<?php

use PHPUnit\Framework\Attributes\DataProvider;

final class HttpRegistrationTest extends HttpTestCase
{
	/** @return array<string, mixed> */
	private static function register(string $name): array
	{
		return self::postJson('/api.php?action=user_register', [
			'username' => $name, 'email' => $name . '@example.test', 'password' => self::USER_PASSWORD,
		]);
	}

	/** @return array<string, mixed> */
	private static function recover(string $name): array
	{
		return self::postJson('/api.php?action=recover_password', ['input' => $name]);
	}

	private static function letter(string $address): string
	{
		return (string) (self::lastMail($address)['html_body'] ?? '');
	}

	/** @return list<array<string, mixed>> */
	private static function pendingNotices(int $userId): array
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT * FROM `' . Database::table('notifications') . "` WHERE `user_id` = ? AND `type` = 'user.pending'"
		);
		$stmt->execute([$userId]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	public function testTheSecondActivationLetterHasAWorkingButtonToo(): void
	{
		self::setting('user_activation_mode', 'email');
		self::setting('registration_enabled', '1');
		self::freshSession();
		$this->assertTrue(self::register('httpactivate')['success'] ?? false);
		$first = self::letter('httpactivate@example.test');
		Database::getInstance()->exec(
			'UPDATE `' . Database::table('users') . "` SET `last_activation_email_at` = 1 WHERE `username` = 'httpactivate'"
		);
		$this->assertTrue(AccountRegistration::resendActivation('httpactivate@example.test')['success']);
		$second = self::letter('httpactivate@example.test');
		$this->assertNotSame($first, $second);
		foreach ([$first, $second] as $letter) {
			$this->assertMatchesRegularExpression("#<a href='[^']+action=verify_email&token=[a-f0-9]{64}'#", $letter);
			$this->assertStringNotContainsString('&lt;a href', $letter);
		}
		$this->assertSame(1, preg_match('/token=([a-f0-9]{64})/', $second, $token));
		self::request('GET', '/api.php?action=verify_email&token=' . $token[1]);
		$this->assertSame(1, (int) Database::getUserByEmailOrUsername('httpactivate')['is_active']);
	}

	public function testAnAccountThatWaitsForAnAdministratorIsAnnouncedOnBothSides(): void
	{
		self::setting('user_activation_mode', 'admin');
		self::setting('default_language', 'en');
		$admin = (int) Database::getUserByEmailOrUsername(self::ADMIN)['id'];
		self::freshSession();
		foreach (['httpwaitone', 'httpwaittwo'] as $name) {
			$this->assertTrue(self::register($name)['success'] ?? false);
		}
		$notices = self::pendingNotices($admin);
		$this->assertCount(1, $notices, 'however many wait, it is one line');
		$this->assertStringContainsString('/panel.php?tab=users', (string) $notices[0]['link']);

		self::signInAdmin();
		$id = (int) Database::getUserByEmailOrUsername('httpwaitone')['id'];
		$act = static fn(string $action): bool => self::postJson('/api.php?action=admin_user_action', ['user_id' => $id, 'action' => $action])['success'] ?? false;
		$this->assertTrue($act('activate'));
		$this->assertSame(1, self::mailCount('httpwaitone@example.test'));
		$this->assertStringContainsString('has enabled your account', self::letter('httpwaitone@example.test'));
		$this->assertStringContainsString('/?action=login', self::letter('httpwaitone@example.test'));
		$this->assertTrue($act('deactivate'));
		$this->assertTrue($act('activate'));
		$this->assertSame(1, self::mailCount('httpwaitone@example.test'), 'the end of a ban is no such news');
	}

	public function testAskingAgainForANewPasswordSendsNothingAndCostsNothing(): void
	{
		self::freshUser('httpforgetful');
		self::awaitFreshWindow(300, 20);
		$answers = [];
		foreach (['httpforgetful', 'httpnobody'] as $name) {
			self::freshAddress();
			self::freshSession();
			for ($i = 0; $i < 5; $i++) {
				$answers[$name][] = array_diff_key(self::recover(strtoupper($name)), ['status' => 1]);
			}
		}
		$this->assertSame($answers['httpnobody'], $answers['httpforgetful'], 'the answers do not tell who has an account');
		$this->assertSame([4, 4, 4, 4, 4], array_column($answers['httpforgetful'], 'remaining_attempts'));
		$this->assertSame(1, self::mailCount('httpforgetful@example.test'));

		self::emptyTables('rate_limits');
		Database::getInstance()->exec('UPDATE `' . Database::table('recovery_tokens') . '` SET `created_at` = `created_at` - 301');
		self::freshAddress();
		self::freshSession();
		$this->assertTrue(self::recover('httpforgetful')['success']);
		$this->assertSame(2, self::mailCount('httpforgetful@example.test'));
	}

	public function testTheRefusalSaysWhenTheNextRequestIsPossible(): void
	{
		self::setting('recovery_attempts_limit', '2');
		self::setting('recovery_window_hours', '48');
		self::awaitFreshWindow(300, 20);
		self::freshSession();
		self::recover('httpfirst');
		Database::getInstance()->exec('UPDATE `' . Database::table('recovery_attempts') . '` SET `attempted_at` = `attempted_at` - 40 * 3600');
		$this->assertSame(0, self::recover('httpsecond')['remaining_attempts'] ?? null);
		$refused = self::postJson('/api.php?action=recover_password&lang=en', ['input' => 'httpthird']);
		$this->assertFalse($refused['success']);
		$this->assertStringContainsString('in 8 h at the latest', $refused['error']);
	}

	public function testANewPasswordFromALinkWorksAtOnceAfterTenMistakes(): void
	{
		self::freshUser('httptenwrong');
		self::freshSession();
		for ($i = 0; $i < 10; $i++) {
			Database::getInstance()->exec('DELETE FROM `' . Database::table('rate_limits') . "` WHERE `bucket` LIKE 'ip:%'");
			self::postJson('/api.php?action=user_login', ['username' => 'httptenwrong', 'password' => 'Wrong' . $i . '!pass']);
		}
		$locked = self::postJson('/api.php?action=user_login', ['username' => 'httptenwrong', 'password' => self::USER_PASSWORD]);
		$this->assertSame(429, $locked['status'], json_encode($locked));

		self::recover('httptenwrong');
		$this->assertSame(1, preg_match('/token=([a-f0-9]{64})/', self::letter('httptenwrong@example.test'), $token));
		$this->assertTrue(self::postJson('/api.php?action=reset_password_submit', ['token' => $token[1], 'password' => 'Fresh2Pass!'])['success'] ?? false);
		Database::getInstance()->exec('DELETE FROM `' . Database::table('rate_limits') . "` WHERE `bucket` LIKE 'ip:%'");
		$this->assertTrue(self::signIn('httptenwrong', 'Fresh2Pass!')['success'] ?? false);
	}

	public function testMistakesInTheOldPasswordCountOnTheAccountOnly(): void
	{
		$id = self::signInFresh('httpchangepw');
		$change = static fn(string $old): array => self::postJson('/api.php?action=user_change_password&lang=en', [
			'current_password' => $old, 'new_password' => 'Fresh2Pass!',
		]);
		for ($i = 0; $i < 3; $i++) {
			$this->assertFalse($change('Wrong' . $i . '!pass')['success']);
		}
		$this->assertTrue($change(self::USER_PASSWORD)['success'] ?? false, 'the right one still works after three mistakes');
		self::useUp('acct:' . $id, 'reauth_account');
		$refused = $change('Fresh2Pass!');
		$this->assertSame(429, $refused['status']);
		$this->assertMatchesRegularExpression('/\d+ min/', $refused['error']);
	}

	public function testTheRefusalsGiveTheNumbersFromTheSettings(): void
	{
		self::setting('registration_enabled', '1');
		self::setting('input_username_min', '5');
		self::setting('email_release_days', '1');
		self::freshSession();
		$refused = static fn(string $name, string $password, string $language): string => (string) (self::postJson('/api.php?action=user_register&lang=' . $language, [
			'username' => $name, 'email' => $name . '@example.test', 'password' => $password,
		])['error'] ?? '');
		$this->assertStringContainsString('5', $refused('four', self::USER_PASSWORD, 'en'));
		$this->assertStringContainsString('72', $refused('fiver', 'Aa1!' . str_repeat('ż', 35), 'en'));
		RegistrationGuard::reserve('released@example.test');
		$this->assertStringContainsString(' 1 day.', $refused('released', self::USER_PASSWORD, 'en'));
		$this->assertStringContainsString(' 1 dzień.', $refused('released', self::USER_PASSWORD, 'pl'));
	}

	public function testClosedRegistrationTellsNobodyWhoHasAnAccount(): void
	{
		self::freshUser('httpexisting');
		self::freshSession();
		$this->assertFalse(self::getJson('/api.php?action=check_email&email=httpexisting@example.test')['available']);
		self::setting('registration_enabled', '0');
		foreach (['check_username&username=httpexisting', 'check_username&username=httpnobodyhere', 'check_email&email=httpexisting@example.test', 'check_email&email=nobody@example.test'] as $query) {
			$answer = self::getJson('/api.php?action=' . $query);
			$this->assertArrayNotHasKey('available', $answer, $query);
			$this->assertNotSame('', $answer['error'] ?? '');
		}
		self::setting('premium_enabled', '1');
		$this->assertStringNotContainsString('/?action=register', self::request('GET', '/premium.php')['body']);
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function wantedTabs(): array
	{
		return [
			'a link from a notification' => ['tab=moderate&mstab=reports', '/?action=login&next=tab%3Dmoderate%26mstab%3Dreports'],
			'no tab' => ['', '/?action=login'],
			'another address' => ['tab=https%3A%2F%2Fevil.example&stab=security', '/?action=login&next=stab%3Dsecurity'],
			'not a tab at all' => ['url=evil&tab%5B%5D=x', '/?action=login'],
		];
	}

	#[DataProvider('wantedTabs')]
	public function testThePanelRemembersOnlyTheTabForAfterSigningIn(string $query, string $target): void
	{
		$answer = self::request('GET', '/panel.php?' . $query, null, [], false);
		$this->assertSame(302, $answer['status']);
		$this->assertSame(self::$base . $target, $answer['fields']['location'] ?? '');
	}

	public function testThePasswordGateOffersRecoveryAndKeepsAnOrder(): void
	{
		self::setting('panel_reauth_minutes', '30');
		self::signInAdmin();
		self::ageSessionTime('panel_auth_at', 7200);
		$this->assertStringContainsString('/?action=recovery"', self::request('GET', '/panel.php?tab=myads&order=fh-1_a')['body']);
		$sent = http_build_query(['action' => 'panel_reauth', 'password' => self::ADMIN_PASSWORD, '_csrf' => self::$csrf]);
		$answer = self::request('POST', '/panel.php?tab=myads&order=fh-1_a&next=evil', $sent, ['Content-Type: application/x-www-form-urlencoded'], false);
		$this->assertSame(self::$base . '/panel.php?tab=myads&order=fh-1_a', $answer['fields']['location'] ?? '');
	}
}
