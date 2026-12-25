<?php

final class HttpSignInTest extends HttpTestCase
{
	protected static function serverEnvironment(): array
	{
		return self::startCaptchaProvider();
	}

	public function testGuessesAtAnAccountAskForACaptchaTheOwnerCanSolve(): void
	{
		self::switchCaptchaOn();
		self::setting('recaptcha_on_admin', '0');
		self::setting('recaptcha_login_attempt_threshold', '3');
		self::freshUser('httpcaptcha');
		self::freshSession();
		$signIn = static fn(string $password, string $ip, string $captcha = ''): array => self::json('POST', '/api.php?action=user_login', [
			'username' => 'httpcaptcha',
			'password' => $password,
			'captcha_response' => $captcha,
		], $ip);

		self::awaitFreshWindow(RateLimiter::limitsFor('login_account')[1], 20);
		for ($i = 1; $i <= 10; $i++) {
			$wrong = $signIn('Wrong' . $i . 'Pass!', '203.0.113.' . $i);
			$this->assertFalse($wrong['success'] ?? true);
			$this->assertSame($i === 10, $wrong['require_captcha'] ?? false, 'the captcha is announced only when the next attempt needs it');
		}

		$owner = '198.51.100.20';
		$asked = $signIn(self::USER_PASSWORD, $owner);
		$this->assertSame(400, $asked['status']);
		$this->assertTrue($asked['require_captcha'] ?? false);
		$this->assertTrue($signIn(self::USER_PASSWORD, $owner, 'not-solved')['require_captcha'] ?? false);
		$this->assertTrue($signIn(self::USER_PASSWORD, $owner, 'solved')['success'] ?? false);
	}

	public function testAnOlderPasswordHashIsRenewedWithoutEndingSessions(): void
	{
		$id = self::makeUser([
			'username' => 'httpoldhash',
			'password_hash' => password_hash(self::USER_PASSWORD, PASSWORD_BCRYPT, ['cost' => 5]),
		]);
		$version = (int) Database::getUserById($id)['session_version'];
		$this->assertTrue(self::signIn('httpoldhash')['success'] ?? false);
		$user = Database::getUserById($id);
		$this->assertFalse(PasswordPolicy::needsRehash((string) $user['password_hash']));
		$this->assertTrue(password_verify(self::USER_PASSWORD, (string) $user['password_hash']));
		$this->assertSame($version, (int) $user['session_version']);
	}

	public function testLoginFlowWithCsrfAndSession(): void
	{
		self::freshUser('httpuser');
		$signedIn = self::signIn('httpuser');
		$this->assertTrue($signedIn['success'] ?? false, 'seeded user should sign in: ' . json_encode($signedIn));

		$count = self::getJson('/api.php?action=notification_count');
		$this->assertTrue($count['success'] ?? false);
		$this->assertArrayHasKey('unread', $count);
	}

	public function testDeactivatedBrowserSessionLosesAccessOnTheNextRequest(): void
	{
		$id = self::signInFresh('httpdeactivated');
		$this->assertTrue(Database::updateUserStatus($id, 0));

		$count = self::getJson('/api.php?action=notification_count');
		$this->assertFalse($count['success'] ?? true);
		$this->assertNotSame(200, $count['status']);
	}

	public function testADeviceCookieRestoresTheSessionButNotThePanel(): void
	{
		self::setting('login_remember_enabled', '1');
		self::setting('panel_reauth_minutes', 30);
		self::setting('panel_reauth_scope', 'staff');

		self::signInAdmin(3600);
		$this->assertArrayHasKey('fh_remember', self::$cookies, 'a duration must issue a cookie');
		$this->assertStringContainsString(
			'id="dashFiles"',
			self::request('GET', '/panel.php?tab=dashboard')['body'],
			'a fresh password opens the panel'
		);

		self::closeBrowser();

		$restored = self::request('GET', '/panel.php?tab=dashboard');
		$this->assertSame(200, $restored['status'], 'the cookie should restore the session');
		$this->assertStringNotContainsString('id="dashFiles"', $restored['body'], 'but not open the panel');
		$this->assertStringContainsString('value="panel_reauth"', $restored['body']);

		$this->assertStringContainsString('/assets/css/base.css', $restored['body']);
		$this->assertStringContainsString('/assets/css/index.css', $restored['body']);
		$this->assertStringContainsString('class="bg-wrap"', $restored['body']);
		$this->assertMatchesRegularExpression('/name="username"[^>]*autocomplete="username"/', $restored['body']);
		$this->assertDoesNotMatchRegularExpression('/<form method="post" autocomplete="off"/', $restored['body']);
		$this->assertStringContainsString('class="auth-box reauth-box"', $restored['body']);
		$this->assertStringContainsString('class="auth-input"', $restored['body']);
		$this->assertStringContainsString('class="auth-submit"', $restored['body']);
		$this->assertMatchesRegularExpression(
			'/\.reauth-shell\s*\{[^}]*align-items:\s*flex-start/',
			$restored['body'],
			'the card sits below the top edge, not dead centre'
		);

		self::refreshCsrf();
		$wrong = self::postForm('/panel.php', ['action' => 'panel_reauth', 'password' => 'NotThePassword1!']);
		$this->assertStringContainsString('value="panel_reauth"', $wrong['body'], 'a wrong password opens nothing');

		$right = self::postForm('/panel.php', ['action' => 'panel_reauth', 'password' => self::ADMIN_PASSWORD]);
		$this->assertSame(200, $right['status']);
		$this->assertStringContainsString('id="dashFiles"', $right['body'], 'the right password opens it');
		$this->assertStringContainsString(
			'id="dashFiles"',
			self::request('GET', '/panel.php?tab=dashboard')['body']
		);
	}

	public function testADeviceCookieRestoresTheSessionOnPublicPagesAndTheApi(): void
	{
		self::setting('login_remember_enabled', '1');
		self::freshUser('httpremember');
		$signedIn = self::signIn('httpremember', self::USER_PASSWORD, 3600);
		$this->assertTrue($signedIn['success'] ?? false, json_encode($signedIn));
		$device = self::$cookies['fh_remember'] ?? '';
		$this->assertNotSame('', $device);

		self::closeBrowser();
		$count = self::getJson('/api.php?action=notification_count');
		$this->assertSame(200, $count['status'], 'an API call restores the session');
		$this->assertTrue($count['success'] ?? false);
		$this->assertNotSame($device, self::$cookies['fh_remember'] ?? '', 'and rotates the device secret');

		self::closeBrowser();
		$home = self::request('GET', '/index.php');
		$this->assertSame(200, $home['status']);
		$this->assertNotSame('', self::$cookies['PHPSESSID'] ?? (self::$cookies[session_name()] ?? ''));
		$this->assertTrue(self::getJson('/api.php?action=notification_count')['success'] ?? false);
	}

	public function testSigningOutOtherDevicesEndsTheirLiveSessions(): void
	{
		self::signInFresh('httptwodevices');
		$laptop = self::$cookies;

		$this->assertTrue(self::signIn('httptwodevices')['success'] ?? false);
		$revoked = self::postJson('/api.php?action=user_remember_revoke', ['password' => self::USER_PASSWORD]);
		$this->assertTrue($revoked['success'] ?? false, json_encode($revoked));
		$this->assertTrue(
			self::getJson('/api.php?action=notification_count')['success'] ?? false,
			'the device that pressed the button stays signed in'
		);

		self::$cookies = $laptop;
		$this->assertNotSame(200, self::getJson('/api.php?action=notification_count')['status']);
	}

	public function testSigningOutFromAPageOpenedLongAgoReallySignsOut(): void
	{
		self::setting('login_remember_enabled', '1');
		$userId = self::freshUser('httpoldpage');
		$this->assertTrue(self::signIn('httpoldpage', self::USER_PASSWORD, 86400)['success'] ?? false);
		self::closeBrowser();

		$refused = self::postJson('/api.php?action=user_logout', []);
		$this->assertSame(403, $refused['status']);
		$this->assertSame('csrf', $refused['code'] ?? null);

		$session = self::getJson('/api.php?action=session');
		$this->assertSame($userId, $session['user_id'] ?? null);
		$this->assertNotSame(self::$csrf, $session['csrf'] ?? '');
		self::$csrf = (string) $session['csrf'];
		$this->assertTrue(self::postJson('/api.php?action=user_logout', [])['success'] ?? false);
		$this->assertArrayNotHasKey('fh_remember', self::$cookies);
		$after = self::getJson('/api.php?action=user_stats');
		$this->assertSame(401, $after['status']);
		$this->assertSame('signed_out', $after['code'] ?? null);
	}

	public function testALateRequestWithTheOldSessionDoesNotSignTheBrowserOut(): void
	{
		self::setting('login_remember_enabled', '1');
		self::freshUser('httplate');
		$this->assertTrue(self::signIn('httplate', self::USER_PASSWORD, 86400)['success'] ?? false);
		self::ageRecentAuthentication(3600);
		$before = self::$cookies;
		self::signInAgain('httplate', 86400);
		$after = self::$cookies;
		$this->assertNotSame($before['PHPSESSID'] ?? '', $after['PHPSESSID'] ?? '');

		foreach (['/api.php?action=config', '/api.php?action=user_stats', '/index.php'] as $path) {
			self::$cookies = $before;
			$late = self::request('GET', $path);
			$this->assertSame([], preg_grep('/^Set-Cookie:\s*(?:PHPSESSID|fh_remember)=/i', $late['headers']), $path);
			$this->assertSame($path === '/api.php?action=user_stats' ? 401 : 200, $late['status'], 'the old number opens nothing');
		}

		self::$cookies = $after;
		$this->assertSame(200, self::getJson('/api.php?action=user_stats')['status']);
		self::closeBrowser();
		$this->assertSame(200, self::getJson('/api.php?action=user_stats')['status'], 'the device is still remembered');
	}

	public function testAReplacedSessionIsWorthNothingAfterAMoment(): void
	{
		self::signInFresh('httpreplaced');
		$before = self::$cookies;
		self::signInAgain('httpreplaced', 0);
		self::$cookies = $before;
		self::ageSessionTime('replaced_at', 60);
		$this->assertSame(401, self::getJson('/api.php?action=user_stats')['status']);
		$this->assertNotSame($before['PHPSESSID'] ?? '', self::$cookies['PHPSESSID'] ?? '', 'an ordinary new session starts');
		self::refreshCsrf();
		$this->assertTrue(self::postJson('/api.php?action=user_login', [
			'username' => 'httpreplaced',
			'password' => self::USER_PASSWORD,
		])['success'] ?? false);
	}

	public function testTheSessionCodeIsOnlyForPagesOfThisSite(): void
	{
		self::freshSession();
		$foreign = self::request('GET', '/api.php?action=session', null, ['Sec-Fetch-Site: cross-site', 'Origin: https://attacker.example']);
		$this->assertSame(403, $foreign['status']);
		$this->assertStringNotContainsString(self::$csrf, $foreign['body']);
		$this->assertArrayNotHasKey('access-control-allow-origin', $foreign['fields']);

		$own = self::request('GET', '/api.php?action=session', null, ['Sec-Fetch-Site: same-origin']);
		$this->assertSame(['success' => true, 'csrf' => self::$csrf, 'user_id' => 0], json_decode($own['body'], true));
		$this->assertStringContainsString('no-store', $own['fields']['cache-control'] ?? '');
	}

	public function testASignInEndsAfterTheConfiguredIdleTime(): void
	{
		self::setting('session_idle_hours', '2');
		self::signInFresh('httpidle');
		self::ageSessionTime('seen_at', 7100);
		$this->assertSame(200, self::getJson('/api.php?action=user_stats')['status']);
		self::ageSessionTime('seen_at', 7300);
		$this->assertSame(401, self::getJson('/api.php?action=user_stats')['status']);
	}

	public function testTheNextSignInSaysWhyEveryDeviceWasSignedOut(): void
	{
		$userId = self::freshUser('httpended');
		Database::getInstance()->prepare(
			'UPDATE `' . Database::table('users') . '` SET `devices_ended_at` = ? WHERE `id` = ?'
		)->execute([strtotime('2026-12-24 10:15:00'), $userId]);
		$this->assertStringContainsString('24 gru 2026, 10:15', self::signIn('httpended')['notice'] ?? '');
		$this->assertArrayNotHasKey('notice', self::signIn('httpended'));
	}

	/** @return list<string> */
	private static function deviceRows(int $userId): array
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT `series` FROM `' . Database::table('remember_tokens') . '` WHERE `user_id` = ?'
		);
		$stmt->execute([$userId]);
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	private static function signInAgain(string $username, int $remember): void
	{
		self::refreshCsrf();
		$answer = self::postJson('/api.php?action=user_login', [
			'username' => $username,
			'password' => self::USER_PASSWORD,
			'remember' => $remember,
		]);
		self::assertTrue($answer['success'] ?? false, json_encode($answer));
	}

	public function testSigningInAgainReplacesThisBrowsersToken(): void
	{
		self::setting('login_remember_enabled', '1');
		$userId = self::freshUser('httpsamebrowser');
		$this->assertTrue(self::signIn('httpsamebrowser', self::USER_PASSWORD, 86400)['success'] ?? false);
		$first = self::$cookies['fh_remember'] ?? '';
		$before = self::deviceRows($userId);
		$this->assertCount(1, $before);

		self::signInAgain('httpsamebrowser', 86400);
		$after = self::deviceRows($userId);
		$this->assertCount(1, $after, 'one browser, one row');
		$this->assertNotSame($before, $after);

		self::$cookies = ['fh_remember' => $first];
		$this->assertSame(401, self::getJson('/api.php?action=notification_count')['status'], 'the superseded token stops working');
	}

	public function testSigningInWithoutADurationForgetsThisBrowser(): void
	{
		self::setting('login_remember_enabled', '1');
		$userId = self::freshUser('httpforgetbrowser');
		$this->assertTrue(self::signIn('httpforgetbrowser', self::USER_PASSWORD, 86400)['success'] ?? false);
		self::signInAgain('httpforgetbrowser', 0);
		$this->assertSame([], self::deviceRows($userId));
		$this->assertArrayNotHasKey('fh_remember', self::$cookies);
	}

	public function testAvailabilityChecksDoNotSpendTheSignInBudget(): void
	{
		for ($i = 0; $i < 12; $i++) {
			$check = self::getJson('/api.php?action=check_username&username=someone' . $i);
			$this->assertSame(200, $check['status'], 'check ' . $i);
		}
		$this->assertNotSame(429, self::signIn(self::ADMIN, self::ADMIN_PASSWORD)['status']);
	}

	public function testAStrangerCannotLockAnAccountOutOfSigningIn(): void
	{
		$limits = Database::table('rate_limits');
		$victimId = self::freshUser('httplockvictim');
		$guess = static fn(string $password, string $ip): array => self::json('POST', '/api.php?action=user_login', [
			'username' => 'httplockvictim',
			'password' => $password,
		], $ip);
		$clearAddresses = static fn(): int|false => Database::getInstance()->exec("DELETE FROM `{$limits}` WHERE `bucket` LIKE 'ip:%'");

		self::freshSession();
		$refused = null;
		for ($attempt = 1; $attempt <= 25 && $refused === null; $attempt++) {
			$clearAddresses();
			if ($guess('Wrong' . $attempt . 'Pass!', '203.0.113.7')['status'] === 429) {
				$refused = $attempt;
			}
		}
		$this->assertNotNull($refused, 'the guessing network was never shut out');
		$this->assertGreaterThan(10, $refused, 'ten wrong passwords are allowed first');
		$clearAddresses();
		$this->assertSame(
			429,
			$guess(self::USER_PASSWORD, '203.0.113.7')['status'],
			'the guessing network waits, right password or not'
		);
		$this->assertTrue(RateLimiter::exceeded(AuthController::loginAccountBucket($victimId), 'login_account'));

		self::freshSession();
		$owner = $guess(self::USER_PASSWORD, '198.51.100.9');
		$this->assertSame(200, $owner['status'], json_encode($owner));
		$this->assertTrue($owner['success'] ?? false, json_encode($owner));
	}

	public function testInSessionPasswordGuessesShareOneBudgetPerAccount(): void
	{
		$limits = Database::table('rate_limits');
		$clearAddresses = static fn(): int|false => Database::getInstance()->exec(
			"DELETE FROM `{$limits}` WHERE `bucket` LIKE 'ip:%' OR `bucket` LIKE 'reauth:%'"
		);
		self::signInFresh('httpguessed');
		$actions = ['user_2fa_setup', 'user_remember_revoke', 'user_2fa_disable', 'user_delete_account', 'user_delete_files'];
		$refusedAfter = null;
		for ($attempt = 1; $attempt <= 25 && $refusedAfter === null; $attempt++) {
			$clearAddresses();
			$answer = self::postJson('/api.php?action=' . $actions[$attempt % count($actions)], [
				'password' => 'NotIt' . $attempt . 'Pass!',
			]);
			if ($answer['status'] === 429) {
				$refusedAfter = $attempt;
			} else {
				$this->assertFalse($answer['success'] ?? true, 'a wrong password was accepted');
			}
		}
		$this->assertNotNull($refusedAfter, 'the account never ran out of guesses');
		$this->assertGreaterThan(10, $refusedAfter, 'ten wrong passwords are allowed first');

		$clearAddresses();
		foreach (['user_reauth', 'user_2fa_setup', 'user_delete_files'] as $action) {
			$this->assertSame(429, self::postJson('/api.php?action=' . $action, ['password' => self::USER_PASSWORD])['status'], $action);
		}

		$this->assertTrue(self::signIn('httpguessed')['success'] ?? false);
	}

	public function testTheUploadTokenFollowsWhoeverIsSignedInInTheTab(): void
	{
		$second = self::freshUser('httptokensecond');
		$first = self::signInFresh('httptokenfirst');
		$token = (string) (self::postJson('/api.php?action=verify_captcha', [])['token'] ?? '');
		$this->assertNotSame('', $token);
		$this->assertSame($first, self::uploadTokenOwner($token));

		self::refreshCsrf();
		$switched = self::postJson('/api.php?action=user_login', [
			'username' => 'httptokensecond',
			'password' => self::USER_PASSWORD,
			'upload_token' => $token,
		]);
		$this->assertTrue($switched['success'] ?? false, json_encode($switched));
		$handed = (string) ($switched['upload_token'] ?? '');
		$this->assertNotSame('', $handed, 'a token of the new account is handed back');
		$this->assertNotSame($token, $handed);
		$this->assertSame($second, self::uploadTokenOwner($handed));
		$this->assertGreaterThan(time(), (int) ($switched['upload_token_expires_at'] ?? 0));

		$this->assertTrue(self::postJson('/api.php?action=user_logout', ['upload_token' => $handed])['success'] ?? false);
		$this->assertNull(self::uploadTokenOwner($handed));

		self::freshSession();
		$guest = (string) (self::postJson('/api.php?action=verify_captcha', [])['token'] ?? '');
		$this->assertNull(self::uploadTokenOwner($guest));
		$claimed = self::postJson('/api.php?action=user_login', [
			'username' => 'httptokenfirst',
			'password' => self::USER_PASSWORD,
			'upload_token' => $guest,
		]);
		$this->assertTrue($claimed['success'] ?? false);
		$this->assertArrayNotHasKey('upload_token', $claimed, 'the page keeps the one it has');
		$this->assertSame($first, self::uploadTokenOwner($guest));
	}

	private static function uploadTokenOwner(string $token): ?int
	{
		$stmt = Database::getInstance()->prepare(
			"SELECT `user_id` FROM `" . Database::table('upload_tokens') . "` WHERE `token` = ?"
		);
		$stmt->execute([$token]);
		$value = $stmt->fetchColumn();
		return $value === false || $value === null ? null : (int) $value;
	}
}
