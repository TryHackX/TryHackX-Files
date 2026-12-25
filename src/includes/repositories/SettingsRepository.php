<?php

final class SettingsRepository
{
	private const CACHE_FORMAT_VERSION = 1;

	private static ?array $cache = null;
	private static bool $problemReported = false;

	private static function dataDirectory(): string
	{
		return defined('DATA_DIR') ? DATA_DIR : dirname(__DIR__, 3) . '/data';
	}

	private static function cachePath(): string
	{
		return self::dataDirectory() . DIRECTORY_SEPARATOR . 'settings.cache.json';
	}

	private static function legacyCachePath(): string
	{
		return self::dataDirectory() . DIRECTORY_SEPARATOR . 'settings.cache.php';
	}

	private static function lockPath(): string
	{
		return self::dataDirectory() . DIRECTORY_SEPARATOR . 'settings.cache.lock';
	}

	private static function ensureDataDirectory(): void
	{
		$directory = self::dataDirectory();
		if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
			throw new RuntimeException('Cannot create the settings cache directory.');
		}
		if (!is_dir($directory) || is_link($directory)) {
			throw new RuntimeException('Settings cache directory is not a regular directory.');
		}
	}

	private static function protectFile(string $path): void
	{
		if (DIRECTORY_SEPARATOR === '\\') {
			@chmod($path, 0600);
			return;
		}
		if (!chmod($path, 0600)) {
			throw new RuntimeException('Cannot restrict settings cache permissions to 0600.');
		}
		clearstatcache(true, $path);
		$mode = fileperms($path);
		if ($mode === false || (($mode & 0777) !== 0600)) {
			throw new RuntimeException('Settings cache permissions are not 0600.');
		}
	}

	/** @param resource $handle */
	private static function writeFully($handle, string $payload): void
	{
		$offset = 0;
		$length = strlen($payload);
		while ($offset < $length) {
			$written = @fwrite($handle, substr($payload, $offset));
			if ($written === false || $written === 0) {
				throw new RuntimeException('Cannot write the settings cache.');
			}
			$offset += $written;
		}
		if (!fflush($handle)) {
			throw new RuntimeException('Cannot flush the settings cache.');
		}
		if (function_exists('fsync') && !fsync($handle)) {
			throw new RuntimeException('Cannot sync the settings cache to disk.');
		}
	}

	/**
	 * @template T
	 * @param callable():T $operation
	 * @return T
	 */
	private static function withCacheLock(callable $operation, int $mode = LOCK_EX)
	{
		self::ensureDataDirectory();
		$lockPath = self::lockPath();
		$created = !file_exists($lockPath);
		$lock = @fopen($lockPath, 'c+b');
		if ($lock === false) {
			throw new RuntimeException('Cannot open the settings cache lock.');
		}

		try {
			if ($created) {
				self::protectFile($lockPath);
			}
			if (!flock($lock, $mode)) {
				throw new RuntimeException('Cannot lock the settings cache.');
			}
			return $operation();
		} finally {
			if (is_resource($lock)) {
				@flock($lock, LOCK_UN);
				fclose($lock);
			}
		}
	}

	private static function removeRegularFile(string $path, string $label): void
	{
		if (!file_exists($path) && !is_link($path)) {
			return;
		}
		if (!is_file($path) || is_link($path)) {
			throw new RuntimeException($label . ' path is not a regular file.');
		}
		if (!@unlink($path)) {
			throw new RuntimeException('Cannot remove ' . $label . '.');
		}
	}

	private static function invalidateUnlocked(): void
	{
		self::$cache = null;
		self::removeRegularFile(self::cachePath(), 'settings cache');
		self::removeRegularFile(self::legacyCachePath(), 'legacy settings cache');
	}

	private static function readCacheUnlocked(): ?array
	{
		$path = self::cachePath();
		if (!file_exists($path) && !is_link($path)) {
			return null;
		}
		if (!is_file($path) || is_link($path)) {
			throw new RuntimeException('Settings cache path is not a regular file.');
		}

		$raw = @file_get_contents($path);
		if ($raw === false) {
			throw new RuntimeException('Cannot read the settings cache.');
		}
		try {
			$payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new RuntimeException('Settings cache contains invalid JSON.', 0, $e);
		}

		if (!is_array($payload)
			|| ($payload['format'] ?? null) !== self::CACHE_FORMAT_VERSION
			|| !is_int($payload['generated_at'] ?? null)
			|| !is_string($payload['generation'] ?? null)
			|| !preg_match('/\A[0-9a-f]{32}\z/D', $payload['generation'])
			|| !is_array($payload['settings'] ?? null)) {
			throw new RuntimeException('Settings cache envelope is invalid.');
		}

		return $payload['settings'];
	}

	private static function writeCacheUnlocked(array $settings): void
	{
		$payload = [
			'format' => self::CACHE_FORMAT_VERSION,
			'generation' => bin2hex(random_bytes(16)),
			'generated_at' => time(),
			'settings' => $settings,
		];
		try {
			$json = json_encode(
				$payload,
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
			);
		} catch (JsonException $e) {
			throw new RuntimeException('Cannot encode the settings cache.', 0, $e);
		}

		$target = self::cachePath();
		$temp = $target . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(8));
		$handle = @fopen($temp, 'x+b');
		if ($handle === false) {
			throw new RuntimeException('Cannot exclusively create a temporary settings cache.');
		}

		try {
			self::protectFile($temp);
			self::writeFully($handle, $json . PHP_EOL);
			fclose($handle);
			$handle = null;

			if (!@rename($temp, $target)) {
				if (file_exists($target) || is_link($target)) {
					self::removeRegularFile($target, 'previous settings cache');
				}
				if (!@rename($temp, $target)) {
					throw new RuntimeException('Cannot publish the settings cache atomically.');
				}
			}
			self::protectFile($target);
		} finally {
			if (is_resource($handle)) {
				fclose($handle);
			}
			if (file_exists($temp) && is_file($temp)) {
				@unlink($temp);
			}
		}
	}

	private static function load(): array
	{
		if (self::$cache !== null) {
			return self::$cache;
		}

		try {
			$cached = self::withCacheLock(static function (): ?array {
				return self::readCacheUnlocked();
			}, LOCK_SH);
		} catch (RuntimeException $e) {
			$cached = null;
		}
		if ($cached !== null) {
			return self::$cache = $cached;
		}

		try {
			$settings = self::withCacheLock(static fn(): ?array => self::rebuildUnlocked());
		} catch (RuntimeException $e) {
			self::reportCacheProblem($e);
			$settings = self::readDatabase();
		}
		if ($settings === null) {
			return [];
		}
		return self::$cache = $settings;
	}

	private static function rebuildUnlocked(): ?array
	{
		try {
			$cached = self::readCacheUnlocked();
		} catch (RuntimeException $e) {
			error_log('Settings cache rejected: ' . $e->getMessage());
			self::removeRegularFile(self::cachePath(), 'invalid settings cache');
			$cached = null;
		}
		if ($cached !== null) {
			return $cached;
		}
		$settings = self::readDatabase();
		if ($settings !== null) {
			try {
				self::removeRegularFile(self::legacyCachePath(), 'legacy settings cache');
				self::writeCacheUnlocked($settings);
			} catch (RuntimeException $e) {
				self::reportCacheProblem($e);
			}
		}
		return $settings;
	}

	private static function readDatabase(): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			return $pdo->query('SELECT `setting_key`, `setting_value` FROM `' . Database::table('settings') . '`')
				->fetchAll(PDO::FETCH_KEY_PAIR);
		} catch (PDOException $e) {
			return null;
		}
	}

	private static function reportCacheProblem(RuntimeException $problem): void
	{
		if (!self::$problemReported) {
			self::$problemReported = true;
			error_log('Settings are read from the database on every request: ' . $problem->getMessage());
		}
	}

	public static function invalidateCache(): void
	{
		self::withCacheLock(static function (): void {
			self::invalidateUnlocked();
		});
	}

	public static function forgetLocalCache(): void
	{
		self::$cache = null;
	}

	public static function get(string $key, $default = null)
	{
		$settings = self::load();
		return array_key_exists($key, $settings) ? $settings[$key] : $default;
	}

	public static function getSecret(string $key, $default = null)
	{
		$raw = self::get($key, null);
		if ($raw === null || $raw === '') {
			return $default;
		}
		require_once __DIR__ . '/../Crypto.php';
		return Crypto::decrypt((string) $raw);
	}

	public static function setSecret(string $key, string $value): bool
	{
		require_once __DIR__ . '/../Crypto.php';
		return self::set($key, $value === '' ? '' : Crypto::encrypt($value));
	}

	public static function set(string $key, $value): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}

		$store = static function () use ($pdo, $key, $value): bool {
			$table = Database::table('settings');
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}` (`setting_key`, `setting_value`) VALUES (?, ?)
				 ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)"
			);
			return $stmt->execute([$key, $value]);
		};
		try {
			return self::withCacheLock(static function () use ($store): bool {
				$ok = $store();
				if ($ok) {
					self::invalidateUnlocked();
				}
				return $ok;
			});
		} catch (PDOException $e) {
			return false;
		} catch (RuntimeException $e) {
			if (file_exists(self::cachePath()) || is_link(self::cachePath())) {
				throw $e;
			}
			self::reportCacheProblem($e);
			self::$cache = null;
			return $store();
		}
	}

	/**
	 * @param array<string, string|int> $values
	 * @param array<string, string> $secrets
	 */
	public static function setMany(array $values, array $secrets = [], ?SettingsHistory $history = null): bool
	{
		require_once __DIR__ . '/../Crypto.php';
		foreach ($secrets as $key => $secret) {
			$values[$key] = $secret === '' ? '' : Crypto::encrypt($secret);
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$values = array_map('strval', $values);
		$store = static function () use ($pdo, $values, $secrets, $history): void {
			$pdo->beginTransaction();
			try {
				if ($history !== null) {
					$before = $pdo->prepare(
						'SELECT `setting_key`, `setting_value` FROM `' . Database::table('settings') . '`
						 WHERE `setting_key` IN (' . implode(', ', array_fill(0, count($values), '?')) . ') FOR UPDATE'
					);
					$before->execute(array_keys($values));
					$history->write($pdo, $before->fetchAll(PDO::FETCH_KEY_PAIR), $values, array_keys($secrets));
				}
				$stmt = $pdo->prepare(
					'INSERT INTO `' . Database::table('settings') . '` (`setting_key`, `setting_value`) VALUES (?, ?)
					 ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
				);
				foreach ($values as $key => $value) {
					$stmt->execute([$key, $value]);
				}
				$pdo->commit();
			} catch (Throwable $e) {
				if ($pdo->inTransaction()) {
					$pdo->rollBack();
				}
				throw $e;
			}
		};
		try {
			self::withCacheLock(static function () use ($store): void {
				$store();
				self::invalidateUnlocked();
			});
			return true;
		} catch (PDOException $e) {
			error_log('Settings were not saved: ' . $e->getMessage());
			return false;
		} catch (RuntimeException $e) {
			if (file_exists(self::cachePath()) || is_link(self::cachePath())) {
				throw $e;
			}
			self::reportCacheProblem($e);
			self::$cache = null;
			try {
				$store();
				return true;
			} catch (PDOException $e) {
				return false;
			}
		}
	}

	public static function all(): array
	{
		return self::load();
	}

	/** @return list<string> */
	public static function unreadableSecrets(): array
	{
		require_once __DIR__ . '/../Crypto.php';
		return array_values(array_filter(
			array_keys(self::load()),
			static fn(string|int $key): bool => $key !== 'payu_access_token'
				&& Crypto::isEncrypted((string) self::$cache[$key])
				&& Crypto::decrypt((string) self::$cache[$key]) === ''
		));
	}
}
