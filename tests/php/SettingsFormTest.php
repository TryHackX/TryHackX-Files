<?php

use PHPUnit\Framework\Attributes\DataProvider;

require_once PROJECT_ROOT . '/src/includes/Lang.php';
require_once PROJECT_ROOT . '/src/includes/SettingsHistory.php';
require_once PROJECT_ROOT . '/src/includes/AdminWarnings.php';

final class SettingsFormTest extends RepoTestCase
{
	/** @var array<string, string> */
	private array $stored = [];

	protected function setUp(): void
	{
		$this->stored = Database::getAllSettings();
	}

	protected function tearDown(): void
	{
		self::emptyTables('settings');
		Database::setSettings($this->stored);
	}

	/** @return iterable<string, array{string, string, array<string, string>, string|int, ?string}> */
	public static function typed(): iterable
	{
		yield 'an empty field keeps the stored value' => ['security', 'panel_reauth_minutes', ['panel_reauth_minutes' => ''], 45, 'kept'];
		yield 'a typed zero switches the gate off' => ['security', 'panel_reauth_minutes', ['panel_reauth_minutes' => '0'], 0, null];
		yield 'below the shortest window' => ['security', 'panel_reauth_minutes', ['panel_reauth_minutes' => '3'], 5, 'moved'];
		yield 'above the longest one' => ['security', 'panel_reauth_minutes', ['panel_reauth_minutes' => '9999'], 480, 'moved'];
		yield 'a field the form does not have' => ['security', 'panel_reauth_minutes', [], 45, null];
		yield 'no number at all' => ['security', 'panel_reauth_minutes', ['panel_reauth_minutes' => 'soon'], 45, 'kept'];
		yield 'a size in the chosen unit' => ['storage', 'min_free_disk_mb', ['min_free_disk_mb' => '1,5', 'min_free_disk_unit' => 'GB'], 1536, null];
		yield 'an emptied size' => ['storage', 'min_free_disk_mb', ['min_free_disk_mb' => '', 'min_free_disk_unit' => 'TB'], 700, 'kept'];
		yield 'a score above one' => ['security', 'recaptcha_min_score', ['recaptcha_min_score' => '7'], '1.00', 'moved'];
		yield 'an unknown choice keeps the stored one' => ['security', 'panel_reauth_scope', ['panel_reauth_scope' => 'nobody'], 'all', null];
		yield 'a chosen empty value is a choice' => ['email', 'smtp_encryption', ['smtp_encryption' => ''], '', null];
	}

	/** @param array<string, string> $form */
	#[DataProvider('typed')]
	public function testWhatIsStoredForWhatWasTyped(string $group, string $key, array $form, string|int $expected, ?string $note): void
	{
		foreach (['panel_reauth_minutes' => '45', 'panel_reauth_scope' => 'all', 'min_free_disk_mb' => '700', 'recaptcha_min_score' => '0.50', 'smtp_encryption' => 'ssl'] as $name => $value) {
			Database::setSetting($name, $value);
		}
		$read = SettingsForm::read($group, $form);
		$this->assertSame($expected, $read->values[$key]);
		$this->assertSame($note === null ? '' : ' panel.ctl.numbers_' . $note, $read->notes());
	}

	public function testTheUpperLimitOfAPairIsNeverBelowTheLowerOne(): void
	{
		$read = SettingsForm::read('security', ['input_username_min' => '12', 'input_username_max' => '6']);
		$read->raise('input_username_max', 'input_username_min');
		$this->assertSame(12, $read->values['input_username_max']);
		$this->assertSame(' panel.ctl.numbers_moved', $read->notes());
	}

	public function testEveryFieldHasALabelAndEveryChoiceAName(): void
	{
		$fields = new ReflectionMethod(SettingsForm::class, 'fields');
		$label = new ReflectionMethod(SettingsHistory::class, 'label');
		$checked = 0;
		foreach (['general', 'site', 'storage', 'security', 'email', 'cron', 'notifications', 'premium', 'ads'] as $group) {
			foreach ($fields->invoke(null, $group) as $key => $field) {
				$this->assertTrue(Lang::has($field[['switch' => 2, 'choice' => 3, 'text' => 3][$field[0]] ?? 4]), $key);
				foreach ($field[0] === 'choice' ? $field[2] : [] as $name) {
					$this->assertTrue(!str_contains($name, 'panel.') || Lang::has($name), $key . ': ' . $name);
				}
				$checked++;
			}
		}
		$this->assertGreaterThan(90, $checked);
		foreach ([...array_keys(AdsSettings::SETTINGS), ...array_keys(PremiumSettings::SETTINGS), 'uploads_path'] as $key) {
			$this->assertTrue(Lang::has($label->invoke(null, $key)), $key);
		}
	}

	public function testAGroupIsStoredWholeOrNotAtAll(): void
	{
		$pdo = Database::getInstance();
		$table = Database::table('settings');
		Database::setSettings(['app_name' => 'Before', 'maintenance_message' => 'before'], ['smtp_pass' => 'old secret']);
		$pdo->exec("CREATE TRIGGER fh_refuse BEFORE UPDATE ON `{$table}` FOR EACH ROW
			IF NEW.setting_key = 'maintenance_message' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF");
		try {
			$this->assertFalse(Database::setSettings(['app_name' => 'After', 'maintenance_message' => 'after'], ['smtp_pass' => 'new secret']));
			foreach ([false, true] as $fresh) {
				if ($fresh) {
					Database::invalidateSettingsCache();
				}
				$this->assertSame('Before', Database::getSetting('app_name'));
				$this->assertSame('old secret', Database::getSecretSetting('smtp_pass'));
			}
		} finally {
			$pdo->exec('DROP TRIGGER fh_refuse');
		}
		$this->assertTrue(Database::setSettings(['app_name' => 'After', 'maintenance_message' => ''], ['smtp_pass' => 'new secret']));
		$this->assertSame(['After', '', 'new secret'], [
			Database::getSetting('app_name'), Database::getSetting('maintenance_message'), Database::getSecretSetting('smtp_pass'),
		]);
		$this->assertStringStartsWith('enc:v1:', (string) Database::getSetting('smtp_pass'), 'a secret is stored encrypted');
	}

	public function testTheStateOfATabFollowsItsOwnSettingsOnly(): void
	{
		$state = SettingsForm::state('security');
		Database::setSetting('cron_last_run', (string) random_int(1, 99999));
		$this->assertSame($state, SettingsForm::state('security'));
		Database::setSetting('reg_ip_limit', '4');
		$this->assertNotSame($state, SettingsForm::state('security'));
	}

	public function testASecretFromAnotherKeyIsNamedAndLoggedOnce(): void
	{
		$foreign = 'enc:v1:' . base64_encode(random_bytes(60));
		Database::setSettings(['smtp_pass' => $foreign, 'hcaptcha_secret_key' => $foreign, 'payu_access_token' => $foreign], ['turnstile_secret_key' => 'readable']);
		$log = tempnam(sys_get_temp_dir(), 'fh');
		$before = ini_set('error_log', $log);
		$logged = new ReflectionProperty(Crypto::class, 'unreadableLogged');
		$logged->setValue(null, false);
		try {
			$this->assertSame(['hcaptcha_secret_key', 'smtp_pass'], array_values(array_intersect(['hcaptcha_secret_key', 'smtp_pass', 'payu_access_token', 'turnstile_secret_key'], Database::unreadableSecrets())));
			$this->assertSame('', Database::getSecretSetting('smtp_pass'));
			$this->assertSame(1, substr_count((string) file_get_contents($log), 'APP_SECRET_KEY'));
			$this->assertStringNotContainsString(substr($foreign, 7), (string) file_get_contents($log));
			$names = AdminWarnings::unreadableSecrets();
			$this->assertContains(__('panel.set.smtp_pass'), $names);
			$this->assertContains(__('panel.set.captcha_hcaptcha') . ' (' . __('panel.set.secret_key') . ')', $names);
		} finally {
			ini_set('error_log', (string) $before);
			unlink($log);
		}
	}
}
