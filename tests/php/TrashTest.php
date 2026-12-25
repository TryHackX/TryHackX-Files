<?php

final class TrashTest extends RepoTestCase
{
	private const FORMER = DATA_DIR . '/file-quarantine';
	private int $userId;
	private int $staffId;

	protected function setUp(): void
	{
		$this->truncate('file_quarantine', 'file_deletion_queue', 'upload_storage_reservations', 'collection_files', 'files', 'users');
		Database::setSetting('file_quarantine_days', '5');
		$this->userId = $this->makeUser(['username' => 'owner']);
		$this->staffId = $this->makeUser(['username' => 'keeper', 'role' => 'admin']);
	}

	protected function tearDown(): void
	{
		foreach (['file_quarantine_days', 'min_free_disk_mb', 'trash_for_users'] as $key) {
			Database::getInstance()->prepare('DELETE FROM `' . Database::table('settings') . '` WHERE `setting_key` = ?')->execute([$key]);
		}
		Database::setSetting('file_quarantine_days', '0');
		foreach ([UPLOADS_DIR . '/' . FileQuarantine::FOLDER, self::FORMER, ...glob(UPLOADS_DIR . '/trash_*')] as $folder) {
			$this->removeTree($folder);
		}
	}

	/** @param array<string, mixed> $columns */
	private function stored(string $id, ?int $owner, array $columns = []): string
	{
		mkdir(UPLOADS_DIR . '/' . $id, 0777, true);
		file_put_contents(UPLOADS_DIR . '/' . $id . '/a.txt', 'content');
		$this->insertFile($id, $owner, $columns + ['original_name' => 'a.txt', 'size' => 7]);
		return $id;
	}

	/** @return list<string> */
	private function listed(?int $owner, string $search = ''): array
	{
		return array_column(FileQuarantine::trash($owner, $search)['rows'], 'file_id');
	}

	private function row(string $id, string $assignment): void
	{
		Database::getInstance()->prepare('UPDATE `' . Database::table('file_quarantine') . "` SET {$assignment} WHERE `file_id` = ?")->execute([$id]);
	}

	public function testAnAccountSeesOnlyWhatItDeletedItself(): void
	{
		$other = $this->makeUser(['username' => 'other']);
		foreach (['mine' => $this->userId, 'all' => $this->userId, 'staff' => $this->userId, 'reported' => $this->userId, 'foreign' => $other, 'guest' => null] as $name => $owner) {
			$this->stored('trash_' . $name, $owner, ['original_name' => $name . '.txt']);
		}
		FileDeletion::deleteOwned('trash_mine', $this->userId);
		FileDeletion::deleteFileIds(['trash_all'], $this->userId, 'owner_delete_all', 'user', (string) $this->userId);
		FileDeletion::deleteFileAdmin('trash_staff', $this->staffId);
		FileDeletion::deleteFileAdmin('trash_reported', $this->staffId, 'report_delete');
		FileDeletion::deleteOwned('trash_foreign', $other);
		FileDeletion::deleteAuthorisedFile('trash_guest', 'delete_link', 'capability');

		$this->assertEqualsCanonicalizing(['trash_mine', 'trash_all'], $this->listed($this->userId));
		$this->assertCount(6, $this->listed(null));
		$this->assertSame(['trash_staff'], $this->listed(null, 'staff.t'));
		$this->assertCount(4, $this->listed(null, 'owner'), 'the name of the owner');
		$this->assertSame([], $this->listed($this->userId, 'staff'));
		$found = FileQuarantine::trash(null, 'staff.txt');
		$this->assertSame(['owner', 'keeper', 'admin_delete', 1, 7], [
			$found['rows'][0]['owner_name'], $found['rows'][0]['actor_name'], $found['rows'][0]['reason'], $found['total'], $found['bytes'],
		]);
		$this->assertSame([['id' => 'trash_mine', 'name' => 'mine.txt']], FileQuarantine::trashNames($this->userId, 'mine'));
		$this->assertCount(2, FileQuarantine::trash(null, '', 3, 2)['rows']);

		foreach (['trash_staff', 'trash_reported', 'trash_foreign', 'trash_guest'] as $id) {
			$this->assertSame('panel.trash.gone', FileQuarantine::giveBack($id, $this->userId), $id);
			$this->assertSame('panel.trash.gone', FileQuarantine::forget($id, $this->userId), $id);
		}
		$this->assertSame('', FileQuarantine::giveBack('TRASH_MINE', $this->userId));
		$this->assertSame('', FileQuarantine::giveBack('trash_reported', null));
		foreach (['trash_mine', 'trash_reported'] as $id) {
			$this->assertFileExists(UPLOADS_DIR . "/{$id}/a.txt");
			$this->assertSame($this->userId, (int) Database::getInstance()->query('SELECT `user_id` FROM `' . Database::table('files') . "` WHERE `id` = '{$id}'")->fetchColumn());
			$this->assertSame('panel.trash.gone', FileQuarantine::giveBack($id, null), 'it is back already');
		}
		$this->assertCount(4, $this->listed(null));
	}

	public function testWhatCannotComeBackIsNotOffered(): void
	{
		$this->stored('trash_old', $this->userId);
		$this->stored('trash_dead', $this->userId);
		$this->removeTree(UPLOADS_DIR . '/trash_dead');
		FileDeletion::deleteOwned('trash_old', $this->userId);
		FileDeletion::deleteOwned('trash_dead', $this->userId);
		$this->row('trash_old', '`quarantine_until` = ' . (time() - 1));

		$this->assertSame([], $this->listed($this->userId));
		$this->assertSame('panel.trash.gone', FileQuarantine::giveBack('trash_old', $this->userId));
	}

	public function testAFileHasToFitTheAccountAgain(): void
	{
		Database::getInstance()->exec('UPDATE `' . Database::table('users') . "` SET `storage_limit` = 20 WHERE `id` = {$this->userId}");
		$this->stored('trash_first', $this->userId);
		FileDeletion::deleteOwned('trash_first', $this->userId);
		$this->insertFile('trash_kept', $this->userId, ['size' => 10]);
		$this->insertRow('upload_storage_reservations', ['id' => str_repeat('a', 32), 'user_id' => $this->userId, 'size' => 4, 'expires_at' => time() + 60, 'created_at' => time()]);

		$this->assertSame('panel.trash.no_space', FileQuarantine::giveBack('trash_first', $this->userId));
		$this->truncate('upload_storage_reservations');
		$this->assertSame('', FileQuarantine::giveBack('trash_first', $this->userId));
		FileDeletion::deleteOwned('trash_first', $this->userId);
		Database::getInstance()->exec('UPDATE `' . Database::table('users') . "` SET `storage_limit` = 5 WHERE `id` = {$this->userId}");
		$this->assertSame('', FileQuarantine::giveBack('trash_first', null), 'an administrator decides alone');
	}

	private function onAnotherDisk(string $id, int $size): void
	{
		$this->stored($id, $this->userId);
		FileDeletion::deleteOwned($id, $this->userId);
		if (!is_dir(self::FORMER)) {
			mkdir(self::FORMER, 0777, true);
		}
		rename(UPLOADS_DIR . '/' . FileQuarantine::FOLDER . '/' . $id, self::FORMER . '/' . $id);
		$this->row($id, "`size` = {$size}");
	}

	public function testALargeFileOnAnotherDiskComesBackInTheBackground(): void
	{
		$this->onAnotherDisk('trash_small', 7);
		$this->onAnotherDisk('trash_large', 300 * 1048576);
		$this->onAnotherDisk('trash_broken', 300 * 1048576);
		$this->assertSame(['', 'later', 'later', 'later'], array_map(
			fn(string $id): string => FileQuarantine::giveBack($id, $this->userId),
			['trash_small', 'trash_large', 'trash_large', 'trash_broken']
		));
		$this->assertFileExists(UPLOADS_DIR . '/trash_small/a.txt');
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/trash_large');

		$this->row('trash_large', '`quarantine_until` = 5');
		$this->assertSame(0, FileQuarantine::purgeExpired()['purged'], 'somebody waits for it');
		file_put_contents(self::FORMER . '/trash_broken/payload/a.txt', 'damaged');
		FileQuarantine::$onStage = static fn(string $stage): bool => $stage !== 'move';
		try {
			$this->assertSame(['processed' => 2, 'restored' => 1, 'failed' => 1], FileQuarantine::restoreRequested());
		} finally {
			FileQuarantine::$onStage = null;
		}
		$this->assertFileExists(UPLOADS_DIR . '/trash_large/a.txt');
		$this->assertSame(['trash_broken'], $this->listed($this->userId));
		$this->assertSame(['processed' => 0, 'restored' => 0, 'failed' => 0], FileQuarantine::restoreRequested(), 'a failure waits for somebody to ask again');
	}

	public function testACopyNeedsSpaceOnTheDiskAMoveDoesNot(): void
	{
		$this->onAnotherDisk('trash_copied', 7);
		$this->stored('trash_moved', $this->userId);
		FileDeletion::deleteOwned('trash_moved', $this->userId);
		Database::setSetting('min_free_disk_mb', (string) (1 << 40));
		$this->assertSame('panel.trash.disk_full', FileQuarantine::giveBack('trash_copied', $this->userId));
		$this->assertSame('', FileQuarantine::giveBack('trash_moved', $this->userId));
	}

	public function testRemovingForGoodLeavesNothing(): void
	{
		$this->stored('trash_done', $this->userId);
		$this->stored('trash_waits', $this->userId);
		FileDeletion::deleteOwned('trash_done', $this->userId);
		$busy = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS);
		$lock = 'fh:delete:' . sha1(DB_NAME . ':' . Database::table('file_deletion_queue'));
		$busy->prepare('SELECT GET_LOCK(?, 0)')->execute([$lock]);
		FileDeletion::deleteOwned('trash_waits', $this->userId);
		$busy->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
		$this->assertDirectoryExists(UPLOADS_DIR . '/trash_waits', 'its deletion waits in the queue');

		foreach (['trash_done', 'trash_waits'] as $id) {
			$this->assertSame('', FileQuarantine::forget($id, $this->userId));
			$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
			$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . FileQuarantine::FOLDER . '/' . $id);
			$this->assertSame('panel.trash.gone', FileQuarantine::giveBack($id, null));
		}
	}

	public function testTheTrashOfUsersCanBeClosed(): void
	{
		$this->assertTrue(FileQuarantine::openToUsers());
		Database::setSetting('trash_for_users', '0');
		$this->assertFalse(FileQuarantine::openToUsers());
		Database::setSetting('trash_for_users', '1');
		Database::setSetting('file_quarantine_days', '0');
		$this->assertFalse(FileQuarantine::openToUsers(), 'without the trash there is nothing to open');
	}
}
