<?php

require_once PROJECT_ROOT . '/src/includes/RateLimiter.php';
require_once PROJECT_ROOT . '/src/includes/api/AuthController.php';

abstract class HttpTestCase extends RepoTestCase
{
	protected const ADMIN = 'httpadmin';
	protected const ADMIN_PASSWORD = 'HttpAdmin1!';

	private const START_SECONDS = 20.0;
	private const TABLES = [
		'webhook_deliveries', 'webhooks', 'api_keys', 'upload_tokens', 'download_tokens',
		'recovery_tokens', 'recovery_attempts', 'remember_tokens', 'sign_ins', 'settings_history', 'totp_recovery_codes',
		'email_reservations', 'blacklists', 'security_events', 'rate_limits', 'audit_log',
		'mail_outbox', 'notifications', 'notification_prefs', 'reports',
		'collection_files', 'collections', 'files', 'file_deletion_queue', 'file_quarantine',
		'active_downloads', 'transfer_quota_usage',
		'ad_stats_daily', 'ads', 'ad_packages', 'promo_reservations', 'promo_codes', 'payment_events', 'payments',
		'users',
	];

	protected static string $base = '';
	/** @var array<string, string> */
	protected static array $cookies = [];
	protected static string $csrf = '';
	protected static string $ip = '';

	/** @var array<string, resource> */
	private static array $servers = [];
	private static int $addresses = 0;
	/** @var array<string, ?string> */
	private array $testSettings = [];

	public static function setUpBeforeClass(): void
	{
		self::freshAddress();
		self::emptyTables(...self::TABLES);
		self::restoreSystemGroups();
		self::resetHttpDirectories();
		self::makeUser(['username' => self::ADMIN, 'password' => self::ADMIN_PASSWORD, 'role' => 'admin']);
		Database::setSetting('app_name', 'FileHostTest');
		Database::setSetting('email_from', 'noreply@example.test');
		Database::setSetting('email_from_name', 'FileHostTest');
		Database::setSetting('recaptcha_enabled', '0');
		Database::setSetting('user_activation_mode', 'auto');
		try {
			static::prepareScenario();
			self::startServer(static::serverEnvironment());
		} catch (Throwable $e) {
			self::stopServers();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::stopServers();
		parent::tearDownAfterClass();
		self::emptyTables(...self::TABLES);
		self::restoreSystemGroups();
		foreach ([TEST_HTTP_DATA, TEST_HTTP_UPLOADS] as $directory) {
			self::removeTree($directory);
		}
	}

	protected static function prepareScenario(): void
	{
	}

	/** @return array<string, string> */
	protected static function serverEnvironment(): array
	{
		return [];
	}

	protected function setUp(): void
	{
		$this->testSettings = self::settingsRows();
		self::emptyTables('rate_limits', 'security_events');
		self::$cookies = [];
		self::$csrf = '';
		self::freshAddress();
	}

	protected function tearDown(): void
	{
		if (self::restoreSettings($this->testSettings)) {
			self::serverSettingsChanged();
		}
	}

	private static function resetHttpDirectories(): void
	{
		foreach ([TEST_HTTP_DATA, TEST_HTTP_UPLOADS] as $directory) {
			self::removeTree($directory);
			mkdir($directory, 0700, true);
		}
	}

	protected static function freshAddress(): void
	{
		$number = self::$addresses++;
		self::$ip = '198.18.' . intdiv($number, 250) . '.' . ($number % 250 + 1);
	}

	/** @param array<string, string> $environment */
	private static function startServer(array $environment): void
	{
		$port = self::reserveFreePort();
		self::$base = 'http://127.0.0.1:' . $port;
		self::startProcess('server', [
			PHP_BINARY, '-d', 'error_log=' . self::phpLog(), '-S', '127.0.0.1:' . $port, '-t', PROJECT_ROOT . '/public',
			PROJECT_ROOT . '/tests/php/http-router.php',
		], PROJECT_ROOT . '/public', $environment + [
			'FH_TEST_MODE' => '1',
			'TEST_HTTP_NONCE' => TEST_HTTP_NONCE,
			'TEST_DB_HOST' => DB_HOST,
			'TEST_DB_USER' => DB_USER,
			'TEST_DB_PASS' => DB_PASS,
			'TEST_DB_NAME' => DB_NAME,
			'FILEHOST_CANONICAL_URL' => self::$base,
			'TEST_TRUSTED_PROXIES' => '127.0.0.1',
			'TEST_UPLOAD_SERVER' => 'http://127.0.0.1:9',
		]);
		$last = 'no response';
		$deadline = microtime(true) + self::START_SECONDS;
		do {
			usleep(100000);
			$answer = self::request('GET', '/api.php?action=health');
			$decoded = json_decode($answer['body'], true);
			if (($decoded['php']['database_connected'] ?? false) === true && array_key_exists('python_running', $decoded)) {
				return;
			}
			if ($answer['status'] > 0) {
				$last = 'HTTP ' . $answer['status'] . ': ' . substr($answer['body'], 0, 300);
			}
		} while (microtime(true) < $deadline);
		self::fail('Test server did not come up on ' . self::$base . " ({$last}).\n" . self::serverErrors());
	}

	/**
	 * @param list<string> $command
	 * @param array<string, string> $environment
	 */
	protected static function startProcess(string $name, array $command, string $directory, array $environment = []): void
	{
		$process = proc_open($command, [
			0 => ['pipe', 'r'],
			1 => ['file', TEST_HTTP_DATA . '/' . $name . '.log', 'w'],
			2 => ['file', TEST_HTTP_DATA . '/' . $name . '.err.log', 'w'],
		], $pipes, $directory, $environment + getenv(), ['bypass_shell' => true]);
		if (!is_resource($process)) {
			self::fail('Could not start the test process ' . $name);
		}
		self::$servers[$name] = $process;
	}

	protected static function lastMail(string $address): ?array
	{
		$stmt = Database::getInstance()->prepare(
			"SELECT * FROM `" . Database::table('mail_outbox') . "` WHERE `to_email` = ? ORDER BY `id` DESC LIMIT 1"
		);
		$stmt->execute([$address]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
	}

	protected static function mailCount(string $address): int
	{
		$stmt = Database::getInstance()->prepare(
			"SELECT COUNT(*) FROM `" . Database::table('mail_outbox') . "` WHERE `to_email` = ?"
		);
		$stmt->execute([$address]);
		return (int) $stmt->fetchColumn();
	}

	protected static function useUp(string $bucket, string $category): void
	{
		[$limit, $window] = RateLimiter::limitsFor($category);
		self::awaitFreshWindow($window, min(10, intdiv($window, 3)));
		Database::getInstance()->prepare(
			'REPLACE INTO `' . Database::table('rate_limits') . '` (`bucket`, `window_start`, `hits`) VALUES (?, ?, ?)'
		)->execute([$bucket . '|' . $category, intdiv(time(), $window) * $window, $limit]);
	}

	/** @return array<string, string> */
	protected static function startCaptchaProvider(): array
	{
		$port = self::reserveFreePort();
		self::startProcess('captcha', [
			PHP_BINARY, '-S', '127.0.0.1:' . $port, PROJECT_ROOT . '/tests/php/fixtures/fake_captcha.php',
		], PROJECT_ROOT . '/tests/php/fixtures');
		return ['TEST_CAPTCHA_HOST' => 'http://127.0.0.1:' . $port];
	}

	protected static function switchCaptchaOn(): void
	{
		Database::setSetting('captcha_provider', CaptchaService::PROVIDER_TURNSTILE);
		Database::setSetting('turnstile_site_key', 'site-key');
		Database::setSecretSetting(CaptchaService::secretKeySetting(CaptchaService::PROVIDER_TURNSTILE), 'secret-key');
		self::setting('recaptcha_enabled', '1');
	}

	private static function stopServers(): void
	{
		foreach (self::$servers as $process) {
			proc_terminate($process);
			proc_close($process);
		}
		self::$servers = [];
	}

	protected static function phpLog(): string
	{
		return TEST_HTTP_DATA . '/server.php.log';
	}

	protected static function serverErrors(): string
	{
		$log = TEST_HTTP_DATA . '/server.err.log';
		return is_file($log) ? trim((string) file_get_contents($log)) : '';
	}

	protected static function reserveFreePort(): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
		if ($socket === false) {
			self::fail("Could not reserve a loopback port: {$error} ({$errno})");
		}
		$name = (string) stream_socket_get_name($socket, false);
		fclose($socket);
		return (int) substr($name, (int) strrpos($name, ':') + 1);
	}

	/**
	 * @param list<string> $headers
	 * @return array{status: int, body: string, headers: list<string>, fields: array<string, string>}
	 */
	protected static function request(string $method, string $path, ?string $body = null, array $headers = [], bool $follow = true): array
	{
		if (preg_grep('/^X-Forwarded-For:/i', $headers) === []) {
			$headers[] = 'X-Forwarded-For: ' . self::$ip;
		}
		if (self::$cookies !== []) {
			$headers[] = 'Cookie: ' . implode('; ', array_map(
				static fn(string $name, string $value): string => $name . '=' . $value,
				array_keys(self::$cookies),
				self::$cookies
			));
		}
		$context = stream_context_create(['http' => [
			'method' => $method,
			'header' => implode("\r\n", $headers),
			'content' => $body ?? '',
			'timeout' => 20,
			'ignore_errors' => true,
			'follow_location' => $follow ? 1 : 0,
		]]);
		$http_response_header = [];
		$answer = @file_get_contents(self::$base . $path, false, $context);
		$received = function_exists('http_get_last_response_headers')
			? (http_get_last_response_headers() ?? [])
			: $http_response_header;
		$status = 0;
		$lines = [];
		$fields = [];
		foreach ($received as $line) {
			if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
				$status = (int) $match[1];
				$lines = [];
				$fields = [];
				continue;
			}
			$lines[] = $line;
			[$name, $value] = explode(':', $line, 2) + [1 => ''];
			$fields[strtolower(trim($name))] = trim($value);
			if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)(.*)$/i', $line, $cookie)) {
				if ($cookie[2] === '' || $cookie[2] === 'deleted' || preg_match('/;\s*Max-Age=0\b/i', $cookie[3])) {
					unset(self::$cookies[trim($cookie[1])]);
				} else {
					self::$cookies[trim($cookie[1])] = trim($cookie[2]);
				}
			}
		}
		return ['status' => $status, 'body' => (string) $answer, 'headers' => $lines, 'fields' => $fields];
	}

	protected static function json(string $method, string $path, ?array $payload = null, string $ip = ''): array
	{
		$headers = ['X-Forwarded-For: ' . ($ip !== '' ? $ip : self::$ip)];
		if ($payload !== null) {
			$headers[] = 'Content-Type: application/json';
			$headers[] = 'X-CSRF-Token: ' . self::$csrf;
		}
		$answer = self::request($method, $path, $payload !== null ? json_encode($payload) : null, $headers);
		return ['status' => $answer['status']] + (json_decode($answer['body'], true) ?: []);
	}

	protected static function getJson(string $path): array
	{
		return self::json('GET', $path);
	}

	protected static function postJson(string $path, array $payload, bool $withCsrf = true, array $extraHeaders = []): array
	{
		$headers = array_merge(['Content-Type: application/json'], $extraHeaders);
		if ($withCsrf) {
			$headers[] = 'X-CSRF-Token: ' . self::$csrf;
		}
		$answer = self::request('POST', $path, json_encode($payload), $headers);
		return ['status' => $answer['status']] + (json_decode($answer['body'], true) ?: []);
	}

	protected static function postForm(string $path, array $fields): array
	{
		if (($fields['action'] ?? '') === 'save_settings' && !array_key_exists('settings_state', $fields)) {
			preg_match('/name="settings_state" value="([a-f0-9]{64})"/', self::request('GET', $path)['body'], $state);
			$fields['settings_state'] = $state[1] ?? '';
		}
		return self::request(
			'POST',
			$path,
			http_build_query($fields + ['_csrf' => self::$csrf]),
			['Content-Type: application/x-www-form-urlencoded']
		);
	}

	protected static function refreshCsrf(string $page = '/index.php'): void
	{
		$body = self::request('GET', $page)['body'];
		self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]{64})"/', $body, $match), $page . ' carries a CSRF token');
		self::$csrf = $match[1];
	}

	protected static function freshSession(): void
	{
		self::$cookies = [];
		self::refreshCsrf();
	}

	protected static function closeBrowser(): void
	{
		unset(self::$cookies[session_name()], self::$cookies['PHPSESSID']);
	}

	protected static function signIn(string $username, string $password = self::USER_PASSWORD, int $remember = 0): array
	{
		self::freshSession();
		return self::postJson('/api.php?action=user_login', [
			'username' => $username,
			'password' => $password,
			'remember' => $remember,
		]);
	}

	protected static function signInAdmin(int $remember = 0): void
	{
		$answer = self::signIn(self::ADMIN, self::ADMIN_PASSWORD, $remember);
		self::assertTrue($answer['success'] ?? false, json_encode($answer));
	}

	protected static function freshUser(string $name, string $password = self::USER_PASSWORD, array $fields = []): int
	{
		return self::makeUser($fields + ['username' => $name, 'password' => $password]);
	}

	protected static function signInFresh(string $name, array $fields = []): int
	{
		$id = self::freshUser($name, self::USER_PASSWORD, $fields);
		$answer = self::signIn($name);
		self::assertTrue($answer['success'] ?? false, json_encode($answer));
		return $id;
	}

	protected static function setting(string $key, string|int $value): void
	{
		self::assertTrue(Database::setSetting($key, (string) $value));
		self::serverSettingsChanged();
	}

	protected static function serverSettingsChanged(): void
	{
		$cache = TEST_HTTP_DATA . '/settings.cache.json';
		if (is_file($cache)) {
			unlink($cache);
		}
	}

	protected static function storeFile(string $name, string $bytes, array $extra = []): string
	{
		$id = (string) ($extra['id'] ?? bin2hex(random_bytes(8)));
		self::removeTree(TEST_HTTP_UPLOADS . '/' . $id);
		mkdir(TEST_HTTP_UPLOADS . '/' . $id, 0700, true);
		file_put_contents(TEST_HTTP_UPLOADS . '/' . $id . '/' . $name, $bytes);
		self::insertRow('files', array_merge([
			'id' => $id,
			'original_name' => $name,
			'mime_type' => 'text/plain',
			'size' => strlen($bytes),
			'delete_token' => self::TOKEN_HASH,
			'uploaded_at' => time(),
			'uploaded_ip' => '203.0.113.1',
			'downloads' => 0,
		], $extra));
		return $id;
	}

	protected static function sessionFile(): string
	{
		$id = self::$cookies[session_name()] ?? (self::$cookies['PHPSESSID'] ?? '');
		self::assertNotSame('', $id, 'the browser holds a session');
		$file = TEST_HTTP_DATA . '/sessions/sess_' . $id;
		self::assertFileExists($file);
		return $file;
	}

	protected static function ageSessionTime(string $key, int $seconds): void
	{
		$file = self::sessionFile();
		$aged = preg_replace_callback(
			'/((?:\A|[;}"])' . preg_quote($key, '/') . '(?:\||";)i:)(\d+);/',
			static fn(array $match): string => $match[1] . ((int) $match[2] - $seconds) . ';',
			(string) file_get_contents($file),
			1,
			$count
		);
		self::assertSame(1, $count, 'the session records ' . $key);
		file_put_contents($file, (string) $aged);
	}

	protected static function ageRecentAuthentication(int $seconds): void
	{
		self::ageSessionTime('recent_auth_at', $seconds);
	}

	protected static function english(string $key): string
	{
		static $english = null;
		$english ??= require PROJECT_ROOT . '/src/lang/en.php';
		return (string) ($english[$key] ?? $key);
	}
}
