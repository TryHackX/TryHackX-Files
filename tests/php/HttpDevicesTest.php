<?php

final class HttpDevicesTest extends HttpTestCase
{
	private const LAPTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:143.0) Gecko/20100101 Firefox/143.0';
	private const PHONE = 'Mozilla/5.0 (Linux; Android 16; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36';
	private const HOME = '203.0.113.9';
	private const AWAY = '198.51.100.7';

	/** @return array<string, string> */
	private static function signInFrom(string $name, string $agent, string $address, int $remember = 0): array
	{
		self::$ip = $address;
		self::freshSession();
		$answer = self::postJson('/api.php?action=user_login', [
			'username' => $name, 'password' => self::USER_PASSWORD, 'remember' => $remember,
		], true, ['User-Agent: ' . $agent]);
		self::assertTrue($answer['success'] ?? false, json_encode($answer));
		return self::$cookies;
	}

	/** @param array<string, string> $cookies */
	private static function signedIn(array $cookies): bool
	{
		$before = self::$cookies;
		self::$cookies = $cookies;
		$status = self::getJson('/api.php?action=user_stats')['status'];
		self::$cookies = $before;
		return $status === 200;
	}

	private static function told(int $userId): int
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT COUNT(*) FROM `' . Database::table('notifications') . "` WHERE `user_id` = ? AND `type` = 'security.login'"
		);
		$stmt->execute([$userId]);
		return (int) $stmt->fetchColumn();
	}

	/** @return list<array<string, mixed>> */
	private static function devices(): array
	{
		return self::getJson('/api.php?action=user_remember_devices')['devices'];
	}

	private static function laterBy(int $seconds): void
	{
		$table = Database::table('sign_ins');
		Database::getInstance()->exec("UPDATE `{$table}` SET `noticed_at` = `noticed_at` - {$seconds} WHERE `noticed_at` IS NOT NULL");
	}

	protected function setUp(): void
	{
		parent::setUp();
		self::setting('notification_defaults', '');
	}

	public function testANewBrowserOrNetworkIsToldAndByLetterOnceADay(): void
	{
		$id = self::freshUser('httpnewdevice');
		$letters = static fn(): int => self::mailCount('httpnewdevice@example.test');
		foreach ([
			'the first one ever' => [self::LAPTOP, self::HOME, 0, 0],
			'the same network at another address' => [self::LAPTOP, '203.0.7.1', 0, 0],
			'another browser' => [self::PHONE, self::HOME, 1, 1],
			'another network on the same day' => [self::LAPTOP, self::AWAY, 2, 1],
			'both known by now' => [self::PHONE, '198.51.3.3', 2, 1],
		] as $case => [$agent, $address, $told, $sent]) {
			self::signInFrom('httpnewdevice', $agent, $address);
			$this->assertSame([$told, $sent], [self::told($id), $letters()], $case);
		}
		$letter = self::lastMail('httpnewdevice@example.test');
		$this->assertStringContainsString('Chrome, Android', $letter['html_body']);
		$this->assertStringContainsString(self::HOME, $letter['html_body']);
		$this->assertStringContainsString('action=user_not_me', $letter['html_body']);

		self::laterBy(86401);
		self::signInFrom('httpnewdevice', self::PHONE, '192.0.2.4');
		$this->assertSame([3, 2], [self::told($id), $letters()], 'a day later a letter goes again');
	}

	public function testOneDeviceIsSignedOutAndTheOthersStay(): void
	{
		self::setting('login_remember_enabled', '1');
		self::freshUser('httponedevice');
		$stranger = self::signInFresh('httpanotherperson');
		$phone = self::signInFrom('httponedevice', self::PHONE, self::AWAY, 86400);
		$laptop = self::signInFrom('httponedevice', self::LAPTOP, self::HOME);
		[$here, $there] = self::devices();
		$this->assertSame(['Firefox, Windows', self::HOME, 0, true], [$here['name'], $here['ip'], $here['until'], $here['current']]);
		$this->assertSame(['Chrome, Android', self::AWAY, false], [$there['name'], $there['ip'], $there['current']]);
		$this->assertGreaterThan(time() + 86000, $there['until']);

		$end = static fn(int $id, string $password = self::USER_PASSWORD): array =>
			self::postJson('/api.php?action=user_device_sign_out', ['id' => (string) $id, 'password' => $password]);
		$this->assertFalse($end($there['id'], 'NotThePassword1!')['success']);
		$this->assertFalse($end($here['id'])['success'], 'this one has the ordinary way out');
		$foreign = Database::getInstance()->query('SELECT `id` FROM `' . Database::table('sign_ins') . '` WHERE `user_id` = ' . $stranger)->fetchColumn();
		$this->assertFalse($end((int) $foreign)['success'], 'a device of somebody else');
		$this->assertTrue(self::signedIn($phone));

		$this->assertTrue($end($there['id'])['success']);
		$this->assertFalse(self::signedIn($phone), 'the open session is over');
		$this->assertFalse(self::signedIn(['fh_remember' => $phone['fh_remember']]), 'and so is what was remembered');
		$this->assertTrue(self::signedIn($laptop));
		$this->assertCount(1, self::devices());
		$left = Database::getInstance()->query(
			'SELECT `last_ip`, `user_agent` FROM `' . Database::table('sign_ins') . '` WHERE `id` = ' . $there['id']
		)->fetch(PDO::FETCH_NUM);
		$this->assertSame(['', ''], $left, 'nothing personal stays of a device that is gone');
	}

	public function testADeviceThatComesBackOrIsKeptIsStillTheSameOne(): void
	{
		self::setting('login_remember_enabled', '1');
		$id = self::freshUser('httpsamedevice');
		$count = static fn(): int => (int) Database::getInstance()->query(
			'SELECT COUNT(*) FROM `' . Database::table('sign_ins') . '` WHERE `user_id` = ' . $id
		)->fetchColumn();
		self::signInFrom('httpsamedevice', self::PHONE, self::HOME, 86400);
		self::closeBrowser();
		$this->assertTrue(self::signedIn(self::$cookies));
		$this->assertSame(1, $count(), 'coming back on the cookie');

		$other = self::signInFrom('httpsamedevice', self::LAPTOP, self::HOME);
		$changed = self::postJson('/api.php?action=user_change_password', [
			'current_password' => self::USER_PASSWORD, 'new_password' => self::USER_PASSWORD . 'x',
		], true, ['User-Agent: ' . self::LAPTOP]);
		$this->assertTrue($changed['success'], json_encode($changed));
		$this->assertSame(['Firefox, Windows'], array_column(self::devices(), 'name'), 'a new password leaves this browser alone');
		$this->assertSame(2, $count());

		self::postJson('/api.php?action=user_logout', []);
		$this->assertFalse(self::signedIn($other));
		$ended = Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('sign_ins') . '` WHERE `ended_at` IS NOT NULL AND `user_id` = ' . $id);
		$this->assertSame(2, (int) $ended->fetchColumn());
	}

	public function testASessionFromBeforeTheUpgradeGetsItsPlaceOnTheList(): void
	{
		self::signInFresh('httpoldsession');
		$file = TEST_HTTP_DATA . '/sessions/sess_' . (self::$cookies[session_name()] ?? self::$cookies['PHPSESSID']);
		$stored = (string) file_get_contents($file);
		$this->assertMatchesRegularExpression('/sign_in\|i:\d+;/', $stored);
		file_put_contents($file, preg_replace('/sign_in\|i:\d+;/', '', $stored));
		self::emptyTables('sign_ins');
		$this->assertCount(1, self::devices());
		$this->assertCount(1, self::devices(), 'written down once');
	}

	public function testTheButtonInTheLetterClosesTheAccountToEverybodyElse(): void
	{
		$id = self::freshUser('httpnotme');
		$laptop = self::signInFrom('httpnotme', self::LAPTOP, self::HOME);
		$this->assertTrue(self::postJson('/api.php?action=user_create_api_key', ['label' => 'script', 'scopes' => ['upload', 'read']])['success'] ?? false);
		$intruder = self::signInFrom('httpnotme', self::PHONE, self::AWAY);
		$this->assertSame(1, preg_match('~/api\.php\?action=user_not_me&(?:amp;)?token=([a-f0-9]{64})~', self::lastMail('httpnotme@example.test')['html_body'], $link));
		$path = '/api.php?action=user_not_me';

		self::$ip = self::HOME;
		self::freshSession();
		$page = self::request('GET', $path . '&token=' . $link[1])['body'];
		$this->assertStringContainsString('Chrome, Android', $page);
		$this->assertSame(1, preg_match('/name="nonce" value="([a-f0-9]{64})"/', $page, $nonce));
		$press = static fn(string $proof): array => self::request(
			'POST',
			$path,
			http_build_query(['token' => $link[1], 'nonce' => $proof, 'answer' => 'yes']),
			['Content-Type: application/x-www-form-urlencoded'],
			false
		);
		$this->assertSame(403, $press('0')['status']);
		$this->assertTrue(self::signedIn($intruder), 'opening the link alone changes nothing');

		$pressed = $press($nonce[1]);
		$this->assertSame(303, $pressed['status']);
		$this->assertSame(1, preg_match('/^Location: .*\?action=reset&token=([a-f0-9]{64})/mi', implode("\n", $pressed['headers']), $reset));
		$this->assertSame([false, false], [self::signedIn($intruder), self::signedIn($laptop)]);
		$keys = Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('api_keys') . '` WHERE `user_id` = ' . $id);
		$this->assertSame(0, (int) $keys->fetchColumn());
		$this->assertFalse(self::signIn('httpnotme')['success'] ?? false, 'the old password opens nothing any more');
		$this->assertSame(410, self::request('GET', $path . '&token=' . $link[1])['status'], 'the link works once');

		self::freshSession();
		$new = self::USER_PASSWORD;
		$this->assertTrue(self::postJson('/api.php?action=reset_password_submit', ['token' => $reset[1], 'password' => $new])['success']);
		$told = self::told($id);
		self::signInFrom('httpnotme', self::LAPTOP, self::HOME);
		$this->assertSame($told, self::told($id), 'the browser of the owner is still known');
		self::signInFrom('httpnotme', self::PHONE, self::AWAY);
		$this->assertSame($told + 1, self::told($id), 'the one of the intruder is not');
	}

	public function testAnOldLetterProtectsNothingAnyMore(): void
	{
		self::freshUser('httpoldletter');
		self::signInFrom('httpoldletter', self::LAPTOP, self::HOME);
		$phone = self::signInFrom('httpoldletter', self::PHONE, self::AWAY);
		preg_match('~token=([a-f0-9]{64})~', self::lastMail('httpoldletter@example.test')['html_body'], $link);
		self::laterBy(SignInRepository::REPORT_HOURS * 3600);
		foreach (['&token=' . $link[1], '&token=nonsense', ''] as $query) {
			$this->assertSame(410, self::request('GET', '/api.php?action=user_not_me' . $query)['status'], $query);
		}
		$this->assertTrue(self::signedIn($phone));
	}
}
