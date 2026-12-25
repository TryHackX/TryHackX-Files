<?php

final class HttpPaymentsTest extends HttpTestCase
{
	public function testPromoCheckRequiresNothingButRejectsJunk(): void
	{
		self::signInFresh('httppromo');
		$d = self::getJson('/api.php?action=promo_check&code=NO-SUCH-CODE');
		$this->assertTrue($d['success'] ?? false);
		$this->assertFalse($d['valid'] ?? true);
	}

	public function testInvoiceIs404WhileDisabled(): void
	{
		$buyer = self::signInFresh('httpinvoice');
		$group = GroupRepository::save(null, ['name' => 'Invoice ' . bin2hex(random_bytes(3))]);
		$plan = PlanRepository::save(null, [
			'name' => 'Invoice plan',
			'kind' => 'paid',
			'group_id' => (int) $group['id'],
			'amount_minor' => 1900,
			'currency' => 'PLN',
			'duration_days' => 30,
			'checkout_type' => 'builtin',
			'enabled' => 1,
		]);
		$order = (string) PaymentRepository::start('payu', (int) $plan['id'], $buyer, 1900, 'PLN');
		Database::getInstance()->prepare(
			'UPDATE `' . Database::table('payments') . '` SET `status` = ?, `granted_at` = ? WHERE `ext_order_id` = ?'
		)->execute([PaymentRepository::COMPLETED, time(), $order]);

		self::setting('invoice_enabled', '0');
		$path = '/api.php?action=invoice&order=' . rawurlencode($order);
		$this->assertSame(404, self::request('GET', $path)['status']);
		self::setting('invoice_enabled', '1');
		$this->assertSame(200, self::request('GET', $path)['status']);
	}

	public function testRefusedPremiumActivationIsAuditedOncePerWindow(): void
	{
		Database::setSecretSetting('premium_api_token', 'right-token');
		self::serverSettingsChanged();
		for ($i = 0; $i < 5; $i++) {
			$answer = self::request('POST', '/api.php?action=premium_activate', '{}', [
				'Content-Type: application/json',
				'Authorization: Bearer wrong-token',
			]);
			$this->assertStringContainsString('"success":false', $answer['body']);
		}
		$this->assertSame(1, (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('audit_log') . "` WHERE `action` = 'premium_activate_denied'"
		)->fetchColumn());
	}

	public function testAdsBuyerSurfaceReportsDisabledCleanly(): void
	{
		$group = Database::saveGroup(null, ['name' => 'HTTP ads buyers', 'permissions' => ['ads.buy']]);
		$this->assertTrue($group['success'] ?? false);
		$this->assertTrue(Database::setUserGroup(self::signInFresh('httpadbuyer'), (int) $group['id']));
		$d = self::getJson('/api.php?action=my_ads');
		$this->assertSame(200, $d['status']);
		$this->assertTrue($d['success'] ?? false);
		$this->assertIsArray($d['ads'] ?? null);
	}

	public function testTheSwitchedOffPlansPageLinksBackHome(): void
	{
		$page = self::request('GET', '/premium.php');
		$this->assertSame(404, $page['status']);
		$this->assertStringContainsString('class="onward" href="' . self::$base . '/"', $page['body']);
	}
}
