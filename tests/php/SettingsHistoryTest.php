<?php

require_once PROJECT_ROOT . '/src/includes/SettingsSaver.php';

final class SettingsHistoryTest extends RepoTestCase
{
	/** @var array<string, string> */
	private array $stored = [];

	protected function setUp(): void
	{
		$this->stored = Database::getAllSettings();
		self::truncate('settings_history');
	}

	protected function tearDown(): void
	{
		self::emptyTables('settings', 'settings_history');
		Database::setSettings($this->stored);
	}

	/** @return list<array<string, mixed>> */
	private static function rows(int $page = 1): array
	{
		return SettingsHistory::page($page)['rows'];
	}

	public function testOnlyWhatDiffersIsWrittenDownAndSecretsWithoutTheirValue(): void
	{
		Database::setSettings(['smtp_host' => 'old.example.test', 'smtp_port' => '25']);
		$this->assertTrue(Database::setSettings(
			['smtp_host' => 'new.example.test', 'smtp_port' => 25, 'smtp_encryption' => 'tls', 'smtp_user' => 'me', 'email_from_other' => 'not a field'],
			['smtp_pass' => 'very secret'],
			new SettingsHistory('email')
		));
		[$row] = self::rows();
		$this->assertSame([
			['label' => 'panel.set.smtp_host', 'before' => 'old.example.test', 'after' => 'new.example.test'],
			['label' => 'panel.set.smtp_user', 'before' => 'panel.hist.empty', 'after' => 'me'],
			['label' => 'panel.set.smtp_pass'],
		], $row['changes']);
		$this->assertSame(['panel.set.smtp_host: old.example.test', 'panel.set.smtp_user: panel.hist.empty'], $row['undo']);
		$kept = (string) Database::getInstance()->query('SELECT `changes` FROM `' . Database::table('settings_history') . '`')->fetchColumn();
		$this->assertStringNotContainsString('secret', $kept);
		$this->assertStringNotContainsString('enc:', $kept);

		Database::setSettings(['smtp_host' => 'new.example.test'], [], new SettingsHistory('email'));
		$this->assertCount(1, self::rows(), 'nothing changed, nothing to remember');
	}

	public function testANumberWrittenInAnotherWayIsNotAChange(): void
	{
		Database::setSettings(['recaptcha_min_score' => '0.5']);
		Database::setSettings(['recaptcha_min_score' => '0.50'], [], new SettingsHistory('security'));
		$this->assertSame([], self::rows());
		Database::setSettings(['recaptcha_min_score' => '0.55'], [], new SettingsHistory('security'));
		$this->assertCount(1, self::rows());
	}

	public function testAValueIsShownInWords(): void
	{
		Database::setSettings([
			'user_activation_mode' => 'auto', 'registration_enabled' => '1', 'min_free_disk_mb' => '0', 'default_language' => 'pl', 'app_timezone' => '',
			'ads_zones_disabled' => '', 'ads_zone_dims' => '', 'ads_consent_mode' => 'off',
		]);
		$zone = (string) array_key_first(AdRenderer::ZONES);
		$name = AdRenderer::ZONES[$zone]['label'];
		foreach ([
			'security' => ['user_activation_mode' => 'admin', 'registration_enabled' => '0'],
			'storage' => ['min_free_disk_mb' => '2048'],
			'general' => ['default_language' => 'es', 'app_timezone' => 'Europe/Warsaw'],
			'ads' => ['ads_zones_disabled' => $zone, 'ads_zone_dims' => json_encode([$zone => [728, 90]]), 'ads_consent_mode' => 'bar'],
		] as $scope => $values) {
			Database::setSettings($values, [], new SettingsHistory($scope));
		}
		$shown = [];
		foreach (self::rows() as $row) {
			foreach ($row['changes'] as $change) {
				$shown[$change['label']] = [$change['before'], $change['after']];
			}
		}
		$this->assertEquals([
			'panel.set.activation_mode' => ['panel.set.activation_auto', 'panel.set.activation_admin'],
			'panel.set.registration' => ['panel.hist.on', 'panel.hist.off'],
			'panel.set.disk_reserve' => ['0', formatSize(2048 * 1048576)],
			'panel.set.language' => ['Polski', 'Español'],
			'panel.set.timezone' => ['panel.set.timezone_server', 'Europe/Warsaw'],
			'panel.hist.zones_off' => ['panel.hist.empty', $name],
			'panel.hist.zone_sizes' => ['panel.hist.empty', $name . ' 728×90'],
			'panel.ads.consent_mode' => ['panel.ads.consent_mode_off', 'panel.ads.consent_mode_bar'],
		], $shown);
	}

	public function testALongTextShowsThePartThatDiffers(): void
	{
		$before = implode("\n", array_map(static fn(int $i): string => "źródło{$i}.example", range(100, 160)));
		$after = str_replace('źródło130.example', 'ośrodek.example', $before);
		Database::setSettings(['email_domain_list' => $before]);
		Database::setSettings(['email_domain_list' => $after], [], new SettingsHistory('security'));
		[$change] = self::rows()[0]['changes'];
		$this->assertStringContainsString('źródło130', $change['before']);
		$this->assertStringContainsString('ośrodek', $change['after']);
		foreach (['before', 'after'] as $side) {
			$this->assertLessThanOrEqual(92, mb_strlen($change[$side]));
			$this->assertStringStartsWith('…', $change[$side]);
			$this->assertTrue(mb_check_encoding($change[$side], 'UTF-8'));
		}
		$this->assertNotNull(SettingsHistory::undo(self::rows()[0]['id'], false));
		$this->assertSame($before, Database::getSetting('email_domain_list'), 'the whole text comes back');
	}

	public function testTheFolderOfTheFilesIsNamedButNeverTakenBack(): void
	{
		Database::setSettings(['auto_delete_days' => '0'], [], new SettingsHistory('storage', null, ['uploads_path' => ['/srv/old', '/srv/new']]));
		[$row] = self::rows();
		$this->assertSame([['label' => 'panel.set.uploads_path', 'before' => '/srv/old', 'after' => '/srv/new']], $row['changes']);
		$this->assertSame([], $row['undo']);
		$this->assertNull(SettingsHistory::undo($row['id'], true));
		$this->assertNull(SettingsHistory::undo(999, true), 'a save that is not there any more');
	}

	public function testTheLastFiftySavesAreKept(): void
	{
		for ($i = 1; $i <= SettingsHistory::KEPT + 3; $i++) {
			Database::setSettings(['app_name' => 'Name ' . $i], [], new SettingsHistory('general'));
		}
		$history = SettingsHistory::page(1);
		$this->assertSame([SettingsHistory::KEPT, 10], [$history['total'], count($history['rows'])]);
		$this->assertSame('Name 53', $history['rows'][0]['changes'][0]['after']);
		$oldest = self::rows(99);
		$this->assertSame('Name 4', end($oldest)['changes'][0]['after']);
	}

	public function testARefusedSaveLeavesNoTrace(): void
	{
		$pdo = Database::getInstance();
		Database::setSettings(['app_name' => 'Before', 'maintenance_message' => 'before']);
		$pdo->exec('CREATE TRIGGER fh_refuse BEFORE UPDATE ON `' . Database::table('settings') . "` FOR EACH ROW
			IF NEW.setting_key = 'maintenance_message' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF");
		try {
			$this->assertFalse(Database::setSettings(['app_name' => 'After', 'maintenance_message' => 'after'], [], new SettingsHistory('general')));
		} finally {
			$pdo->exec('DROP TRIGGER fh_refuse');
		}
		$this->assertSame([], self::rows());
	}
}
