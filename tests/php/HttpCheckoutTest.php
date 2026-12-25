<?php

final class HttpCheckoutTest extends HttpSalesTestCase
{
	/** @var array<string, mixed> */
	private array $plan = [];

	protected function setUp(): void
	{
		parent::setUp();
		self::setting('premium_enabled', '1');
		$this->plan = $this->makePlan();
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function makePlan(array $fields = []): array
	{
		$group = GroupRepository::save(null, ['name' => 'Sold ' . bin2hex(random_bytes(4))]);
		$saved = PlanRepository::save(null, $fields + [
			'name' => 'Pro', 'group_id' => (int) $group['id'], 'price' => '19 zł', 'amount_minor' => 1900, 'currency' => 'PLN',
			'duration_days' => 30, 'checkout_type' => 'builtin', 'enabled' => 1,
		]);
		$this->assertTrue($saved['success'], $saved['error'] ?? '');
		return PlanRepository::get((int) $saved['id']) ?? [];
	}

	/** @param array<string, string> $fields */
	private function checkout(?array $plan = null, array $fields = [], string $extra = ''): array
	{
		self::refreshCsrf('/premium.php');
		return self::request(
			'POST',
			'/api.php?action=checkout&plan=' . ($plan ?? $this->plan)['id'] . $extra,
			http_build_query($fields + ['_csrf' => self::$csrf, '_idempotency_key' => bin2hex(random_bytes(16))]),
			['Content-Type: application/x-www-form-urlencoded'],
			false
		);
	}

	private function group(int $userId): ?int
	{
		$group = Database::getUserById($userId)['group_id'] ?? null;
		return $group !== null ? (int) $group : null;
	}

	/** @param array<string, mixed> $fields */
	private function p24Notify(string $action, array $fields, ?string $sign = null): int
	{
		$sign ??= hash('sha384', (string) json_encode($fields + ['crc' => 'p24-crc'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		return self::request('POST', '/api.php?action=' . $action, (string) json_encode($fields + ['sign' => $sign]), ['Content-Type: application/json'])['status'];
	}

	/** @param array<string, mixed> $order */
	private function p24Paid(array $order, array $changes = []): array
	{
		return array_replace([
			'merchantId' => 123456, 'posId' => 123456, 'sessionId' => $order['ext_order_id'], 'amount' => (int) $order['amount_minor'],
			'originAmount' => (int) $order['amount_minor'], 'currency' => 'PLN', 'orderId' => 700, 'methodId' => 1, 'statement' => 'p24',
		], $changes);
	}

	public function testBuyingAPlanWithPayU(): void
	{
		$buyer = self::signInFresh('payu' . random_int(1000, 9999));
		$page = self::request('GET', '/premium.php')['body'];
		$this->assertStringContainsString('action=checkout&amp;plan=' . $this->plan['id'], $page);
		$answer = $this->checkout();
		$this->assertSame(200, $answer['status']);
		$order = $this->lastOrder();
		$this->assertStringContainsString('/pay?orderId=' . $order['provider_order_id'], $answer['body']);
		$this->assertSame(PaymentRepository::PENDING, $order['status']);
		$sent = $this->sentTo('POST', '/api/v2_1/orders')[0];
		$this->assertSame(['1900', 'PLN'], [$sent['totalAmount'], $sent['currencyCode']]);

		$back = self::request('GET', '/premium.php?order=' . $order['ext_order_id'])['body'];
		$this->assertStringContainsString('data-order="' . $order['ext_order_id'] . '"', $back);
		$this->assertSame('pending', self::getJson('/api.php?action=order_status&order=' . $order['ext_order_id'])['state'] ?? '');

		$this->assertSame(400, $this->payuNotify($this->paid($order), 'wrong-key'));
		$this->assertNull($this->group($buyer), 'a letter without a valid signature gives nothing');
		$this->assertSame(200, $this->payuNotify($this->paid($order, ['status' => 'PENDING'])));
		$this->assertNull($this->group($buyer));
		$this->assertSame(200, $this->payuNotify($this->paid($order)));
		$this->assertSame((int) $this->plan['group_id'], $this->group($buyer));
		$until = (int) Database::getUserById($buyer)['group_expires_at'];
		$this->assertSame(200, $this->payuNotify($this->paid($order)));
		$this->assertSame($until, (int) Database::getUserById($buyer)['group_expires_at'], 'the same letter twice is one purchase');
		foreach (['PENDING', 'CANCELED'] as $late) {
			$this->assertSame(200, $this->payuNotify($this->paid($order, ['status' => $late])));
			$this->assertSame(PaymentRepository::COMPLETED, $this->row($order['ext_order_id'])['status'], 'a late ' . $late . ' changes nothing');
		}

		$done = self::getJson('/api.php?action=order_status&order=' . $order['ext_order_id']);
		$this->assertSame(['done', 'success'], [$done['state'] ?? '', $done['kind'] ?? '']);
		$back = self::request('GET', '/premium.php?order=' . $order['ext_order_id'])['body'];
		$this->assertStringNotContainsString('data-order=', $back);
		$this->assertSame(1, substr_count($back, 'is-owned'), 'one card is the buyer\'s plan');

		self::signInFresh('payuother' . random_int(1000, 9999));
		$this->assertFalse(self::getJson('/api.php?action=order_status&order=' . $order['ext_order_id'])['success'] ?? true);
		$this->assertStringNotContainsString('premium-notice', self::request('GET', '/premium.php?order=' . $order['ext_order_id'])['body']);
	}

	public function testBuyingAPlanWithPrzelewy24(): void
	{
		$this->provider('przelewy24');
		$buyer = self::signInFresh('p24buyer' . random_int(1000, 9999));
		$answer = $this->checkout();
		$this->assertStringContainsString('/trnRequest/FAKE-', $answer['body']);
		$order = $this->lastOrder();

		$this->assertSame(400, $this->p24Notify('p24_notify', $this->p24Paid($order), 'forged'));
		$this->assertSame(400, $this->p24Notify('p24_notify', $this->p24Paid($order, ['amount' => 100])), 'signed, but for another amount');
		$this->assertSame([], $this->sentTo('PUT', '*/verify'));
		$this->answers(['PUT */verify' => [400, ['error' => 'not yet']]]);
		$this->assertSame(503, $this->p24Notify('p24_notify', $this->p24Paid($order)), 'Przelewy24 should call again');
		$this->assertNull($this->group($buyer));
		$this->answers([]);
		$this->assertSame(200, $this->p24Notify('p24_notify', $this->p24Paid($order)));
		$this->assertSame([700, 1900], [$this->sentTo('PUT', '*/verify')[0]['orderId'], $this->sentTo('PUT', '*/verify')[0]['amount']]);
		$this->assertSame((int) $this->plan['group_id'], $this->group($buyer));
		$this->assertSame(200, $this->p24Notify('p24_notify', $this->p24Paid($order)));
		$this->assertCount(1, $this->sentTo('PUT', '*/verify'), 'a finished order is not confirmed again');
	}

	public function testLettersNobodyWaitsForAreAnsweredWithoutWork(): void
	{
		$this->assertSame(200, $this->payuNotify(['order' => ['extOrderId' => 'unknown', 'status' => 'COMPLETED']]));
		$this->assertSame(400, self::request('POST', '/api.php?action=payu_notify', str_repeat('a', 70000), ['Content-Type: application/json'])['status']);
		$this->assertSame(400, self::request('POST', '/api.php?action=payu_notify', '', ['Content-Type: application/json'])['status']);
		$this->assertSame(404, $this->p24Notify('p24_notify', $this->p24Paid(['ext_order_id' => 'x', 'amount_minor' => 1])), 'Przelewy24 is not set up here');
		$this->assertSame(404, $this->p24Notify('p24_refund_notify', ['orderId' => 1]));
		FakeProvider::forget();
		self::serverSettingsChanged();
		$this->assertSame(404, $this->payuNotify(['order' => ['extOrderId' => 'unknown']]));
		$this->assertSame(2, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('audit_log') . "` WHERE `action` LIKE 'payu_notify%'")->fetchColumn(), 'one line for each kind of refusal');
	}

	public function testTheCheckoutSaysNoBeforeAnyMoneyMoves(): void
	{
		$error = fn(array $answer): string => preg_match('/[?&]err=([a-z_]+)/', $answer['fields']['location'] ?? '', $match) ? $match[1] : 'HTTP ' . $answer['status'];
		self::freshSession();
		$this->assertContains($error($this->checkout()), ['login', 'HTTP 401'], 'a guest has no account to put the plan on');

		$name = 'checkno' . random_int(1000, 9999);
		$buyer = self::signInFresh($name);
		$this->assertSame('currency', $error($this->checkout($this->makePlan(['currency' => 'EUR']))));
		$this->assertSame('plan', $error($this->checkout(['id' => 999999])));
		foreach (['link', 'none', 'html'] as $type) {
			$this->assertSame('plan', $error($this->checkout($this->makePlan(['checkout_type' => $type, 'checkout_url' => 'https://shop.example/']))), 'sold in another way: ' . $type);
		}
		$this->assertSame('code', $error($this->checkout(null, [], '&code=NOTHING')));
		PromoCodeRepository::save(null, ['code' => 'LAST', 'percent_off' => 50, 'max_uses' => 1, 'enabled' => 1]);
		PaymentRepository::start('payu', (int) $this->plan['id'], self::freshUser('faster' . random_int(1000, 9999)), 950, 'PLN', PromoCodeRepository::findByCode('LAST'));
		$this->assertSame('code_busy', $error($this->checkout(null, [], '&code=LAST')));
		$busy = self::getJson('/api.php?action=promo_check&code=LAST');
		$this->assertSame([false, true], [$busy['valid'] ?? null, $busy['busy'] ?? null]);
		foreach (['currency', 'code_busy', 'switch', 'owned_forever', 'email_long', 'unconfigured'] as $code) {
			$this->assertStringContainsString('premium-notice is-error', self::request('GET', '/premium.php?err=' . $code)['body'], $code . ' is explained on the page');
		}

		$other = $this->makePlan(['name' => 'Max']);
		$this->assertTrue(PlanRepository::grant($buyer, $other)['success']);
		$page = self::request('GET', '/premium.php')['body'];
		$this->assertStringContainsString('name="switch" value="1" required', $page);
		$this->assertSame('switch', $error($this->checkout()));
		$this->assertSame(200, $this->checkout(null, ['switch' => '1'])['status']);
		Database::getInstance()->prepare('UPDATE `' . Database::table('users') . '` SET `group_expires_at` = NULL WHERE `id` = ?')->execute([$buyer]);
		$this->assertSame('owned_forever', $error($this->checkout($other)));
		$this->assertCount(1, $this->sentTo('POST', '/api/v2_1/orders'));

		$this->provider('payu', 'sandbox');
		$this->assertSame('unconfigured', $error($this->checkout(null, ['switch' => '1'])), 'play money buys nothing');
		$this->assertStringNotContainsString('plan-checkout-form', self::request('GET', '/premium.php')['body']);
		self::signInAdmin();
		$this->assertStringContainsString('fa-flask', self::request('GET', '/premium.php')['body']);
		$this->assertSame(200, $this->checkout()['status'], 'an administrator can try the whole way');
		$this->assertSame(1, (int) $this->lastOrder()['is_test']);
	}

	public function testAPromoCodeIsPricedByTheServer(): void
	{
		self::signInFresh('promo' . random_int(1000, 9999));
		$linked = $this->makePlan(['name' => 'Elsewhere', 'checkout_type' => 'link', 'checkout_url' => 'https://shop.example/']);
		PromoCodeRepository::save(null, ['code' => 'SPRING', 'percent_off' => 20, 'enabled' => 1]);
		$answer = self::getJson('/api.php?action=promo_check&code=spring');
		$this->assertTrue($answer['valid'] ?? false);
		$this->assertArrayHasKey((string) $this->plan['id'], $answer['prices']);
		$this->assertArrayNotHasKey((string) $linked['id'], $answer['prices'], 'another shop knows nothing of this code');
		$this->assertStringContainsString('15', $answer['prices'][(string) $this->plan['id']]);
		$this->assertSame(200, $this->checkout(null, [], '&code=SPRING')['status']);
		$this->assertSame('1520', $this->sentTo('POST', '/api/v2_1/orders')[0]['totalAmount']);
	}

	public function testARefundFromThePanelWithPayU(): void
	{
		$buyer = self::signInFresh('refund' . random_int(1000, 9999));
		$this->checkout();
		$order = $this->lastOrder();
		$this->assertSame(200, $this->payuNotify($this->paid($order)));

		self::signInAdmin();
		$payments = self::getJson('/api.php?action=premium_payments');
		$this->assertTrue($payments['payments'][0]['refundable'] ?? false);
		$this->assertStringNotContainsString('processing_token', (string) json_encode($payments));
		$preview = self::getJson('/api.php?action=premium_refund_preview&ext_order_id=' . $order['ext_order_id']);
		$this->assertTrue($preview['success'] ?? false, (string) json_encode($preview));
		$this->assertSame('PayU', $preview['provider']);
		$this->assertNotSame('', $preview['effect']);
		$this->answers(['POST */refunds' => [200, ['status' => ['statusCode' => 'SUCCESS'], 'refund' => ['refundId' => '77', 'status' => 'PENDING']]]]);
		$refund = self::postJson('/api.php?action=admin_premium_refund', ['ext_order_id' => $order['ext_order_id']]);
		$this->assertSame([true, true], [$refund['success'] ?? null, $refund['pending'] ?? null], (string) json_encode($refund));
		$this->assertSame((int) $this->plan['group_id'], $this->group($buyer));

		$letter = static fn(string $status, string $amount): array => ['orderId' => $order['provider_order_id'], 'refund' => ['refundId' => '77', 'amount' => $amount, 'status' => $status]];
		$this->assertSame(200, $this->payuNotify($letter('FINALIZED', '500')));
		$this->assertSame(PaymentRepository::REFUNDING, $this->row($order['ext_order_id'])['status'], 'a part is not the whole');
		$this->assertSame(200, $this->payuNotify($letter('FINALIZED', '1900')));
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($order['ext_order_id'])['status']);
		$this->assertNull($this->group($buyer));
		$this->assertSame(200, $this->payuNotify($letter('FINALIZED', '1900')));
		$this->assertFalse(self::postJson('/api.php?action=admin_premium_refund', ['ext_order_id' => $order['ext_order_id']])['success'] ?? true);
	}

	public function testARefundMadeAtPayUReachesThePlan(): void
	{
		$buyer = self::signInFresh('outside' . random_int(1000, 9999));
		$this->checkout();
		$order = $this->lastOrder();
		$this->payuNotify($this->paid($order));
		$letter = static fn(string $status): array => ['orderId' => $order['provider_order_id'], 'extOrderId' => $order['ext_order_id'], 'refund' => ['refundId' => '5', 'amount' => '1900', 'status' => $status]];
		$this->assertSame(200, $this->payuNotify($letter('CANCELED')));
		$this->assertSame(PaymentRepository::COMPLETED, $this->row($order['ext_order_id'])['status']);
		$this->assertSame(200, $this->payuNotify($letter('FINALIZED')));
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($order['ext_order_id'])['status']);
		$this->assertNull($this->group($buyer));
	}

	public function testARefundFromThePanelWithPrzelewy24(): void
	{
		$this->provider('przelewy24');
		$buyer = self::signInFresh('p24refund' . random_int(1000, 9999));
		$this->checkout();
		$order = $this->lastOrder();
		$this->p24Notify('p24_notify', $this->p24Paid($order));
		self::signInAdmin();
		$this->answers(['POST */transaction/refund' => [201, ['data' => [['status' => true]], 'responseCode' => 0]]]);
		$this->assertTrue(self::postJson('/api.php?action=admin_premium_refund', ['ext_order_id' => $order['ext_order_id']])['pending'] ?? false);
		$context = RefundLedger::context($this->row($order['ext_order_id']));
		$letter = static fn(array $changes = []): array => array_replace([
			'orderId' => 700, 'sessionId' => $order['ext_order_id'], 'refundsUuid' => $context['refundsUuid'], 'merchantId' => 123456, 'amount' => 1900, 'currency' => 'PLN', 'status' => 0,
		], $changes);
		$this->assertSame(400, $this->p24Notify('p24_refund_notify', $letter(), 'forged'));
		$this->assertSame(409, $this->p24Notify('p24_refund_notify', $letter(['amount' => 100])));
		$this->assertSame(PaymentRepository::REFUNDING, $this->row($order['ext_order_id'])['status']);
		$this->assertSame(200, $this->p24Notify('p24_refund_notify', $letter()));
		$this->assertSame(PaymentRepository::REFUNDED, $this->row($order['ext_order_id'])['status']);
		$this->assertNull($this->group($buyer));
	}

	public function testAnOrderThatCannotBeDeliveredIsShownAndTriedAgain(): void
	{
		$buyer = self::signInFresh('held' . random_int(1000, 9999));
		$this->checkout();
		$order = $this->lastOrder();
		$this->assertSame(200, $this->payuNotify($this->paid($order, ['totalAmount' => '1'])), 'PayU need not call again');
		$held = self::getJson('/api.php?action=order_status&order=' . $order['ext_order_id']);
		$this->assertSame(['held', 'warning'], [$held['state'] ?? '', $held['kind'] ?? '']);

		self::signInAdmin();
		$stuck = self::getJson('/api.php?action=premium_payments&status=STUCK')['payments'][0];
		$this->assertSame([true, true], [$stuck['stuck'], $stuck['refundable']]);
		$this->assertNotSame('', $stuck['stuck_text']);
		$this->answers(['GET */orders/*' => [200, ['orders' => [['status' => 'COMPLETED', 'totalAmount' => '1', 'currencyCode' => 'PLN']]]]]);
		$this->assertFalse(self::postJson('/api.php?action=admin_premium_retry', ['ext_order_id' => $order['ext_order_id']])['success'] ?? true);
		$this->answers(['GET */orders/*' => [200, ['orders' => [['status' => 'COMPLETED', 'totalAmount' => '1900', 'currencyCode' => 'PLN']]]]]);
		$this->assertTrue(self::postJson('/api.php?action=admin_premium_retry', ['ext_order_id' => $order['ext_order_id']])['success'] ?? false);
		$this->assertSame((int) $this->plan['group_id'], $this->group($buyer));
		$this->assertFalse(self::postJson('/api.php?action=admin_premium_retry', ['ext_order_id' => $order['ext_order_id']])['success'] ?? true, 'nothing to try again');
	}

	public function testTheProviderFormKeepsItsKeysToItself(): void
	{
		self::setting('default_language', 'en');
		self::signInAdmin();
		$plugins = array_column(self::getJson('/api.php?action=admin_payment_plugins')['plugins'] ?? [], null, 'id');
		$this->assertStringNotContainsString('payu-secret', (string) json_encode($plugins));
		$this->assertTrue($plugins['payu']['active']);
		$save = static fn(array $body): array => self::postJson('/api.php?action=admin_payment_plugin_save', $body + ['id' => 'payu', 'values' => []]);
		$this->assertSame(self::english('panel.plug.err_currency'), $save(['values' => ['currency' => 'zloty']])['error'] ?? '');
		$this->assertTrue($save(['values' => ['environment' => 'production', 'client_secret' => '']])['success'] ?? false);
		$this->assertSame('payu-secret', PayU::config()['client_secret']);
		$this->assertTrue($save(['clear' => ['client_secret']])['success'] ?? false);
		Database::invalidateSettingsCache();
		$this->assertSame('', PayU::config()['client_secret']);
	}

	public function testAGrantFromAnotherShopIsWrittenDownAndAnnounced(): void
	{
		$name = 'external' . random_int(1000, 9999);
		$buyer = self::freshUser($name);
		Database::setSecretSetting('premium_api_token', 'right-token');
		self::serverSettingsChanged();
		$activate = static fn(string $reference): array => json_decode(self::request('POST', '/api.php?action=premium_activate', (string) json_encode([
			'user' => $name, 'username' => $name, 'plan_id' => (int) Database::getInstance()->query('SELECT MAX(`id`) FROM `' . Database::table('plans') . '`')->fetchColumn(), 'reference' => $reference,
		]), ['Content-Type: application/json', 'Authorization: Bearer right-token'])['body'], true) ?: [];
		$first = $activate('shop-1');
		$this->assertTrue($first['success'] ?? false, (string) json_encode($first));
		$until = (int) Database::getUserById($buyer)['group_expires_at'];
		$activate('shop-1');
		$this->assertSame($until, (int) Database::getUserById($buyer)['group_expires_at'], 'the same order twice is one grant');
		$this->assertSame(1, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('payments') . "` WHERE `kind` = 'external_grant'")->fetchColumn());
		$this->assertSame(1, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('notifications') . "` WHERE `type` = 'plan.granted'")->fetchColumn());
	}
}
