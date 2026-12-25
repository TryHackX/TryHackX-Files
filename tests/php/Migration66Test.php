<?php

final class Migration66Test extends RepoTestCase
{
	private function upgradeFrom65(): void
	{
		Database::getInstance()->exec('DELETE FROM `' . Database::table('migration_journal') . '` WHERE `version` >= 66');
		Database::setSetting('schema_version', '65');
		Database::setSetting('schema_ready', '0');
		Database::migrate();
		Database::invalidateSettingsCache();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
	}

	public function testReportsOfTheFormerVersionLearnToOutliveTheirFile(): void
	{
		$this->truncate('reports', 'files', 'users');
		$pdo = Database::getInstance();
		$reports = Database::table('reports');
		$key = (string) $pdo->query(
			"SELECT `CONSTRAINT_NAME` FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$reports}'"
		)->fetchColumn();
		$user = self::makeUser();
		$this->insertFile('reported', $user, ['original_name' => 'reported.txt']);
		self::insertRow('reports', [
			'file_id' => 'reported', 'reporter_name' => 'x', 'reporter_email' => 'r@example.test', 'report_title' => 'x', 'ip_address' => 'x', 'created_at' => time(),
		]);
		$pdo->exec("ALTER TABLE `{$reports}` DROP FOREIGN KEY `{$key}`");
		$pdo->exec("ALTER TABLE `{$reports}` DROP COLUMN `file_name`, DROP COLUMN `file_owner_id`, DROP INDEX `idx_report_status`, DROP COLUMN `status`,
			DROP COLUMN `resolved_at`, DROP COLUMN `resolved_by`, DROP COLUMN `resolved_name`, DROP COLUMN `resolution_note`, MODIFY `file_id` VARCHAR(32) NOT NULL");
		$pdo->exec("ALTER TABLE `{$reports}` ADD CONSTRAINT `{$key}` FOREIGN KEY (`file_id`) REFERENCES `" . Database::table('files') . '` (`id`) ON DELETE CASCADE');

		$this->upgradeFrom65();
		$this->upgradeFrom65();
		$this->assertTrue(FileDeletion::deleteFileAdmin('reported'));
		$row = $pdo->query("SELECT * FROM `{$reports}`")->fetch(PDO::FETCH_ASSOC);
		$this->assertSame(
			[null, 'reported.txt', $user, 'open'],
			[$row['file_id'], $row['file_name'], (int) $row['file_owner_id'], $row['status']]
		);
	}

	public function testMessagesSentBeforeTheUpgradeLoseTheirBodyAndWaitingOnesKeepIt(): void
	{
		$this->truncate('mail_outbox');
		foreach (['sent', 'pending', 'dead'] as $status) {
			self::insertRow('mail_outbox', [
				'idempotency_key' => hash('sha256', $status), 'content_hash' => hash('sha256', $status), 'to_email' => 'person@example.test',
				'from_email' => 'noreply@example.test', 'subject' => 'S', 'subject_header' => 'S', 'headers' => 'H', 'html_body' => 'a link',
				'status' => $status, 'next_attempt_at' => 0, 'created_at' => time(), 'updated_at' => time(),
			]);
		}
		for ($run = 0; $run < 2; $run++) {
			$this->upgradeFrom65();
			$this->assertSame(
				['dead' => 'a link', 'pending' => 'a link', 'sent' => ''],
				Database::getInstance()->query(
					'SELECT `status`, `html_body` FROM `' . Database::table('mail_outbox') . '` ORDER BY `status`'
				)->fetchAll(PDO::FETCH_KEY_PAIR)
			);
		}
	}
	public function testDevicesRememberedBeforeTheUpgradeAreKnownAfterIt(): void
	{
		$this->truncate('remember_tokens', 'sign_ins', 'users');
		$user = self::makeUser();
		Database::setSetting('login_remember_enabled', '1');
		$agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:143.0) Gecko/20100101 Firefox/143.0';
		$this->assertNotSame('', RememberTokenRepository::issue($user, 86400, '203.0.113.9', $agent));
		$pdo = Database::getInstance();
		$pdo->exec('DROP TABLE `' . Database::table('sign_ins') . '`');
		$pdo->exec('ALTER TABLE `' . Database::table('remember_tokens') . '` DROP COLUMN `sign_in_id`');
		$this->upgradeFrom65();
		$this->upgradeFrom65();
		$devices = SignInRepository::active($user, 0);
		$this->assertCount(1, $devices);
		$this->assertSame(['Firefox, Windows', '203.0.113.9'], [$devices[0]['name'], $devices[0]['ip']]);
		$this->assertGreaterThan(time(), $devices[0]['until']);
	}
	public function testASignInWithoutItsAccountDoesNotStopTheUpgrade(): void
	{
		$this->truncate('sign_ins', 'users');
		$pdo = Database::getInstance();
		$signIns = Database::table('sign_ins');
		$key = (string) $pdo->query(
			"SELECT `CONSTRAINT_NAME` FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$signIns}'"
		)->fetchColumn();
		$pdo->exec("ALTER TABLE `{$signIns}` DROP FOREIGN KEY `{$key}`");
		$kept = self::makeUser();
		foreach ([$kept, 4711] as $user) {
			self::insertRow('sign_ins', ['user_id' => $user, 'browser' => 'x', 'network' => '', 'created_at' => time(), 'last_seen_at' => time()]);
		}
		$this->upgradeFrom65();
		$this->assertSame([$kept], array_map('intval', $pdo->query("SELECT `user_id` FROM `{$signIns}`")->fetchAll(PDO::FETCH_COLUMN)));
	}
}
