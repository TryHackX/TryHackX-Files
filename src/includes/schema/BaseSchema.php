<?php

final class BaseSchema
{
	public static function create(PDO $pdo, string $prefix): void
	{
		self::createOrRepairTable($pdo, "{$prefix}files", "
			`id` VARCHAR(32) NOT NULL PRIMARY KEY,
			`original_name` VARCHAR(255) NOT NULL,
			`mime_type` VARCHAR(100) DEFAULT 'application/octet-stream',
			`size` BIGINT UNSIGNED DEFAULT 0,
			`delete_token` VARCHAR(255) NOT NULL,
			`uploaded_at` INT UNSIGNED NOT NULL,
			`uploaded_ip` VARCHAR(45) DEFAULT '',
			`downloads` INT UNSIGNED DEFAULT 0,
			`user_id` INT UNSIGNED DEFAULT NULL,
			INDEX `idx_uploaded_at` (`uploaded_at`),
			INDEX `idx_size` (`size`)
		");
		self::createOrRepairTable($pdo, "{$prefix}settings", "
			`setting_key` VARCHAR(50) NOT NULL PRIMARY KEY,
			`setting_value` TEXT
		");
		self::createOrRepairTable($pdo, "{$prefix}users", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`username` VARCHAR(50) NOT NULL UNIQUE,
			`email` VARCHAR(255) NOT NULL UNIQUE,
			`password_hash` VARCHAR(255) NOT NULL,
			`role` VARCHAR(20) DEFAULT 'user',
			`is_active` TINYINT(1) DEFAULT 1,
			`storage_limit` BIGINT UNSIGNED DEFAULT 0,
			`pending_email` VARCHAR(255) DEFAULT NULL,
			`email_change_token` VARCHAR(64) DEFAULT NULL,
			`last_email_change_at` INT UNSIGNED DEFAULT 0,
			`created_at` INT UNSIGNED NOT NULL
		");
		self::createOrRepairTable($pdo, "{$prefix}upload_tokens", "
			`token` VARCHAR(64) NOT NULL PRIMARY KEY,
			`ip_address` VARCHAR(45) NOT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`files_count` INT UNSIGNED DEFAULT 0,
			INDEX `idx_created` (`created_at`),
			INDEX `idx_ip` (`ip_address`)
		");
		self::createOrRepairTable($pdo, "{$prefix}blacklists", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`type` ENUM('ip', 'email', 'username') NOT NULL,
			`value` VARCHAR(255) NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`expires_at` INT UNSIGNED DEFAULT NULL,
			`reason` VARCHAR(255) DEFAULT '',
			UNIQUE KEY `unique_entry` (`type`, `value`)
		");
		self::createOrRepairTable($pdo, "{$prefix}reports", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`file_id` VARCHAR(32) DEFAULT NULL,
			`reporter_name` VARCHAR(100) NOT NULL,
			`reporter_email` VARCHAR(255) NOT NULL,
			`reporter_entity` VARCHAR(255) DEFAULT '',
			`reporter_org` VARCHAR(255) DEFAULT '',
			`report_title` VARCHAR(255) NOT NULL,
			`report_link` VARCHAR(255) DEFAULT '',
			`additional_info` TEXT,
			`created_at` INT UNSIGNED NOT NULL,
			`ip_address` VARCHAR(45) NOT NULL,
			INDEX `idx_file_id` (`file_id`),
			INDEX `idx_created` (`created_at`)
		");
		self::createOrRepairTable($pdo, "{$prefix}download_tokens", "
			`token` VARCHAR(64) NOT NULL PRIMARY KEY,
			`file_id` VARCHAR(32) NOT NULL,
			`ip_address` VARCHAR(45) NOT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`used` TINYINT(1) DEFAULT 0,
			INDEX `idx_created` (`created_at`),
			INDEX `idx_file` (`file_id`)
		");
		self::createOrRepairTable($pdo, "{$prefix}active_downloads", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`ip_address` VARCHAR(45) NOT NULL,
			`file_id` VARCHAR(32) NOT NULL,
			`started_at` INT UNSIGNED NOT NULL,
			INDEX `idx_ip` (`ip_address`),
			INDEX `idx_started` (`started_at`)
		");
		self::createOrRepairTable($pdo, "{$prefix}recovery_tokens", "
			`token` VARCHAR(64) NOT NULL PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`expires_at` INT UNSIGNED NOT NULL,
			INDEX `idx_expires` (`expires_at`)
		");
		self::createOrRepairTable($pdo, "{$prefix}recovery_attempts", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`ip_address` VARCHAR(45) NOT NULL,
			`attempted_at` INT UNSIGNED NOT NULL,
			INDEX `idx_ip_time` (`ip_address`, `attempted_at`)
		");
		self::createOrRepairTable($pdo, "{$prefix}security_events", "
			`ip_address` VARCHAR(45) NOT NULL,
			`event_type` VARCHAR(32) NOT NULL,
			`counter` INT UNSIGNED DEFAULT 0,
			`last_updated_at` INT UNSIGNED NOT NULL,
			PRIMARY KEY (`ip_address`, `event_type`)
		");
		self::createOrRepairTable($pdo, "{$prefix}traffic_logs", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`ip_address` VARCHAR(45) NOT NULL,
			`transfer_size` BIGINT UNSIGNED DEFAULT 0,
			`transfer_type` ENUM('upload', 'download') NOT NULL,
			`file_id` VARCHAR(32) DEFAULT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_ip` (`ip_address`),
			INDEX `idx_created` (`created_at`),
			INDEX `idx_type` (`transfer_type`)
		");
	}

	public static function createOrRepairTable(PDO $pdo, string $table, string $definition): void
	{
		$create = static fn(string $name): string => "CREATE TABLE IF NOT EXISTS `{$name}` ({$definition})"
			. ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
		$exists = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?'
		);
		$exists->execute([$table]);
		if ((int) $exists->fetchColumn() === 0) {
			$pdo->exec($create($table));
			return;
		}

		$pattern = '__fh_repair_' . bin2hex(random_bytes(8));
		try {
			$pdo->exec($create($pattern));
			[$columns, $indexes] = self::partsOf($pdo, $pattern);
			[$presentColumns, $presentIndexes] = self::partsOf($pdo, $table);
			foreach (array_diff_key($columns, $presentColumns) as $column) {
				$pdo->exec("ALTER TABLE `{$table}` ADD COLUMN {$column}");
			}
			foreach (array_diff_key($indexes, $presentIndexes) as $index) {
				$pdo->exec("ALTER TABLE `{$table}` ADD {$index}");
			}
		} finally {
			$pdo->exec("DROP TABLE IF EXISTS `{$pattern}`");
		}
	}

	/** @return array{0: array<string, string>, 1: array<string, string>} */
	private static function partsOf(PDO $pdo, string $table): array
	{
		$columns = [];
		$indexes = [];
		$created = (string) $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
		foreach (preg_split('/\R/', $created) ?: [] as $line) {
			$definition = rtrim(trim($line), ',');
			if (preg_match('/^`([^`]+)`\s/', $definition, $name)) {
				$columns[strtolower($name[1])] = $definition;
			} elseif (preg_match('/^(?:PRIMARY KEY|(?:\w+ )?KEY `([^`]+)`)\s/', $definition, $name)) {
				$indexes[strtolower($name[1] ?? 'primary')] = $definition;
			}
		}
		return [$columns, $indexes];
	}

	/** @param array<string, string> $columns */
	public static function addColumns(PDO $pdo, string $table, array $columns): void
	{
		$present = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
		foreach ($columns as $name => $definition) {
			if (!in_array($name, $present, true)) {
				$pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
			}
		}
	}

	public static function dropIndex(PDO $pdo, string $table, string $name): void
	{
		if ($pdo->query("SHOW INDEX FROM `{$table}` WHERE `Key_name` = " . $pdo->quote($name))->fetch() !== false) {
			$pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
		}
	}
}
