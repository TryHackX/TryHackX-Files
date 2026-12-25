<?php

final class SecurityEventsCleanupTest extends RepoTestCase
{
	private string $originalWindow = '60';

	protected function setUp(): void
	{
		$this->truncate('security_events');
		$this->originalWindow = (string) Database::getSetting('recaptcha_security_window', '60');
	}

	protected function tearDown(): void
	{
		Database::setSetting('recaptcha_security_window', $this->originalWindow);
		$this->truncate('security_events');
	}

	private function event(string $key, string $type, int $age): void
	{
		Database::getInstance()->prepare(
			"INSERT INTO `" . Database::table('security_events') . "`
			 (`ip_address`, `event_type`, `counter`, `last_updated_at`) VALUES (?, ?, 3, ?)"
		)->execute([$key, $type, time() - $age]);
	}

	/** @return list<string> */
	private function remaining(): array
	{
		return Database::getInstance()->query(
			"SELECT CONCAT(`ip_address`, '|', `event_type`) FROM `" . Database::table('security_events') . "`
			 ORDER BY 1"
		)->fetchAll(PDO::FETCH_COLUMN);
	}

	public function testRowsUntouchedForADayAreRemoved(): void
	{
		Database::setSetting('recaptcha_security_window', '60');
		$this->event('203.0.113.5', 'login_fail', 2 * 86400);
		$this->event('2001:db8:1:2::/64', 'totp_fail', 86400 + 60);
		$this->event('user:7', 'totp_last_step', 90 * 86400);
		$this->event('198.51.100.7', 'login_fail', 3600);
		$this->event('user:8', 'totp_last_step', 30);

		$deleted = Database::cleanupExpired();

		$this->assertSame(3, $deleted['security_events']);
		$this->assertSame(['198.51.100.7|login_fail', 'user:8|totp_last_step'], $this->remaining());
	}

	public function testTheCountStartsAgainOnceItsWindowHasPassed(): void
	{
		Database::setSetting('recaptcha_security_window', '60');
		$this->event('203.0.113.5', 'login_fail', 3700);
		$this->event('203.0.113.6', 'login_fail', 3500);
		foreach (['203.0.113.5', '203.0.113.6', '203.0.113.7'] as $address) {
			Database::incrementSecurityEvent($address, 'login_fail');
		}
		$this->assertSame(1, Database::getSecurityEvent('203.0.113.5', 'login_fail'));
		$this->assertSame(4, Database::getSecurityEvent('203.0.113.6', 'login_fail'));
		$this->assertSame(1, Database::getSecurityEvent('203.0.113.7', 'login_fail'));
		$this->assertEqualsWithDelta(3600, Database::securityEventSecondsLeft('203.0.113.6', 'login_fail'), 5);
	}

	public function testAUsedDownloadTokenStaysForResuming(): void
	{
		$this->truncate('download_tokens');
		$token = static function (string $name, int $hours, int $used): void {
			self::insertRow('download_tokens', [
				'token' => $name, 'file_id' => 'f', 'ip_address' => '192.0.2.1', 'created_at' => time() - $hours * 3600, 'used' => $used,
			]);
		};
		$left = static function (): array {
			Database::cleanupExpired();
			return Database::getInstance()->query('SELECT `token` FROM `' . Database::table('download_tokens') . '` ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
		};
		$token('fresh', 0, 0);
		$token('old', 1, 0);
		$token('used', 23, 1);
		$token('used long ago', 25, 1);
		$this->assertSame(['fresh', 'used'], $left());

		Database::setSetting('download_resume_hours', '48');
		$token('used long ago', 25, 1);
		$this->assertSame(['fresh', 'used', 'used long ago'], $left());
		Database::setSetting('download_resume_hours', '24');
	}

	public function testALongerConfiguredWindowIsKept(): void
	{
		Database::setSetting('recaptcha_security_window', (string) (3 * 1440));
		$this->event('203.0.113.5', 'login_fail', 2 * 86400);
		$this->event('203.0.113.6', 'login_fail', 4 * 86400);

		Database::cleanupExpired();

		$this->assertSame(['203.0.113.5|login_fail'], $this->remaining());
	}
}
