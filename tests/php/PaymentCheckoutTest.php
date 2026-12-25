<?php

final class PaymentCheckoutTest extends SalesTestCase
{
	/** @var array<string, mixed> */
	private array $session = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->session = $_SESSION ?? [];
		$_SESSION = [];
	}

	protected function tearDown(): void
	{
		$_SESSION = $this->session;
		parent::tearDown();
	}

	private function begin(string $provider, string $ext): array
	{
		return PaymentCheckout::begin($provider, $ext, [
			'amount_minor' => 1900,
			'currency' => 'PLN',
			'description' => 'Pro',
			'customer_ip' => '203.0.113.5',
			'continue_url' => 'https://files.example/premium.php?order=' . $ext,
		], Database::getUserById($this->userId) ?? [], 'plan #1');
	}

	public function testTheCheckoutOpensOnlyForMoneyItCanTake(): void
	{
		$this->assertSame('payu', PaymentCheckout::provider());
		$this->assertNull(PaymentCheckout::problem('payu', ['currency' => 'pln']));
		$this->assertSame('currency', PaymentCheckout::problem('payu', ['currency' => 'EUR']));
		$this->assertSame('unconfigured', PaymentCheckout::problem(null, ['currency' => 'PLN']));

		FakeProvider::configure('payu', 'sandbox');
		$this->assertSame('unconfigured', PaymentCheckout::problem('payu', ['currency' => 'PLN']), 'a visitor must not get a plan for play money');
		$_SESSION['is_admin'] = true;
		$this->assertNull(PaymentCheckout::problem('payu', ['currency' => 'PLN']), 'an administrator may try it');

		FakeProvider::configure('przelewy24', 'production', 'EUR');
		$this->assertSame('przelewy24', PaymentCheckout::provider(), 'the provider saved last is the one in use');
		$this->assertNull(PaymentCheckout::problem('przelewy24', ['currency' => 'EUR']));
		FakeProvider::forget();
		$this->assertNull(PaymentCheckout::provider());
	}

	public function testAStartedPaymentCanBeResumed(): void
	{
		foreach (['payu', 'przelewy24'] as $name) {
			$ext = (string) PaymentRepository::start($name, (int) $this->plan['id'], $this->userId, 1900, 'PLN');
			$provider = new FakeProvider([
				'POST */orders' => [302, ['status' => ['statusCode' => 'SUCCESS'], 'redirectUri' => 'https://secure.payu.com/pay/1', 'orderId' => 'PU1']],
				'POST */transaction/register' => [200, ['data' => ['token' => 'tok'], 'responseCode' => 0]],
			]);
			$result = $this->begin($name, $ext);
			$this->assertTrue($result['success']);
			$row = $this->row($ext);
			$this->assertSame(PaymentRepository::PENDING, $row['status']);
			$this->assertSame($result['redirectUri'], PaymentCheckout::resumeUrl($row));
			$this->assertSame($name === 'payu' ? 'PU1' : null, $row['provider_order_id']);
			$sent = $provider->calls[0]['body'];
			$this->assertSame($ext, $sent[$name === 'payu' ? 'extOrderId' : 'sessionId']);
			$this->assertStringEndsWith($name === 'payu' ? 'payu_notify' : 'p24_notify', $sent[$name === 'payu' ? 'notifyUrl' : 'urlStatus']);
		}
	}

	public function testAnOrderTheProviderRefusedIsClosed(): void
	{
		foreach ([
			[[400, ['status' => ['statusCode' => 'ERROR', 'codeLiteral' => 'INVALID_CURRENCY']]], 'INVALID_CURRENCY'],
			[[302, ['status' => ['statusCode' => 'SUCCESS'], 'redirectUri' => 'javascript:alert(1)', 'orderId' => 'X']], 'unusable_payment_url'],
		] as [$answer, $error]) {
			$ext = $this->order();
			new FakeProvider(['POST */orders' => $answer]);
			$this->assertSame(['success' => false, 'error' => $error], $this->begin('payu', $ext));
			$this->assertSame(PaymentRepository::CANCELED, $this->row($ext)['status']);
			$this->assertSame('', PaymentCheckout::resumeUrl($this->row($ext)));
		}

		$this->changeBuyer(['email' => str_repeat('a', 45) . '@example.test']);
		$ext = $this->order('przelewy24');
		$provider = new FakeProvider();
		$this->assertSame('email_long', $this->begin('przelewy24', $ext)['error']);
		$this->assertSame([], $provider->calls, 'Przelewy24 takes at most 50 characters');
	}

	public function testAnAddressFromTheLedgerIsCheckedBeforeItIsUsed(): void
	{
		foreach (['http://pay.example/', 'javascript:alert(1)', '//pay.example', ''] as $url) {
			$this->assertSame('', PaymentCheckout::resumeUrl(['meta' => json_encode(['checkout_url' => $url])]), $url);
		}
		$this->assertSame('https://pay.example/1', PaymentCheckout::resumeUrl(['meta' => '{"checkout_url":"https://pay.example/1"}']));
	}

	public function testTheNoticeAfterAPayment(): void
	{
		$notice = fn(string $ext, bool $error = false): array => array_slice(PaymentCheckout::notice($ext, $this->userId, $error) ?? [], 0, 2);
		$ext = $this->order();
		$this->assertSame(['state' => 'pending', 'kind' => 'info'], $notice($ext));
		$this->assertSame(['state' => 'canceled', 'kind' => 'error'], $notice($ext, true), 'the buyer gave up at the provider');
		$this->change($ext, ['fulfillment_last_error' => PaymentReconciler::PERMANENT . 'plan_group_missing']);
		$this->assertSame(['state' => 'held', 'kind' => 'warning'], $notice($ext, true), 'the money arrived, whatever the address says');
		$this->change($ext, ['fulfillment_last_error' => 'plan_grant_failed']);
		$this->assertSame(['state' => 'pending', 'kind' => 'info'], $notice($ext));
		foreach ([PaymentRepository::CANCELED => 'canceled', PaymentRepository::REFUNDING => 'refunded', PaymentRepository::REFUNDED => 'refunded'] as $status => $state) {
			$this->change($ext, ['status' => $status]);
			$this->assertSame($state, $notice($ext)['state'], $status);
		}
		$paid = $this->bought();
		$this->assertSame(['state' => 'done', 'kind' => 'success'], $notice($paid, true));

		$this->assertNull(PaymentCheckout::notice($paid, $this->adminId), 'somebody else\'s order');
		$this->assertNull(PaymentCheckout::notice($paid, 0));
		$this->assertNull(PaymentCheckout::notice('nothing', $this->userId));
		PaymentRepository::recordAdminAction(PaymentRepository::KIND_ADMIN_GRANT, (int) $this->plan['id'], $this->userId, $this->adminId);
		$given = Database::getInstance()->query('SELECT `ext_order_id` FROM `' . Database::table('payments') . "` WHERE `kind` = 'admin_grant'")->fetchColumn();
		$this->assertNull(PaymentCheckout::notice((string) $given, $this->userId), 'a gift is not an order');
	}

	public function testReplacedOrdersDoNotPileUp(): void
	{
		PromoCodeRepository::save(null, ['code' => 'ONCE', 'percent_off' => 10, 'max_uses' => 1, 'enabled' => 1]);
		$code = static fn(): array => PromoCodeRepository::findByCode('ONCE') ?? [];
		$first = PaymentRepository::start('payu', (int) $this->plan['id'], $this->userId, 1710, 'PLN', $code());
		$this->assertNotNull($first);
		$busy = false;
		$this->assertNotNull(PromoCodeRepository::validate('ONCE', (int) $this->plan['id'], $this->userId, $busy), 'the buyer\'s own started payment does not block the code');
		$this->assertNull(PromoCodeRepository::validate('ONCE', (int) $this->plan['id'], $this->adminId, $busy));
		$this->assertTrue($busy, 'for others it is taken for now, not wrong');

		PaymentRepository::clearOpenPlanOrders($this->userId, (int) $this->plan['id'], 'ONCE');
		$this->assertSame(0, (int) $code()['reserved_count']);
		$this->assertSame(PaymentRepository::NEW, $this->row((string) $first)['status'], 'the first payment can still be finished');
		$second = PaymentRepository::start('payu', (int) $this->plan['id'], $this->userId, 1710, 'PLN', $code());
		$this->assertNotNull($second);

		foreach ([$first, $second] as $ext) {
			$this->assertTrue(PaymentReconciler::fulfil($this->row((string) $ext), 1710, 'PLN', 'notify'), 'both were paid, both are delivered');
		}
		PromoCodeRepository::validate('ONCE', (int) $this->plan['id'], $this->adminId, $busy);
		$this->assertFalse($busy, 'used up, not busy');

		$open = [];
		for ($i = 0; $i < 7; $i++) {
			PaymentRepository::clearOpenPlanOrders($this->userId, (int) $this->plan['id'], '');
			$open[] = $this->order();
		}
		$states = array_map(fn(string $ext): string => (string) $this->row($ext)['status'], $open);
		$this->assertSame(5, count(array_keys($states, PaymentRepository::NEW, true)));
		$this->assertSame([PaymentRepository::CANCELED, PaymentRepository::CANCELED], array_slice($states, 0, 2), 'the oldest go first');
	}
}
