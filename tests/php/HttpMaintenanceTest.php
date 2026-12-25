<?php

final class HttpMaintenanceTest extends HttpTestCase
{
	private static function signInDuringMaintenance(string $username, string $password): array
	{
		self::$cookies = [];
		self::refreshCsrf('/?action=login');
		return self::postJson('/api.php?action=user_login', ['username' => $username, 'password' => $password]);
	}

	public function testMaintenanceLeavesTheWholeSignInOpen(): void
	{
		self::freshSession();
		self::setting('maintenance_mode', '1');
		$this->assertSame(200, self::getJson('/api.php?action=config')['status']);
		$this->assertSame(200, self::getJson('/api.php?action=config')['status']);
		$this->assertSame(200, self::getJson('/api.php?action=session')['status']);
		$twoFactor = self::postJson('/api.php?action=user_2fa_login', ['code' => '123456']);
		$this->assertSame(200, $twoFactor['status'], 'the 2FA step is reachable');
		$this->assertSame(503, self::getJson('/api.php?action=check_username&username=someone')['status']);
	}

	public function testMaintenanceClosesTheSiteButLeavesAWayIn(): void
	{
		$keys = [];
		foreach ([
			'admin' => (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'],
			'user' => self::freshUser('httpmaintuser'),
		] as $who => $ownerId) {
			$keys[$who] = 'fh_' . bin2hex(random_bytes(24));
			Database::createApiKey($ownerId, hash('sha256', $keys[$who]), substr($keys[$who], 0, 11), 'HTTP ' . $who . ' key');
		}
		$open = self::request('GET', '/?action=login')['body'];
		$this->assertStringContainsString('data-auth-tab="register"', $open, 'outside maintenance sign-up is offered');
		$this->assertStringContainsString('id="userStats"', $open);

		self::setting('maintenance_mode', '1');
		self::$cookies = [];
		$home = self::request('GET', '/');
		$this->assertSame([503, '600'], [$home['status'], $home['fields']['retry-after'] ?? null]);
		$this->assertStringNotContainsString('class="auth-message show warning"', $home['body']);
		$this->assertStringContainsString('href="' . self::$base . '/?action=login"', $home['body']);
		$this->assertStringNotContainsString('href="' . self::$base . '/"', $home['body'], 'no link back to itself');
		$this->assertStringNotContainsString('id="loginForm"', $home['body']);

		$signInPage = self::request('GET', '/?action=login');
		$this->assertSame(503, $signInPage['status']);
		$this->assertStringContainsString('id="loginForm"', $signInPage['body']);
		foreach (['/assets/js/api.js', '/assets/js/auth.js', '/assets/css/base.css'] as $asset) {
			$this->assertStringContainsString($asset, $signInPage['body']);
		}
		$this->assertStringNotContainsString('data-auth-tab="register"', $signInPage['body']);
		$this->assertStringNotContainsString('data-auth-action="recovery"', $signInPage['body']);
		$this->assertStringNotContainsString('id="userStats"', $signInPage['body']);

		foreach (['/download.php?id=doesnotexist1', '/collection.php?id=doesnotexist1', '/premium.php'] as $page) {
			$this->assertSame(503, self::request('GET', $page)['status'], $page);
		}
		$notify = self::request('POST', '/api.php?action=payu_notify', '{}', ['Content-Type: application/json']);
		$this->assertNotSame(503, $notify['status']);
		$this->assertSame(503, self::request('GET', '/api/v1/whoami', null, ['Authorization: Bearer ' . $keys['user']])['status']);
		$this->assertSame(200, self::request('GET', '/api/v1/whoami', null, ['Authorization: Bearer ' . $keys['admin']])['status']);

		$this->assertTrue(self::signInDuringMaintenance('httpmaintuser', self::USER_PASSWORD)['success'] ?? false);
		$panel = self::request('GET', '/panel.php?tab=myfiles');
		$this->assertSame(503, $panel['status']);
		$this->assertStringNotContainsString('id="myFilesBody"', $panel['body']);

		$this->assertTrue(self::signInDuringMaintenance(self::ADMIN, self::ADMIN_PASSWORD)['success'] ?? false);
		$adminPanel = self::request('GET', '/panel.php?tab=dashboard');
		$this->assertSame(200, $adminPanel['status']);
		$this->assertStringContainsString('id="dashFiles"', $adminPanel['body']);
		$pages = ['/', '/download.php?id=' . self::storeFile('seen.txt', 'x'), '/panel.php?tab=files'];
		foreach ($pages as $page) {
			$body = self::request('GET', $page . (str_contains($page, '?') ? '&' : '?') . 'lang=en')['body'];
			$this->assertStringContainsString(self::english('error.maintenance_bar'), $body, $page);
			$this->assertStringContainsString('tab=settings&amp;stab=general">' . self::english('error.maintenance_open'), $body, $page);
		}
		self::setting('maintenance_mode', '0');
		$this->assertStringNotContainsString(self::english('error.maintenance_bar'), self::request('GET', '/?lang=en')['body']);
	}

	public function testARecentlyFailedMigrationAnswers503WithoutRerunningIt(): void
	{
		$pdo = Database::getInstance();
		$journal = Database::table('migration_journal');
		$version = Database::CURRENT_SCHEMA_VERSION;
		$read = $pdo->prepare("SELECT * FROM `{$journal}` WHERE `version` = ?");
		$read->execute([$version]);
		$saved = $read->fetch(PDO::FETCH_ASSOC);
		$pdo->prepare(
			"INSERT INTO `{$journal}` (`version`, `status`, `attempts`, `started_at`, `finished_at`, `last_error`)
			 VALUES (?, 'failed', 1, ?, ?, 'injected failure')
			 ON DUPLICATE KEY UPDATE `status` = 'failed', `finished_at` = VALUES(`finished_at`),
			  `last_error` = VALUES(`last_error`)"
		)->execute([$version, time(), time()]);
		$read->execute([$version]);
		$failedAttempts = (int) $read->fetch(PDO::FETCH_ASSOC)['attempts'];
		self::setting('schema_ready', '0');
		try {
			$page = self::request('GET', '/index.php');
			$this->assertSame(503, $page['status']);
			$this->assertContains('Retry-After: 300', $page['headers']);
			$this->assertDoesNotMatchRegularExpression('/Fatal error|Uncaught/', $page['body']);
			$read->execute([$version]);
			$row = $read->fetch(PDO::FETCH_ASSOC);
			$this->assertSame('failed', $row['status'], 'the failed step was not re-run');
			$this->assertSame($failedAttempts, (int) $row['attempts']);
		} finally {
			$pdo->prepare("DELETE FROM `{$journal}` WHERE `version` = ?")->execute([$version]);
			if (is_array($saved)) {
				self::insertRow('migration_journal', $saved);
			}
			self::setting('schema_ready', '1');
		}
		$this->assertSame(200, self::request('GET', '/index.php')['status']);
	}
}
