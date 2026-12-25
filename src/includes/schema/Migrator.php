<?php

require_once __DIR__ . '/SchemaContracts.php';
require_once __DIR__ . '/BaseSchema.php';
require_once __DIR__ . '/MigrationSteps.php';

final class Migrator
{
	private const RETRY_AFTER = 300;
	private const WAIT_FOR_OTHERS = 15;

	private static string $prefix = '';

	public static function run(bool $retryFailedStepNow, int $recheckAfter): void
	{
		$pdo = self::connection();
		self::$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		if (Database::schemaPublished() && self::passesRecheck($pdo, $recheckAfter)) {
			return;
		}
		if (!$retryFailedStepNow) {
			self::waitAfterFailure($pdo);
		}
		if (!self::lock($pdo, 'migrate:all', self::WAIT_FOR_OTHERS)) {
			throw new MigrationUnavailableException('Could not acquire the database migration lock.');
		}
		try {
			Database::forgetLocalSettingsCache();
			if (!Database::schemaPublished($recheckAfter)) {
				self::upgrade($pdo);
			}
		} finally {
			self::unlock($pdo, 'migrate:all');
		}
	}

	/** @return list<string> */
	public static function problems(): array
	{
		self::$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		Database::forgetLocalSettingsCache();
		return SchemaContracts::allProblems(self::connection(), self::$prefix);
	}

	private static function passesRecheck(PDO $pdo, int $recheckAfter): bool
	{
		if (!self::lock($pdo, 'recheck', 0)) {
			return true;
		}
		try {
			Database::forgetLocalSettingsCache();
			if (Database::schemaPublished($recheckAfter)) {
				return true;
			}
			$problems = SchemaContracts::allProblems($pdo, self::$prefix);
			if ($problems !== []) {
				error_log('Periodic schema verification found drift: ' . implode('; ', $problems));
				return false;
			}
			Database::setSetting('schema_contract_checked_at', (string) time());
		} catch (PDOException $e) {
			error_log('Periodic schema verification could not run: ' . $e->getMessage());
		} finally {
			self::unlock($pdo, 'recheck');
		}
		return true;
	}

	private static function upgrade(PDO $pdo): void
	{
		$version = (int) Database::getSetting('schema_version', 1);
		$step = min($version, Database::CURRENT_SCHEMA_VERSION);
		try {
			self::announce('0');
			self::openJournal($pdo, $version);
			if ($version > Database::CURRENT_SCHEMA_VERSION) {
				throw new RuntimeException(
					"Unsupported schema version {$version}; expected " . Database::CURRENT_SCHEMA_VERSION
				);
			}
			$repairing = $version === Database::CURRENT_SCHEMA_VERSION;
			$structure = null;
			for ($step = $repairing ? 2 : $version + 1; $step <= Database::CURRENT_SCHEMA_VERSION; $step++) {
				if ($repairing) {
					$structure ??= SchemaContracts::structure($pdo, self::$prefix);
					$problems = SchemaContracts::problems($pdo, self::$prefix, $step, $structure);
					if ($problems === []) {
						continue;
					}
					error_log("Forward-repairing migration {$step}: " . implode('; ', $problems));
					$structure = null;
				}
				self::journal($step, 'running');
				MigrationSteps::run($step, $pdo, self::$prefix, !$repairing);
				self::publish($step);
			}
			$step = Database::CURRENT_SCHEMA_VERSION;
			$problems = SchemaContracts::allProblems($pdo, self::$prefix);
			if ($problems !== []) {
				throw new RuntimeException(implode('; ', $problems));
			}
			self::journal($step, 'completed');
			Database::setSetting('schema_contract_hash', Database::SCHEMA_CONTRACT);
			Database::setSetting('schema_contract_checked_at', (string) time());
			self::announce('1');
		} catch (Throwable $e) {
			error_log("Database migration v{$step} failed: " . $e->getMessage());
			try {
				self::journal($step, 'failed', $e->getMessage());
			} catch (Throwable $journalError) {
				error_log('Could not record migration failure: ' . $journalError->getMessage());
			}
			throw new RuntimeException('Database schema verification failed: ' . $e->getMessage(), 0, $e);
		}
	}

	public static function publish(int $step): void
	{
		$pdo = self::connection();
		SchemaContracts::repairIndexes($pdo, self::$prefix, $step);
		SchemaContracts::repairForeignKeys($pdo, self::$prefix, $step);
		$problems = SchemaContracts::problems($pdo, self::$prefix, $step);
		if ($problems !== []) {
			throw new RuntimeException("Migration {$step} contract failed: " . implode('; ', $problems));
		}
		if ((int) Database::getSetting('schema_version', 0) < $step
			&& !Database::setSetting('schema_version', (string) $step)) {
			throw new RuntimeException("Could not persist schema_version={$step}.");
		}
		self::journal($step, 'completed');
	}

	private static function announce(string $ready): void
	{
		if (!Database::setSetting('schema_ready', $ready)) {
			throw new RuntimeException('Could not record whether the schema is ready.');
		}
	}

	private static function connection(): PDO
	{
		return Database::getInstance() ?? throw new RuntimeException('The database is unavailable.');
	}

	private static function lockName(string $purpose): string
	{
		return "filehost:{$purpose}:" . sha1((defined('DB_NAME') ? DB_NAME : '') . ':' . self::$prefix);
	}

	private static function lock(PDO $pdo, string $purpose, int $seconds): bool
	{
		$lock = $pdo->prepare('SELECT GET_LOCK(?, ?)');
		$lock->execute([self::lockName($purpose), $seconds]);
		return (int) $lock->fetchColumn() === 1;
	}

	private static function unlock(PDO $pdo, string $purpose): void
	{
		try {
			$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::lockName($purpose)]);
		} catch (Throwable $e) {
			error_log("Could not release the {$purpose} lock: " . $e->getMessage());
		}
	}

	private static function openJournal(PDO $pdo, int $version): void
	{
		BaseSchema::createOrRepairTable($pdo, self::$prefix . 'migration_journal', "
			`version` INT UNSIGNED NOT NULL PRIMARY KEY,
			`status` VARCHAR(16) NOT NULL,
			`attempts` INT UNSIGNED NOT NULL DEFAULT 0,
			`started_at` INT UNSIGNED DEFAULT NULL,
			`finished_at` INT UNSIGNED DEFAULT NULL,
			`last_error` VARCHAR(1000) DEFAULT NULL
		");
		$pdo->prepare(
			'UPDATE `' . self::$prefix . "migration_journal`
			 SET `status` = 'completed', `finished_at` = COALESCE(`finished_at`, ?), `last_error` = NULL
			 WHERE `version` <= ? AND `status` <> 'completed'"
		)->execute([time(), $version]);
	}

	private static function journal(int $step, string $status, ?string $error = null): void
	{
		$running = $status === 'running';
		self::connection()->prepare(
			'INSERT INTO `' . self::$prefix . 'migration_journal`
			 (`version`, `status`, `attempts`, `started_at`, `finished_at`, `last_error`) VALUES (?, ?, 1, ?, ?, ?)
			 ON DUPLICATE KEY UPDATE `status` = VALUES(`status`), `last_error` = VALUES(`last_error`),
			  `finished_at` = VALUES(`finished_at`)'
			. ($running ? ', `attempts` = `attempts` + 1, `started_at` = VALUES(`started_at`)' : '')
		)->execute([$step, $status, time(), $running ? null : time(), $error === null ? null : mb_substr($error, 0, 1000)]);
	}

	private static function waitAfterFailure(PDO $pdo): void
	{
		try {
			$failure = $pdo->query(
				'SELECT `version`, `finished_at`, `last_error` FROM `' . self::$prefix . "migration_journal`
				 WHERE `status` = 'failed' ORDER BY `finished_at` DESC LIMIT 1"
			)->fetch(PDO::FETCH_ASSOC);
		} catch (PDOException) {
			return;
		}
		$age = time() - (int) ($failure['finished_at'] ?? 0);
		if (!$failure || $age < 0 || $age >= self::RETRY_AFTER) {
			return;
		}
		throw new MigrationUnavailableException(sprintf(
			'Database migration v%d failed %d s ago; web requests retry it after %d s (php scripts/migrate.php retries now): %s',
			$failure['version'],
			$age,
			self::RETRY_AFTER,
			$failure['last_error'] ?? ''
		));
	}
}
