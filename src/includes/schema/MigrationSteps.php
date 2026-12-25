<?php

// A step may run again on a damaged database: values an administrator can edit belong under $firstTime.
final class MigrationSteps
{
	public static function run(int $step, PDO $pdo, string $prefix, bool $firstTime): void
	{
		$method = "step{$step}";
		if (method_exists(self::class, $method)) {
			self::$method($pdo, $prefix, $firstTime);
		}
	}

	protected static function step2(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}audit_log", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`username` VARCHAR(64) DEFAULT NULL,
			`action` VARCHAR(64) NOT NULL,
			`details` VARCHAR(512) DEFAULT '',
			`ip_address` VARCHAR(45) DEFAULT '',
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_created` (`created_at`),
			INDEX `idx_action` (`action`)
		");
		BaseSchema::addColumns($pdo, "{$prefix}files", [
			'expires_at' => 'INT UNSIGNED DEFAULT NULL',
			'max_downloads' => 'INT UNSIGNED DEFAULT NULL',
			'password_hash' => 'VARCHAR(255) DEFAULT NULL',
		]);
	}

	protected static function step3(PDO $pdo, string $prefix): void
	{
		$pdo->exec(
			"DELETE r FROM `{$prefix}reports` r LEFT JOIN `{$prefix}files` f ON f.`id` = r.`file_id`
			 WHERE r.`file_id` IS NOT NULL AND f.`id` IS NULL"
		);
	}

	protected static function step4(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}groups", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`name` VARCHAR(50) NOT NULL UNIQUE,
			`max_file_size_mb` INT UNSIGNED DEFAULT 0,
			`max_files_per_session` INT UNSIGNED DEFAULT 0,
			`storage_quota_mb` INT UNSIGNED DEFAULT 0,
			`limit_upload` BIGINT UNSIGNED DEFAULT 0,
			`limit_download` BIGINT UNSIGNED DEFAULT 0,
			`concurrent_downloads` INT UNSIGNED DEFAULT 0,
			`concurrent_connections_per_file` INT UNSIGNED DEFAULT 0,
			`is_default` TINYINT(1) DEFAULT 0,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_is_default` (`is_default`)
		");
		BaseSchema::addColumns($pdo, "{$prefix}users", ['group_id' => 'INT UNSIGNED DEFAULT NULL AFTER `role`']);
		if ((int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}groups`")->fetchColumn() > 0) {
			if ((int) $pdo->query("SELECT COUNT(*) FROM `{$prefix}groups` WHERE `is_default` = 1")->fetchColumn() === 0) {
				$pdo->exec("UPDATE `{$prefix}groups` SET `is_default` = 1 ORDER BY `id` LIMIT 1");
			}
			return;
		}
		$pdo->prepare(
			"INSERT INTO `{$prefix}groups`
			 (`name`, `max_file_size_mb`, `max_files_per_session`, `storage_quota_mb`, `limit_upload`, `limit_download`,
			  `concurrent_downloads`, `concurrent_connections_per_file`, `is_default`, `created_at`)
			 VALUES ('User', ?, ?, ?, ?, ?, ?, ?, 1, ?)"
		)->execute([
			(int) Database::getSetting('user_max_file_size_mb', 5120),
			(int) Database::getSetting('user_max_files', 15),
			(int) Database::getSetting('default_storage_limit_mb', 0),
			(int) Database::getSetting('limit_upload_user', 0),
			(int) Database::getSetting('limit_download_user', 0),
			(int) Database::getSetting('concurrent_downloads_user', 0),
			(int) Database::getSetting('concurrent_connections_file_user', 32),
			time(),
		]);
	}

	protected static function step5(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}files", [
			'one_time' => 'TINYINT(1) DEFAULT 0',
			'consumed_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
	}

	protected static function step6(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}collections", "
			`id` VARCHAR(32) NOT NULL PRIMARY KEY,
			`name` VARCHAR(255) NOT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`delete_token` VARCHAR(255) NOT NULL,
			`downloads` INT UNSIGNED DEFAULT 0,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_user_id` (`user_id`),
			INDEX `idx_created` (`created_at`)
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}collection_files", "
			`collection_id` VARCHAR(32) NOT NULL,
			`file_id` VARCHAR(32) NOT NULL,
			`position` INT UNSIGNED DEFAULT 0,
			PRIMARY KEY (`collection_id`, `file_id`),
			INDEX `idx_file` (`file_id`)
		");
	}

	protected static function step7(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}api_keys", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`key_hash` CHAR(64) NOT NULL,
			`key_prefix` VARCHAR(16) NOT NULL,
			`label` VARCHAR(100) DEFAULT '',
			`created_at` INT UNSIGNED NOT NULL,
			`last_used_at` INT UNSIGNED DEFAULT NULL,
			UNIQUE KEY `uniq_hash` (`key_hash`),
			INDEX `idx_user` (`user_id`)
		");
	}

	protected static function step8(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}webhooks", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`url` VARCHAR(500) NOT NULL,
			`secret` VARCHAR(64) NOT NULL,
			`events` VARCHAR(100) NOT NULL DEFAULT 'upload,download,delete',
			`is_active` TINYINT(1) DEFAULT 1,
			`created_at` INT UNSIGNED NOT NULL,
			`last_status` VARCHAR(64) DEFAULT NULL,
			`last_delivery_at` INT UNSIGNED DEFAULT NULL,
			INDEX `idx_user` (`user_id`)
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}webhook_deliveries", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`webhook_id` INT UNSIGNED NOT NULL,
			`event` VARCHAR(20) NOT NULL,
			`payload` TEXT NOT NULL,
			`attempts` INT UNSIGNED DEFAULT 0,
			`status` VARCHAR(20) DEFAULT 'pending',
			`next_attempt_at` INT UNSIGNED NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_pending` (`status`, `next_attempt_at`),
			INDEX `idx_webhook` (`webhook_id`)
		");
	}

	protected static function step9(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", [
			'totp_secret' => 'TEXT DEFAULT NULL',
			'totp_enabled' => 'TINYINT(1) DEFAULT 0',
		]);
	}

	protected static function step10(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}rate_limits", "
			`bucket` VARCHAR(190) NOT NULL PRIMARY KEY,
			`window_start` INT UNSIGNED NOT NULL,
			`hits` INT UNSIGNED NOT NULL DEFAULT 0,
			INDEX `idx_window` (`window_start`)
		");
	}

	protected static function step11(PDO $pdo, string $prefix): void
	{
		$pdo->exec(
			"INSERT IGNORE INTO `{$prefix}settings` (`setting_key`, `setting_value`)
			 SELECT 'recaptcha_security_window', `setting_value`
			 FROM `{$prefix}settings` WHERE `setting_key` = 'recaptcha_report_threshold_time'"
		);
		self::deleteSettings($pdo, $prefix, "IN ('recaptcha_report_threshold_time', 'recaptcha_on_download')");
	}

	protected static function step12(): void
	{
		$password = (string) Database::getSetting('smtp_pass', '');
		if ($password !== '' && !Crypto::isEncrypted($password)) {
			self::save('smtp_pass', Crypto::encrypt($password));
		}
	}

	protected static function step13(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}collections", [
			'password_hash' => 'VARCHAR(255) DEFAULT NULL',
			'expires_at' => 'INT UNSIGNED DEFAULT NULL',
			'max_downloads' => 'INT UNSIGNED DEFAULT NULL',
			'one_time' => 'TINYINT(1) NOT NULL DEFAULT 0',
			'consumed_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
	}

	protected static function step14(PDO $pdo, string $prefix, bool $firstTime): void
	{
		$groups = "{$prefix}groups";
		BaseSchema::addColumns($pdo, $groups, [
			'slug' => 'VARCHAR(20) DEFAULT NULL',
			'is_system' => 'TINYINT(1) NOT NULL DEFAULT 0',
			'permissions' => 'TEXT DEFAULT NULL',
		]);
		$userGroup = (int) $pdo->query(
			"SELECT `id` FROM `{$groups}` ORDER BY COALESCE(`slug`, '') = 'user' DESC, `is_default` DESC, `id` LIMIT 1"
		)->fetchColumn();
		$pdo->prepare("UPDATE `{$groups}` SET `slug` = 'user', `is_system` = 1 WHERE `id` = ?")->execute([$userGroup]);
		if ($firstTime) {
			$pdo->prepare("UPDATE `{$groups}` SET `is_default` = 1, `name` = IF(`name` = 'Użytkownik', 'User', `name`) WHERE `id` = ?")
				->execute([$userGroup]);
		}
		if ($pdo->query("SELECT `id` FROM `{$groups}` WHERE `slug` = 'guest'")->fetchColumn()) {
			return;
		}
		$pdo->prepare(
			"INSERT INTO `{$groups}`
			 (`name`, `slug`, `is_system`, `max_file_size_mb`, `max_files_per_session`, `storage_quota_mb`, `limit_upload`,
			  `limit_download`, `concurrent_downloads`, `concurrent_connections_per_file`, `permissions`, `is_default`, `created_at`)
			 VALUES ('Guest', 'guest', 1, ?, ?, 0, ?, ?, ?, ?, '', 0, ?)"
		)->execute([
			(int) Database::getSetting('guest_max_file_size_mb', 250),
			(int) Database::getSetting('guest_max_files', 5),
			(int) Database::getSetting('limit_upload_guest', 0),
			(int) Database::getSetting('limit_download_guest', 0),
			(int) Database::getSetting('concurrent_downloads_guest', 1),
			(int) Database::getSetting('concurrent_connections_file_guest', 8),
			time(),
		]);
	}

	protected static function step15(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}totp_recovery_codes", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`code_hash` VARCHAR(255) NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`used_at` INT UNSIGNED DEFAULT NULL,
			INDEX `idx_user_unused` (`user_id`, `used_at`)
		");
	}

	protected static function step16(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", ['language' => 'VARCHAR(5) DEFAULT NULL']);
	}

	protected static function step17(PDO $pdo, string $prefix): void
	{
		foreach (["{$prefix}files", "{$prefix}collections"] as $table) {
			BaseSchema::addColumns($pdo, $table, ['on_limit_action' => "VARCHAR(10) NOT NULL DEFAULT 'keep'"]);
		}
	}

	protected static function step18(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}plans", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`name` VARCHAR(100) NOT NULL,
			`group_id` INT UNSIGNED DEFAULT NULL,
			`price` VARCHAR(50) NOT NULL DEFAULT '',
			`period` VARCHAR(50) NOT NULL DEFAULT '',
			`duration_days` INT UNSIGNED NOT NULL DEFAULT 0,
			`description` MEDIUMTEXT,
			`description_format` VARCHAR(10) NOT NULL DEFAULT 'markdown',
			`features` TEXT,
			`badge` VARCHAR(50) NOT NULL DEFAULT '',
			`checkout_type` VARCHAR(10) NOT NULL DEFAULT 'link',
			`checkout_url` VARCHAR(500) NOT NULL DEFAULT '',
			`checkout_html` MEDIUMTEXT,
			`button_label` VARCHAR(80) NOT NULL DEFAULT '',
			`highlighted` TINYINT(1) NOT NULL DEFAULT 0,
			`enabled` TINYINT(1) NOT NULL DEFAULT 0,
			`sort_order` INT NOT NULL DEFAULT 0,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_enabled` (`enabled`)
		");
		BaseSchema::addColumns($pdo, "{$prefix}users", ['group_expires_at' => 'INT UNSIGNED DEFAULT NULL']);
	}

	protected static function step19(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", ['limits_over_since' => 'INT UNSIGNED DEFAULT NULL']);
	}

	protected static function step20(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", ['registered_ip' => 'VARCHAR(45) DEFAULT NULL']);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}email_reservations", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`email` VARCHAR(255) NOT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`released_at` INT UNSIGNED NOT NULL,
			UNIQUE KEY `uniq_email` (`email`),
			INDEX `idx_released` (`released_at`)
		");
	}

	protected static function step21(PDO $pdo, string $prefix, bool $firstTime): void
	{
		$pdo->exec("ALTER TABLE `{$prefix}users` MODIFY `storage_limit` BIGINT UNSIGNED DEFAULT 0");
		if ($firstTime) {
			$pdo->exec("UPDATE `{$prefix}users` SET `storage_limit` = 0 WHERE `storage_limit` = 524288000");
		}
	}

	protected static function step22(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}groups", ['auto_delete_days' => 'INT NOT NULL DEFAULT 0']);
		BaseSchema::addColumns($pdo, "{$prefix}users", ['group_changed_at' => 'INT UNSIGNED DEFAULT NULL']);
	}

	protected static function step23(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}plans", [
			'amount_minor' => 'INT UNSIGNED NOT NULL DEFAULT 0',
			'currency' => "VARCHAR(3) NOT NULL DEFAULT 'PLN'",
		]);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}payments", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`ext_order_id` VARCHAR(64) NOT NULL,
			`provider` VARCHAR(20) NOT NULL DEFAULT 'payu',
			`provider_order_id` VARCHAR(64) DEFAULT NULL,
			`plan_id` INT UNSIGNED DEFAULT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`amount_minor` INT UNSIGNED NOT NULL DEFAULT 0,
			`currency` VARCHAR(3) NOT NULL DEFAULT 'PLN',
			`status` VARCHAR(20) NOT NULL DEFAULT 'NEW',
			`granted_at` INT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			UNIQUE KEY `uniq_ext_order` (`ext_order_id`),
			INDEX `idx_user` (`user_id`)
		");
	}

	protected static function step24(PDO $pdo, string $prefix, bool $firstTime): void
	{
		if ($firstTime) {
			self::changePermissions($pdo, $prefix, static function (array $permissions): array {
				array_push($permissions, 'myfiles.collections', 'myfiles.coll_create', 'myfiles.coll_add', 'myfiles.coll_delete');
				if (in_array('mfilter.coll_files', $permissions, true)) {
					$permissions = array_diff($permissions, ['mfilter.coll_files']);
					array_push($permissions, 'myfiles.coll_filters', 'mcfilter.files', 'mcfilter.empty');
				}
				return $permissions;
			});
		}
	}

	protected static function step25(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}payments", [
			'kind' => "VARCHAR(20) NOT NULL DEFAULT 'purchase'",
			'actor_id' => 'INT UNSIGNED DEFAULT NULL',
		]);
		$pdo->exec("ALTER TABLE `{$prefix}payments` MODIFY `provider` VARCHAR(20) NOT NULL DEFAULT 'payu'");
	}

	protected static function step26(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}plans", [
			'kind' => "VARCHAR(10) NOT NULL DEFAULT 'paid'",
			'show_limits' => 'TINYINT(1) NOT NULL DEFAULT 0',
		]);
	}

	protected static function step27(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}notifications", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`type` VARCHAR(40) NOT NULL,
			`group_key` VARCHAR(80) NOT NULL DEFAULT '',
			`subject` VARCHAR(255) NOT NULL DEFAULT '',
			`link` VARCHAR(255) NOT NULL DEFAULT '',
			`data` TEXT DEFAULT NULL,
			`count` INT UNSIGNED NOT NULL DEFAULT 1,
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			`read_at` INT UNSIGNED DEFAULT NULL,
			INDEX `idx_user_time` (`user_id`, `updated_at`),
			INDEX `idx_user_unread` (`user_id`, `read_at`)
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}notification_prefs", "
			`user_id` INT UNSIGNED NOT NULL PRIMARY KEY,
			`prefs` TEXT DEFAULT NULL,
			`updated_at` INT UNSIGNED NOT NULL
		");
	}

	protected static function step28(PDO $pdo, string $prefix, bool $firstTime): void
	{
		$plans = "{$prefix}plans";
		BaseSchema::addColumns($pdo, $plans, [
			'auto_content' => 'TINYINT(1) NOT NULL DEFAULT 0',
			'is_system' => 'TINYINT(1) NOT NULL DEFAULT 0',
		]);
		foreach (['free' => ['Free', 'user', -1], 'guest' => ['Guest', 'guest', -2]] as $kind => [$name, $slug, $order]) {
			$find = $pdo->prepare("SELECT `id` FROM `{$prefix}groups` WHERE `slug` = ?");
			$find->execute([$slug]);
			$group = (int) $find->fetchColumn() ?: null;
			$find = $pdo->prepare("SELECT `id` FROM `{$plans}` WHERE `kind` = ? ORDER BY `id` LIMIT 1");
			$find->execute([$kind]);
			$plan = (int) $find->fetchColumn();
			if ($plan === 0) {
				$pdo->prepare(
					"INSERT INTO `{$plans}` (`name`, `kind`, `group_id`, `checkout_type`, `auto_content`, `show_limits`,
					  `is_system`, `enabled`, `sort_order`, `created_at`) VALUES (?, ?, ?, 'none', 1, 1, 1, 0, ?, ?)"
				)->execute([$name, $kind, $group, $order, time()]);
				continue;
			}
			$pdo->prepare("UPDATE `{$plans}` SET `is_system` = 1, `group_id` = COALESCE(`group_id`, ?) WHERE `id` = ?")
				->execute([$group, $plan]);
			if ($firstTime) {
				$pdo->prepare("UPDATE `{$plans}` SET `show_limits` = 1 WHERE `id` = ?")->execute([$plan]);
			}
		}
	}

	protected static function step29(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}active_uploads", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`ip_address` VARCHAR(45) NOT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`filename` VARCHAR(255) NOT NULL DEFAULT '',
			`size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`received` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`started_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			INDEX `idx_started` (`started_at`),
			INDEX `idx_updated` (`updated_at`)
		");
	}

	protected static function step30(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}ads", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`name` VARCHAR(120) NOT NULL,
			`type` VARCHAR(10) NOT NULL DEFAULT 'image',
			`zone` VARCHAR(48) NOT NULL,
			`owner_id` INT UNSIGNED DEFAULT NULL,
			`status` VARCHAR(10) NOT NULL DEFAULT 'draft',
			`image_path` VARCHAR(120) DEFAULT NULL,
			`image_url` VARCHAR(500) DEFAULT NULL,
			`image_mime` VARCHAR(40) DEFAULT NULL,
			`target_url` VARCHAR(500) DEFAULT NULL,
			`alt_text` VARCHAR(200) DEFAULT NULL,
			`html` MEDIUMTEXT,
			`adsense_slot` VARCHAR(32) DEFAULT NULL,
			`weight` INT UNSIGNED NOT NULL DEFAULT 1,
			`package_id` INT UNSIGNED DEFAULT NULL,
			`starts_at` INT UNSIGNED DEFAULT NULL,
			`ends_at` INT UNSIGNED DEFAULT NULL,
			`reject_reason` VARCHAR(255) DEFAULT NULL,
			`approved_at` INT UNSIGNED DEFAULT NULL,
			`approved_by` INT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			INDEX `idx_zone_status` (`zone`, `status`),
			INDEX `idx_owner` (`owner_id`),
			INDEX `idx_status` (`status`)
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}ad_packages", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`name` VARCHAR(120) NOT NULL,
			`description` TEXT,
			`zone` VARCHAR(48) NOT NULL,
			`duration_days` INT UNSIGNED NOT NULL DEFAULT 30,
			`amount_minor` INT UNSIGNED NOT NULL DEFAULT 0,
			`currency` VARCHAR(3) NOT NULL DEFAULT 'PLN',
			`enabled` TINYINT(1) NOT NULL DEFAULT 1,
			`sort` INT NOT NULL DEFAULT 0,
			`created_at` INT UNSIGNED NOT NULL
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}ad_stats_daily", "
			`ad_id` INT UNSIGNED NOT NULL,
			`day` DATE NOT NULL,
			`impressions` INT UNSIGNED NOT NULL DEFAULT 0,
			`clicks` INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (`ad_id`, `day`)
		");
		BaseSchema::addColumns($pdo, "{$prefix}payments", ['ad_id' => 'INT UNSIGNED DEFAULT NULL']);
	}

	protected static function step31(PDO $pdo, string $prefix, bool $firstTime): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}ad_packages", [
			'kind' => "VARCHAR(10) NOT NULL DEFAULT 'placement'",
			'priority' => 'INT UNSIGNED NOT NULL DEFAULT 10',
			'weight_bonus' => 'INT UNSIGNED NOT NULL DEFAULT 0',
		]);
		BaseSchema::addColumns($pdo, "{$prefix}ads", [
			'boost_weight' => 'INT UNSIGNED NOT NULL DEFAULT 0',
			'boost_until' => 'INT UNSIGNED DEFAULT NULL',
		]);
		BaseSchema::addColumns($pdo, "{$prefix}payments", ['package_id' => 'INT UNSIGNED DEFAULT NULL']);
		if ($firstTime) {
			self::changePermissions($pdo, $prefix, static fn(array $permissions): array => [...$permissions, 'ads.buy']);
		}
	}

	protected static function step32(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}ads", [
			'parent_ad_id' => 'INT UNSIGNED DEFAULT NULL',
			'self_paused' => 'TINYINT(1) NOT NULL DEFAULT 0',
			'resubmitted_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
		BaseSchema::addColumns($pdo, "{$prefix}ad_packages", ['addon_zones' => 'TEXT']);
		BaseSchema::addColumns($pdo, "{$prefix}users", ['notification_seen_at' => 'INT UNSIGNED NOT NULL DEFAULT 0']);
		$megabytes = Database::getSetting('ads_max_banner_mb');
		if ($megabytes !== null && Database::getSetting('ads_max_banner_kb') === null) {
			self::save('ads_max_banner_kb', (string) (max(1, (int) $megabytes) * 1024));
		}
	}

	protected static function step33(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}payments", ['meta' => 'TEXT']);
	}

	protected static function step34(PDO $pdo, string $prefix): void
	{
		self::deleteSettings($pdo, $prefix, "= 'ads_max_banner_mb'");
	}

	protected static function step35(PDO $pdo, string $prefix): void
	{
		if (Database::getSetting('ads_consent_required') === '1' && Database::getSetting('ads_consent_mode') === null) {
			self::save('ads_consent_mode', 'bar');
		}
		self::deleteSettings($pdo, $prefix, "= 'ads_consent_required'");
	}

	protected static function step36(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}promo_codes", "
			`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			`code` VARCHAR(40) NOT NULL,
			`percent_off` TINYINT UNSIGNED NOT NULL DEFAULT 10,
			`max_uses` INT UNSIGNED NOT NULL DEFAULT 0,
			`used_count` INT UNSIGNED NOT NULL DEFAULT 0,
			`expires_at` INT UNSIGNED NULL,
			`enabled` TINYINT(1) NOT NULL DEFAULT 1,
			`created_at` INT UNSIGNED NOT NULL,
			UNIQUE KEY `uniq_code` (`code`)
		");
	}

	protected static function step37(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}payments", [
			'processing_token' => 'CHAR(64) DEFAULT NULL AFTER `granted_at`',
			'processing_started_at' => 'INT UNSIGNED DEFAULT NULL AFTER `processing_token`',
			'processing_expires_at' => 'INT UNSIGNED DEFAULT NULL AFTER `processing_started_at`',
			'fulfillment_attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `processing_expires_at`',
			'fulfillment_last_error' => 'VARCHAR(1000) DEFAULT NULL AFTER `fulfillment_attempts`',
		]);
	}

	protected static function step38(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", [
			'session_version' => 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER `is_active`',
		]);
	}

	protected static function step39(): void
	{
		$blocked = array_unique([...SchemaContracts::blockedExtensions(), ...Database::ACTIVE_DOCUMENT_EXTENSIONS]);
		sort($blocked, SORT_STRING);
		self::save('blocked_extensions', implode(',', $blocked));
	}

	protected static function step40(PDO $pdo, string $prefix, bool $firstTime): void
	{
		$users = "{$prefix}users";
		$recovery = "{$prefix}recovery_tokens";
		BaseSchema::addColumns($pdo, $users, [
			'activation_token' => 'VARCHAR(64) DEFAULT NULL',
			'activation_expires_at' => 'INT UNSIGNED DEFAULT NULL',
			'last_activation_email_at' => 'INT UNSIGNED DEFAULT 0',
			'email_change_expires_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
		$pdo->exec(
			"DELETE older FROM `{$recovery}` older JOIN `{$recovery}` newer ON newer.`user_id` = older.`user_id`
			  AND (newer.`created_at` > older.`created_at`
			   OR (newer.`created_at` = older.`created_at` AND newer.`token` > older.`token`))"
		);
		if (!$firstTime) {
			return;
		}
		SchemaContracts::repairIndexes($pdo, $prefix, 40);
		$pdo->beginTransaction();
		try {
			$pdo->exec(
				"UPDATE `{$users}` SET `activation_token` = SHA2(`activation_token`, 256),
				  `activation_expires_at` = COALESCE(`activation_expires_at`, `last_activation_email_at` + 86400)
				 WHERE `activation_token` IS NOT NULL"
			);
			$pdo->exec(
				"UPDATE `{$users}` SET `email_change_token` = SHA2(`email_change_token`, 256),
				  `email_change_expires_at` = COALESCE(`email_change_expires_at`, UNIX_TIMESTAMP() + 900)
				 WHERE `email_change_token` IS NOT NULL"
			);
			$pdo->exec("UPDATE `{$recovery}` SET `token` = SHA2(`token`, 256)");
			Migrator::publish(40);
			$pdo->commit();
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			Database::invalidateSettingsCache();
			throw $e;
		}
	}

	protected static function step41(PDO $pdo, string $prefix): void
	{
		$users = "{$prefix}users";
		$pdo->exec("ALTER TABLE `{$users}` MODIFY `totp_secret` TEXT DEFAULT NULL");
		$save = $pdo->prepare("UPDATE `{$users}` SET `totp_secret` = ? WHERE `id` = ?");
		$stored = $pdo->query("SELECT `id`, `totp_secret` FROM `{$users}` WHERE `totp_secret` IS NOT NULL AND `totp_secret` <> ''")
			->fetchAll(PDO::FETCH_KEY_PAIR);
		foreach ($stored as $id => $secret) {
			if (!Crypto::isEncrypted((string) $secret)) {
				$save->execute([Crypto::encrypt((string) $secret), $id]);
			}
		}
	}

	protected static function step42(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}file_deletion_queue", "
			`file_id` VARCHAR(32) NOT NULL PRIMARY KEY,
			`attempts` INT UNSIGNED NOT NULL DEFAULT 0,
			`next_attempt_at` INT UNSIGNED NOT NULL DEFAULT 0,
			`last_error` VARCHAR(1000) DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_deletion_due` (`next_attempt_at`, `created_at`)
		");
	}

	protected static function step43(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}payments", ['product_snapshot' => 'MEDIUMTEXT DEFAULT NULL']);
		BaseSchema::addColumns($pdo, "{$prefix}promo_codes", [
			'reserved_count' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `used_count`',
		]);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}promo_reservations", "
			`ext_order_id` VARCHAR(64) NOT NULL PRIMARY KEY,
			`promo_id` INT UNSIGNED NOT NULL,
			`status` VARCHAR(12) NOT NULL DEFAULT 'reserved',
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			INDEX `idx_promo_reservation` (`promo_id`, `status`)
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}payment_events", "
			`provider` VARCHAR(20) NOT NULL,
			`event_id` CHAR(64) NOT NULL,
			`ext_order_id` VARCHAR(64) NOT NULL DEFAULT '',
			`provider_status` VARCHAR(32) NOT NULL DEFAULT '',
			`received_at` INT UNSIGNED NOT NULL,
			PRIMARY KEY (`provider`, `event_id`),
			INDEX `idx_payment_event_order` (`ext_order_id`, `received_at`)
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}ad_file_deletion_queue", "
			`filename` VARCHAR(120) NOT NULL PRIMARY KEY,
			`attempts` INT UNSIGNED NOT NULL DEFAULT 0,
			`next_attempt_at` INT UNSIGNED NOT NULL DEFAULT 0,
			`last_error` VARCHAR(1000) DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_ad_deletion_due` (`next_attempt_at`, `created_at`)
		");
	}

	protected static function step44(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}upload_storage_reservations", "
			`id` CHAR(32) NOT NULL PRIMARY KEY,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`size` BIGINT UNSIGNED NOT NULL,
			`expires_at` INT UNSIGNED NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			INDEX `idx_upload_reservation_expiry` (`expires_at`),
			INDEX `idx_upload_reservation_user` (`user_id`, `expires_at`)
		");
	}

	protected static function step45(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}ads", [
			'purchase_duration_days' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `package_id`',
		]);
		$pdo->exec(
			"UPDATE `{$prefix}ads` a JOIN `{$prefix}ad_packages` p ON p.`id` = a.`package_id`
			 SET a.`purchase_duration_days` = p.`duration_days` WHERE a.`purchase_duration_days` = 0"
		);
	}

	protected static function step46(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", [
			'group_payment_ext_order_id' => 'VARCHAR(64) DEFAULT NULL AFTER `group_expires_at`',
		]);
	}

	protected static function step48(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}active_downloads", [
			'instance_id' => "CHAR(32) NOT NULL DEFAULT '' AFTER `started_at`",
			'heartbeat_at' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `instance_id`',
		]);
		$pdo->exec("UPDATE `{$prefix}active_downloads` SET `heartbeat_at` = `started_at` WHERE `heartbeat_at` = 0");
	}

	protected static function step49(PDO $pdo, string $prefix): void
	{
		$deliveries = "{$prefix}webhook_deliveries";
		BaseSchema::addColumns($pdo, $deliveries, [
			'event_id' => 'CHAR(32) DEFAULT NULL AFTER `webhook_id`',
			'lease_owner' => 'CHAR(32) DEFAULT NULL AFTER `next_attempt_at`',
			'lease_until' => 'INT UNSIGNED DEFAULT NULL AFTER `lease_owner`',
			'delivered_at' => 'INT UNSIGNED DEFAULT NULL AFTER `lease_until`',
		]);
		$pdo->exec(
			"UPDATE `{$deliveries}` SET `event_id` = MD5(CONCAT('legacy:', `id`)) WHERE `event_id` IS NULL OR `event_id` = ''"
		);
		$pdo->exec("ALTER TABLE `{$deliveries}` MODIFY `event_id` CHAR(32) NOT NULL");
	}

	protected static function step50(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}notifications", [
			'open_stack_key' => 'VARCHAR(80) DEFAULT NULL AFTER `group_key`',
			'dedupe_key' => 'VARCHAR(80) DEFAULT NULL AFTER `open_stack_key`',
		]);
	}

	protected static function step51(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}traffic_daily", "
			`day` DATE NOT NULL,
			`transfer_type` ENUM('upload', 'download') NOT NULL,
			`transfer_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`transfer_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (`day`, `transfer_type`)
		");
	}

	protected static function step52(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}download_reservations", "
			`id` CHAR(32) NOT NULL PRIMARY KEY,
			`resource_type` VARCHAR(16) NOT NULL,
			`resource_id` VARCHAR(64) NOT NULL,
			`token_fingerprint` CHAR(64) NOT NULL,
			`active_download_id` INT UNSIGNED DEFAULT NULL,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`ip_address` VARCHAR(45) NOT NULL,
			`state` VARCHAR(12) NOT NULL DEFAULT 'reserved',
			`bytes_sent` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`lease_until` INT UNSIGNED NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`started_at` INT UNSIGNED DEFAULT NULL,
			`finished_at` INT UNSIGNED DEFAULT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			INDEX `idx_download_reservation_lease` (`state`, `lease_until`),
			INDEX `idx_download_reservation_resource` (`resource_type`, `resource_id`)
		");
	}

	protected static function step53(PDO $pdo, string $prefix, bool $firstTime): void
	{
		foreach (["{$prefix}files", "{$prefix}collections"] as $table) {
			BaseSchema::addColumns($pdo, $table, ['consume_reservation_id' => 'CHAR(32) DEFAULT NULL']);
		}
		BaseSchema::addColumns($pdo, "{$prefix}download_tokens", [
			'reservation_id' => 'CHAR(32) DEFAULT NULL',
			'reserved_until' => 'INT UNSIGNED DEFAULT NULL',
			'used_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}download_reservation_effects", "
			`reservation_id` CHAR(32) NOT NULL,
			`effect_type` VARCHAR(16) NOT NULL,
			`resource_type` VARCHAR(16) NOT NULL,
			`resource_id` VARCHAR(64) NOT NULL,
			`applied_at` INT UNSIGNED DEFAULT NULL,
			PRIMARY KEY (`reservation_id`, `effect_type`, `resource_type`, `resource_id`),
			INDEX `idx_download_effect_resource` (`effect_type`, `resource_type`, `resource_id`, `reservation_id`)
		");
		if ($firstTime) {
			$pdo->exec(
				"UPDATE `{$prefix}download_reservations`
				 SET `state` = 'completed', `finished_at` = COALESCE(`finished_at`, UNIX_TIMESTAMP()),
				     `lease_until` = UNIX_TIMESTAMP(), `updated_at` = UNIX_TIMESTAMP()
				 WHERE `state` IN ('reserved', 'started')"
			);
		}
	}

	protected static function step54(PDO $pdo, string $prefix): void
	{
		$pdo->exec(
			"ALTER TABLE `{$prefix}payments` MODIFY `plan_id` INT UNSIGNED DEFAULT NULL, MODIFY `user_id` INT UNSIGNED DEFAULT NULL"
		);
		foreach ([
			['webhooks', 'user_id', 'users'],
			['collections', 'user_id', 'users'],
			['webhook_deliveries', 'webhook_id', 'webhooks'],
			['collection_files', 'collection_id', 'collections'],
			['collection_files', 'file_id', 'files'],
			['reports', 'file_id', 'files'],
			['api_keys', 'user_id', 'users'],
			['notifications', 'user_id', 'users'],
			['notification_prefs', 'user_id', 'users'],
			['recovery_tokens', 'user_id', 'users'],
			['totp_recovery_codes', 'user_id', 'users'],
			['upload_tokens', 'user_id', 'users'],
			['download_tokens', 'user_id', 'users'],
			['active_uploads', 'user_id', 'users'],
			['upload_storage_reservations', 'user_id', 'users'],
			['ad_stats_daily', 'ad_id', 'ads'],
			['download_reservation_effects', 'reservation_id', 'download_reservations'],
			['promo_reservations', 'promo_id', 'promo_codes'],
		] as [$child, $column, $parent]) {
			$pdo->exec(
				"DELETE c FROM `{$prefix}{$child}` c LEFT JOIN `{$prefix}{$parent}` p ON p.`id` = c.`{$column}`
				 WHERE c.`{$column}` IS NOT NULL AND p.`id` IS NULL"
			);
		}
		$pdo->exec(
			"DELETE r FROM `{$prefix}promo_reservations` r LEFT JOIN `{$prefix}payments` p ON p.`ext_order_id` = r.`ext_order_id`
			 WHERE p.`ext_order_id` IS NULL"
		);
		$pdo->exec(
			"UPDATE `{$prefix}users` u LEFT JOIN `{$prefix}groups` g ON g.`id` = u.`group_id`
			 SET u.`group_id` = NULL, u.`group_expires_at` = NULL WHERE u.`group_id` IS NOT NULL AND g.`id` IS NULL"
		);
		foreach ([
			['files', 'user_id', 'users'],
			['plans', 'group_id', 'groups'],
			['payments', 'user_id', 'users'],
			['payments', 'actor_id', 'users'],
			['payments', 'plan_id', 'plans'],
			['payments', 'ad_id', 'ads'],
			['payments', 'package_id', 'ad_packages'],
			['ads', 'owner_id', 'users'],
			['ads', 'approved_by', 'users'],
			['ads', 'package_id', 'ad_packages'],
			['traffic_logs', 'user_id', 'users'],
			['traffic_logs', 'file_id', 'files'],
			['audit_log', 'user_id', 'users'],
			['email_reservations', 'user_id', 'users'],
			['download_reservations', 'user_id', 'users'],
		] as [$child, $column, $parent]) {
			$pdo->exec(
				"UPDATE `{$prefix}{$child}` c LEFT JOIN `{$prefix}{$parent}` p ON p.`id` = c.`{$column}`
				 SET c.`{$column}` = NULL WHERE c.`{$column}` IS NOT NULL AND p.`id` IS NULL"
			);
		}
		$pdo->exec(
			"UPDATE `{$prefix}promo_codes` c SET `reserved_count` = (
			  SELECT COUNT(*) FROM `{$prefix}promo_reservations` r WHERE r.`promo_id` = c.`id` AND r.`status` = 'reserved')"
		);
		self::letReportsOutliveFiles($pdo, $prefix);
	}

	protected static function step56(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}mail_outbox", "
			`id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`idempotency_key` CHAR(64) NOT NULL,
			`content_hash` CHAR(64) NOT NULL,
			`to_email` VARCHAR(255) NOT NULL,
			`from_email` VARCHAR(255) NOT NULL,
			`subject` VARCHAR(255) NOT NULL,
			`subject_header` VARCHAR(512) NOT NULL,
			`headers` TEXT NOT NULL,
			`html_body` MEDIUMTEXT NOT NULL,
			`status` VARCHAR(16) NOT NULL DEFAULT 'pending',
			`attempts` INT UNSIGNED NOT NULL DEFAULT 0,
			`max_attempts` INT UNSIGNED NOT NULL DEFAULT 8,
			`next_attempt_at` INT UNSIGNED NOT NULL,
			`lease_owner` CHAR(64) DEFAULT NULL,
			`lease_until` INT UNSIGNED DEFAULT NULL,
			`last_error` VARCHAR(1000) DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			`sent_at` INT UNSIGNED DEFAULT NULL,
			UNIQUE KEY `uq_mail_outbox_idempotency` (`idempotency_key`),
			INDEX `idx_mail_outbox_ready` (`status`, `next_attempt_at`, `id`),
			INDEX `idx_mail_outbox_lease` (`status`, `lease_until`)
		");
	}

	protected static function step58(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}file_quarantine", "
			`file_id` VARCHAR(32) NOT NULL PRIMARY KEY,
			`manifest_json` MEDIUMTEXT NOT NULL,
			`reason` VARCHAR(64) NOT NULL,
			`actor_type` VARCHAR(32) NOT NULL,
			`actor_id` VARCHAR(64) DEFAULT NULL,
			`size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`checksum` CHAR(64) DEFAULT NULL,
			`state` VARCHAR(16) NOT NULL DEFAULT 'pending',
			`quarantine_until` INT UNSIGNED NOT NULL,
			`attempts` INT UNSIGNED NOT NULL DEFAULT 0,
			`next_attempt_at` INT UNSIGNED NOT NULL DEFAULT 0,
			`last_error` VARCHAR(1000) DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			INDEX `idx_quarantine_due` (`state`, `next_attempt_at`, `quarantine_until`)
		");
		self::addSettings($pdo, $prefix, ['file_quarantine_days' => '0']);
	}

	protected static function step59(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", ['staff_group_id' => 'INT UNSIGNED DEFAULT NULL AFTER `group_id`']);
		BaseSchema::addColumns($pdo, "{$prefix}promo_codes", [
			'scope' => "VARCHAR(16) NOT NULL DEFAULT 'all' AFTER `code`",
			'plan_id' => 'INT UNSIGNED DEFAULT NULL AFTER `scope`',
		]);
		$pdo->exec(
			"UPDATE `{$prefix}users` u
			 JOIN (SELECT `id` FROM `{$prefix}groups` WHERE `is_default` = 1 AND (`slug` IS NULL OR `slug` <> 'guest')
			       ORDER BY `id` LIMIT 1) d
			 SET u.`staff_group_id` = COALESCE(u.`group_id`, d.`id`)
			 WHERE u.`role` = 'moderator' AND u.`staff_group_id` IS NULL"
		);
	}

	protected static function step60(PDO $pdo, string $prefix, bool $firstTime): void
	{
		$users = "{$prefix}users";
		$groups = "{$prefix}groups";
		$moderator = $pdo->query("SELECT `id`, `permissions` FROM `{$groups}` WHERE `slug` = 'moderator' LIMIT 1")
			->fetch(PDO::FETCH_ASSOC) ?: null;
		if ($moderator !== null && !$firstTime) {
			$pdo->prepare("UPDATE `{$groups}` SET `is_system` = 1, `is_default` = 0 WHERE `id` = ?")->execute([$moderator['id']]);
		} else {
			$permissions = [...Permissions::DEFAULT_MODERATOR_PERMS, ...Permissions::parse((string) ($moderator['permissions'] ?? ''))];
			foreach ($pdo->query(
				"SELECT DISTINCT g.`permissions` FROM `{$users}` u JOIN `{$groups}` g ON g.`id` = u.`staff_group_id`
				 WHERE u.`role` = 'moderator'"
			)->fetchAll(PDO::FETCH_COLUMN) as $held) {
				$permissions = [...$permissions, ...Permissions::parse((string) $held)];
			}
			if ($moderator === null) {
				$pdo->prepare(
					"INSERT INTO `{$groups}` (`name`, `slug`, `is_system`, `is_default`, `created_at`) VALUES (?, 'moderator', 1, 0, ?)"
				)->execute([self::freeGroupName($pdo, $groups, 'Moderator'), time()]);
				$moderator = ['id' => (int) $pdo->lastInsertId()];
			}
			$pdo->prepare(
				"UPDATE `{$groups}` SET `is_system` = 1, `is_default` = 0, `max_file_size_mb` = 0, `max_files_per_session` = 0,
				  `storage_quota_mb` = 0, `limit_upload` = 0, `limit_download` = 0, `concurrent_downloads` = 0,
				  `concurrent_connections_per_file` = 0, `auto_delete_days` = 0, `permissions` = ? WHERE `id` = ?"
			)->execute([Permissions::serialize($permissions), $moderator['id']]);
		}
		$pdo->prepare("UPDATE `{$users}` SET `staff_group_id` = IF(`role` = 'moderator', ?, NULL)")->execute([$moderator['id']]);
	}

	protected static function step61(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}groups", [
			'transfer_quota_bytes' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
			'transfer_quota_period' => "VARCHAR(10) NOT NULL DEFAULT 'week'",
		]);
		BaseSchema::addColumns($pdo, "{$prefix}plans", [
			'limit_fields' => "VARCHAR(255) NOT NULL DEFAULT 'quota,file,files,concurrent,retention,transfer'",
		]);
		BaseSchema::addColumns($pdo, "{$prefix}active_uploads", [
			'client_id' => 'CHAR(32) DEFAULT NULL',
			'status' => "VARCHAR(12) NOT NULL DEFAULT 'active'",
		]);
		BaseSchema::addColumns($pdo, "{$prefix}download_reservations", [
			'quota_subject_type' => 'VARCHAR(8) DEFAULT NULL',
			'quota_subject_key' => 'VARCHAR(64) DEFAULT NULL',
			'quota_period' => 'VARCHAR(10) DEFAULT NULL',
			'quota_period_start' => 'INT UNSIGNED DEFAULT NULL',
			'quota_reserved_bytes' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
		]);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}transfer_quota_usage", "
			`subject_type` VARCHAR(8) NOT NULL,
			`subject_key` VARCHAR(64) NOT NULL,
			`period` VARCHAR(10) NOT NULL,
			`period_start` INT UNSIGNED NOT NULL,
			`used_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`reserved_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`updated_at` INT UNSIGNED NOT NULL,
			PRIMARY KEY (`subject_type`, `subject_key`, `period`, `period_start`),
			INDEX `idx_transfer_quota_updated` (`updated_at`)
		");
	}

	protected static function step62(PDO $pdo, string $prefix, bool $firstTime): void
	{
		if (!$firstTime) {
			return;
		}
		$limits = [
			'max_file_size_mb', 'max_files_per_session', 'storage_quota_mb', 'limit_upload', 'limit_download',
			'concurrent_downloads', 'concurrent_connections_per_file', 'transfer_quota_bytes', 'auto_delete_days',
		];
		$pdo->exec(
			"UPDATE `{$prefix}groups` m JOIN `{$prefix}groups` d
			  ON d.`is_default` = 1 AND (d.`slug` IS NULL OR d.`slug` NOT IN ('guest', 'moderator'))
			 SET m.`transfer_quota_period` = d.`transfer_quota_period`, "
			. implode(', ', array_map(static fn(string $limit): string => "m.`{$limit}` = d.`{$limit}`", $limits))
			. " WHERE m.`slug` = 'moderator' AND m.`is_system` = 1 AND "
			. implode(' AND ', array_map(static fn(string $limit): string => "m.`{$limit}` = 0", $limits))
		);
	}

	protected static function step63(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}remember_tokens", "
			`id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`series` CHAR(64) NOT NULL,
			`token_hash` CHAR(64) NOT NULL,
			`expires_at` INT UNSIGNED NOT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`last_used_at` INT UNSIGNED DEFAULT NULL,
			`last_ip` VARCHAR(45) DEFAULT NULL,
			`user_agent` VARCHAR(255) DEFAULT NULL,
			UNIQUE INDEX `uniq_remember_series` (`series`),
			INDEX `idx_remember_user` (`user_id`),
			INDEX `idx_remember_expires` (`expires_at`)
		");
		$pdo->exec(
			"DELETE r FROM `{$prefix}remember_tokens` r LEFT JOIN `{$prefix}users` u ON u.`id` = r.`user_id` WHERE u.`id` IS NULL"
		);
	}

	protected static function step64(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}users", [
			'email_change_stage' => 'VARCHAR(8) DEFAULT NULL AFTER `email_change_expires_at`',
		]);
		$pdo->exec(
			"UPDATE `{$prefix}users` SET `pending_email` = NULL, `email_change_token` = NULL, `email_change_expires_at` = NULL,
			  `email_change_stage` = NULL WHERE `email_change_token` IS NOT NULL"
		);
	}

	protected static function step65(PDO $pdo, string $prefix, bool $firstTime): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}files", [
			'retention_from' => 'INT UNSIGNED DEFAULT NULL',
			'retention_warned' => 'INT UNSIGNED DEFAULT NULL',
			'last_download_at' => 'INT UNSIGNED DEFAULT NULL',
			'sha256' => 'CHAR(64) DEFAULT NULL',
		]);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}blocked_hashes", "
			`sha256` CHAR(64) NOT NULL PRIMARY KEY,
			`file_name` VARCHAR(255) NOT NULL DEFAULT '',
			`size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`blocked_by` INT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`attempts` INT UNSIGNED NOT NULL DEFAULT 0,
			`announced` INT UNSIGNED NOT NULL DEFAULT 0,
			`last_attempt_at` INT UNSIGNED DEFAULT NULL,
			`last_user_id` INT UNSIGNED DEFAULT NULL,
			`last_ip` VARCHAR(45) DEFAULT NULL
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}upload_parts", "
			`id` CHAR(64) NOT NULL PRIMARY KEY,
			`file_id` VARCHAR(32) NOT NULL,
			`folder` VARCHAR(80) NOT NULL,
			`file_name` VARCHAR(255) NOT NULL,
			`size` BIGINT UNSIGNED NOT NULL,
			`received` BIGINT UNSIGNED NOT NULL DEFAULT 0,
			`user_id` INT UNSIGNED DEFAULT NULL,
			`ip_address` VARCHAR(45) NOT NULL,
			`upload_token` VARCHAR(64) DEFAULT NULL,
			`reservation_id` VARCHAR(64) DEFAULT NULL,
			`client_id` CHAR(32) DEFAULT NULL,
			`live_row` BIGINT UNSIGNED DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			`done_at` INT UNSIGNED DEFAULT NULL
		");
		BaseSchema::addColumns($pdo, "{$prefix}groups", ['retention_since' => 'INT UNSIGNED DEFAULT NULL']);
		BaseSchema::addColumns($pdo, "{$prefix}users", ['limits_over_kinds' => 'TINYINT UNSIGNED DEFAULT NULL']);
		BaseSchema::addColumns($pdo, "{$prefix}file_quarantine", [
			'owner_id' => 'INT UNSIGNED DEFAULT NULL',
			'file_name' => "VARCHAR(255) NOT NULL DEFAULT ''",
			'restore_requested_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
		$name = $pdo->prepare("UPDATE `{$prefix}file_quarantine` SET `file_name` = ?, `owner_id` = ? WHERE `file_id` = ?");
		foreach ($pdo->query(
			"SELECT `file_id`, `manifest_json` FROM `{$prefix}file_quarantine` WHERE `file_name` = ''"
		)->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $manifest) {
			$file = json_decode((string) $manifest, true)['file'] ?? [];
			$name->execute([
				mb_substr((string) ($file['original_name'] ?? '') ?: (string) $id, 0, 255),
				(int) ($file['user_id'] ?? 0) ?: null,
				(string) $id,
			]);
		}
		if ($firstTime) {
			self::save('blocked_extensions', implode(',', array_unique([
				...SchemaContracts::blockedExtensions(),
				...Database::ACTIVE_DOCUMENT_EXTENSIONS,
				...Database::WINDOWS_PROGRAM_EXTENSIONS,
			])));
			if ((int) Database::getSetting('file_quarantine_days', 0) <= 0
				&& time() - (int) Database::getSetting('cron_last_run', 0) < 2 * 86400) {
				self::save('file_quarantine_days', (string) FILEHOST_QUARANTINE_DAYS);
			}
			$pdo->exec(
				"UPDATE `{$prefix}files` f
				 LEFT JOIN (SELECT `file_id`, MAX(`created_at`) AS `at` FROM `{$prefix}traffic_logs`
				            WHERE `transfer_type` = 'download' AND `file_id` IS NOT NULL GROUP BY `file_id`) l
				   ON l.`file_id` = f.`id`
				 SET f.`last_download_at` = COALESCE(l.`at`, IF(f.`downloads` > 0, UNIX_TIMESTAMP(), NULL))
				 WHERE f.`last_download_at` IS NULL"
			);
		}
		self::addSettings($pdo, $prefix, [
			'min_free_disk_mb' => (string) filehostDefaultFreeDiskMb(defined('UPLOADS_DIR') ? UPLOADS_DIR : ''),
			'guest_daily_upload_mb' => (string) FILEHOST_GUEST_DAILY_MB,
			'file_quarantine_max_mb' => (string) FILEHOST_QUARANTINE_MAX_MB,
			'preview_key' => bin2hex(random_bytes(32)),
		]);
		$fixType = $pdo->prepare("UPDATE `{$prefix}files` SET `mime_type` = ? WHERE `original_name` LIKE ? AND `mime_type` <> ?");
		foreach ([
			'%.gz' => 'application/gzip',
			'%.tgz' => 'application/gzip',
			'%.svgz' => 'application/gzip',
			'%.bz2' => 'application/x-bzip2',
			'%.xz' => 'application/x-xz',
		] as $names => $type) {
			$fixType->execute([$type, $names, $type]);
		}
	}

	protected static function step66(PDO $pdo, string $prefix): void
	{
		$reports = "{$prefix}reports";
		BaseSchema::addColumns($pdo, $reports, [
			'file_name' => 'VARCHAR(255) DEFAULT NULL',
			'file_owner_id' => 'INT UNSIGNED DEFAULT NULL',
			'status' => "VARCHAR(16) NOT NULL DEFAULT 'open'",
			'resolved_at' => 'INT UNSIGNED DEFAULT NULL',
			'resolved_by' => 'INT UNSIGNED DEFAULT NULL',
			'resolved_name' => 'VARCHAR(64) DEFAULT NULL',
			'resolution_note' => 'TEXT DEFAULT NULL',
		]);
		self::letReportsOutliveFiles($pdo, $prefix);
		$pdo->exec(
			"UPDATE `{$reports}` r JOIN `{$prefix}files` f ON f.`id` = r.`file_id`
			 SET r.`file_name` = f.`original_name`, r.`file_owner_id` = f.`user_id` WHERE r.`file_name` IS NULL"
		);
		BaseSchema::addColumns($pdo, "{$prefix}users", [
			'devices_ended_at' => 'INT UNSIGNED DEFAULT NULL',
			'banned_at' => 'INT UNSIGNED DEFAULT NULL',
			'banned_until' => 'INT UNSIGNED DEFAULT NULL',
			'ban_reason' => 'VARCHAR(255) DEFAULT NULL',
		]);
		BaseSchema::addColumns($pdo, "{$prefix}blacklists", ['user_id' => 'INT UNSIGNED DEFAULT NULL']);
		BaseSchema::addColumns($pdo, "{$prefix}notifications", ['hidden_at' => 'INT UNSIGNED DEFAULT NULL']);
		BaseSchema::addColumns($pdo, "{$prefix}collection_files", ['password_checked' => 'CHAR(64) DEFAULT NULL']);
		BaseSchema::addColumns($pdo, "{$prefix}mail_outbox", ['expires_at' => 'INT UNSIGNED DEFAULT NULL']);
		$pdo->exec("ALTER TABLE `{$prefix}mail_outbox` MODIFY `subject_header` VARCHAR(2048) NOT NULL");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}settings_history", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`saved_at` INT UNSIGNED NOT NULL,
			`username` VARCHAR(64) DEFAULT NULL,
			`scope` VARCHAR(20) NOT NULL,
			`undoes` INT UNSIGNED DEFAULT NULL,
			`changes` MEDIUMTEXT NOT NULL
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}sign_ins", "
			`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`browser` VARCHAR(60) NOT NULL,
			`network` CHAR(64) NOT NULL,
			`user_agent` VARCHAR(255) NOT NULL DEFAULT '',
			`last_ip` VARCHAR(45) NOT NULL DEFAULT '',
			`created_at` INT UNSIGNED NOT NULL,
			`last_seen_at` INT UNSIGNED NOT NULL,
			`ended_at` INT UNSIGNED DEFAULT NULL,
			`noticed_at` INT UNSIGNED DEFAULT NULL,
			`report_token` CHAR(64) DEFAULT NULL
		");
		$pdo->exec(
			"DELETE s FROM `{$prefix}sign_ins` s LEFT JOIN `{$prefix}users` u ON u.`id` = s.`user_id` WHERE u.`id` IS NULL"
		);
		self::giveRememberedDevicesASignIn($pdo, $prefix);
		BaseSchema::addColumns($pdo, "{$prefix}api_keys", [
			'scopes' => 'VARCHAR(60) DEFAULT NULL',
			'expires_at' => 'INT UNSIGNED DEFAULT NULL',
		]);
		$pdo->exec("ALTER TABLE `{$prefix}users` MODIFY `last_activation_email_at` INT UNSIGNED DEFAULT 0");
		$pdo->exec("UPDATE `{$prefix}mail_outbox` SET `html_body` = '', `headers` = '' WHERE `status` = 'sent' AND `html_body` <> ''");
	}

	protected static function step67(PDO $pdo, string $prefix): void
	{
		BaseSchema::createOrRepairTable($pdo, "{$prefix}site_pages", "
			`page` VARCHAR(16) NOT NULL,
			`lang` VARCHAR(8) NOT NULL,
			`body` MEDIUMTEXT NOT NULL,
			`updated_at` INT UNSIGNED NOT NULL,
			`updated_by` INT UNSIGNED DEFAULT NULL,
			PRIMARY KEY (`page`, `lang`)
		");
		BaseSchema::addColumns($pdo, "{$prefix}users", ['terms_accepted_at' => 'INT UNSIGNED DEFAULT NULL']);
		BaseSchema::createOrRepairTable($pdo, "{$prefix}upload_passwords", "
			`id` CHAR(64) NOT NULL PRIMARY KEY,
			`password_hash` VARCHAR(255) NOT NULL,
			`created_at` INT UNSIGNED NOT NULL
		");
		BaseSchema::createOrRepairTable($pdo, "{$prefix}drop_boxes", "
			`id` VARCHAR(32) NOT NULL PRIMARY KEY,
			`user_id` INT UNSIGNED NOT NULL,
			`title` VARCHAR(255) NOT NULL,
			`note` VARCHAR(1000) NOT NULL DEFAULT '',
			`password_hash` VARCHAR(255) DEFAULT NULL,
			`expires_at` INT UNSIGNED NOT NULL,
			`max_bytes` BIGINT UNSIGNED NOT NULL,
			`max_files` INT UNSIGNED NOT NULL,
			`collection_id` VARCHAR(32) DEFAULT NULL,
			`created_at` INT UNSIGNED NOT NULL
		");
		foreach (['upload_tokens', 'upload_parts', 'upload_storage_reservations'] as $table) {
			BaseSchema::addColumns($pdo, $prefix . $table, ['drop_box_id' => 'VARCHAR(32) DEFAULT NULL']);
		}
		self::deleteSettings($pdo, $prefix, "= 'email_verification_required'");
	}

	private static function giveRememberedDevicesASignIn(PDO $pdo, string $prefix): void
	{
		BaseSchema::addColumns($pdo, "{$prefix}remember_tokens", ['sign_in_id' => 'INT UNSIGNED DEFAULT NULL']);
		$add = $pdo->prepare(
			"INSERT INTO `{$prefix}sign_ins` (`user_id`, `browser`, `network`, `user_agent`, `last_ip`, `created_at`, `last_seen_at`) VALUES (?, ?, ?, ?, ?, ?, ?)"
		);
		$link = $pdo->prepare("UPDATE `{$prefix}remember_tokens` SET `sign_in_id` = ? WHERE `id` = ?");
		$tokens = $pdo->query("SELECT * FROM `{$prefix}remember_tokens` WHERE `sign_in_id` IS NULL")->fetchAll(PDO::FETCH_ASSOC);
		foreach ($tokens as $token) {
			$agent = (string) $token['user_agent'];
			$ip = (string) $token['last_ip'];
			$add->execute([
				$token['user_id'], SignInRepository::browser($agent), SignInRepository::network($ip), $agent, $ip,
				$token['created_at'], $token['last_used_at'] ?? $token['created_at'],
			]);
			$link->execute([$pdo->lastInsertId(), $token['id']]);
		}
	}

	protected static function step68(PDO $pdo, string $prefix): void
	{
		$ads = "{$prefix}ads";
		BaseSchema::addColumns($pdo, "{$prefix}payments", ['is_test' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `kind`']);
		BaseSchema::addColumns($pdo, $ads, [
			'former_owner' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `owner_id`',
			'paused_at' => 'INT UNSIGNED DEFAULT NULL AFTER `resubmitted_at`',
			'banner_inherited' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `image_mime`',
		]);
		$pdo->exec(
			"UPDATE `{$ads}` c JOIN `{$ads}` p ON p.`id` = c.`parent_ad_id` SET c.`ends_at` = p.`ends_at`
			 WHERE c.`status` = 'active' AND c.`owner_id` IS NOT NULL AND c.`ends_at` IS NULL
			   AND p.`status` = 'active' AND p.`ends_at` IS NOT NULL"
		);
		$pdo->exec(
			"UPDATE `{$ads}` c JOIN `{$ads}` p ON p.`id` = c.`parent_ad_id` SET c.`status` = 'pending'
			 WHERE c.`status` = 'active' AND c.`owner_id` IS NOT NULL AND c.`ends_at` IS NULL
			   AND p.`status` IN ('draft', 'pending', 'rejected')"
		);
		self::deleteSettings($pdo, $prefix, "LIKE 'payplugin\\_%\\_config\\_version'");
		LanguagePack::importOldFiles();
		foreach ([
			'files' => 'idx_user_id',
			'users' => 'idx_email',
			'payments' => 'idx_status',
			'totp_recovery_codes' => 'idx_user',
			'notifications' => 'idx_stack',
		] as $table => $covered) {
			BaseSchema::dropIndex($pdo, "{$prefix}{$table}", $covered);
		}
	}

	private static function save(string $setting, string $value): void
	{
		if (!Database::setSetting($setting, $value)) {
			throw new RuntimeException("The setting {$setting} could not be saved.");
		}
	}

	/** @param array<string, string> $settings */
	private static function addSettings(PDO $pdo, string $prefix, array $settings): void
	{
		$add = $pdo->prepare("INSERT IGNORE INTO `{$prefix}settings` (`setting_key`, `setting_value`) VALUES (?, ?)");
		foreach ($settings as $setting => $value) {
			$add->execute([$setting, $value]);
		}
		Database::invalidateSettingsCache();
	}

	private static function deleteSettings(PDO $pdo, string $prefix, string $which): void
	{
		$pdo->exec("DELETE FROM `{$prefix}settings` WHERE `setting_key` {$which}");
		Database::invalidateSettingsCache();
	}

	/** @param callable(list<string>): array<string> $change */
	private static function changePermissions(PDO $pdo, string $prefix, callable $change): void
	{
		$save = $pdo->prepare("UPDATE `{$prefix}groups` SET `permissions` = ? WHERE `id` = ?");
		foreach ($pdo->query(
			"SELECT `id`, `permissions` FROM `{$prefix}groups` WHERE COALESCE(`slug`, '') <> 'guest'"
		)->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $stored) {
			$held = array_values(array_filter(array_map('trim', explode(',', (string) $stored))));
			$save->execute([Permissions::serialize($change($held)), $id]);
		}
	}

	private static function freeGroupName(PDO $pdo, string $groups, string $wanted): string
	{
		$taken = $pdo->prepare("SELECT COUNT(*) FROM `{$groups}` WHERE `name` = ?");
		$name = $wanted;
		for ($number = 1; ; $number++) {
			$taken->execute([$name]);
			if ((int) $taken->fetchColumn() === 0) {
				return $name;
			}
			$name = $wanted . ($number === 1 ? ' (system)' : " (system {$number})");
		}
	}

	private static function letReportsOutliveFiles(PDO $pdo, string $prefix): void
	{
		SchemaContracts::dropOutdatedForeignKey($pdo, $prefix, 'report_file');
		$pdo->exec("ALTER TABLE `{$prefix}reports` MODIFY `file_id` VARCHAR(32) DEFAULT NULL");
	}
}
