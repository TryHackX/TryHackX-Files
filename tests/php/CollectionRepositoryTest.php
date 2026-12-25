<?php

final class CollectionRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('collections', 'collection_files', 'files');
	}

	private function seed(): void
	{
		$this->insertFile('cr_a', null, ['size' => 1024 * 1024, 'original_name' => 'a.bin']);
		$this->insertFile('cr_b', null, ['size' => 2 * 1024 * 1024, 'original_name' => 'b.bin']);

		$this->insertCollection('full1', 'Holiday photos');
		Database::addFilesToCollection('full1', ['cr_a', 'cr_b'], null);

		$this->insertCollection('empty1', 'Leftovers');
	}

	public function testBrowseReturnsCountsAndSizes(): void
	{
		$this->seed();
		$res = Database::browseCollections(['per_page' => 20]);

		$this->assertSame(2, $res['total']);
		$byId = array_column($res['collections'], null, 'id');
		$this->assertSame(2, (int) $byId['full1']['file_count']);
		$this->assertSame(3 * 1024 * 1024, (int) $byId['full1']['total_size']);
		$this->assertSame(0, (int) $byId['empty1']['file_count']);
	}

	public function testEmptyFilterFindsOnlyCollectionsWithoutFiles(): void
	{
		$this->seed();
		$res = Database::browseCollections(['filters' => ['empty' => 1]]);

		$this->assertSame(1, $res['total']);
		$this->assertSame('empty1', $res['collections'][0]['id']);
	}

	public function testFileCountAndSizeRanges(): void
	{
		$this->seed();

		$this->assertSame(1, Database::browseCollections(['filters' => ['files_min' => 1]])['total']);
		$this->assertSame(2, Database::browseCollections(['filters' => ['files_max' => 5]])['total']);
		$this->assertSame(1, Database::browseCollections(['filters' => ['size_min' => 2 * 1024 * 1024]])['total']);
		$this->assertSame(0, Database::browseCollections(['filters' => ['size_min' => 4 * 1024 * 1024]])['total']);
	}

	public function testFilesAndCollectionsAreFilteredByTheSameStates(): void
	{
		$states = [
			'open' => ['public'], 'hash' => ['password'], 'once' => ['onetime'], 'used' => ['onetime', 'burned'],
			'soon' => ['expiring'], 'past' => ['expired'], 'cap' => ['capped'],
		];
		$columns = [
			'hash' => ['password_hash' => 'x'], 'once' => ['one_time' => 1], 'used' => ['one_time' => 1, 'consumed_at' => 5],
			'soon' => ['expires_at' => time() + 900], 'past' => ['expires_at' => 5], 'cap' => ['max_downloads' => 3],
		];
		foreach (array_keys($states) as $id) {
			$this->insertFile($id, null, $columns[$id] ?? []);
			$this->insertCollection($id, $id, null, $columns[$id] ?? []);
		}
		foreach (['public', 'password', 'onetime', 'burned', 'expiring', 'expired', 'capped'] as $state) {
			$expected = array_keys(array_filter($states, static fn(array $of): bool => in_array($state, $of, true)));
			$filter = ['filters' => ['sharing' => [$state, 'unknown']], 'per_page' => 50];
			$this->assertEqualsCanonicalizing($expected, array_column(FileBrowser::browse($filter)['files'], 'id'), 'files: ' . $state);
			$this->assertEqualsCanonicalizing($expected, array_column(Database::browseCollections($filter)['collections'], 'id'), 'collections: ' . $state);
		}
		$both = ['filters' => ['sharing' => ['expired', 'expiring', 'password']], 'per_page' => 50];
		$this->assertEqualsCanonicalizing(['past', 'soon', 'hash'], array_column(Database::browseCollections($both)['collections'], 'id'));
	}

	public function testSearchMatchesNameAndId(): void
	{
		$this->seed();
		$this->assertSame(1, Database::browseCollections(['search' => 'Holiday'])['total']);
		$this->assertSame(1, Database::browseCollections(['search' => 'empty1'])['total']);
		$this->assertSame(0, Database::browseCollections(['search' => 'nothing-here'])['total']);
	}

	public function testPaginationSplitsTheResult(): void
	{
		$this->seed();
		$first = Database::browseCollections(['per_page' => 1, 'page' => 1]);
		$second = Database::browseCollections(['per_page' => 1, 'page' => 2]);

		$this->assertSame(2, $first['total']);
		$this->assertCount(1, $first['collections']);
		$this->assertCount(1, $second['collections']);
		$this->assertNotSame($first['collections'][0]['id'], $second['collections'][0]['id']);
	}

	public function testEveryCollectionIsOnExactlyOnePageWhateverTheOrder(): void
	{
		$this->truncate('collections', 'collection_files');
		$insert = Database::getInstance()->prepare('INSERT INTO `' . Database::table('collections') . '` (`id`, `name`, `user_id`, `delete_token`, `downloads`, `created_at`) VALUES (?, ?, NULL, ?, 0, 5)');
		for ($i = 1; $i <= 60; $i++) {
			$insert->execute(['p' . $i, 'same_' . $i % 2, 'x']);
		}
		foreach (['owner', 'files', 'size', 'downloads', 'name', 'created_at'] as $sort) {
			$seen = [];
			foreach ([1, 2, 3] as $page) {
				$rows = Database::browseCollections(['sort' => $sort, 'page' => $page, 'per_page' => 20])['collections'];
				$seen = array_merge($seen, array_column($rows, 'id'));
			}
			$this->assertCount(60, array_unique($seen), $sort);
		}
		$this->assertCount(60, Database::browseCollections(['ids_only' => true, 'per_page' => 20])['collections']);
		$this->assertSame(0, Database::browseCollections(['search' => 'same%'])['total'], 'a percent sign is a character like any other');
	}

	public function testDeletingCollectionsKeepsTheirFiles(): void
	{
		$this->seed();
		foreach (['full1', 'empty1'] as $id) {
			$this->assertTrue(Database::deleteCollection($id, null));
		}

		$this->assertSame(0, Database::browseCollections([])['total']);

		$pdo = Database::getInstance();
		$this->assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM `' . Database::table('files') . '`')->fetchColumn());
		$this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM `' . Database::table('collection_files') . '`')->fetchColumn());
	}
}
