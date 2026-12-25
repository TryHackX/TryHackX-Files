<?php

final class HousekeepingTest extends RepoTestCase
{
	private const DAY = 86400;

	protected function setUp(): void
	{
		self::truncate(
			'ads', 'ad_file_deletion_queue', 'active_uploads', 'file_deletion_queue', 'file_quarantine', 'files',
			'mail_outbox', 'notifications', 'payments', 'reports', 'traffic_daily', 'traffic_logs', 'upload_tokens',
			'users', 'collection_files'
		);
		foreach ([
			'app_name' => 'Moja Strona', 'default_language' => 'pl', 'email_from' => 'noreply@example.test', 'cron_last_run' => '0', 'cron_last_attempt' => '0',
			'cron_last_error' => 'old', 'auto_delete_days' => '0', 'storage_enforce' => '1',
			'storage_grace_days' => '15', 'thumbs_swept_at' => '0', 'file_quarantine_max_mb' => '0',
		] as $key => $value) {
			Database::setSetting($key, $value);
		}
		foreach ([TEST_HTTP_DATA, TEST_HTTP_UPLOADS, TEST_HTTP_DATA . '/thumbs'] as $folder) {
			is_dir($folder) || mkdir($folder, 0700, true);
		}
	}

	protected function tearDown(): void
	{
		Database::setSetting('auto_delete_days', '0');
		Database::setSetting('app_name', 'FileHostTest');
		Database::invalidateSettingsCache();
		applyTestNotificationDefaults();
		foreach ([TEST_HTTP_DATA, TEST_HTTP_UPLOADS] as $folder) {
			self::removeTree($folder);
		}
	}

	/** @return array{0: int, 1: string} */
	private function cleanup(): array
	{
		return self::runScript('cleanup.php', [], ['FILEHOST_CANONICAL_URL' => 'https://pliki.example.test/dysk/']);
	}

	/** @return list<string> */
	private function column(string $table, string $column): array
	{
		return array_map('strval', Database::getInstance()->query(
			'SELECT `' . $column . '` FROM `' . Database::table($table) . "` ORDER BY `{$column}`"
		)->fetchAll(PDO::FETCH_COLUMN));
	}

	private function stored(string $id, ?int $owner = null, array $overrides = []): void
	{
		mkdir(TEST_HTTP_UPLOADS . '/' . $id);
		file_put_contents(TEST_HTTP_UPLOADS . '/' . $id . '/test.bin', str_repeat('x', 123));
		$this->insertFile($id, $owner, $overrides);
	}

	public function testDuringMaintenanceNoFileGoes(): void
	{
		Database::setSetting('auto_delete_days', '10');
		$this->stored('ancient', null, ['uploaded_at' => time() - 90 * self::DAY]);
		Database::setSetting('maintenance_mode', '1');
		try {
			[$code, $output] = $this->cleanup();
			$this->assertSame(0, $code, $output);
			$this->assertStringContainsString('skipped, maintenance mode is on', $output);
			$this->assertSame(['ancient'], $this->column('files', 'id'));
		} finally {
			Database::setSetting('maintenance_mode', '0');
		}
		$this->cleanup();
		$this->assertSame([], $this->column('files', 'id'));
	}

	public function testEveryStageRemovesOnlyWhatIsOld(): void
	{
		$now = time();
		$owner = self::makeUser(['username' => 'owner']);
		$pdo = Database::getInstance();
		foreach (['released' => $now - 5, 'still' => $now + self::DAY, 'forgood' => null] as $name => $until) {
			self::makeUser(['username' => $name, 'is_active' => 0, 'banned_at' => 1, 'banned_until' => $until]);
		}

		self::insertRow('upload_tokens', ['token' => 'old', 'ip_address' => 'x', 'created_at' => $now - 9 * self::DAY]);
		self::insertRow('upload_tokens', ['token' => 'new', 'ip_address' => 'x', 'created_at' => $now]);
		mkdir(TEST_HTTP_UPLOADS . '/deleted1');
		file_put_contents(TEST_HTTP_UPLOADS . '/deleted1/a.bin', 'x');
		self::insertRow('file_deletion_queue', ['file_id' => 'deleted1', 'created_at' => $now]);
		foreach (['trash1' => $now - 1, 'trash2' => $now + self::DAY] as $id => $until) {
			mkdir(TEST_HTTP_UPLOADS . '/.quarantine/' . $id . '/payload', 0700, true);
			self::insertRow('file_quarantine', [
				'file_id' => $id, 'manifest_json' => '{}', 'reason' => 'x', 'actor_type' => 'x', 'state' => 'quarantined',
				'quarantine_until' => $until, 'created_at' => $now, 'updated_at' => $now,
			]);
		}
		Database::setSetting('auto_delete_days', '10');
		$this->stored('kept1', null, ['uploaded_at' => $now - 2 * self::DAY]);
		$this->stored('stale1', null, ['uploaded_at' => $now - 11 * self::DAY]);
		self::insertRow('ads', [
			'name' => 'ended', 'type' => 'image', 'zone' => 'home_top', 'status' => 'active', 'owner_id' => $owner,
			'created_at' => 1, 'updated_at' => 1, 'starts_at' => 1, 'ends_at' => $now - 5,
		]);
		self::insertRow('ads', [
			'name' => 'running', 'type' => 'image', 'zone' => 'home_top', 'status' => 'active', 'owner_id' => $owner,
			'created_at' => 1, 'updated_at' => 1, 'starts_at' => 1, 'ends_at' => $now + 90 * self::DAY,
		]);
		self::insertRow('ads', [
			'name' => 'long gone', 'type' => 'image', 'zone' => 'home_top', 'status' => 'expired', 'owner_id' => $owner,
			'created_at' => 1, 'updated_at' => 1, 'starts_at' => 1, 'ends_at' => $now - 60 * self::DAY,
		]);
		foreach (['old' => $now - 400 * self::DAY, 'new' => $now] as $subject => $at) {
			self::insertRow('notifications', [
				'user_id' => $owner, 'type' => 'file.downloaded', 'group_key' => $subject, 'subject' => $subject,
				'link' => '', 'created_at' => $at, 'updated_at' => $at, 'read_at' => $at,
			]);
			$this->insertTraffic('203.0.113.9', 5, 'download', null, null, $at);
			self::insertRow('active_uploads', [
				'ip_address' => $subject, 'filename' => 'a', 'started_at' => $at, 'updated_at' => $at,
			]);
		}
		file_put_contents(TEST_HTTP_DATA . '/thumbs/kept1.jpg', 'x');

		[$code, $output] = $this->cleanup();

		$this->assertSame(0, $code, $output);
		$this->assertSame(
			['forgood' => 0, 'owner' => 1, 'released' => 1, 'still' => 0],
			$pdo->query('SELECT `username`, `is_active` FROM `' . Database::table('users') . '` ORDER BY `username`')->fetchAll(PDO::FETCH_KEY_PAIR)
		);
		$this->assertSame(['new'], $this->column('upload_tokens', 'token'));
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/deleted1');
		$this->assertSame(['trash2'], $this->column('file_quarantine', 'file_id'));
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/.quarantine/trash1');
		$this->assertSame(['kept1'], $this->column('files', 'id'));
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/stale1');
		$this->assertSame(
			['ended' => 'expired', 'running' => 'active'],
			$pdo->query('SELECT `name`, `status` FROM `' . Database::table('ads') . '` ORDER BY `name`')->fetchAll(PDO::FETCH_KEY_PAIR)
		);
		$this->assertNotContains('old', $this->column('notifications', 'subject'));
		$this->assertContains('new', $this->column('notifications', 'subject'));
		$this->assertCount(1, $this->column('traffic_logs', 'id'));
		$this->assertCount(1, $this->column('traffic_daily', 'day'));
		$this->assertSame(['new'], $this->column('active_uploads', 'ip_address'));
		$this->assertFileExists(TEST_HTTP_DATA . '/thumbs/kept1.jpg');
		$this->assertEqualsWithDelta($now, (int) Database::getSetting('thumbs_swept_at'), 60);
		$this->assertSame('', Database::getSetting('cron_last_error'));
		$this->assertEqualsWithDelta($now, (int) Database::getSetting('cron_last_run'), 60);
		$this->assertStringContainsString('cleanup: done in', $output);
	}

	public function testOneBrokenStageDoesNotStopTheOthersAndIsReported(): void
	{
		self::insertRow('file_quarantine', [
			'file_id' => 'trash1', 'manifest_json' => '{}', 'reason' => 'x', 'actor_type' => 'x', 'state' => 'quarantined',
			'quarantine_until' => 1, 'created_at' => 1, 'updated_at' => 1,
		]);
		file_put_contents(TEST_HTTP_UPLOADS . '/.quarantine', 'a file where the folder should be');

		[$code, $output] = $this->cleanup();

		$this->assertSame(1, $code, $output);
		foreach (['storage: checked=', 'retention: expired_files=', 'warnings: files_warned=', 'payments: checked='] as $line) {
			$this->assertStringContainsString($line, $output);
		}
		$this->assertStringContainsString('FAILED (file_quarantine)', $output);
		$this->assertStringStartsWith('file_quarantine: 1 of 1', (string) Database::getSetting('cron_last_error'));
		$this->assertSame('0', Database::getSetting('cron_last_run'));
		$this->assertEqualsWithDelta(time(), (int) Database::getSetting('cron_last_attempt'), 60);

		unlink(TEST_HTTP_UPLOADS . '/.quarantine');
		[$code, $output] = $this->cleanup();
		$this->assertSame(0, $code, $output);
		$this->assertSame('', Database::getSetting('cron_last_error'));
		$this->assertSame([], $this->column('file_quarantine', 'file_id'));
	}

	public function testNothingIsDeletedWhileTheDiskWithTheFilesIsAway(): void
	{
		Database::setSetting('auto_delete_days', '10');
		$this->insertFile('aged1', null, ['uploaded_at' => time() - 90 * self::DAY]);
		self::insertRow('file_deletion_queue', ['file_id' => 'deleted1', 'created_at' => 1]);

		[$code, $output] = $this->cleanup();

		$this->assertSame(1, $code, $output);
		$this->assertStringContainsString('retention: skipped', $output);
		$this->assertStringContainsString('payments: checked=0', $output);
		$this->assertSame(['aged1'], $this->column('files', 'id'));
		$this->assertSame(['deleted1'], $this->column('file_deletion_queue', 'file_id'));
		$this->assertStringStartsWith('uploads_folder: the stored files are not in', (string) Database::getSetting('cron_last_error'));

		mkdir(TEST_HTTP_UPLOADS . '/aged1');
		[$code, $output] = $this->cleanup();
		$this->assertSame(0, $code, $output);
		$this->assertSame([], $this->column('files', 'id'));
	}

	public function testWarningMailsNameTheSiteAndLinkToIt(): void
	{
		$map = [];
		foreach (Notifications::TYPES as $type => $_meta) {
			$map[$type] = ['enabled' => true, 'app' => true, 'mail' => true];
		}
		Notifications::saveDefaults($map);
		$owner = self::makeUser(['username' => 'mailed', 'language' => 'pl', 'storage_limit' => 100]);
		Database::setSetting('auto_delete_days', '10');
		$this->stored('soon1', $owner, ['uploaded_at' => time() - 9 * self::DAY]);

		[$code, $output] = $this->cleanup();

		$this->assertSame(0, $code, $output);
		$mails = Database::getInstance()->query(
			'SELECT `subject`, `html_body` FROM `' . Database::table('mail_outbox') . '`'
		)->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(2, $mails, 'the full account and the file about to go');
		foreach ($mails as $mail) {
			$this->assertStringStartsWith('Moja Strona', $mail['subject']);
			$this->assertStringContainsString('https://pliki.example.test/dysk/panel.php?tab=myfiles', $mail['html_body']);
			$this->assertStringNotContainsString('TryHackX Files', $mail['html_body']);
		}
	}
}
