<?php

final class MigrationJournalTest extends RepoTestCase
{
	protected function setUp(): void
	{
		Database::setSetting('schema_contract_checked_at', '0');
		Database::migrate();
		Database::invalidateSettingsCache();
	}

	private function assertStepCompleted(int $version, int $attempts = 1): void
	{
		$stmt = Database::getInstance()->prepare(
			"SELECT `status`, `attempts`, `last_error` FROM `" . Database::table('migration_journal') . "` WHERE `version` = ?"
		);
		$stmt->execute([$version]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		$this->assertIsArray($row, "no journal entry of step {$version}");
		$this->assertSame('completed', $row['status']);
		$this->assertGreaterThanOrEqual($attempts, (int) $row['attempts']);
		$this->assertNull($row['last_error']);
	}

	public function testEachVersionHasAContractAndTheDatabaseKeepsAllOfThem(): void
	{
		$this->assertSame(range(1, Database::CURRENT_SCHEMA_VERSION), array_keys(SchemaContracts::steps()));
		$this->assertSame([], Database::schemaContractProblems());
	}

	public function testTheCodeKnowsTheContractsWithoutLoadingThem(): void
	{
		$this->assertSame(
			SchemaContracts::hash(),
			Database::SCHEMA_CONTRACT,
			'a contract has changed: a version that was released gets a new step instead, otherwise put this value into Database::SCHEMA_CONTRACT'
		);
	}

	public function testNoStepIsWrittenForAVersionThatDoesNotExist(): void
	{
		$steps = array_filter(
			array_map(static fn(ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(MigrationSteps::class))->getMethods()),
			static fn(string $name): bool => preg_match('/^step\d+$/', $name) === 1
		);
		$known = array_map(static fn(int $version): string => "step{$version}", range(2, Database::CURRENT_SCHEMA_VERSION));
		$this->assertSame([], array_values(array_diff($steps, $known)));
		foreach (array_diff($known, $steps) as $withoutCode) {
			$version = (int) substr($withoutCode, 4);
			$settled = SchemaContracts::steps()[$version] !== [] || $version === 55 || $version === 67;
			$this->assertTrue($settled, "version {$version} changes nothing");
		}
	}

	/** @return array<string, array<string, string>> */
	private static function schemaOutline(): array
	{
		$pdo = Database::getInstance();
		$prefix = str_replace('_', '\\_', defined('DB_PREFIX') ? DB_PREFIX : '');
		$outline = [];
		foreach ($pdo->query(
			"SELECT `TABLE_NAME`, `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `EXTRA`
			 FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE '{$prefix}%'"
		) as $row) {
			$outline[$row['TABLE_NAME']]['column ' . $row['COLUMN_NAME']] = $row['COLUMN_TYPE']
				. ($row['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL')
				. ' DEFAULT ' . ($row['COLUMN_DEFAULT'] ?? 'none') . ' ' . $row['EXTRA'];
		}
		foreach ($pdo->query(
			"SELECT `TABLE_NAME`, `INDEX_NAME`, MAX(`NON_UNIQUE`) AS `NON_UNIQUE`,
			        GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `COLUMNS`
			 FROM information_schema.STATISTICS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE '{$prefix}%'
			 GROUP BY `TABLE_NAME`, `INDEX_NAME`"
		) as $row) {
			$outline[$row['TABLE_NAME']]['index ' . $row['INDEX_NAME']] = ($row['NON_UNIQUE'] ? '' : 'unique ') . $row['COLUMNS'];
		}
		ksort($outline);
		array_walk($outline, static fn(array &$table): bool => ksort($table));
		return $outline;
	}

	private static function dropTables(PDO $pdo): void
	{
		$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
		foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
			$pdo->exec("DROP TABLE `{$table}`");
		}
		$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
	}

	public function testADatabaseOfTheFirstPublicReleaseBecomesLikeAFreshOne(): void
	{
		$pdo = Database::getInstance();
		$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		$fresh = self::schemaOutline();
		self::dropTables($pdo);
		foreach (file(__DIR__ . '/fixtures/schema-62.txt', FILE_IGNORE_NEW_LINES) as $statement) {
			$pdo->exec($statement);
		}
		Database::invalidateSettingsCache();
		try {
			$this->assertNotEquals($fresh, self::schemaOutline());
			Database::migrate();
			$this->assertEquals($fresh, self::schemaOutline());
			Database::setSetting('user_activation_mode', 'auto');
			$this->assertTrue(Database::registerUser('upgraded', 'upgraded@example.test', self::USER_PASSWORD)['success']);
		} finally {
			self::dropTables($pdo);
			Database::createTables($prefix);
			Database::invalidateSettingsCache();
			Database::migrate();
		}
	}

	public function testSchemaContractProblemsNamesSeededDrift(): void
	{
		$this->assertSame([], Database::schemaContractProblems());
		$original = (string) Database::getSetting('blocked_extensions', '');
		try {
			Database::setSetting('blocked_extensions', 'php,exe,html,svg,xml');
			$this->assertSame(
				['v39: active-document extension blocklist is incomplete'],
				Database::schemaContractProblems()
			);
		} finally {
			Database::setSetting('blocked_extensions', $original);
		}
		$this->assertSame([], Database::schemaContractProblems());
	}

	public function testAVersionThatLacksAColumnIsNotRecorded(): void
	{
		$pdo = Database::getInstance();
		$queue = Database::table('file_deletion_queue');
		$pdo->exec("ALTER TABLE `{$queue}` DROP COLUMN `last_error`");
		Database::setSetting('schema_version', '41');
		try {
			Migrator::publish(42);
			$this->fail('A step without its column was recorded.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('last_error', $e->getMessage());
		}
		$this->assertSame('41', (string) Database::getSetting('schema_version'));
		Database::migrate();
		$this->assertSame([], Database::schemaContractProblems());
	}

	public function testAVersionIsRecordedOnlyWhenItsStepIsDone(): void
	{
		$pdo = Database::getInstance();
		$settings = Database::table('settings');
		$refusal = 'fh_test_refuse_version';
		$this->assertTrue(Database::setSetting('schema_version', '1'));
		$this->assertTrue(Database::setSetting('schema_ready', '0'));
		try {
			foreach (range(2, Database::CURRENT_SCHEMA_VERSION) as $version) {
				$pdo->exec(
					"CREATE TRIGGER `{$refusal}` BEFORE UPDATE ON `{$settings}` FOR EACH ROW
					 IF NEW.`setting_key` = 'schema_version' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF"
				);
				try {
					Migrator::publish($version);
					$this->fail("Version {$version} was recorded although the database refused it.");
				} catch (RuntimeException) {
				} finally {
					$pdo->exec("DROP TRIGGER `{$refusal}`");
				}
				Database::invalidateSettingsCache();
				$this->assertSame((string) ($version - 1), (string) Database::getSetting('schema_version'));
				Migrator::publish($version);
				Database::invalidateSettingsCache();
				$this->assertSame((string) $version, (string) Database::getSetting('schema_version'));
			}
		} finally {
			$pdo->exec("DROP TRIGGER IF EXISTS `{$refusal}`");
		}

		Database::migrate();
		Database::invalidateSettingsCache();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
	}

	public function testARepairKeepsTheLimitsAndPermissionsOfTheModerators(): void
	{
		$pdo = Database::getInstance();
		$groups = Database::table('groups');
		$users = Database::table('users');
		$group = (int) $pdo->query("SELECT `id` FROM `{$groups}` WHERE `slug` = 'moderator'")->fetchColumn();
		$chosen = ['permissions' => 'files.view_all', 'max_file_size_mb' => 777, 'storage_quota_mb' => 999];
		$pdo->exec("UPDATE `{$groups}` SET `permissions` = 'files.view_all', `max_file_size_mb` = 777, `storage_quota_mb` = 999 WHERE `id` = {$group}");
		$moderator = self::makeUser(['role' => 'moderator', 'staff_group_id' => null]);
		$member = self::makeUser(['role' => 'user', 'staff_group_id' => $group]);
		try {
			Database::setSetting('schema_contract_checked_at', '0');
			Database::migrate();

			$this->assertEquals($chosen, $pdo->query(
				"SELECT `permissions`, `max_file_size_mb`, `storage_quota_mb` FROM `{$groups}` WHERE `id` = {$group}"
			)->fetch(PDO::FETCH_ASSOC));
			$this->assertEquals([$moderator => $group, $member => null], $pdo->query(
				"SELECT `id`, `staff_group_id` FROM `{$users}` WHERE `id` IN ({$moderator}, {$member})"
			)->fetchAll(PDO::FETCH_KEY_PAIR));
		} finally {
			$pdo->exec("DELETE FROM `{$users}` WHERE `id` IN ({$moderator}, {$member})");
			self::restoreSystemGroups();
		}
	}

	public function testRowsOfDeletedAccountsDoNotStopTheUpgradeToForeignKeys(): void
	{
		$pdo = Database::getInstance();
		foreach ($pdo->query(
			"SELECT `TABLE_NAME`, `CONSTRAINT_NAME` FROM information_schema.TABLE_CONSTRAINTS
			 WHERE `TABLE_SCHEMA` = DATABASE() AND `CONSTRAINT_TYPE` = 'FOREIGN KEY'"
		)->fetchAll(PDO::FETCH_NUM) as [$table, $key]) {
			$pdo->exec("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$key}`");
		}
		$gone = 987654;
		self::insertRow('webhooks', ['id' => 71, 'user_id' => $gone, 'url' => 'https://gone.example', 'secret' => 'x', 'created_at' => 1]);
		self::insertRow('webhook_deliveries', [
			'webhook_id' => 71, 'event_id' => str_repeat('a', 32), 'event' => 'upload', 'payload' => '{}', 'next_attempt_at' => 1, 'created_at' => 1,
		]);
		$this->insertFile('kept1');
		$this->insertCollection('coll1', 'Of nobody', $gone);
		self::insertRow('collection_files', ['collection_id' => 'coll1', 'file_id' => 'kept1']);
		Database::setSetting('schema_version', '53');
		Database::setSetting('schema_ready', '0');

		Database::migrate();

		foreach (['webhooks', 'webhook_deliveries', 'collections', 'collection_files'] as $table) {
			$this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM `' . Database::table($table) . '`')->fetchColumn(), $table);
		}
		$this->assertSame([], Database::schemaContractProblems());
		$this->truncate('files');
	}

	public function testAMissingTableOfTheFirstVersionIsReportedAndNotReplacedByAnEmptyOne(): void
	{
		$pdo = Database::getInstance();
		$events = Database::table('security_events');
		$pdo->exec("RENAME TABLE `{$events}` TO `{$events}_away`");
		try {
			Database::setSetting('schema_contract_checked_at', '0');
			try {
				Database::migrate();
				$this->fail('The missing table was not noticed.');
			} catch (RuntimeException $e) {
				$this->assertStringContainsString("table {$events} is missing", $e->getMessage());
			}
			$this->assertSame([], $pdo->query("SHOW TABLES LIKE '{$events}'")->fetchAll());
		} finally {
			$pdo->exec("RENAME TABLE `{$events}_away` TO `{$events}`");
		}
		Database::migrate();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
	}

	public function testVisitorsDoNotPayForTheDailyCheckWhileTheHousekeepingRuns(): void
	{
		$checked = static fn(): int => (int) Database::getSetting('schema_contract_checked_at');
		$beforeVisit = time() - Database::SCHEMA_RECHECK_SECONDS + 600;
		Database::setSetting('schema_contract_checked_at', (string) $beforeVisit);
		Database::migrate(false);
		$this->assertSame($beforeVisit, $checked(), 'a visit within a day checks nothing');

		require_once dirname(__DIR__, 2) . '/src/includes/Housekeeping.php';
		$result = Housekeeping::run(Database::getInstance());
		$this->assertSame('in order', $result['lines']['schema']);
		$this->assertEqualsWithDelta(time(), $checked(), 30, 'the housekeeping checks before the day is over');

		Database::setSetting('schema_contract_checked_at', (string) (time() - 3600));
		Housekeeping::run(Database::getInstance());
		$this->assertEqualsWithDelta(time() - 3600, $checked(), 30, 'and not at every run');

		Database::setSetting('schema_contract_checked_at', (string) (time() - Database::SCHEMA_RECHECK_SECONDS - 1));
		Database::migrate(false);
		$this->assertEqualsWithDelta(time(), $checked(), 30, 'without housekeeping a visit checks once a day');
	}

	public function testVersion46UpgradeCreatesIndexesLeasesAndCompletesJournal(): void
	{
		$pdo = Database::getInstance();
		$pdo->exec('ALTER TABLE `' . Database::table('files') . '` ADD INDEX `idx_user_id` (`user_id`)');
		$dropped = [
			'files' => [[], ['idx_user_uploaded_id']],
			'active_downloads' => [['instance_id', 'heartbeat_at'], []],
			'webhook_deliveries' => [['event_id', 'lease_owner', 'lease_until'], []],
			'notifications' => [['open_stack_key', 'dedupe_key'], ['uniq_open_stack', 'uniq_notification_dedupe']],
			'download_reservations' => [['state', 'bytes_sent', 'lease_until'], []],
			'download_tokens' => [['reservation_id', 'reserved_until', 'used_at'], []],
		];
		foreach ($dropped as $table => [$columns, $indexes]) {
			$name = Database::table($table);
			foreach ($indexes as $index) {
				$pdo->exec("ALTER TABLE `{$name}` DROP INDEX `{$index}`");
			}
			foreach ($columns as $column) {
				$pdo->exec("ALTER TABLE `{$name}` DROP COLUMN `{$column}`");
			}
		}
		foreach (['download_reservation_effects', 'traffic_daily'] as $table) {
			$pdo->exec('DROP TABLE `' . Database::table($table) . '`');
		}
		$pdo->exec('DELETE FROM `' . Database::table('migration_journal') . '` WHERE `version` > 46');
		$this->assertTrue(Database::setSetting('schema_version', '46'));
		$this->assertTrue(Database::setSetting('schema_ready', '0'));

		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		foreach (range(47, Database::CURRENT_SCHEMA_VERSION) as $version) {
			$this->assertStepCompleted($version);
		}
		$this->assertSame([], $pdo->query('SHOW INDEX FROM `' . Database::table('files') . "` WHERE `Key_name` = 'idx_user_id'")->fetchAll());
		$dropped['download_reservation_effects'] = [['effect_type', 'applied_at'], []];
		$dropped['traffic_daily'] = [['day', 'transfer_size'], []];
		foreach ($dropped as $table => [$columns, $indexes]) {
			$name = Database::table($table);
			$present = $pdo->query("SHOW COLUMNS FROM `{$name}`")->fetchAll(PDO::FETCH_COLUMN);
			$this->assertSame([], array_diff($columns, $present), $table);
			foreach ($indexes as $index) {
				$this->assertNotEmpty($pdo->query("SHOW INDEX FROM `{$name}` WHERE `Key_name` = '{$index}'")->fetchAll(), $index);
			}
		}
	}

	public function testRoutineRecheckNeitherFlipsReadinessNorQueuesOtherRequests(): void
	{
		$pdo = Database::getInstance();
		$journal = Database::table('migration_journal');
		$journalState = static fn(): array => $pdo->query(
			"SELECT `version`, `status`, `attempts` FROM `{$journal}` ORDER BY `version`"
		)->fetchAll(PDO::FETCH_NUM);
		Database::migrate();
		Database::invalidateSettingsCache();
		$before = $journalState();

		$other = new PDO(
			'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
			DB_USER,
			DB_PASS,
			[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
		);
		$lockName = 'filehost:recheck:' . sha1(DB_NAME . ':' . DB_PREFIX);
		$this->assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $other->quote($lockName) . ', 0)')->fetchColumn());
		$this->assertTrue(Database::setSetting('schema_contract_checked_at', '1'));
		Database::invalidateSettingsCache();

		$started = microtime(true);
		Database::migrate();
		$this->assertLessThan(2.0, microtime(true) - $started, 'nobody waits for the other worker');
		Database::invalidateSettingsCache();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$this->assertSame('1', (string) Database::getSetting('schema_contract_checked_at'), 'left to the lock holder');

		$other->query('SELECT RELEASE_LOCK(' . $other->quote($lockName) . ')');
		Database::migrate();
		Database::invalidateSettingsCache();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$this->assertGreaterThan(time() - 60, (int) Database::getSetting('schema_contract_checked_at'));
		$this->assertSame($before, $journalState(), 'a routine re-check journals nothing');
	}

	public function testAnIndexThatStoppedBeingUniqueIsNoticedAndRebuilt(): void
	{
		$pdo = Database::getInstance();
		foreach (['groups' => ['uniq_slug', 'slug'], 'remember_tokens' => ['uniq_remember_series', 'series']] as $name => [$index, $column]) {
			$table = Database::table($name);
			$pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$index}`, ADD INDEX `{$index}` (`{$column}`)");
			$this->assertStringContainsString("{$table}.{$index} is missing or malformed", implode("\n", Database::schemaContractProblems()));
			Database::setSetting('schema_contract_checked_at', '0');
			Database::migrate();
			$this->assertSame(0, (int) $pdo->query("SHOW INDEX FROM `{$table}` WHERE `Key_name` = '{$index}'")->fetch(PDO::FETCH_ASSOC)['Non_unique']);
		}
	}

	public function testAnIndexAForeignKeyNeedsIsRepairedInOneStatement(): void
	{
		$pdo = Database::getInstance();
		$files = Database::table('files');
		$pdo->exec("ALTER TABLE `{$files}` DROP INDEX `idx_user_uploaded_id`, ADD INDEX `idx_user_uploaded_id` (`user_id`)");
		Database::setSetting('schema_contract_checked_at', '0');
		Database::migrate();
		$this->assertSame([], Database::schemaContractProblems());
	}

	public function testPublishedVersionRepairsMissingHistoricalColumnWithoutDowngrade(): void
	{
		$pdo = Database::getInstance();
		$reservations = Database::table('upload_storage_reservations');
		$journal = Database::table('migration_journal');
		$before = $pdo->query(
			"SELECT `attempts` FROM `{$journal}` WHERE `version` = 44"
		)->fetchColumn();
		$pdo->exec("ALTER TABLE `{$reservations}` DROP COLUMN `created_at`");
		$this->assertTrue(Database::setSetting('schema_contract_checked_at', '0'));

		Database::migrate();
		Database::invalidateSettingsCache();

		$columns = $pdo->query(
			"SHOW COLUMNS FROM `{$reservations}`"
		)->fetchAll(PDO::FETCH_COLUMN);
		$this->assertContains('created_at', $columns);
		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$this->assertStepCompleted(44, (int) $before + 1);
	}

	public function testPublishedVersionRepairsOldTableAndAlterColumnContracts(): void
	{
		$pdo = Database::getInstance();
		$rateLimits = Database::table('rate_limits');
		$users = Database::table('users');
		$journal = Database::table('migration_journal');
		$before = [];
		foreach ([10, 16] as $step) {
			$stmt = $pdo->prepare(
				"SELECT `attempts` FROM `{$journal}` WHERE `version` = ?"
			);
			$stmt->execute([$step]);
			$before[$step] = (int) $stmt->fetchColumn();
		}
		$pdo->exec("DROP TABLE `{$rateLimits}`");
		$pdo->exec("ALTER TABLE `{$users}` DROP COLUMN `language`");
		$this->assertTrue(Database::setSetting('schema_contract_checked_at', '0'));

		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$this->assertSame(
			['bucket', 'window_start', 'hits'],
			$pdo->query("SHOW COLUMNS FROM `{$rateLimits}`")->fetchAll(PDO::FETCH_COLUMN)
		);
		$this->assertContains(
			'language',
			$pdo->query("SHOW COLUMNS FROM `{$users}`")->fetchAll(PDO::FETCH_COLUMN)
		);
		foreach ([10, 16] as $step) {
			$this->assertStepCompleted($step, $before[$step] + 1);
		}
	}

	public function testPublishedVersionRepairsColumnsAndIndexesInPartialHistoricalTables(): void
	{
		$pdo = Database::getInstance();
		$rateLimits = Database::table('rate_limits');
		$deliveries = Database::table('webhook_deliveries');
		$journal = Database::table('migration_journal');
		$before = [];
		foreach ([8, 10] as $step) {
			$stmt = $pdo->prepare(
				"SELECT `attempts` FROM `{$journal}` WHERE `version` = ?"
			);
			$stmt->execute([$step]);
			$before[$step] = (int) $stmt->fetchColumn();
		}

		$pdo->exec("ALTER TABLE `{$rateLimits}` DROP PRIMARY KEY");
		$pdo->exec("ALTER TABLE `{$rateLimits}` DROP INDEX `idx_window`");
		$pdo->exec("ALTER TABLE `{$rateLimits}` ADD INDEX `idx_window` (`bucket`)");
		$pdo->exec("ALTER TABLE `{$rateLimits}` DROP COLUMN `hits`");
		$pdo->exec("ALTER TABLE `{$deliveries}` DROP COLUMN `event`");
		$this->assertTrue(Database::setSetting('schema_contract_checked_at', '0'));

		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$this->assertContains(
			'hits',
			$pdo->query("SHOW COLUMNS FROM `{$rateLimits}`")->fetchAll(PDO::FETCH_COLUMN)
		);
		$this->assertContains(
			'event',
			$pdo->query("SHOW COLUMNS FROM `{$deliveries}`")->fetchAll(PDO::FETCH_COLUMN)
		);
		$rateIndex = $pdo->query(
			"SHOW INDEX FROM `{$rateLimits}` WHERE `Key_name` = 'idx_window'"
		)->fetchAll(PDO::FETCH_ASSOC);
		$this->assertNotEmpty($rateIndex);
		$this->assertSame('window_start', (string) $rateIndex[0]['Column_name']);
		$primary = $pdo->query(
			"SHOW INDEX FROM `{$rateLimits}` WHERE `Key_name` = 'PRIMARY'"
		)->fetchAll(PDO::FETCH_ASSOC);
		$this->assertNotEmpty($primary);
		$this->assertSame('bucket', (string) $primary[0]['Column_name']);

		foreach ([8, 10] as $step) {
			$this->assertStepCompleted($step, $before[$step] + 1);
		}
	}

	public function testVersion53ForwardRepairDoesNotCompleteALiveReservation(): void
	{
		$pdo = Database::getInstance();
		$tokens = Database::table('download_tokens');
		$reservations = Database::table('download_reservations');
		$reservationId = str_repeat('d', 32);
		$pdo->exec("ALTER TABLE `{$tokens}` DROP INDEX `idx_download_token_reservation`");
		$stmt = $pdo->prepare(
			"INSERT INTO `{$reservations}`
			 (`id`, `resource_type`, `resource_id`, `token_fingerprint`,
			  `active_download_id`, `user_id`, `ip_address`, `state`, `bytes_sent`,
			  `lease_until`, `created_at`, `started_at`, `finished_at`, `updated_at`)
			 VALUES (?, 'file', 'repair-live', ?, NULL, NULL, '203.0.113.90',
			  'started', 123, ?, ?, ?, NULL, ?)"
		);
		$now = time();
		$stmt->execute([
			$reservationId,
			str_repeat('e', 64),
			$now + 120,
			$now,
			$now,
			$now,
		]);
		$this->assertTrue(Database::setSetting('schema_contract_checked_at', '0'));

		try {
			Database::migrate();
			Database::invalidateSettingsCache();

			$this->assertSame(
				'started',
				$pdo->query(
					"SELECT `state` FROM `{$reservations}` "
					. "WHERE `id` = '{$reservationId}'"
				)->fetchColumn()
			);
			$indexQuery = $pdo->prepare(
				"SELECT `COLUMN_NAME` FROM information_schema.STATISTICS "
				. "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? "
				. "AND INDEX_NAME = 'idx_download_token_reservation' "
				. "ORDER BY `SEQ_IN_INDEX`"
			);
			$indexQuery->execute([$tokens]);
			$columns = $indexQuery->fetchAll(PDO::FETCH_COLUMN);
			$this->assertSame(['reservation_id', 'reserved_until'], $columns);
			$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		} finally {
			$pdo->prepare("DELETE FROM `{$reservations}` WHERE `id` = ?")
				->execute([$reservationId]);
		}
	}

	public function testVersion40ForwardRepairDoesNotHashCurrentCapabilitiesAgain(): void
	{
		$pdo = Database::getInstance();
		$users = Database::table('users');
		$recovery = Database::table('recovery_tokens');
		$username = 'migration-cap-' . bin2hex(random_bytes(4));
		$email = $username . '@example.test';
		$tokenHash = hash('sha256', 'already-hashed-capability');
		$now = time();
		$stmt = $pdo->prepare(
			"INSERT INTO `{$users}`
			 (`username`, `email`, `password_hash`, `created_at`, `activation_token`,
			  `activation_expires_at`)
			 VALUES (?, ?, ?, ?, ?, ?)"
		);
		$stmt->execute([
			$username,
			$email,
			self::USER_PASSWORD_HASH,
			$now,
			$tokenHash,
			$now + 900,
		]);
		$userId = (int) $pdo->lastInsertId();
		$pdo->exec("ALTER TABLE `{$recovery}` ADD INDEX `idx_recovery_user_repair` (`user_id`)");
		$pdo->exec("ALTER TABLE `{$recovery}` DROP INDEX `uniq_recovery_user`");
		$pdo->exec("ALTER TABLE `{$recovery}` ADD INDEX `uniq_recovery_user` (`user_id`)");
		$this->assertTrue(Database::setSetting('schema_contract_checked_at', '0'));

		try {
			Database::migrate();
			Database::invalidateSettingsCache();

			$stmt = $pdo->prepare(
				"SELECT `activation_token` FROM `{$users}` WHERE `id` = ?"
			);
			$stmt->execute([$userId]);
			$this->assertSame($tokenHash, $stmt->fetchColumn());
			$index = $pdo->query(
				"SHOW INDEX FROM `{$recovery}` WHERE `Key_name` = 'uniq_recovery_user'"
			)->fetchAll(PDO::FETCH_ASSOC);
			$this->assertNotEmpty($index);
			$this->assertSame('0', (string) $index[0]['Non_unique']);
			$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		} finally {
			$pdo->prepare("DELETE FROM `{$users}` WHERE `id` = ?")->execute([$userId]);
			$indexes = $pdo->query(
				"SHOW INDEX FROM `{$recovery}` "
				. "WHERE `Key_name` = 'idx_recovery_user_repair'"
			)->fetchAll(PDO::FETCH_ASSOC);
			if ($indexes !== []) {
				$pdo->exec(
					"ALTER TABLE `{$recovery}` DROP INDEX `idx_recovery_user_repair`"
				);
			}
		}
	}

	public function testVersion40DataTransformRollsBackWithVersionPublication(): void
	{
		$pdo = Database::getInstance();
		$users = Database::table('users');
		$journal = Database::table('migration_journal');
		$trigger = 'fh_test_fail_v40_journal_update';
		$username = 'migration-v40-' . bin2hex(random_bytes(4));
		$rawToken = str_repeat('a', 64);
		$now = time();
		$stmt = $pdo->prepare(
			"INSERT INTO `{$users}`
			 (`username`, `email`, `password_hash`, `created_at`, `activation_token`,
			  `activation_expires_at`)
			 VALUES (?, ?, ?, ?, ?, ?)"
		);
		$stmt->execute([
			$username,
			$username . '@example.test',
			self::USER_PASSWORD_HASH,
			$now,
			$rawToken,
			$now + 900,
		]);
		$userId = (int) $pdo->lastInsertId();
		$pdo->exec("DROP TRIGGER IF EXISTS `{$trigger}`");
		$pdo->prepare(
			"DELETE FROM `{$journal}` WHERE `version` >= 40"
		)->execute();
		$this->assertTrue(Database::setSetting('schema_version', '39'));
		$this->assertTrue(Database::setSetting('schema_ready', '0'));
		$pdo->exec(
			"CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON `{$journal}` "
			. "FOR EACH ROW SIGNAL SQLSTATE '45000' "
			. "SET MESSAGE_TEXT = 'injected v40 journal failure'"
		);

		try {
			try {
				Database::migrate();
				$this->fail('The injected journal failure must abort migration v40.');
			} catch (RuntimeException $e) {
				$this->assertStringContainsString(
					'injected v40 journal failure',
					strtolower($e->getMessage())
				);
				Database::invalidateSettingsCache();
				$this->assertSame('39', (string) Database::getSetting('schema_version'));
				$stmt = $pdo->prepare(
					"SELECT `activation_token` FROM `{$users}` WHERE `id` = ?"
				);
				$stmt->execute([$userId]);
				$this->assertSame($rawToken, $stmt->fetchColumn());
			}
		} finally {
			$pdo->exec("DROP TRIGGER IF EXISTS `{$trigger}`");
		}

		Database::migrate();
		Database::invalidateSettingsCache();
		$stmt = $pdo->prepare(
			"SELECT `activation_token` FROM `{$users}` WHERE `id` = ?"
		);
		$stmt->execute([$userId]);
		$this->assertSame(hash('sha256', $rawToken), $stmt->fetchColumn());
		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$pdo->prepare("DELETE FROM `{$users}` WHERE `id` = ?")->execute([$userId]);
	}

	public function testFutureSchemaVersionFailsClosedWithoutDowngrade(): void
	{
		$future = Database::CURRENT_SCHEMA_VERSION + 1;
		$this->assertTrue(Database::setSetting('schema_version', (string) $future));
		$this->assertTrue(Database::setSetting('schema_ready', '1'));

		try {
			Database::migrate();
			$this->fail('A future schema version must not be silently downgraded.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString(
				'unsupported schema version ' . $future,
				strtolower($e->getMessage())
			);
			Database::invalidateSettingsCache();
			$this->assertSame((string) $future, (string) Database::getSetting('schema_version'));
			$this->assertSame('0', (string) Database::getSetting('schema_ready'));
		} finally {
			$this->assertTrue(Database::setSetting(
				'schema_version',
				(string) Database::CURRENT_SCHEMA_VERSION
			));
			Database::migrate();
			Database::invalidateSettingsCache();
		}

		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
	}

	public function testLegacyMigrationFailureStopsVersionAndNextRunResumes(): void
	{
		$pdo = Database::getInstance();
		$reports = Database::table('reports');
		$blockedReports = $reports . '_migration_blocked';
		$journal = Database::table('migration_journal');
		$renamed = false;

		$pdo->exec("RENAME TABLE `{$reports}` TO `{$blockedReports}`");
		$renamed = true;
		$this->assertTrue(Database::setSetting('schema_version', '2'));
		$this->assertTrue(Database::setSetting('schema_ready', '1'));

		try {
			Database::migrate();
			$this->fail('A legacy migration error must stop before publishing the next version.');
		} catch (RuntimeException $e) {
			$this->assertStringContainsString('reports', strtolower($e->getMessage()));
			Database::invalidateSettingsCache();
			$this->assertSame('2', (string) Database::getSetting('schema_version'));
			$this->assertSame('0', (string) Database::getSetting('schema_ready'));

			$stmt = $pdo->prepare(
				"SELECT `status`, `attempts`, `last_error`
				 FROM `{$journal}` WHERE `version` = 3"
			);
			$stmt->execute();
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			$this->assertSame('failed', $row['status']);
			$this->assertGreaterThanOrEqual(1, (int) $row['attempts']);
			$this->assertStringContainsString('reports', strtolower((string) $row['last_error']));
		} finally {
			if ($renamed) {
				$pdo->exec("RENAME TABLE `{$blockedReports}` TO `{$reports}`");
			}
		}

		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$this->assertStepCompleted(3, 2);
	}

	public function testWebRequestsWaitBeforeRetryingAFailedStep(): void
	{
		$pdo = Database::getInstance();
		$reports = Database::table('reports');
		$blockedReports = $reports . '_migration_blocked';
		$journal = Database::table('migration_journal');
		$attempts = static function () use ($pdo, $journal): int {
			return (int) $pdo->query("SELECT `attempts` FROM `{$journal}` WHERE `version` = 3")->fetchColumn();
		};

		$pdo->exec("RENAME TABLE `{$reports}` TO `{$blockedReports}`");
		try {
			$this->assertTrue(Database::setSetting('schema_version', '2'));
			$this->assertTrue(Database::setSetting('schema_ready', '1'));
			try {
				Database::migrate(true);
				$this->fail('The migration must fail while its table is missing.');
			} catch (RuntimeException $e) {
				$this->assertNotInstanceOf(MigrationUnavailableException::class, $e);
			}
			$afterFailure = $attempts();

			try {
				Database::migrate(false);
				$this->fail('A web request must not re-run a step that just failed.');
			} catch (MigrationUnavailableException $e) {
				$this->assertStringContainsString('v3 failed', $e->getMessage());
				$this->assertStringContainsString('scripts/migrate.php', $e->getMessage());
			}
			$this->assertSame($afterFailure, $attempts());
			Database::invalidateSettingsCache();
			$this->assertSame('0', (string) Database::getSetting('schema_ready'));

			$pdo->exec("UPDATE `{$journal}` SET `finished_at` = `finished_at` - 301 WHERE `status` = 'failed'");
			try {
				Database::migrate(false);
				$this->fail('The table is still missing.');
			} catch (RuntimeException $e) {
				$this->assertNotInstanceOf(MigrationUnavailableException::class, $e);
			}
			$this->assertSame($afterFailure + 1, $attempts());
		} finally {
			$pdo->exec("RENAME TABLE `{$blockedReports}` TO `{$reports}`");
		}

		Database::migrate(true);
		Database::invalidateSettingsCache();
		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
	}

	public function testVersion54RepairsThePublishedPlanGroupDeletePolicy(): void
	{
		$pdo = Database::getInstance();
		$prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
		$constraintName = substr(
			'fk_' . substr(hash('sha256', $prefix), 0, 8) . '_plan_group',
			0,
			64
		);
		$plans = Database::table('plans');
		$groups = Database::table('groups');
		$journal = Database::table('migration_journal');

		$pdo->exec("ALTER TABLE `{$plans}` DROP FOREIGN KEY `{$constraintName}`");
		$pdo->exec(
			"ALTER TABLE `{$plans}`
			 ADD CONSTRAINT `{$constraintName}` FOREIGN KEY (`group_id`)
			 REFERENCES `{$groups}` (`id`) ON DELETE RESTRICT"
		);
		$pdo->prepare("DELETE FROM `{$journal}` WHERE `version` BETWEEN 55 AND 59")->execute();
		$this->assertTrue(Database::setSetting('schema_version', '54'));
		$this->assertTrue(Database::setSetting('schema_ready', '0'));

		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$stmt = $pdo->prepare(
			"SELECT `DELETE_RULE` FROM information_schema.REFERENTIAL_CONSTRAINTS
			 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?"
		);
		$stmt->execute([$constraintName]);
		$this->assertSame('SET NULL', $stmt->fetchColumn());
		$this->assertStepCompleted(55);
	}

	public function testAForeignKeyWithoutARuleIsAsGoodAsOneThatRestricts(): void
	{
		$pdo = Database::getInstance();
		$files = Database::table('files');
		$key = (string) $pdo->query(
			"SELECT `CONSTRAINT_NAME` FROM information_schema.REFERENTIAL_CONSTRAINTS
			 WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$files}' AND `CONSTRAINT_NAME` LIKE '%file_owner'"
		)->fetchColumn();
		$make = static function (string $rule) use ($pdo, $files, $key): void {
			$pdo->exec("ALTER TABLE `{$files}` DROP FOREIGN KEY `{$key}`");
			$pdo->exec("ALTER TABLE `{$files}` ADD CONSTRAINT `{$key}` FOREIGN KEY (`user_id`) REFERENCES `" . Database::table('users') . "` (`id`) {$rule}");
		};
		$make('ON DELETE NO ACTION');
		try {
			$this->assertSame([], Database::schemaContractProblems());
		} finally {
			$make('ON DELETE RESTRICT');
		}
	}

	public function testVersion56RepairsThePublishedMailRetentionIndex(): void
	{
		$pdo = Database::getInstance();
		$outbox = Database::table('mail_outbox');
		$journal = Database::table('migration_journal');
		$pdo->exec("ALTER TABLE `{$outbox}` DROP INDEX `idx_mail_outbox_sent`");
		$pdo->prepare("DELETE FROM `{$journal}` WHERE `version` = 57")->execute();
		$this->assertTrue(Database::setSetting('schema_version', '56'));
		$this->assertTrue(Database::setSetting('schema_ready', '0'));

		Database::migrate();
		Database::invalidateSettingsCache();

		$this->assertSame((string) Database::CURRENT_SCHEMA_VERSION, (string) Database::getSetting('schema_version'));
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
		$stmt = $pdo->prepare(
			"SELECT `COLUMN_NAME` FROM information_schema.STATISTICS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
			   AND INDEX_NAME = 'idx_mail_outbox_sent'
			 ORDER BY `SEQ_IN_INDEX`"
		);
		$stmt->execute([$outbox]);
		$this->assertSame(['status', 'sent_at'], $stmt->fetchAll(PDO::FETCH_COLUMN));
		$this->assertStepCompleted(57);
	}
}
