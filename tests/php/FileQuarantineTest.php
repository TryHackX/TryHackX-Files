<?php

final class FileQuarantineTest extends RepoTestCase
{
	private array $ids = [];

	private const FORMER = DATA_DIR . '/file-quarantine';
	private const PLACE = UPLOADS_DIR . '/.quarantine';

	protected function setUp(): void
	{
		$this->truncate('file_quarantine', 'file_deletion_queue', 'reports', 'collection_files', 'files');
		Database::setSetting('file_quarantine_days', '2');
		Database::invalidateSettingsCache();
	}

	protected function tearDown(): void
	{
		FileQuarantine::$onStage = null;
		Database::setSetting('file_quarantine_days', '0');
		Database::setSetting('file_quarantine_max_mb', '0');
		Database::invalidateSettingsCache();
		$this->removeTree(self::PLACE);
		$this->removeTree(self::FORMER);
		foreach ($this->ids as $id) {
			$this->removeTree(UPLOADS_DIR . '/' . $id);
			$this->removeTree(UPLOADS_DIR . '/' . $id . '.restore-partial');
			@unlink(DATA_DIR . '/thumbs/' . $id . '.jpg');
		}
	}

	/** @return array<string, array{0: bool}> */
	public static function ways(): array
	{
		return ['moved' => [false], 'copied to another volume' => [true]];
	}

	private function copying(bool $copy, string $failsAfter = ''): void
	{
		FileQuarantine::$onStage = static function (string $stage) use ($copy, $failsAfter): bool {
			if ($stage === $failsAfter) {
				throw new RuntimeException("Injected quarantine failure after {$stage}.");
			}
			return !$copy || $stage !== 'move';
		};
	}

	private function due(string $id): void
	{
		Database::getInstance()->prepare(
			"UPDATE `" . Database::table('file_deletion_queue') . "` SET `next_attempt_at` = 0 WHERE `file_id` = ?"
		)->execute([$id]);
	}

	private function fixture(string $suffix): string
	{
		$id = 'q_' . $suffix . '_' . substr(hash('sha256', uniqid('', true)), 0, 12);
		$this->ids[] = $id;
		$directory = UPLOADS_DIR . '/' . $id;
		mkdir($directory, 0777, true);
		file_put_contents($directory . '/payload.bin', 'recoverable-bytes');
		$this->insertFile($id, null, [
			'original_name' => 'payload.bin',
			'size' => 17,
			'downloads' => 7,
		]);
		return $id;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('ways')]
	public function testDeleteRestoreAndExplicitPurgeAreRecoverableAndIdempotent(bool $copy): void
	{
		$this->copying($copy);
		$id = $this->fixture('roundtrip');
		$thumbDir = DATA_DIR . '/thumbs';
		if (!is_dir($thumbDir)) {
			mkdir($thumbDir, 0777, true);
		}
		file_put_contents($thumbDir . '/' . $id . '.jpg', 'thumbnail');

		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		$this->assertNull(FileAccess::getFile($id));
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
		$row = FileQuarantine::find($id);
		$this->assertNotNull($row);
		$this->assertSame('quarantined', $row['state']);
		$this->assertSame('admin_delete', $row['reason']);
		$this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', (string) $row['checksum']);
		$this->assertFileExists(self::PLACE . '/' . $id . '/manifest.json');
		$this->assertFileExists(self::PLACE . '/' . $id . '/payload/payload.bin');

		$this->assertTrue(FileQuarantine::restore($id));
		$this->assertTrue(FileQuarantine::restore($id), 'A completed restore must be idempotent.');
		$file = FileAccess::getFile($id);
		$this->assertNotNull($file);
		$this->assertSame(7, $file['downloads']);
		$this->assertSame('recoverable-bytes', file_get_contents($file['path']));
		$this->assertFileExists(DATA_DIR . '/thumbs/' . $id . '.jpg');
		$this->assertSame('restored', FileQuarantine::find($id)['state']);

		$this->assertTrue(FileQuarantine::purge($id));
		$this->assertNull(FileQuarantine::find($id));
		$this->assertNotNull(FileAccess::getFile($id), 'Purging the audit bundle must not delete a restored live file.');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('captureFailureStages')]
	public function testCaptureRetriesAfterEveryPublicationBoundary(string $stage, bool $copy): void
	{
		$this->copying($copy);
		$id = $this->fixture($stage);
		$this->copying($copy, $stage);

		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		if ($copy) {
			$this->assertFileExists(
				UPLOADS_DIR . '/' . $id . '/payload.bin',
				'The live bytes must remain until quarantine publication succeeds.'
			);
		} else {
			$bundle = self::PLACE . '/' . $id;
			$this->assertTrue(
				is_file($bundle . '/payload/payload.bin') || is_file($bundle . '.partial/payload/payload.bin'),
				'The only copy is never lost.'
			);
		}
		$this->assertNotNull(FileQuarantine::find($id));
		$queue = Database::getInstance()->prepare(
			"SELECT `file_id` FROM `" . Database::table('file_deletion_queue') . "`
			 WHERE `file_id` = ?"
		);
		$queue->execute([$id]);
		$this->assertSame($id, $queue->fetchColumn());

		$this->copying($copy);
		$this->due($id);
		$result = FileDeletion::processDeletionQueue(1);
		$this->assertSame(1, $result['quarantined']);
		$this->assertSame(0, $result['failed']);
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
		$this->assertSame('quarantined', FileQuarantine::find($id)['state']);
		$this->assertTrue(FileQuarantine::restore($id));
		$this->assertSame('recoverable-bytes', file_get_contents(FileAccess::getFile($id)['path']));
	}

	public function testAFileIsMovedNotCopied(): void
	{
		$id = $this->fixture('inode');
		$this->assertNotNull(FileAccess::getFile($id), 'the manifest is written');
		$inode = fileinode(UPLOADS_DIR . '/' . $id . '/payload.bin');

		$this->assertTrue(FileDeletion::deleteFileAdmin($id));

		clearstatcache();
		$this->assertSame($inode, fileinode(self::PLACE . '/' . $id . '/payload/payload.bin'));
		$this->assertTrue(FileQuarantine::restore($id));
		clearstatcache();
		$this->assertSame($inode, fileinode(UPLOADS_DIR . '/' . $id . '/payload.bin'));
	}

	public function testACopyThatDiffersIsNotTrusted(): void
	{
		$id = $this->fixture('rot');
		$copy = self::PLACE . '/copy';
		mkdir($copy, 0700, true);
		file_put_contents($copy . '/payload.bin', 'recoverable-byteS');

		$compare = new ReflectionMethod(FileQuarantine::class, 'comparedHashes');
		$this->expectExceptionMessage('differs from the original');
		$compare->invoke(null, UPLOADS_DIR . '/' . $id, $copy);
	}

	public function testAnOriginalDamagedOnTheDiskIsKeptAsItIsWithARemark(): void
	{
		$this->copying(true);
		$id = $this->fixture('damaged');
		$this->assertNotNull(FileAccess::getFile($id), 'the manifest is written');
		file_put_contents(UPLOADS_DIR . '/' . $id . '/payload.bin', 'recoverable-byteS');

		$this->assertTrue(FileDeletion::deleteFileAdmin($id));

		$row = FileQuarantine::find($id);
		$this->assertSame('quarantined', $row['state']);
		$this->assertStringContainsString('did not match', (string) $row['last_error']);
		$this->assertTrue(FileQuarantine::restore($id));
		$this->assertSame('recoverable-byteS', file_get_contents(FileAccess::getFile($id)['path']));
	}

	public function testCopiesFromTheFormerPlaceStayUsable(): void
	{
		$ids = [];
		foreach (['old1', 'old2'] as $name) {
			$ids[] = $id = $this->fixture($name);
			$this->assertTrue(FileDeletion::deleteFileAdmin($id));
			@mkdir(self::FORMER, 0700, true);
			$this->assertTrue(rename(self::PLACE . '/' . $id, self::FORMER . '/' . $id));
		}

		$this->assertTrue(FileQuarantine::restore($ids[0]));
		$this->assertSame('recoverable-bytes', file_get_contents(FileAccess::getFile($ids[0])['path']));
		$this->assertTrue(FileQuarantine::purge($ids[1]));
		$this->assertDirectoryDoesNotExist(self::FORMER . '/' . $ids[1]);
	}

	public function testAFileDeletedAgainAfterARestoreIsCapturedAgain(): void
	{
		$id = $this->fixture('again');
		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		$this->assertTrue(FileQuarantine::restore($id));

		$this->assertTrue(FileDeletion::deleteFileAdmin($id));

		$this->assertSame('quarantined', FileQuarantine::find($id)['state']);
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
		$this->assertTrue(FileQuarantine::restore($id));
		$this->assertNotNull(FileAccess::getFile($id));
	}

	public function testARestoredFileIsNotDeletedAgainForItsAge(): void
	{
		$id = $this->fixture('aged');
		$files = Database::table('files');
		Database::getInstance()->exec("UPDATE `{$files}` SET `uploaded_at` = 1000, `retention_warned` = 5 WHERE `id` = '{$id}'");
		Database::setSetting('auto_delete_days', '10');
		try {
			$this->assertSame(1, Retention::deleteExpired());
			$this->assertTrue(FileQuarantine::restore($id));

			$this->assertSame(0, Retention::deleteExpired());
			$row = Database::getInstance()->query("SELECT * FROM `{$files}` WHERE `id` = '{$id}'")->fetch(PDO::FETCH_ASSOC);
			$this->assertSame([1000, null], [(int) $row['uploaded_at'], $row['retention_warned']]);
			$this->assertEqualsWithDelta(time(), (int) $row['retention_from'], 5);

			Database::getInstance()->exec("UPDATE `{$files}` SET `retention_from` = `retention_from` - 11 * 86400 WHERE `id` = '{$id}'");
			$this->assertSame(1, Retention::deleteExpired());
		} finally {
			Database::setSetting('auto_delete_days', '0');
		}
	}

	public function testAFileStillInItsPlaceIsRestoredAtOnce(): void
	{
		$id = $this->fixture('undo');
		$this->copying(true, 'copy');
		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		$this->assertSame('pending', FileQuarantine::find($id)['state']);
		$this->assertNull(FileAccess::getFile($id));

		$this->assertTrue(FileQuarantine::restore($id));

		$this->assertSame('recoverable-bytes', file_get_contents(FileAccess::getFile($id)['path']));
		$this->copying(true);
		$this->due($id);
		$this->assertSame(0, FileDeletion::processDeletionQueue(10)['processed']);
		$this->assertNotNull(FileAccess::getFile($id), 'the old job does not delete it after all');
	}

	public function testTheOldestCopiesGoWhenTheyTakeTooMuchSpace(): void
	{
		$ids = [];
		foreach ([300, 200, 100] as $age) {
			$ids[$age] = $this->fixture("cap{$age}");
			$this->assertTrue(FileDeletion::deleteFileAdmin($ids[$age]));
			Database::getInstance()->prepare(
				'UPDATE `' . Database::table('file_quarantine') . '` SET `created_at` = ?, `size` = 700000 WHERE `file_id` = ?'
			)->execute([time() - $age, $ids[$age]]);
		}

		$this->assertSame(['processed' => 0, 'purged' => 0, 'failed' => 0], FileQuarantine::purgeExpired(), 'no limit');
		Database::setSetting('file_quarantine_max_mb', '1');
		$this->assertSame(['processed' => 2, 'purged' => 2, 'failed' => 0], FileQuarantine::purgeExpired());

		$this->assertNull(FileQuarantine::find($ids[300]));
		$this->assertNull(FileQuarantine::find($ids[200]));
		$this->assertDirectoryExists(self::PLACE . '/' . $ids[100]);
	}

	public function testABrokenQuarantineFolderIsAFailureNotAnException(): void
	{
		$id = $this->fixture('broken');
		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		Database::getInstance()->exec('UPDATE `' . Database::table('file_quarantine') . '` SET `quarantine_until` = 0');
		$this->assertTrue(rename(self::PLACE, self::PLACE . '-away'));
		file_put_contents(self::PLACE, 'a file where the folder should be');

		$broken = FileQuarantine::purgeExpired();
		unlink(self::PLACE);
		rename(self::PLACE . '-away', self::PLACE);

		$this->assertSame(['processed' => 1, 'purged' => 0, 'failed' => 1], $broken);
		$this->assertStringContainsString('directory', (string) FileQuarantine::find($id)['last_error']);
		$this->assertSame(1, FileQuarantine::purgeExpired()['purged']);
	}

	public function testOnlyTheCleanupJobCopiesFilesIntoTheQuarantine(): void
	{
		$held = $this->fixture('held');
		$this->copying(true, 'copy');
		$this->assertTrue(FileDeletion::deleteFileAdmin($held));
		$this->copying(true);
		$this->assertSame('pending', FileQuarantine::find($held)['state']);
		$pdo = Database::getInstance();
		$queue = Database::table('file_deletion_queue');
		$pdo->prepare("UPDATE `{$queue}` SET `next_attempt_at` = 0, `created_at` = 1 WHERE `file_id` = ?")->execute([$held]);
		$plain = 'q_plain_' . substr(hash('sha256', uniqid('', true)), 0, 12);
		$this->ids[] = $plain;
		mkdir(UPLOADS_DIR . '/' . $plain, 0777, true);
		file_put_contents(UPLOADS_DIR . '/' . $plain . '/gone.bin', 'gone');
		$pdo->prepare(
			"INSERT INTO `{$queue}` (`file_id`, `attempts`, `next_attempt_at`, `last_error`, `created_at`) VALUES (?, 0, 0, NULL, 2)"
		)->execute([$plain]);

		$request = FileDeletion::processDeletionQueue(1, false);
		$this->assertSame(['processed' => 1, 'deleted' => 1, 'quarantined' => 0, 'failed' => 0], $request);
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $plain, 'the job behind it is not held up');
		$this->assertSame('pending', FileQuarantine::find($held)['state']);
		$this->assertDirectoryExists(UPLOADS_DIR . '/' . $held, 'nothing is removed before its copy exists');

		$cleanup = FileDeletion::processDeletionQueue(10);
		$this->assertSame(1, $cleanup['quarantined']);
		$this->assertSame('quarantined', FileQuarantine::find($held)['state']);
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $held);
	}

	public static function captureFailureStages(): array
	{
		return [
			['copy', false], ['manifest', false], ['publish', false],
			['copy', true], ['manifest', true], ['publish', true],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('restoreFailureStages')]
	public function testRestoreRollsBackAfterEveryPublicationBoundary(string $stage, bool $copy): void
	{
		$this->copying($copy);
		$id = $this->fixture($stage);
		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		$this->copying($copy, $stage);

		$this->assertFalse(FileQuarantine::restore($id));
		$this->assertNull(FileAccess::getFile($id));
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
		$this->assertSame('quarantined', FileQuarantine::find($id)['state']);

		$this->copying($copy);
		$this->assertTrue(FileQuarantine::restore($id));
		$this->assertNotNull(FileAccess::getFile($id));
	}

	public static function restoreFailureStages(): array
	{
		return [['restore_copy', false], ['restore_metadata', false], ['restore_copy', true], ['restore_metadata', true]];
	}

	public function testRestoreRefusesToOverwriteDifferentLiveBytes(): void
	{
		$id = $this->fixture('collision');
		$this->assertTrue(FileDeletion::deleteFileAdmin($id));

		mkdir(UPLOADS_DIR . '/' . $id, 0777, true);
		file_put_contents(UPLOADS_DIR . '/' . $id . '/different.bin', 'different');
		$this->assertFalse(FileQuarantine::restore($id));
		$this->assertNull(FileAccess::getFile($id));
		$this->assertSame(
			'different',
			file_get_contents(UPLOADS_DIR . '/' . $id . '/different.bin')
		);
	}

	public function testExpiryWorkerPermanentlyPurgesOnlyDueBundles(): void
	{
		$id = $this->fixture('expiry');
		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		Database::getInstance()->prepare(
			"UPDATE `" . Database::table('file_quarantine') . "`
			 SET `quarantine_until` = 0 WHERE `file_id` = ?"
		)->execute([$id]);

		$result = FileQuarantine::purgeExpired(10);
		$this->assertSame(
			['processed' => 1, 'purged' => 1, 'failed' => 0],
			$result
		);
		$this->assertNull(FileQuarantine::find($id));
		$this->assertDirectoryDoesNotExist(self::PLACE . '/' . $id);
	}

	public function testFileWhoseBytesAreGoneStillLeavesTheDeletionQueue(): void
	{
		$id = 'q_dead_' . substr(hash('sha256', uniqid('', true)), 0, 12);
		$this->ids[] = $id;
		$this->insertFile($id, null, ['original_name' => 'gone.bin', 'size' => 5]);

		$this->assertTrue(FileDeletion::deleteFileAdmin($id));
		$left = (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('file_deletion_queue') . "`"
		)->fetchColumn();
		$this->assertSame(0, $left, 'the job must complete instead of retrying for ever');
		$this->assertSame('quarantined', FileQuarantine::find($id)['state'] ?? null);

		$this->assertFalse(FileQuarantine::restore($id));
		$row = Database::getInstance()->prepare(
			"SELECT COUNT(*) FROM `" . Database::table('files') . "` WHERE `id` = ?"
		);
		$row->execute([$id]);
		$this->assertSame(0, (int) $row->fetchColumn());
	}

	/** @return array{0: int, 1: int, 2: string} */
	private function accountWithAFile(string $suffix): array
	{
		$ids = [];
		foreach (['q-owner-', 'q-user-'] as $prefix) {
			$ids[] = self::makeUser(['username' => $prefix . bin2hex(random_bytes(4))]);
		}
		$id = $this->fixture($suffix);
		Database::getInstance()->prepare(
			"UPDATE `" . Database::table('files') . "` SET `user_id` = ? WHERE `id` = ?"
		)->execute([$ids[1], $id]);
		return [$ids[0], $ids[1], $id];
	}

	public function testDeletingOnesOwnAccountBypassesQuarantine(): void
	{
		[, $userId, $id] = $this->accountWithAFile('self');
		$_SESSION['user_id'] = $userId;
		try {
			$this->assertTrue(AccountAdministration::delete($userId));
		} finally {
			unset($_SESSION['user_id']);
		}
		FileDeletion::processDeletionQueue(10);
		$this->assertNull(FileQuarantine::find($id));
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
	}

	public function testAccountDeletedByAnAdministratorIsQuarantined(): void
	{
		[$adminId, $userId, $id] = $this->accountWithAFile('admin');
		$_SESSION['user_id'] = $adminId;
		try {
			$this->assertTrue(AccountAdministration::delete($userId));
		} finally {
			unset($_SESSION['user_id']);
		}
		$result = FileDeletion::processDeletionQueue(10);
		$this->assertSame(1, $result['quarantined']);
		$this->assertSame(0, $result['deleted']);
		$row = FileQuarantine::find($id);
		$this->assertSame('quarantined', $row['state'] ?? null);
		$this->assertSame('account_delete', $row['reason']);
		$this->assertSame((string) $adminId, (string) $row['actor_id']);
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);

		$this->assertTrue(FileQuarantine::restore($id));
		$file = FileAccess::getFile($id);
		$this->assertNotNull($file);
		$this->assertSame('recoverable-bytes', file_get_contents($file['path']));
	}
}
