<?php

use PHPUnit\Framework\Attributes\DataProvider;

final class SignInRepositoryTest extends RepoTestCase
{
	/** @return iterable<string, array{0: string, 1: string}> */
	public static function agents(): iterable
	{
		$chrome = 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0';
		yield 'Chrome' => ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$chrome} Safari/537.36", 'Chrome, Windows'];
		yield 'Edge' => ["Mozilla/5.0 (Windows NT 10.0; Win64; x64) {$chrome} Safari/537.36 Edg/141.0.0.0", 'Edge, Windows'];
		yield 'Opera' => ["Mozilla/5.0 (X11; Linux x86_64) {$chrome} Safari/537.36 OPR/120.0.0.0", 'Opera, Linux'];
		yield 'Android' => ["Mozilla/5.0 (Linux; Android 16; K) {$chrome} Mobile Safari/537.36", 'Chrome, Android'];
		yield 'Samsung' => ["Mozilla/5.0 (Linux; Android 16; SM-S931B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/28.0 Chrome/130.0.0.0 Mobile Safari/537.36", 'Samsung Internet, Android'];
		yield 'Safari' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Safari/605.1.15', 'Safari, macOS'];
		yield 'iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/141.0.0.0 Mobile/15E148 Safari/604.1', 'Chrome, iPhone'];
		yield 'Firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:143.0) Gecko/20100101 Firefox/143.0', 'Firefox, Linux'];
		yield 'a script' => ['curl/8.17.0', ''];
		yield 'nothing' => ['', ''];
	}

	#[DataProvider('agents')]
	public function testABrowserIsCalledByItsName(string $agent, string $name): void
	{
		$this->assertSame($name, SignInRepository::browser($agent));
	}

	public function testANetworkIsWiderThanAnAddressAndDoesNotShowIt(): void
	{
		$same = static fn(string $a, string $b): bool => SignInRepository::network($a) === SignInRepository::network($b);
		$this->assertTrue($same('203.0.113.9', '203.0.1.200'));
		$this->assertFalse($same('203.0.113.9', '203.1.113.9'));
		$this->assertTrue($same('::ffff:203.0.113.9', '203.0.1.1'));
		$this->assertTrue($same('2001:db8:1::1', '2001:db8:ffff:5::9'));
		$this->assertFalse($same('2001:db8::1', '2001:db9::1'));
		$this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', SignInRepository::network('203.0.113.9'));
		$this->assertSame('', SignInRepository::network('not an address'));
	}

	public function testDevicesNotSeenForNinetyDaysAreForgotten(): void
	{
		$this->truncate('sign_ins');
		$user = self::makeUser();
		foreach ([91 => 'old', 89 => 'recent'] as $days => $name) {
			self::insertRow('sign_ins', [
				'user_id' => $user, 'browser' => $name, 'network' => '', 'created_at' => time() - 200 * 86400, 'last_seen_at' => time() - $days * 86400,
			]);
		}
		$this->assertSame(1, ExpiredRows::delete()['sign_ins']);
		$this->assertSame('recent', Database::getInstance()->query('SELECT `browser` FROM `' . Database::table('sign_ins') . '`')->fetchColumn());
	}

	public function testASessionThatRanOutIsClosedAndARememberedDeviceIsNot(): void
	{
		$this->truncate('sign_ins', 'remember_tokens');
		$user = self::makeUser();
		$add = static function (string $name, int $seen) use ($user): int {
			self::insertRow('sign_ins', [
				'user_id' => $user, 'browser' => $name, 'network' => '', 'last_ip' => '203.0.113.9', 'user_agent' => 'x', 'created_at' => $seen, 'last_seen_at' => $seen,
			]);
			return (int) Database::getInstance()->lastInsertId();
		};
		$idle = time() - SessionAuth::idleSeconds() - 600;
		$add('ran out', $idle);
		$add('in use', time() - 60);
		$remembered = $add('remembered', $idle);
		RememberTokenRepository::link(RememberTokenRepository::issue($user, 86400, '203.0.113.9', 'x'), $remembered);
		$names = static fn(): array => array_column(SignInRepository::active($user, 0), 'name');
		$this->assertSame(['in use', 'remembered'], $names());
		$this->assertSame(1, SignInRepository::closeIdle());
		$this->assertSame(['in use', 'remembered'], $names());
		$this->assertSame(['', ''], Database::getInstance()->query(
			'SELECT `last_ip`, `user_agent` FROM `' . Database::table('sign_ins') . "` WHERE `browser` = 'ran out'"
		)->fetch(PDO::FETCH_NUM));
	}

	public function testAnAccountTakesItsSignInsWithIt(): void
	{
		$this->truncate('sign_ins');
		self::makeUser();
		$user = self::makeUser();
		$this->assertGreaterThan(0, SignInRepository::open($user, 0, false));
		$this->assertTrue(Database::deleteUser($user));
		$this->assertSame(0, (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('sign_ins') . '`')->fetchColumn());
	}
}
