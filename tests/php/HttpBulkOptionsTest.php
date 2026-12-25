<?php

final class HttpBulkOptionsTest extends HttpTestCase
{
	/** @param list<string> $ids */
	private static function change(array $ids, array $options): array
	{
		return self::postJson('/api.php?action=user_set_files_options', ['ids' => $ids, 'options' => $options]);
	}

	/** @return list<mixed> */
	private static function column(string $column, string $table = 'files', string $order = 'id'): array
	{
		return Database::getInstance()->query('SELECT `' . $column . '` FROM `' . Database::table($table) . '` ORDER BY `' . $order . '`')->fetchAll(PDO::FETCH_COLUMN);
	}

	public function testOnlyWhatWasFilledInChangesInEveryFile(): void
	{
		self::emptyTables('files');
		$user = self::signInFresh('bulkowner');
		self::storeFile('a.txt', 'a', ['id' => 'a', 'user_id' => $user, 'max_downloads' => 9, 'expires_at' => time() + 50]);
		self::storeFile('b.txt', 'b', ['id' => 'b', 'user_id' => $user, 'password_hash' => 'old', 'one_time' => 1, 'consumed_at' => 5]);

		$answer = self::change(['a', 'b'], ['expiry_days' => 3, 'one_time' => true]);
		$this->assertSame([true, ['a', 'b'], []], [$answer['success'], $answer['changed'], $answer['refused']]);
		foreach (self::column('expires_at') as $until) {
			$this->assertEqualsWithDelta(time() + 3 * 86400, (int) $until, 5);
		}
		$this->assertEquals([1, 1], self::column('one_time'));
		$this->assertEquals([9, null], self::column('max_downloads'));
		$this->assertSame([null, 'old'], self::column('password_hash'));
		$this->assertEquals([null, 5], self::column('consumed_at'), 'a used link does not come back by itself');

		self::change(['a', 'b'], ['password' => 'a long password']);
		[$first, $second] = self::column('password_hash');
		$this->assertTrue(password_verify('a long password', $first));
		$this->assertSame($first, $second, 'hashed once for all of them');
		self::change(['a', 'b'], ['expiry_days' => 0, 'max_downloads' => 0, 'clear_password' => true]);
		$this->assertSame([[null, null], [null, null], [null, null]], [self::column('expires_at'), self::column('max_downloads'), self::column('password_hash')]);
	}

	public function testEveryFileIsCheckedForItself(): void
	{
		self::emptyTables('files');
		$user = self::signInFresh('bulkchecker');
		self::storeFile('a.txt', 'a', ['id' => 'a', 'user_id' => $user, 'downloads' => 7]);
		self::storeFile('b.txt', 'b', ['id' => 'b', 'user_id' => $user]);
		self::storeFile('c.txt', 'c', ['id' => 'c']);

		$answer = self::change(['a', 'b', 'c', 'gone'], ['max_downloads' => 5, 'expiry_days' => 1]);

		$this->assertSame(['b'], $answer['changed']);
		$this->assertSame(['a', 'c', 'gone'], array_column($answer['refused'], 'id'));
		$this->assertEquals([null, 5, null], self::column('max_downloads'));
		$this->assertNull(self::column('expires_at')[0], 'a refused file keeps everything it had');
	}

	public function testAnAdministratorMayChangeFilesOfOthersAndItIsWrittenDown(): void
	{
		self::emptyTables('files', 'audit_log');
		$owner = self::freshUser('bulkvictim');
		self::storeFile('a.txt', 'a', ['id' => 'a', 'user_id' => $owner]);
		self::signInAdmin();
		$this->assertSame(['a'], self::change(['a'], ['max_downloads' => 2])['changed']);
		$this->assertEquals([2], self::column('max_downloads'));
		$written = Database::getInstance()->query('SELECT `details` FROM `' . Database::table('audit_log') . "` WHERE `action` = 'file_options_changed'");
		$this->assertSame(['1: a'], $written->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testFilesJoinACollectionOfTheSamePerson(): void
	{
		self::emptyTables('files');
		$user = self::signInFresh('bulkcollector');
		foreach (['a' => [], 'b' => [], 'locked' => ['password_hash' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4])]] as $id => $extra) {
			self::storeFile($id . '.txt', $id, ['id' => $id, 'user_id' => $user] + $extra);
		}
		foreach (['bulkalbum' => $user, 'foreignalbum' => self::freshUser('bulkstranger')] as $id => $owner) {
			self::insertRow('collections', ['id' => $id, 'name' => 'Holiday', 'user_id' => $owner, 'delete_token' => 'x', 'created_at' => time()]);
		}
		self::insertRow('collection_files', ['collection_id' => 'bulkalbum', 'file_id' => 'a', 'position' => 0]);

		$foreign = self::change(['a', 'b'], ['collection_id' => 'foreignalbum', 'expiry_days' => 3]);
		$this->assertSame([422, false], [$foreign['status'], $foreign['success']]);
		$answer = self::change(['a', 'b', 'locked'], ['collection_id' => 'bulkalbum', 'expiry_days' => 3]);
		$this->assertSame([['a', 'b'], ['locked']], [$answer['changed'], array_column($answer['refused'], 'id')]);
		$this->assertSame(['a', 'b'], self::column('file_id', 'collection_files', 'position'));
		$this->assertSame([true, true, false], array_map(static fn($until): bool => $until !== null, self::column('expires_at')));
	}

	public function testARequestWithoutAChangeOrWithoutFilesIsRefused(): void
	{
		self::signInFresh('bulkempty');
		foreach ([[], ['unknown' => 1], ['password' => 'short'], ['password' => ['x']], ['collection_id' => 'nothere']] as $options) {
			$answer = self::change(['a'], $options);
			$this->assertSame([422, false], [$answer['status'], $answer['success']], json_encode($options));
		}
		$this->assertFalse(self::change([], ['expiry_days' => 1])['success']);
		$this->assertSame(413, self::change(array_map(static fn(int $n): string => 'f' . $n, range(1, 201)), ['expiry_days' => 1])['status']);
	}
}
