<?php

final class HttpDeletionTest extends HttpTestCase
{
	/** @return list<string> */
	private static function stored(): array
	{
		return Database::getInstance()
			->query('SELECT `id` FROM `' . Database::table('files') . '` ORDER BY `id`')
			->fetchAll(PDO::FETCH_COLUMN);
	}

	public function testABulkCleanupRemovesExactlyWhatThePreviewShowed(): void
	{
		self::signInAdmin();
		self::emptyTables('files');
		$old = time() - 40 * 86400;
		foreach (['aged1' => $old, 'aged2' => $old, 'recent1' => time()] as $id => $uploaded) {
			self::storeFile('a.txt', 'content', ['id' => $id, 'uploaded_at' => $uploaded]);
		}
		$preview = static fn(): array => self::postJson('/api.php?action=admin_cleanup_preview', ['older_than_days' => 30]);
		$first = $preview();
		$this->assertSame([2, 14], [$first['count'] ?? null, $first['total_size'] ?? null], json_encode($first));

		self::storeFile('a.txt', 'content', ['id' => 'aged3', 'uploaded_at' => $old]);
		$late = self::postJson('/api.php?action=admin_cleanup_execute', ['nonce' => $first['nonce']]);
		$this->assertSame(409, $late['status']);
		$this->assertSame(['aged1', 'aged2', 'aged3', 'recent1'], self::stored());

		$second = $preview();
		$done = self::postJson('/api.php?action=admin_cleanup_execute', ['nonce' => $second['nonce']]);
		$this->assertSame([200, 3], [$done['status'], $done['deleted'] ?? null], json_encode($done));
		$this->assertSame(['recent1'], self::stored());
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/aged1');
		$this->assertDirectoryExists(TEST_HTTP_UPLOADS . '/recent1');
		$again = self::postJson('/api.php?action=admin_cleanup_execute', ['nonce' => $second['nonce']]);
		$this->assertSame(409, $again['status'], 'one confirmation works once');
	}

	public function testDeletingAReportedFileRemovesThatFileAndClosesItsReport(): void
	{
		self::signInAdmin();
		self::emptyTables('files');
		$reports = [];
		foreach (['reported1', 'innocent1'] as $id) {
			self::storeFile('a.txt', 'content', ['id' => $id]);
			self::insertRow('reports', [
				'file_id' => $id, 'reporter_name' => 'x', 'reporter_email' => 'reporter@example.test',
				'report_title' => 'x', 'ip_address' => 'x', 'created_at' => time(),
			]);
			$reports[$id] = (int) Database::getInstance()->lastInsertId();
		}
		$wrong = self::postJson('/api.php?action=delete_reported_file', [
			'file_id' => 'innocent1', 'report_id' => $reports['reported1'],
		]);
		$this->assertSame(409, $wrong['status']);

		$done = self::postJson('/api.php?action=delete_reported_file', [
			'file_id' => 'reported1', 'report_id' => $reports['reported1'],
		]);

		$this->assertTrue($done['success'] ?? false, json_encode($done));
		$this->assertSame(['innocent1'], self::stored());
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/reported1');
		$this->assertDirectoryExists(TEST_HTTP_UPLOADS . '/innocent1');
		$open = Database::getInstance()->query('SELECT `id` FROM `' . Database::table('reports') . "` WHERE `status` = 'open'")->fetchAll(PDO::FETCH_COLUMN);
		$this->assertSame([$reports['innocent1']], array_map('intval', $open));
	}

	private static function remove(string $action, array $ids): array
	{
		return self::postJson('/api.php?action=' . $action, ['ids' => $ids]);
	}

	private static function rowsWhere(string $table, string $where): int
	{
		return (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table($table) . '` WHERE ' . $where)->fetchColumn();
	}

	public function testTheAdministratorDeletesPickedFilesInOneRequest(): void
	{
		self::emptyTables('files', 'notifications', 'audit_log');
		$owner = self::freshUser('bulkowner');
		foreach (['pick1', 'pick2', 'stays'] as $id) {
			self::storeFile('a.txt', 'content', ['id' => $id, 'user_id' => $owner]);
		}
		self::signInAdmin();
		self::$cookies['lang'] = 'en';
		$answer = self::remove('admin_delete_files', ['pick1', 'pick2', 'gone']);

		$this->assertSame(['pick1', 'pick2'], $answer['deleted'] ?? null, json_encode($answer));
		$this->assertSame([['id' => 'gone', 'error' => self::english('api.file_not_found')]], $answer['refused']);
		$this->assertSame(['stays'], self::stored());
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/pick1');
		$this->assertSame(2, self::rowsWhere('audit_log', "`action` = 'file_deleted'"));
		$this->assertSame(2, self::rowsWhere('notifications', "`user_id` = {$owner} AND `type` = 'file.removed'"));
	}

	public function testDeletingFromTheListsNeedsTheRightAndAFreshPassword(): void
	{
		self::emptyTables('files');
		self::storeFile('a.txt', 'content', ['id' => 'pick1']);
		self::signInAdmin();
		self::ageRecentAuthentication(86400);
		$this->assertSame('recent_auth_required', self::remove('admin_delete_files', ['pick1'])['code'] ?? null);
		self::signInFresh('passerby');
		$this->assertSame(403, self::remove('admin_delete_files', ['pick1'])['status']);
		$this->assertSame(['pick1'], self::stored());
	}

	public function testAnAccountDeletesOnlyItsOwnFilesAndCollections(): void
	{
		self::emptyTables('files', 'collections', 'collection_files');
		$me = self::signInFresh('collector');
		self::$cookies['lang'] = 'en';
		$other = self::freshUser('neighbour');
		foreach (['mine1' => $me, 'mine2' => $me, 'theirs' => $other] as $id => $owner) {
			self::storeFile('a.txt', 'content', ['id' => $id, 'user_id' => $owner]);
		}
		foreach (['own' => $me, 'foreign' => $other] as $id => $owner) {
			self::insertRow('collections', ['id' => $id, 'name' => $id, 'user_id' => $owner, 'delete_token' => 'x', 'downloads' => 0, 'created_at' => time()]);
		}

		$files = self::remove('delete_my_files', ['mine1', 'theirs', 'mine1', '../x']);
		$this->assertSame([['mine1'], ['theirs']], [$files['deleted'], array_column($files['refused'], 'id')], json_encode($files));
		$this->assertSame(['mine2', 'theirs'], self::stored());

		$collections = self::remove('delete_my_collections', ['own', 'foreign']);
		$this->assertSame([['own'], ['foreign']], [$collections['deleted'], array_column($collections['refused'], 'id')]);
		$this->assertSame(1, self::rowsWhere('collections', "`id` = 'foreign'"));

		$many = self::remove('delete_my_files', array_map(static fn(int $i): string => 'f' . $i, range(1, 201)));
		$this->assertSame([413, self::english('api.too_many_files')], [$many['status'], $many['error']]);
		$this->assertFalse(self::remove('delete_my_files', [])['success']);
	}

	public function testTheListOfAllFilesNamesEveryMatchForTheAdministratorOnly(): void
	{
		self::emptyTables('files');
		for ($i = 1; $i <= 25; $i++) {
			self::storeFile($i % 5 ? 'a_' . $i . '.txt' : 'other.txt', 'x', ['id' => 'n' . $i]);
		}
		self::signInAdmin();
		$answer = self::getJson('/api.php?action=list&ids=1&search=a_&per_page=5');
		$this->assertCount(20, $answer['rows']);
		$this->assertSame(['id', 'name'], array_keys($answer['rows'][0]));
	}

	public function testACompressedAnswerStillCountsAsKnown(): void
	{
		self::signInAdmin();
		$path = '/api.php?action=list&per_page=5';
		$first = self::request('GET', $path);
		$tag = $first['fields']['etag'] ?? '';
		$this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $tag);
		foreach ([$tag, substr($tag, 0, -1) . '-gzip"', 'W/' . $tag] as $known) {
			$this->assertSame(304, self::request('GET', $path, null, ['If-None-Match: ' . $known])['status'], $known);
		}
		$this->assertSame(200, self::request('GET', $path, null, ['If-None-Match: "' . str_repeat('0', 32) . '-gzip"'])['status']);
	}

	public function testUnchangedCollectionsKeepTheirTagThoughTheirLinksAreSigned(): void
	{
		$me = self::signInFresh('collectorofsets');
		self::insertRow('collections', ['id' => 'steady', 'name' => 'Steady', 'user_id' => $me, 'delete_token' => 'x', 'downloads' => 0, 'created_at' => time()]);
		sleep(time() % 900 > 885 ? 16 : 0);
		$first = self::request('GET', '/api.php?action=user_collections');
		$this->assertStringContainsString('&v=', json_decode($first['body'], true)['collections'][0]['zipUrl']);
		sleep(1);
		$this->assertSame(304, self::request('GET', '/api.php?action=user_collections', null, ['If-None-Match: ' . $first['fields']['etag']])['status']);
	}
}
