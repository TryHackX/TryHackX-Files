<?php

require_once PROJECT_ROOT . '/src/includes/InstallerSecurity.php';

final class InstallerWizardTest extends RepoTestCase
{
	private const ADMIN = ['username' => 'owner', 'email' => 'owner@example.test', 'password' => 'Wizard#2026'];

	private string $root = '';
	private string $base = '';
	private string $secret = '';
	private string $csrf = '';
	private string $cookie = '';
	/** @var resource|null */
	private $server = null;
	/** @var list<string> */
	private array $databases = [];

	protected function setUp(): void
	{
		$this->root = str_replace('\\', '/', DATA_DIR) . '/wizard-' . bin2hex(random_bytes(4));
		foreach (['src', 'public'] as $part) {
			self::copyTree(PROJECT_ROOT . '/' . $part, $this->root . '/' . $part);
		}
		$upload = $this->root . '/src/includes/UploadServer.php';
		file_put_contents($upload, str_replace('http://127.0.0.1:8001', 'http://127.0.0.1:9', (string) file_get_contents($upload)));
		$this->secret = bin2hex(random_bytes(24));
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);
		$this->base = 'http://127.0.0.1:' . $port;
		$this->server = proc_open(
			[PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $this->root . '/errors.log', '-S', '127.0.0.1:' . $port, '-t', $this->root . '/public'],
			[0 => ['pipe', 'r'], 1 => ['file', $this->root . '/server.log', 'a'], 2 => ['file', $this->root . '/server.log', 'a']],
			$pipes,
			$this->root . '/public',
			['FILEHOST_INSTALL_TOKEN' => $this->secret, 'FILEHOST_LOCAL_MTA' => '127.0.0.1:9', 'FH_TEST_MODE' => '0'] + getenv(),
			['bypass_shell' => true]
		) ?: null;
		for ($i = 0; $i < 100 && $this->request('GET', '/install.php')['status'] === 0; $i++) {
			usleep(50000);
		}
	}

	protected function tearDown(): void
	{
		if (is_resource($this->server)) {
			proc_terminate($this->server);
			proc_close($this->server);
		}
		foreach ($this->databases as $name) {
			Database::getInstance()->exec("DROP DATABASE IF EXISTS `{$name}`");
		}
		self::removeTree($this->root);
	}

	private static function copyTree(string $from, string $to): void
	{
		mkdir($to, 0700, true);
		foreach (scandir($from) ?: [] as $entry) {
			if (in_array($entry, ['.', '..', 'fontawesome'], true)) {
				continue;
			}
			is_dir("{$from}/{$entry}") ? self::copyTree("{$from}/{$entry}", "{$to}/{$entry}") : copy("{$from}/{$entry}", "{$to}/{$entry}");
		}
	}

	/** @param list<string> $headers */
	private function request(string $method, string $path, string $body = '', array $headers = []): array
	{
		$context = stream_context_create(['http' => [
			'method' => $method, 'content' => $body, 'ignore_errors' => true, 'timeout' => 600, 'follow_location' => 0,
			'header' => implode("\r\n", [...$headers, ...($this->cookie !== '' ? ['Cookie: ' . $this->cookie] : [])]),
		]]);
		$http_response_header = [];
		$answer = (string) @file_get_contents($this->base . $path, false, $context);
		$lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
		foreach ($lines as $line) {
			if (preg_match('/^Set-Cookie:\s*(FILEHOST_INSTALLER=[^;]+)/i', $line, $match)) {
				$this->cookie = $match[1];
			}
		}
		return ['status' => preg_match('/ (\d{3})/', $lines[0] ?? '', $match) ? (int) $match[1] : 0, 'body' => $answer];
	}

	private function step(string $name, array $payload = []): array
	{
		$answer = $this->request('POST', '/install.php?api=' . $name, (string) json_encode($payload), ['Content-Type: application/json', 'X-Installer-CSRF: ' . $this->csrf]);
		return ['status' => $answer['status']] + (json_decode($answer['body'], true) ?: ['success' => false, 'error' => $answer['body']]);
	}

	private function readToken(): void
	{
		$this->assertSame(1, preg_match('/(?:filehost-installer-csrf" content|installer_bootstrap_csrf" value)="([a-f0-9]{64})"/', $this->request('GET', '/install.php')['body'], $match));
		$this->csrf = $match[1];
	}

	private function unlock(): void
	{
		$this->cookie = '';
		$this->readToken();
		$this->request('POST', '/install.php', http_build_query(['installer_bootstrap_csrf' => $this->csrf, 'bootstrap_token' => $this->secret]), ['Content-Type: application/x-www-form-urlencoded']);
		$this->readToken();
	}

	private function database(): string
	{
		$name = DB_NAME . '_w' . count($this->databases);
		$this->databases[] = $name;
		return $name;
	}

	/**
	 * @param array<string, mixed> $db
	 * @param array<string, array<string, string>> $refused
	 * @return array<string, array<string, mixed>>
	 */
	private function install(string $database, string $prefix, array $db = [], array $refused = []): array
	{
		$this->unlock();
		$answers = [];
		foreach ([
			'test_db' => $db + ['host' => DB_HOST, 'user' => DB_USER, 'pass' => DB_PASS, 'name' => $database, 'prefix' => $prefix],
			'db_prepare' => [], 'create_tables' => [],
			'default_settings' => ['app_name' => 'Wizard files', 'canonical_url' => $this->base],
			'create_admin' => self::ADMIN, 'write_config' => [], 'finalize' => [],
		] as $step => $payload) {
			foreach ($step === 'create_admin' ? $refused : [] as $case => $admin) {
				$answer = $this->step($step, $admin);
				$this->assertSame([409, false, 3], [$answer['status'], $answer['success'], $answer['step'] ?? null], $case);
			}
			$answers[$step] = $this->step($step, $payload);
			if (empty($answers[$step]['success'])) {
				break;
			}
		}
		return $answers;
	}

	private function reopen(): void
	{
		foreach (['config/config.local.php', 'data/install.lock', 'data/install.bootstrap.claim', 'data/settings.cache.json'] as $file) {
			@unlink($this->root . '/' . $file);
		}
	}

	private function contractProblems(): string
	{
		$process = proc_open(
			[PHP_BINARY, '-r', 'require "src/config.php"; echo "\n#", json_encode([Database::schemaContractProblems(), Database::getSetting("schema_ready", "0")]);'],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->root . '/errors.log', 'a']],
			$pipes,
			$this->root,
			['FH_TEST_MODE' => '0'] + getenv(),
			['bypass_shell' => true]
		);
		$output = (string) stream_get_contents($pipes[1]);
		proc_close($process);
		return substr((string) strrchr($output, '#'), 1);
	}

	private function value(string $database, string $sql): mixed
	{
		return Database::getInstance()->query(str_replace('{db}', "`{$database}`", $sql))->fetchColumn();
	}

	public function testTheWizardFinishesWhateverThePrefixAndTheSiteOpens(): void
	{
		foreach (['abc_', ''] as $prefix) {
			$database = $this->database();
			$answers = $this->install($database, $prefix);
			$this->assertTrue($answers['finalize']['success'] ?? false, $prefix . ': ' . json_encode(end($answers)));
			$this->assertSame([500, false, 'php', false], [$answers['default_settings']['account_quota_mb'], $answers['default_settings']['kept'], $answers['default_settings']['email_method'], $answers['default_settings']['email_sender_valid']], 'an IP address cannot send mail, and the summary says so');
			$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) $this->value($database, "SELECT `setting_value` FROM {db}.`{$prefix}settings` WHERE `setting_key` = 'schema_version'"));
			$this->assertSame(500, (int) $this->value($database, "SELECT `storage_quota_mb` FROM {db}.`{$prefix}groups` WHERE `slug` = 'user'"));
			$this->assertSame(implode(',', filehostInstallerDefaultBlockedExtensions()), $this->value($database, "SELECT `setting_value` FROM {db}.`{$prefix}settings` WHERE `setting_key` = 'blocked_extensions'"));
			$config = (string) file_get_contents($this->root . '/config/config.local.php');
			$this->assertStringContainsString("define('DB_PREFIX', '{$prefix}');", $config);
			$this->assertDoesNotMatchRegularExpression('/[ąćęłńóśźż]|Wygenerowano/iu', $config);
			$this->assertSame('[[],"1"]', $this->contractProblems());
			$this->assertSame(404, $this->request('GET', '/install.php')['status']);
			$home = $this->request('GET', '/index.php');
			$this->assertSame(200, $home['status'], $home['body']);
			$this->assertStringContainsString('Wizard files', $home['body']);
			$this->reopen();
		}
	}

	public function testADatabaseThatSurvivedKeepsItsSettingsAndItsAccounts(): void
	{
		$database = $this->database();
		$first = $this->install($database, 'fh_');
		$this->assertTrue($first['finalize']['success'] ?? false, (string) json_encode(end($first)));
		$changed = ['registration_enabled' => '0', 'user_activation_mode' => 'email', 'app_name' => 'My own name', 'guest_max_file_size_mb' => '999', 'captcha_provider' => 'turnstile'];
		$pdo = Database::getInstance();
		foreach ($changed as $key => $value) {
			$pdo->prepare("UPDATE `{$database}`.`fh_settings` SET `setting_value` = ? WHERE `setting_key` = ?")->execute([$value, $key]);
		}
		$pdo->exec("DELETE FROM `{$database}`.`fh_settings` WHERE `setting_key` = 'cron_interval'");
		$pdo->exec("UPDATE `{$database}`.`fh_groups` SET `storage_quota_mb` = 2000 WHERE `slug` = 'user'");

		$pdo->exec("INSERT INTO `{$database}`.`fh_users` (`username`, `email`, `password_hash`, `role`, `is_active`, `created_at`) VALUES ('plain', 'plain@example.test', '" . password_hash(self::ADMIN['password'], PASSWORD_BCRYPT, ['cost' => 4]) . "', 'user', 1, 1)");

		$this->reopen();
		$again = $this->install($database, 'fh_', ['uploads_path' => $this->root . '/disk', 'lock_uploads_path' => true], [
			'another password' => ['password' => 'Other#2026'] + self::ADMIN,
			'an ordinary user' => ['username' => 'plain', 'email' => 'plain@example.test'] + self::ADMIN,
			'an address in use' => ['username' => 'fresh'] + self::ADMIN,
		]);
		$this->assertTrue($again['finalize']['success'] ?? false, (string) json_encode(end($again)));
		$this->assertTrue($again['test_db']['tables_exist']);
		$this->assertTrue($again['create_admin']['skipped'] ?? false, 'the same administrator with the same password');
		$this->assertSame([true, 'My own name', 2000], [$again['default_settings']['kept'], $again['default_settings']['app_name'], $again['default_settings']['account_quota_mb']]);
		foreach ($changed as $key => $value) {
			$this->assertSame($value, $this->value($database, "SELECT `setting_value` FROM {db}.`fh_settings` WHERE `setting_key` = '{$key}'"), $key);
		}
		$this->assertSame('15', $this->value($database, "SELECT `setting_value` FROM {db}.`fh_settings` WHERE `setting_key` = 'cron_interval'"), 'what was missing is added');
		$config = (string) file_get_contents($this->root . '/config/config.local.php');
		$this->assertStringContainsString("define('UPLOADS_PATH', '" . $this->root . "/disk');", $config);
		$this->assertStringContainsString("define('UPLOADS_PATH_LOCKED', true);", $config);
		$this->assertSame(2, (int) $this->value($database, 'SELECT COUNT(*) FROM {db}.`fh_users`'));
	}

	public function testWrongSecretsRunOutAndTheRightOneIsNotTriedThen(): void
	{
		$try = function (string $secret): string {
			$this->readToken();
			$this->request('POST', '/install.php', http_build_query(['installer_bootstrap_csrf' => $this->csrf, 'bootstrap_token' => $secret]), ['Content-Type: application/x-www-form-urlencoded']);
			preg_match('/alert err show">([^<]*)/', $this->request('GET', '/install.php')['body'], $match);
			return $match[1] ?? '';
		};
		for ($i = 0; $i < 5; $i++) {
			$this->assertSame('Invalid installer secret.', $try(str_repeat('0123456789abcdef', 3)));
		}
		$this->assertSame('Too many attempts. Try again in 15 minutes.', $try($this->secret));
		$this->assertFileDoesNotExist($this->root . '/data/install.bootstrap.claim');
		$this->assertSame(404, $this->step('requirements')['status'], 'nothing answers before the secret');
	}

	public function testAStepNeedsItsTokenAndPost(): void
	{
		$this->unlock();
		$this->assertTrue($this->step('requirements')['success']);
		$this->assertSame(405, $this->request('GET', '/install.php?api=requirements')['status']);
		$this->csrf = str_repeat('0', 64);
		$this->assertSame(403, $this->step('requirements')['status']);
	}

	public function testALostSessionIsExplainedInTheLogOnly(): void
	{
		$this->unlock();
		$this->cookie = '';
		for ($i = 0; $i < 2; $i++) {
			$answer = $this->request('GET', '/install.php');
			$this->assertSame([404, 'Not found'], [$answer['status'], $answer['body']]);
		}
		$log = (string) file_get_contents($this->root . '/errors.log');
		$this->assertSame(1, substr_count($log, 'install.bootstrap.claim'), 'one line, however often somebody knocks');
	}
}
