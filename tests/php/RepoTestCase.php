<?php

use PHPUnit\Framework\TestCase;

abstract class RepoTestCase extends TestCase
{
	public const TOKEN_HASH = '$2y$04$1omTT1c32znc/DH3NPZfBOng7hLpCiugXqu3SUpPGT2A7vcUtZUQi';
	public const USER_PASSWORD = 'Str0ng!pass';
	public const USER_PASSWORD_HASH = '$2y$04$SboBfaN6sIKszDQcXRMpceefjqRkz1T1MqE4hub8QdZ1pCaCCcAf.';

	/** @var array<string, list<array<string, mixed>>> */
	private static array $freshInstall = [];
	/** @var array<string, ?string> */
	private static array $freshSettings = [];
	/** @var array<string, true> */
	private static array $usedTables = [];

	public static function tearDownAfterClass(): void
	{
		$used = array_keys(self::$usedTables + (isset(self::$usedTables['users']) ? ['sign_ins' => true] : []));
		self::$usedTables = [];
		self::emptyTables(...array_diff($used, array_keys(self::$freshInstall)));
		if (array_intersect(array_keys(self::$freshInstall), $used) !== []) {
			self::restoreSystemGroups();
		}
		self::restoreSettings(self::$freshSettings);
	}

	public static function rememberFreshInstall(): void
	{
		self::$freshSettings = self::settingsRows();
		foreach (['groups', 'plans'] as $table) {
			self::$freshInstall[$table] = Database::getInstance()
				->query('SELECT * FROM `' . Database::table($table) . '`')
				->fetchAll(PDO::FETCH_ASSOC);
		}
	}

	/** @return array<string, ?string> */
	protected static function settingsRows(): array
	{
		return Database::getInstance()
			->query('SELECT `setting_key`, `setting_value` FROM `' . Database::table('settings') . '`')
			->fetchAll(PDO::FETCH_KEY_PAIR);
	}

	/** @param array<string, ?string> $before */
	protected static function restoreSettings(array $before): bool
	{
		$pdo = Database::getInstance();
		$table = Database::table('settings');
		$now = self::settingsRows();
		$changed = false;
		foreach ($now + $before as $key => $value) {
			if (str_starts_with((string) $key, 'schema_')) {
				continue;
			}
			if (!array_key_exists($key, $before)) {
				$pdo->prepare("DELETE FROM `{$table}` WHERE `setting_key` = ?")->execute([$key]);
				$changed = true;
			} elseif (!array_key_exists($key, $now) || $before[$key] !== $value) {
				$pdo->prepare("REPLACE INTO `{$table}` (`setting_key`, `setting_value`) VALUES (?, ?)")
					->execute([$key, $before[$key]]);
				$changed = true;
			}
		}
		if ($changed) {
			Database::invalidateSettingsCache();
		}
		return $changed;
	}

	protected static function restoreSystemGroups(): void
	{
		$pdo = Database::getInstance();
		$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
		foreach (self::$freshInstall as $table => $rows) {
			$name = Database::table($table);
			$pdo->exec("DELETE FROM `{$name}`");
			foreach ($rows as $row) {
				self::insertRow($table, $row);
			}
		}
		$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
	}

	private static function forgetPreferences(): void
	{
		(new ReflectionProperty(NotificationRepository::class, 'prefsCache'))->setValue(null, []);
	}

	protected static function emptyTables(string ...$tables): void
	{
		self::forgetPreferences();
		$pdo = Database::getInstance();
		$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
		foreach ($tables as $table) {
			$pdo->exec('DELETE FROM `' . Database::table($table) . '`');
		}
		$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
	}

	protected static function truncate(string ...$tables): void
	{
		self::$usedTables += array_fill_keys($tables, true);
		self::forgetPreferences();
		$pdo = Database::getInstance();
		$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
		foreach ($tables as $t) {
			$pdo->exec('TRUNCATE TABLE `' . Database::table($t) . '`');
		}
		$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
	}

	/** @param array<string, mixed> $row */
	protected static function insertRow(string $table, array $row): void
	{
		if (!isset(self::$freshInstall[$table]) && $table !== 'migration_journal') {
			self::$usedTables[$table] = true;
		}
		Database::getInstance()->prepare(
			'INSERT INTO `' . Database::table($table) . '` (`' . implode('`, `', array_keys($row)) . '`)
			 VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
		)->execute(array_values($row));
	}

	/** @param array<string, mixed> $fields */
	protected static function makeUser(array $fields = []): int
	{
		$name = (string) ($fields['username'] ?? 'user' . bin2hex(random_bytes(6)));
		if (isset($fields['password'])) {
			$fields['password_hash'] = password_hash((string) $fields['password'], PASSWORD_BCRYPT, ['cost' => 4]);
			unset($fields['password']);
		}
		self::insertRow('users', $fields + [
			'username' => $name,
			'email' => $name . '@example.test',
			'password_hash' => self::USER_PASSWORD_HASH,
			'role' => 'user',
			'is_active' => 1,
			'created_at' => time(),
		]);
		return (int) Database::getInstance()->lastInsertId();
	}

	protected static function removeTree(string $path): void
	{
		if (is_link($path) || is_file($path)) {
			unlink($path);
			return;
		}
		if (!is_dir($path)) {
			return;
		}
		foreach (scandir($path) ?: [] as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				self::removeTree($path . '/' . $entry);
			}
		}
		rmdir($path);
	}

	/**
	 * @param list<string> $arguments
	 * @param array<string, string> $environment
	 * @return array{0: int, 1: string}
	 */
	protected static function runScript(string $script, array $arguments = [], array $environment = []): array
	{
		foreach ([TEST_HTTP_DATA, TEST_HTTP_UPLOADS] as $directory) {
			is_dir($directory) || mkdir($directory, 0700, true);
		}
		$process = proc_open(
			[PHP_BINARY, PROJECT_ROOT . '/scripts/' . $script, '--allow-root', ...$arguments],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			PROJECT_ROOT,
			$environment + [
				'FH_TEST_MODE' => '1',
				'TEST_HTTP_NONCE' => TEST_HTTP_NONCE,
				'TEST_DB_HOST' => DB_HOST,
				'TEST_DB_USER' => DB_USER,
				'TEST_DB_PASS' => DB_PASS,
				'TEST_DB_NAME' => DB_NAME,
			] + getenv(),
			['bypass_shell' => true]
		);
		$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		$code = proc_close($process);
		Database::invalidateSettingsCache();
		return [$code, $output];
	}

	protected static function awaitFreshWindow(int $seconds, int $margin = 5): void
	{
		$left = $seconds - time() % $seconds;
		if ($left < $margin) {
			sleep($left);
		}
	}

	protected function insertFile(string $id, ?int $userId = null, array $overrides = []): void
	{
		self::insertRow('files', array_merge([
			'id' => $id,
			'original_name' => 'test.bin',
			'mime_type' => 'application/octet-stream',
			'size' => 123,
			'delete_token' => self::TOKEN_HASH,
			'uploaded_at' => time(),
			'downloads' => 0,
			'user_id' => $userId,
		], $overrides));
	}

	protected function insertCollection(string $id, string $name, ?int $userId = null, array $overrides = []): void
	{
		self::insertRow('collections', array_merge([
			'id' => $id,
			'name' => $name,
			'user_id' => $userId,
			'delete_token' => self::TOKEN_HASH,
			'downloads' => 0,
			'created_at' => time(),
		], $overrides));
	}

	protected function insertTraffic(string $ip, int $size, string $type, ?string $fileId = null, ?int $userId = null, ?int $at = null): void
	{
		self::insertRow('traffic_logs', [
			'ip_address' => $ip,
			'transfer_size' => $size,
			'transfer_type' => $type,
			'file_id' => $fileId,
			'user_id' => $userId,
			'created_at' => $at ?? time(),
		]);
	}
}
