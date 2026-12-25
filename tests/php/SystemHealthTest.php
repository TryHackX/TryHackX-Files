<?php

require_once PROJECT_ROOT . '/src/includes/SystemHealth.php';

final class SystemHealthTest extends RepoTestCase
{
	private const NOW = 1800000000;
	private const MINUTE = 60;

	protected function setUp(): void
	{
		$this->truncate('users', 'notifications', 'notification_prefs', 'mail_outbox', 'reports', 'webhook_deliveries', 'files');
		foreach (['health_state' => '', 'health_alert_minutes' => '15', 'maintenance_mode' => '0', 'email_from' => 'noreply@example.test'] as $setting => $value) {
			Database::setSetting($setting, $value);
		}
		self::makeUser(['username' => 'boss', 'role' => 'admin', 'language' => 'en']);
	}

	protected function tearDown(): void
	{
		Database::setSetting('health_state', '');
		Database::setSetting('maintenance_mode', '0');
		$snapshot = DATA_DIR . '/mail-worker.json';
		is_file($snapshot) && unlink($snapshot);
	}

	/** @param list<string> $down */
	private static function reportAt(int $minute, array $down): int
	{
		$checks = [];
		foreach (['uploads', 'mail', 'space'] as $name) {
			$checks[$name] = ['state' => in_array($name, $down, true) ? SystemHealth::DOWN : SystemHealth::OK, 'text' => '', 'link' => ''];
		}
		return SystemHealth::report($checks, self::NOW + $minute * self::MINUTE)['told'];
	}

	/** @return list<string> */
	private static function messages(): array
	{
		$render = new ReflectionMethod(Notifications::class, 'renderMessage');
		$rows = Database::getInstance()->query('SELECT * FROM `' . Database::table('notifications') . '` ORDER BY `id`')->fetchAll(PDO::FETCH_ASSOC);
		return array_map(static fn(array $row): string => $render->invoke(null, $row['type'], '', 1, json_decode($row['data'], true), 'en'), $rows);
	}

	public function testSomethingDownIsAnnouncedOnceAndItsReturnToo(): void
	{
		$told = [];
		foreach ([0 => ['uploads'], 14 => ['uploads'], 15 => ['uploads'], 30 => ['uploads', 'space'], 45 => ['uploads', 'space'], 60 => ['uploads', 'space'], 75 => []] as $minute => $down) {
			$told[$minute] = self::reportAt($minute, $down);
		}
		$this->assertSame([0 => 0, 14 => 0, 15 => 1, 30 => 0, 45 => 1, 60 => 0, 75 => 1], $told);
		$this->assertSame([
			'Not working: File server. The dashboard says more.',
			'Not working: Free space. The dashboard says more.',
			'Working again: File server, Free space.',
		], self::messages());
		$this->assertSame('', (string) Database::getSetting('health_state', ''));
	}

	public function testAShortBreakIsNoNews(): void
	{
		foreach ([0 => ['mail'], 10 => [], 20 => ['mail'], 30 => []] as $minute => $down) {
			$this->assertSame(0, self::reportAt($minute, $down));
		}
		$this->assertSame([], self::messages());
	}

	public function testNobodyIsToldDuringMaintenanceOrWhenSwitchedOff(): void
	{
		Database::setSetting('maintenance_mode', '1');
		self::reportAt(0, ['uploads']);
		$this->assertSame(0, self::reportAt(60, ['uploads']));
		Database::setSetting('maintenance_mode', '0');
		$this->assertSame(1, self::reportAt(61, ['uploads']), 'still down once the work is over');

		Database::setSetting('health_state', '');
		Database::setSetting('health_alert_minutes', '0');
		self::reportAt(0, ['uploads']);
		$this->assertSame(0, self::reportAt(600, ['uploads']));
	}

	/** @return array{0: string, 1: string} */
	private static function check(string $name): array
	{
		$check = SystemHealth::checks()[$name];
		return [$check['state'], str_replace('panel.health.', '', $check['text'])];
	}

	public function testMailTellsWhyMessagesWait(): void
	{
		$outbox = Database::table('mail_outbox');
		$pdo = Database::getInstance();
		$this->assertSame(['warn', 'mail_quiet'], self::check('mail'));
		MailService::publishRuntime([], 0);
		$this->assertSame(['ok', 'mail_works'], self::check('mail'));

		$this->assertTrue(MailService::send('reader@example.test', 'Subject', 'Body'));
		$this->assertSame(['ok', 'mail_works'], self::check('mail'), 'a fresh message is no trouble');
		$pdo->exec("UPDATE `{$outbox}` SET `created_at` = `created_at` - 3600, `last_error` = 'Connection refused'");
		$this->assertSame(['down', 'mail_refused'], self::check('mail'));
		unlink(DATA_DIR . '/mail-worker.json');
		$this->assertSame(['down', 'mail_stopped'], self::check('mail'));

		MailService::publishRuntime(['again' => 1], 0);
		(new ReflectionProperty(MailService::class, 'runtimeFingerprint'))->setValue(null, '');
		MailService::publishRuntime([], 0);
		$pdo->exec("UPDATE `{$outbox}` SET `status` = 'dead'");
		$this->assertSame(['warn', 'mail_failed'], self::check('mail'));
	}

	public function testReportsWebhooksAndSpaceAreWatched(): void
	{
		$this->assertSame([['ok', 'reports_none'], ['ok', 'webhooks_none'], ['ok', 'maintenance_off']], array_map(self::check(...), ['reports', 'webhooks', 'maintenance']));
		self::insertRow('reports', ['reporter_name' => 'x', 'reporter_email' => 'r@example.test', 'report_title' => 'x', 'ip_address' => 'x', 'created_at' => time()]);
		$owner = self::makeUser();
		self::insertRow('webhooks', ['user_id' => $owner, 'url' => 'https://example.test/', 'secret' => 'x', 'created_at' => time()]);
		$hook = (int) Database::getInstance()->lastInsertId();
		foreach ([time() - 60, time() - 2 * 86400] as $i => $at) {
			self::insertRow('webhook_deliveries', [
				'webhook_id' => $hook, 'event_id' => str_repeat((string) $i, 32), 'event' => 'upload', 'payload' => '{}', 'status' => 'failed', 'next_attempt_at' => 0, 'created_at' => $at,
			]);
		}
		Database::setSetting('maintenance_mode', '1');
		$this->assertSame([['warn', 'reports_open'], ['warn', 'webhooks_failed'], ['warn', 'maintenance_on']], array_map(self::check(...), ['reports', 'webhooks', 'maintenance']));

		$free = intdiv((int) AdminWarnings::freeSpace(), 1048576);
		$kept = (string) Database::getSetting('min_free_disk_mb', '');
		try {
			foreach ([$free + 5000 => 'down', intdiv($free, 2) + 5000 => 'warn', 1 => 'ok'] as $megabytes => $state) {
				Database::setSetting('min_free_disk_mb', (string) $megabytes);
				$this->assertSame($state, self::check('space')[0], (string) $megabytes);
			}
		} finally {
			Database::setSetting('min_free_disk_mb', $kept);
		}
	}
}
