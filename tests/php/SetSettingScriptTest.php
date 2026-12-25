<?php

final class SetSettingScriptTest extends RepoTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Database::setSetting('php_stream_max_global', '4');
		Database::setSetting('metrics_token', '');
	}

	protected function tearDown(): void
	{
		Database::setSetting('php_stream_max_global', '4');
		Database::setSetting('metrics_token', '');
		parent::tearDown();
	}

	public function testAValueIsSavedListedAndPutBack(): void
	{
		[$code, $output] = self::runScript('set-setting.php', ['php_stream_max_global', '6']);
		$this->assertSame(0, $code, $output);
		$this->assertSame('6', (string) Database::getSetting('php_stream_max_global'));

		[$code, $output] = self::runScript('set-setting.php');
		$this->assertSame(0, $code, $output);
		$this->assertMatchesRegularExpression('/^php_stream_max_global +6 +default 4, 1 to 1000$/m', $output);

		[$code, $output] = self::runScript('set-setting.php', ['php_stream_max_global', '--default']);
		$this->assertSame(0, $code, $output);
		$this->assertSame('4', (string) Database::getSetting('php_stream_max_global'));

		$row = Database::getInstance()->query('SELECT `action`, `details` FROM `' . Database::table('audit_log') . '` ORDER BY `id` DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
		$this->assertSame(['action' => 'setting_changed', 'details' => 'php_stream_max_global = 4 (command line)'], $row);
	}

	public function testWrongNamesAndValuesChangeNothing(): void
	{
		$wrong = [
			['site_title', 'x'],
			['php_stream_max_global'],
			['php_stream_max_global', '0'],
			['php_stream_max_global', '1001'],
			['php_stream_max_global', '6x'],
			['php_stream_max_global', '6', '7'],
			['metrics_token', 'short'],
			['metrics_token', 'with a space inside it'],
		];
		foreach ($wrong as $arguments) {
			[$code, $output] = self::runScript('set-setting.php', $arguments);
			$this->assertSame(64, $code, implode(' ', $arguments) . "\n" . $output);
		}
		$this->assertSame('4', (string) Database::getSetting('php_stream_max_global'));
		$this->assertSame('', (string) Database::getSetting('metrics_token'));
	}

	public function testTheTokenIsNeverPrinted(): void
	{
		$token = bin2hex(random_bytes(16));
		[$code, $output] = self::runScript('set-setting.php', ['metrics_token', $token]);
		$this->assertSame(0, $code, $output);
		$this->assertStringNotContainsString($token, $output);
		$this->assertSame($token, (string) Database::getSetting('metrics_token'));

		[, $output] = self::runScript('set-setting.php');
		$this->assertMatchesRegularExpression('/^metrics_token +\(set\)/m', $output);
		$this->assertStringNotContainsString($token, $output);
		$details = Database::getInstance()->query('SELECT `details` FROM `' . Database::table('audit_log') . '` ORDER BY `id` DESC LIMIT 1')->fetchColumn();
		$this->assertStringNotContainsString($token, (string) $details);
	}
}
