<?php

final class BlockedFilesTest extends RepoTestCase
{
	private const NOTHING = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	protected function setUp(): void
	{
		$this->truncate('blocked_hashes', 'file_quarantine', 'file_deletion_queue', 'notifications', 'collection_files', 'files', 'users');
		Database::setSetting('file_quarantine_days', '5');
	}

	protected function tearDown(): void
	{
		Database::setSetting('file_quarantine_days', '0');
		foreach ([UPLOADS_DIR . '/' . FileQuarantine::FOLDER, ...glob(UPLOADS_DIR . '/blk_*')] as $folder) {
			$this->removeTree($folder);
		}
	}

	private function stored(string $id, string $content, ?int $owner = null): string
	{
		mkdir(UPLOADS_DIR . '/' . $id, 0777, true);
		file_put_contents(UPLOADS_DIR . '/' . $id . '/a.txt', $content);
		$this->insertFile($id, $owner, ['original_name' => 'a.txt', 'size' => strlen($content)]);
		return hash('sha256', $content);
	}

	private function kept(string $id): ?string
	{
		return Database::getInstance()->query('SELECT `sha256` FROM `' . Database::table('files') . "` WHERE `id` = '{$id}'")->fetchColumn();
	}

	public function testOldFilesLearnTheirChecksumOnce(): void
	{
		$sum = $this->stored('blk_old', 'one');
		$this->stored('blk_same', 'one');
		$this->insertFile('blk_dead', null, ['original_name' => 'a.txt', 'size' => 3]);
		$this->assertSame(3, BlockedFiles::learnChecksums());
		$this->assertSame([$sum, $sum, ''], [$this->kept('blk_old'), $this->kept('blk_same'), $this->kept('blk_dead')]);
		$this->assertSame(0, BlockedFiles::learnChecksums(), 'also a file that cannot be read is asked once');
		$this->assertSame(['blk_same'], BlockedFiles::copiesOf($sum, 'blk_old'));
		$this->assertSame([], BlockedFiles::copiesOf('', 'blk_old'), 'files without a checksum are not copies of each other');

		$this->stored('blk_new', 'two');
		$this->assertSame(hash('sha256', 'two'), BlockedFiles::checksumOf('blk_new'), 'nobody waits for the housekeeping');
		$this->assertSame('', BlockedFiles::checksumOf('blk_dead'));
	}

	public function testBlockingRemembersTheFileUntilItIsTakenOff(): void
	{
		$staff = $this->makeUser(['username' => 'judge', 'role' => 'moderator']);
		$sum = $this->stored('blk_bad', 'bad');
		BlockedFiles::learnChecksums();
		$this->assertFalse(BlockedFiles::block('', 'x', 1, $staff), 'nothing to recognise it by');
		$this->assertFalse(BlockedFiles::has($sum));
		$this->assertTrue(BlockedFiles::block($sum, 'bad.txt', 3, $staff));
		$this->assertTrue(BlockedFiles::block($sum, 'renamed.txt', 3, $staff), 'blocked already');
		$this->assertTrue(BlockedFiles::has($sum));

		$page = BlockedFiles::page('BAD', 1, 20);
		$this->assertSame(['bad.txt', 'judge', 1, 1], [$page['rows'][0]['file_name'], $page['rows'][0]['blocked_name'], (int) $page['rows'][0]['copies'], $page['total']]);
		$this->assertSame(1, BlockedFiles::page(substr($sum, 0, 12), 1, 20)['total']);
		$this->assertSame(0, BlockedFiles::page('nothing', 1, 20)['total']);
		$this->assertSame('bad.txt', BlockedFiles::unblock($sum)['file_name'] ?? null);
		$this->assertNull(BlockedFiles::unblock($sum));
		$this->assertFalse(BlockedFiles::has($sum));
	}

	public function testTheStaffHearsAboutNewAttemptsOnly(): void
	{
		$group = (int) GroupRepository::getBySlug('moderator')['id'];
		$groups = Database::table('groups');
		$before = Database::getInstance()->query("SELECT `permissions` FROM `{$groups}` WHERE `id` = {$group}")->fetchColumn();
		$rights = Database::getInstance()->prepare("UPDATE `{$groups}` SET `permissions` = ? WHERE `id` = {$group}");
		$admin = $this->makeUser(['username' => 'boss', 'role' => 'admin']);
		$moderator = $this->makeUser(['username' => 'judge', 'role' => 'moderator', 'staff_group_id' => $group]);
		$user = $this->makeUser(['username' => 'sender']);
		BlockedFiles::block(self::NOTHING, 'bad.txt', 0, $admin);
		$table = Database::table('blocked_hashes');
		$tried = static fn(int $attempts) => Database::getInstance()->exec(
			"UPDATE `{$table}` SET `attempts` = {$attempts}, `last_attempt_at` = " . time() . ", `last_user_id` = {$user}, `last_ip` = '203.0.113.9'"
		);
		$told = static fn(int $userId): array => array_map(
			static fn(array $row): array => [$row['type'], (int) $row['count']],
			NotificationRepository::browse($userId, 10)['items']
		);
		try {
			$rights->execute(['moderation.reports.view']);
			$this->assertSame(0, BlockedFiles::announceAttempts());
			$tried(2);
			$this->assertSame([1, 0], [BlockedFiles::announceAttempts(), BlockedFiles::announceAttempts()]);
			$this->assertSame([['file.blocked', 2]], $told($admin));
			$rights->execute(['moderation.reports.view,moderation.files.delete']);
			$tried(3);
			BlockedFiles::announceAttempts();
			$this->assertSame([[['file.blocked', 3]], [['file.blocked', 1]], []], [$told($admin), $told($moderator), $told($user)]);
		} finally {
			$rights->execute([$before]);
		}

		$this->assertSame(0, BlockedFiles::forgetAddresses(30));
		Database::getInstance()->exec("UPDATE `{$table}` SET `last_attempt_at` = " . (time() - 31 * 86400));
		$this->assertSame(1, BlockedFiles::forgetAddresses(30));
		$tried(4);
		$this->assertTrue(Database::deleteUser($user));
		$row = BlockedFiles::find(self::NOTHING);
		$this->assertSame([4, null, null], [(int) $row['attempts'], $row['last_user_id'], $row['last_ip']]);
	}

	public function testABlockedFileStaysInTheTrash(): void
	{
		$owner = $this->makeUser();
		$sum = $this->stored('blk_mine', 'mine', $owner);
		$this->stored('blk_early', 'early', $owner);
		FileDeletion::deleteOwned('blk_early', $owner);
		$this->assertSame('', FileQuarantine::contentOf('blk_early')['sum'] ?? null, 'deleted before it learned its checksum');
		$early = ['sum' => hash('sha256', 'early'), 'name' => 'a.txt', 'size' => 5];
		$this->assertSame([$early, $early], [FileQuarantine::contentOf('blk_early', true), FileQuarantine::contentOf('blk_early')], 'read once, then known');
		BlockedFiles::learnChecksums();
		FileDeletion::deleteOwned('blk_mine', $owner);
		BlockedFiles::block($sum, 'a.txt', 4, 1);
		$this->assertSame(['panel.trash.blocked', 'panel.trash.blocked', ''], [
			FileQuarantine::giveBack('blk_mine', $owner), FileQuarantine::giveBack('blk_mine', null), FileQuarantine::giveBack('blk_early', $owner),
		]);
		BlockedFiles::unblock($sum);
		$this->assertSame('', FileQuarantine::giveBack('blk_mine', $owner));
		$this->assertSame($sum, $this->kept('blk_mine'));
	}
}
