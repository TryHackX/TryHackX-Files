<?php

final class PaymentPluginsTest extends RepoTestCase
{
	protected function setUp(): void
	{
		FakeProvider::forget();
	}

	protected function tearDown(): void
	{
		FakeProvider::forget();
	}

	/** @return array<string, array<string, mixed>> */
	private function form(string $plugin): array
	{
		return array_column(PaymentPlugins::form($plugin), null, 'key');
	}

	public function testAnEmptyKeyFieldKeepsTheKey(): void
	{
		FakeProvider::configure('przelewy24');
		$this->assertTrue(PaymentPlugins::save('przelewy24', ['merchant_id' => '999999', 'crc' => '', 'api_key' => '••••••••', 'environment' => 'sandbox', 'currency' => 'eur']));
		$config = P24::config();
		$this->assertSame(['999999', 'p24-crc', 'p24-key', true, 'EUR'], [$config['merchant_id'], $config['crc'], $config['api_key'], $config['sandbox'], $config['currency']]);
		$this->assertTrue(PaymentPlugins::save('przelewy24', ['crc' => 'new-crc']));
		$this->assertSame(['new-crc', '999999'], [P24::config()['crc'], P24::config()['merchant_id']], 'fields that were not sent stay');
		$this->assertTrue(PaymentPlugins::save('przelewy24', [], ['crc']));
		$this->assertSame('', P24::config()['crc']);
		$this->assertFalse(P24::isConfigured());
	}

	public function testWhatIsRefused(): void
	{
		foreach ([
			'unknown' => ['stripe', []],
			'masked' => ['payu', ['client_secret' => '••••••••abc']],
			'environment' => ['payu', ['environment' => 'live']],
			'currency' => ['payu', ['currency' => 'zloty']],
		] as $problem => [$plugin, $values]) {
			$this->assertSame($problem, PaymentPlugins::problem($plugin, $values));
			$this->assertFalse(PaymentPlugins::save($plugin, $values));
		}
		$this->assertNull(PaymentPlugins::problem('payu', ['environment' => 'Production', 'currency' => 'czk', 'md5' => 'x']));
	}

	public function testTheFormNeverCarriesAKey(): void
	{
		FakeProvider::configure('payu');
		$fields = $this->form('payu');
		$this->assertStringNotContainsString('payu-secret', (string) json_encode($fields));
		foreach (['client_secret', 'md5'] as $key) {
			$this->assertSame(['secret', '', true], [$fields[$key]['type'], $fields[$key]['value'], $fields[$key]['saved']]);
		}
		$this->assertSame(['select', ['sandbox', 'production'], 'production'], [$fields['environment']['type'], $fields['environment']['options'], $fields['environment']['value']]);
		$this->assertContains('EUR', $fields['currency']['options']);
		$this->assertSame(['text', '300746'], [$fields['pos_id']['type'], $fields['pos_id']['value']]);

		FakeProvider::configure('payu', 'production', 'HUF');
		$this->assertContains('HUF', $this->form('payu')['currency']['options'], 'a currency saved before the list existed stays selectable');
		FakeProvider::forget();
		$this->assertSame(['sandbox', 'PLN', false], [$this->form('payu')['environment']['value'], $this->form('payu')['currency']['value'], $this->form('payu')['md5']['saved']]);
	}

	public function testAnythingButProductionIsTheTestMode(): void
	{
		FakeProvider::configure('payu', 'production');
		$this->assertFalse(PaymentPlugins::isTestMode('payu'));
		Database::setSetting('payplugin_payu_environment', 'live');
		Database::invalidateSettingsCache();
		$this->assertTrue(PaymentPlugins::isTestMode('payu'));
		$this->assertSame('sandbox', $this->form('payu')['environment']['value'], 'the form shows what is really in use');
	}

	public function testATransferBlockShowsTheDetailsAsText(): void
	{
		$this->assertTrue(PaymentPlugins::save('transfer', ['account_name' => 'A & B <b>', 'account_number' => '12 3456', 'title' => 'Plan']));
		$checkout = PaymentPlugins::checkoutFor('transfer');
		$this->assertSame('html', $checkout['checkout_type']);
		$this->assertStringContainsString('A &amp; B &lt;b&gt;', $checkout['checkout_html']);
		$this->assertNull(CheckoutHtml::problem($checkout['checkout_html']));
		$this->assertTrue(PaymentPlugins::save('link', ['checkout_url' => 'https://buy.example/x']));
		$this->assertSame('https://buy.example/x', PaymentPlugins::checkoutFor('link')['checkout_url']);
		$this->assertNull(PaymentPlugins::checkoutFor('nothing'));
	}

	public function testNewKeysAreNotUsedWithAnOldToken(): void
	{
		FakeProvider::configure('payu');
		$provider = new FakeProvider(['GET */orders/*' => [200, ['orders' => [['status' => 'PENDING']]]]]);
		PayU::orderStatus('A');
		$this->assertNotSame('', Database::getSecretSetting('payu_access_token', ''));
		FakeProvider::configure('payu', 'sandbox');
		$this->assertSame('', Database::getSecretSetting('payu_access_token', ''));
		$this->assertCount(1, $provider->calls);
	}
}
