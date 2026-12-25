<?php

final class HttpTrashTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::setting('file_quarantine_days', '9');
	}

	protected function tearDown(): void
	{
		foreach (['file_quarantine_days', 'trash_for_users'] as $key) {
			Database::getInstance()->prepare('DELETE FROM `' . Database::table('settings') . '` WHERE `setting_key` = ?')->execute([$key]);
		}
		self::serverSettingsChanged();
		self::removeTree(TEST_HTTP_UPLOADS . '/.quarantine');
		parent::tearDown();
	}

	/** @param list<string> $ids */
	private static function send(string $action, array $ids): array
	{
		return self::postJson('/api.php?lang=en&action=' . $action, ['ids' => $ids]);
	}

	private static function opens(string $file): int
	{
		return self::request('GET', '/download.php?id=' . $file)['status'];
	}

	public function testSomebodyTakesTheirOwnFileBack(): void
	{
		$user = self::signInFresh('httptrash');
		$ids = array_map(static fn(string $name): string => self::storeFile($name, 'content', ['user_id' => $user]), ['one.txt', 'two.txt']);
		$this->assertSame($ids, self::send('delete_my_files', $ids)['deleted']);
		$list = self::getJson('/api.php?action=trash');
		$this->assertEqualsCanonicalizing(['one.txt', 'two.txt'], array_column($list['rows'], 'name'));
		$this->assertSame([2, 14, 9], [$list['total'], $list['bytes'], (int) round(($list['rows'][0]['until'] - time()) / 86400)]);
		$this->assertSame([], array_intersect(['owner', 'why', 'by', 'problem'], array_keys($list['rows'][0])), 'that is for the staff');

		$answer = self::send('trash_restore', [$ids[0], 'nosuchfile']);
		$this->assertSame([[$ids[0]], [['id' => 'nosuchfile', 'error' => self::english('panel.trash.gone')]], 0], [$answer['restored'], $answer['refused'], $answer['later']]);
		$this->assertSame([$ids[1]], self::send('trash_purge', [$ids[1]])['deleted']);
		$this->assertSame([200, 404], [self::opens($ids[0]), self::opens($ids[1])]);
		$this->assertSame(0, self::getJson('/api.php?action=trash')['total']);

		$page = self::request('GET', '/panel.php?lang=en&tab=myfiles')['body'];
		$this->assertStringContainsString('href="?tab=trash"', $page);
		$this->assertStringContainsString('&quot;trashDays&quot;:9', $page);
		$this->assertStringContainsString(self::english('panel.trash.count'), self::request('GET', '/panel.php?lang=en&tab=trash')['body']);
	}

	public function testTheTrashOfUsersCanBeSwitchedOff(): void
	{
		$user = self::signInFresh('httpnotrash');
		$file = self::storeFile('gone.txt', 'content', ['user_id' => $user]);
		self::setting('trash_for_users', '0');
		self::send('delete_my_files', [$file]);
		$this->assertSame(403, self::getJson('/api.php?action=trash')['status']);
		$this->assertSame([403, 403], [self::send('trash_restore', [$file])['status'], self::send('trash_purge', [$file])['status']]);
		$page = self::request('GET', '/panel.php?tab=trash')['body'];
		$this->assertSame([true, false, true], [
			str_contains($page, 'id="myFilesBody"'), str_contains($page, 'href="?tab=trash"'), str_contains($page, '&quot;trashDays&quot;:0'),
		], 'my files again, no way to the trash, and the question promises nothing');

		self::signInAdmin();
		$this->assertSame([$file], self::send('admin_trash_restore', [$file])['restored']);
	}

	public function testAFileInTheTrashCanBeRefusedForGood(): void
	{
		$user = self::freshUser('httptrashblock');
		self::signInAdmin();
		$file = self::storeFile('bad.txt', 'bad content', ['user_id' => $user]);
		$this->assertStringContainsString(hash('sha256', 'bad content'), self::request('GET', '/download.php?id=' . $file)['body'], 'the page says the checksum');
		self::send('admin_delete_files', [$file]);
		$answer = self::send('admin_trash_block', [$file, 'nosuchfile']);
		$this->assertSame([[$file], [['id' => 'nosuchfile', 'error' => self::english('panel.trash.gone')]]], [$answer['blocked'], $answer['refused']]);
		$this->assertTrue(BlockedFiles::has(hash('sha256', 'bad content')));
		$this->assertSame(self::english('panel.trash.blocked'), self::send('admin_trash_restore', [$file])['refused'][0]['error'] ?? null);
		self::emptyTables('blocked_hashes');
	}

	public function testTheStaffSeesWhoDeletedWhat(): void
	{
		$user = self::freshUser('httptrashowner');
		self::signInAdmin();
		$removed = self::storeFile('removed.txt', 'content', ['user_id' => $user]);
		$reported = self::storeFile('reported.txt', 'content');
		self::send('admin_delete_files', [$removed]);
		self::postJson('/api.php?action=delete_reported_file', ['file_id' => $reported]);
		$rows = array_column(self::getJson('/api.php?lang=en&action=admin_trash')['rows'], null, 'id');
		$this->assertSame(['httptrashowner', 'ok', self::english('panel.trash.why_admin_delete'), self::ADMIN], [
			$rows[$removed]['owner'], $rows[$removed]['ownerState'], $rows[$removed]['why'], $rows[$removed]['by'],
		]);
		$this->assertSame([null, 'guest', self::english('panel.trash.why_report_delete')], [
			$rows[$reported]['owner'], $rows[$reported]['ownerState'], $rows[$reported]['why'],
		]);
		$this->assertSame([['id' => $removed, 'name' => 'removed.txt']], self::getJson('/api.php?action=admin_trash&ids=1&search=httptrashowner')['rows']);
		$this->assertStringContainsString('id="trashBody"', self::request('GET', '/panel.php?tab=moderate&mstab=trash')['body']);

		$news = static fn(): int => (int) Database::getInstance()->query(
			'SELECT COUNT(*) FROM `' . Database::table('notifications') . "` WHERE `user_id` = {$user} AND `type` = 'file.removed'"
		)->fetchColumn();
		$this->assertSame(1, $news());
		$this->assertSame([$removed], self::send('admin_trash_restore', [$removed])['restored']);
		$this->assertSame(0, $news(), 'the file is back, so nobody reads that it was removed');
		$this->assertSame([$reported], self::send('admin_trash_purge', [$reported])['deleted']);
		$this->assertSame([200, 404], [self::opens($removed), self::opens($reported)]);
		$log = Database::getInstance()->query(
			'SELECT `action`, `details` FROM `' . Database::table('audit_log') . "` WHERE `action` LIKE 'trash_%' ORDER BY `id`"
		)->fetchAll(PDO::FETCH_KEY_PAIR);
		$this->assertSame(['trash_restored' => '1: ' . $removed, 'trash_purged' => '1: ' . $reported], $log);
	}
}
