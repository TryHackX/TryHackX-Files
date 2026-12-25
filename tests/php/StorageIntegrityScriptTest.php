<?php

final class StorageIntegrityScriptTest extends RepoTestCase
{
	protected function setUp(): void
	{
		self::truncate('files', 'collection_files', 'file_deletion_queue', 'file_quarantine', 'reports');
		self::removeTree(TEST_HTTP_UPLOADS);
		mkdir(TEST_HTTP_UPLOADS, 0700, true);
		foreach (['kept1', 'kept2', 'kept3', 'lost1'] as $id) {
			$this->insertFile($id, null, ['size' => 5, 'original_name' => 'a.bin']);
		}
		$old = time() - 2 * 86400;
		foreach ([
			'kept1' => $old, 'kept2' => $old, 'kept3' => $old, 'alone1' => $old, 'queued1' => $old, 'trash1' => $old,
			'fresh1' => time(), '.staging' => $old,
		] as $folder => $modified) {
			mkdir(TEST_HTTP_UPLOADS . '/' . $folder);
			file_put_contents(TEST_HTTP_UPLOADS . '/' . $folder . '/a.bin', '12345');
			touch(TEST_HTTP_UPLOADS . '/' . $folder, $modified);
		}
		self::insertRow('file_deletion_queue', ['file_id' => 'queued1', 'created_at' => $old]);
		self::insertRow('file_quarantine', [
			'file_id' => 'trash1', 'manifest_json' => '{}', 'reason' => 'x', 'actor_type' => 'x',
			'quarantine_until' => time() + 86400, 'created_at' => $old, 'updated_at' => $old,
		]);
	}

	protected function tearDown(): void
	{
		self::removeTree(TEST_HTTP_UPLOADS);
		self::removeTree(TEST_HTTP_DATA);
	}

	/** @return array<string, mixed> */
	private function report(string ...$options): array
	{
		[$code, $output] = self::runScript('check-storage-integrity.php', ['--json', ...array_values($options)]);
		$report = json_decode($output, true);
		$this->assertIsArray($report, $output);
		$this->assertSame($report['success'] ? 0 : 2, $code);
		return $report;
	}

	public function testFoldersThatBelongToNoFileAreListedAndRemovedOnRequest(): void
	{
		self::runScript('check-storage-integrity.php', ['--repair-missing']);
		$report = $this->report();
		$this->assertSame(['lost1'], $report['invalid_file_ids']);
		$this->assertSame(['alone1' => 5], $report['orphans']);
		$this->assertDirectoryExists(TEST_HTTP_UPLOADS . '/alone1', 'a report changes nothing');

		$this->assertSame(1, $this->report('--remove-orphans')['orphans_removed']);
		$this->assertSame(
			['.staging', 'fresh1', 'kept1', 'kept2', 'kept3', 'queued1', 'trash1'],
			array_values(array_diff(scandir(TEST_HTTP_UPLOADS), ['.', '..']))
		);
		$this->assertSame(0, $this->report()['orphan_count']);
	}

	public function testAWrongDatabaseDoesNotEmptyTheFolder(): void
	{
		self::truncate('files', 'file_deletion_queue', 'file_quarantine');

		[$code, $output] = self::runScript('check-storage-integrity.php', ['--remove-orphans']);
		$this->assertSame(2, $code);
		$this->assertStringContainsString('Nothing removed: 6 of 7', $output);
		$this->assertDirectoryExists(TEST_HTTP_UPLOADS . '/kept1');

		$this->assertSame(6, $this->report('--remove-orphans', '--force')['orphans_removed']);
		$this->assertDirectoryExists(TEST_HTTP_UPLOADS . '/fresh1');
	}
}
