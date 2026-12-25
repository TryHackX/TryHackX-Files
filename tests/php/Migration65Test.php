<?php

final class Migration65Test extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('reports', 'collection_files', 'files');
	}

	private function upgradeFrom64(): void
	{
		Database::getInstance()->exec(
			'DELETE FROM `' . Database::table('migration_journal') . '` WHERE `version` >= 65'
		);
		Database::setSetting('schema_version', '64');
		Database::setSetting('schema_ready', '0');
		Database::migrate();
		Database::invalidateSettingsCache();
		$this->assertSame('1', (string) Database::getSetting('schema_ready'));
	}

	public function testTheSavedListOfBlockedExtensionsLearnsTheNewOnesOnce(): void
	{
		$original = (string) Database::getSetting('blocked_extensions', '');
		try {
			Database::setSetting('blocked_extensions', 'php, .EXE,html,htm,xhtml,svg,shtml,xml,abc');
			$this->upgradeFrom64();
			$this->assertSame(
				'php,exe,html,htm,xhtml,svg,shtml,xml,abc,svgz,scr,com,pif,msi,lnk,hta,vbs,ps1',
				Database::getSetting('blocked_extensions')
			);

			$chosen = 'php,html,htm,xhtml,svg,svgz,shtml,xml';
			Database::setSetting('blocked_extensions', $chosen);
			Database::setSetting('schema_contract_checked_at', '0');
			Database::migrate();
			$this->assertSame($chosen, Database::getSetting('blocked_extensions'), 'a later choice of the operator stays');
		} finally {
			Database::setSetting('blocked_extensions', $original);
		}
	}

	public function testTheTrashOfAnOlderVersionGetsNamesAndOwners(): void
	{
		$this->truncate('file_quarantine');
		$pdo = Database::getInstance();
		$table = Database::table('file_quarantine');
		$pdo->exec("ALTER TABLE `{$table}` DROP INDEX `idx_quarantine_owner`, DROP COLUMN `owner_id`, DROP COLUMN `file_name`, DROP COLUMN `restore_requested_at`");
		$pdo->exec('ALTER TABLE `' . Database::table('files') . '` DROP INDEX `idx_files_sha256`, DROP COLUMN `sha256`');
		$pdo->exec('DROP TABLE `' . Database::table('blocked_hashes') . '`');
		foreach (['mine' => ['original_name' => 'zażółć.txt', 'user_id' => 7], 'guest' => ['original_name' => 'b.txt', 'user_id' => null], 'odd' => null] as $id => $file) {
			$this->insertRow('file_quarantine', [
				'file_id' => $id, 'manifest_json' => json_encode(['file' => $file]), 'reason' => 'owner_delete', 'actor_type' => 'user',
				'state' => 'quarantined', 'quarantine_until' => 1, 'created_at' => 1, 'updated_at' => 1,
			]);
		}
		$this->upgradeFrom64();
		$rows = $pdo->query("SELECT `file_id`, `file_name`, `owner_id` FROM `{$table}` ORDER BY `file_id`")->fetchAll(PDO::FETCH_NUM);
		$this->assertEquals([['guest', 'b.txt', null], ['mine', 'zażółć.txt', 7], ['odd', 'odd', null]], $rows);
		$this->assertFalse(BlockedFiles::has(str_repeat('a', 64)));
		$this->truncate('file_quarantine');
	}

	/** @return array<string, array{0: ?string, 1: int, 2: string}> */
	public static function quarantineBefore(): array
	{
		return [
			'off, the housekeeping works' => ['0', 3600, '14'],
			'off, no housekeeping to remove old copies' => ['0', 5 * 86400, '0'],
			'chosen by the operator' => ['30', 3600, '30'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('quarantineBefore')]
	public function testDeletedFilesAreKeptWhereOldCopiesGetRemoved(string $days, int $sinceLastRun, string $expected): void
	{
		$before = [];
		foreach (['file_quarantine_days', 'cron_last_run', 'min_free_disk_mb', 'guest_daily_upload_mb', 'file_quarantine_max_mb'] as $key) {
			$before[$key] = (string) Database::getSetting($key, '');
		}
		try {
			Database::setSetting('file_quarantine_days', $days);
			Database::setSetting('cron_last_run', (string) (time() - $sinceLastRun));
			Database::setSetting('guest_daily_upload_mb', '7');
			Database::getInstance()->exec(
				'DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` IN ('min_free_disk_mb', 'file_quarantine_max_mb')"
			);
			$this->upgradeFrom64();

			$this->assertSame($expected, Database::getSetting('file_quarantine_days'));
			$this->assertSame((string) filehostDefaultFreeDiskMb(UPLOADS_DIR), Database::getSetting('min_free_disk_mb'));
			$this->assertSame('10240', Database::getSetting('file_quarantine_max_mb'));
			$this->assertSame('7', Database::getSetting('guest_daily_upload_mb'), 'what was chosen already stays');
		} finally {
			foreach ($before as $key => $value) {
				Database::setSetting($key, $value);
			}
		}
	}

	public function testASmallDiskKeepsATenthFree(): void
	{
		$tenth = (int) (disk_total_space(UPLOADS_DIR) / 1048576 / 10);
		$this->assertSame(min(5120, $tenth), filehostDefaultFreeDiskMb(UPLOADS_DIR));
		$this->assertSame(5120, filehostDefaultFreeDiskMb(UPLOADS_DIR . '/not-here'));
	}

	public function testTheLastUseOfOldFilesComesFromTheTransferLog(): void
	{
		$this->truncate('traffic_logs');
		$old = time() - 90 * 86400;
		$this->insertFile('logged1', null, ['uploaded_at' => $old, 'downloads' => 2]);
		$this->insertFile('counted1', null, ['uploaded_at' => $old, 'downloads' => 50]);
		$this->insertFile('unused1', null, ['uploaded_at' => $old]);
		$this->insertTraffic('x', 1, 'download', 'logged1', null, $old + 100);
		$this->insertTraffic('x', 1, 'download', 'logged1', null, $old + 200);
		$this->insertTraffic('x', 1, 'upload', 'unused1', null, $old);

		$this->upgradeFrom64();

		$used = Database::getInstance()
			->query('SELECT `id`, `last_download_at` FROM `' . Database::table('files') . '`')
			->fetchAll(PDO::FETCH_KEY_PAIR);
		$this->assertSame($old + 200, (int) $used['logged1']);
		$this->assertEqualsWithDelta(time(), (int) $used['counted1'], 120, 'downloaded before the log begins: not idle today');
		$this->assertNull($used['unused1']);
	}

	public function testArchivesStoredAsPicturesAndFilmsGetTheirOwnType(): void
	{
		foreach ([
			'gz' => ['Photo.JPG.GZ', 'image/jpeg'],
			'tgz' => ['backup.tgz', 'application/x-tar'],
			'svgz' => ['logo.svgz', 'image/svg+xml'],
			'bz2' => ['report.pdf.bz2', 'application/pdf'],
			'xz' => ['film.mp4.xz', 'video/mp4'],
			'jpg' => ['photo.gz.jpg', 'image/jpeg'],
		] as $id => [$name, $type]) {
			$this->insertFile($id, null, ['original_name' => $name, 'mime_type' => $type]);
		}

		$this->upgradeFrom64();

		$types = Database::getInstance()
			->query('SELECT `id`, `mime_type` FROM `' . Database::table('files') . '`')
			->fetchAll(PDO::FETCH_KEY_PAIR);
		$this->assertEquals([
			'gz' => 'application/gzip',
			'tgz' => 'application/gzip',
			'svgz' => 'application/gzip',
			'bz2' => 'application/x-bzip2',
			'xz' => 'application/x-xz',
			'jpg' => 'image/jpeg',
		], $types);
	}
}
