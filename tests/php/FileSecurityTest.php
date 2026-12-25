<?php

// Every fixture has an id of its own and tearDown removes only that directory.
final class FileSecurityTest extends RepoTestCase
{
	private array $ids = [];

	protected function setUp(): void
	{
		$this->truncate('reports', 'collection_files', 'files');
	}

	protected function tearDown(): void
	{
		foreach ($this->ids as $id) {
			$dir = UPLOADS_DIR . '/' . $id;
			if (is_dir($dir)) {
				foreach (scandir($dir) ?: [] as $entry) {
					if ($entry !== '.' && $entry !== '..') {
						@unlink($dir . '/' . $entry);
					}
				}
				@rmdir($dir);
			}
			@unlink(DATA_DIR . '/thumbs/' . $id . '.jpg');
		}
	}

	private function fixtureId(string $suffix): string
	{
		$id = 'fmsec_' . $suffix . '_' . substr(hash('sha256', uniqid('', true)), 0, 10);
		$this->ids[] = $id;
		return $id;
	}

	private function createArtifact(string $id): string
	{
		$dir = UPLOADS_DIR . '/' . $id;
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		$path = $dir . '/payload.bin';
		file_put_contents($path, 'fixture');
		return $path;
	}

	public function testFileIdRejectsEveryPathForm(): void
	{
		foreach ([
			'../config',
			'..\\config',
			'/absolute',
			'C:\\windows',
			'with.dot',
			"line\nbreak",
			str_repeat('a', 33),
		] as $id) {
			$this->assertFalse(FileAccess::isValidFileId($id), $id);
		}

		$this->assertTrue(FileAccess::isValidFileId('abcDEF0123_-'));
	}

	public function testInlineAllowlistRejectsActiveDocumentFormats(): void
	{
		foreach ([
			'image/jpeg' => ['image', 'image/jpeg'], 'video/mp4' => ['video', 'video/mp4'], 'audio/mpeg' => ['audio', 'audio/mpeg'],
			'application/pdf' => ['pdf', 'application/pdf'], 'text/plain; charset=UTF-8' => ['text', 'text/plain'],
			'audio/x-m4a' => ['audio', 'audio/mp4'], 'audio/mp4a-latm' => ['audio', 'audio/mp4'], 'audio/opus' => ['audio', 'audio/ogg'],
		] as $mime => $shown) {
			$this->assertSame($shown, FileAccess::preview('file.bin', $mime), $mime);
		}
		foreach (['text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/xml', 'text/xml', 'application/javascript', 'application/octet-stream'] as $mime) {
			$this->assertNull(FileAccess::preview('file.bin', $mime), $mime);
			foreach (['page.html', 'page.htm', 'page.xhtml', 'drawing.svg', 'data.xml', 'no-ending', 'txt'] as $name) {
				$this->assertNull(FileAccess::preview($name, $mime), "$name, $mime");
			}
			foreach (['notes.TXT', 'README.md', 'script.js', 'run.log'] as $name) {
				$this->assertSame(['text', 'text/plain'], FileAccess::preview($name, $mime), "$name is sent as plain text, whatever it was stored as");
			}
		}

		$this->assertTrue(FileAccess::isEmbeddableImage('image/webp'));
		$this->assertFalse(FileAccess::isEmbeddableImage('image/svg+xml'));
		$this->assertFalse(FileAccess::isEmbeddableImage('text/html'));
	}

	public function testSingleRangeParserCoversClosedOpenSuffixAndInvalidRanges(): void
	{
		$this->assertSame(
			['status' => 200, 'start' => 0, 'end' => 99],
			FileAccess::parseByteRange(null, 100)
		);
		$this->assertSame(
			['status' => 206, 'start' => 10, 'end' => 20],
			FileAccess::parseByteRange('bytes=10-20', 100)
		);
		$this->assertSame(
			['status' => 206, 'start' => 90, 'end' => 99],
			FileAccess::parseByteRange('bytes=-10', 100)
		);
		$this->assertSame(
			['status' => 206, 'start' => 10, 'end' => 99],
			FileAccess::parseByteRange('bytes=10-', 100)
		);
		$this->assertSame(416, FileAccess::parseByteRange('bytes=100-', 100)['status']);
		$this->assertSame(416, FileAccess::parseByteRange('bytes=50-20', 100)['status']);
		$this->assertSame(416, FileAccess::parseByteRange('bytes=nope', 100)['status']);
		$this->assertSame(200, FileAccess::parseByteRange('bytes=0-1,4-5', 100)['status']);
	}

	public function testLinkClosedReasonNamesExpiredUsedAndCappedLinks(): void
	{
		$now = 1_800_000_000;
		$this->assertNull(FileAccess::linkClosedReason([], $now));
		$this->assertNull(FileAccess::linkClosedReason(['expires_at' => $now + 60, 'downloads' => 3], $now));
		$this->assertSame('expired', FileAccess::linkClosedReason(['expires_at' => $now - 1], $now));
		$this->assertSame('used', FileAccess::linkClosedReason(['one_time' => 1, 'consumed_at' => $now - 5], $now));
		$this->assertNull(FileAccess::linkClosedReason(['one_time' => 1, 'consumed_at' => null], $now), 'not used yet');
		$this->assertSame('limit', FileAccess::linkClosedReason(['max_downloads' => 2, 'downloads' => 2], $now));
		$this->assertNull(FileAccess::linkClosedReason(['max_downloads' => 2, 'downloads' => 1], $now));
		$this->assertNull(FileAccess::linkClosedReason(['max_downloads' => 0, 'downloads' => 9], $now), '0 = no cap');
		$this->assertSame(
			'expired',
			FileAccess::linkClosedReason(['expires_at' => $now - 1, 'one_time' => 1, 'consumed_at' => $now], $now),
			'an expired link says so first'
		);
	}

	public function testAdminDeleteDoesNotTouchArtifactsWithoutDatabaseRow(): void
	{
		$id = $this->fixtureId('orphan');
		$artifact = $this->createArtifact($id);

		$this->assertFalse(FileDeletion::deleteFileAdmin($id));
		$this->assertFileExists($artifact);
	}

	public function testAdminDeleteRemovesOnlyKnownValidFile(): void
	{
		$id = $this->fixtureId('known');
		$artifact = $this->createArtifact($id);
		$thumbDir = DATA_DIR . '/thumbs';
		if (!is_dir($thumbDir)) {
			mkdir($thumbDir, 0777, true);
		}
		$thumb = $thumbDir . '/' . $id . '.jpg';
		file_put_contents($thumb, 'thumb');
		$this->insertFile($id);
		$this->truncate('file_deletion_queue');
		self::insertRow('file_deletion_queue', ['file_id' => 'waiting', 'created_at' => 1]);

		$this->assertTrue(FileDeletion::deleteFileAdmin($id), 'the file just deleted goes before those that wait longer');
		$this->assertFileDoesNotExist($artifact);
		$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
		$this->assertFileDoesNotExist($thumb);
		$this->truncate('file_deletion_queue');
	}

	public function testStorageResolverRepairsLegacyDirectoryUsingDatabaseName(): void
	{
		$id = $this->fixtureId('manifest');
		$dir = UPLOADS_DIR . '/' . $id;
		mkdir($dir, 0777, true);
		file_put_contents($dir . '/000-decoy.bin', 'decoy!!');
		$payload = $dir . '/payload.bin';
		file_put_contents($payload, 'payload');
		$this->insertFile($id, null, ['original_name' => 'payload.bin', 'size' => 7]);

		$file = FileAccess::getFile($id);

		$this->assertIsArray($file);
		$this->assertSame(realpath($payload), $file['path']);
		$manifestPath = $dir . '/' . StorageManifest::FILE_NAME;
		$this->assertFileExists($manifestPath);
		$manifest = json_decode((string) file_get_contents($manifestPath), true);
		$this->assertSame('payload.bin', $manifest['name'] ?? null);
		$this->assertSame(hash('sha256', 'payload'), $manifest['sha256'] ?? null);

		file_put_contents($payload, 'PAYLOAD');
		$this->assertNull(StorageManifest::resolve(
			UPLOADS_DIR,
			$id,
			'payload.bin',
			7,
			true,
			false
		));
	}

	public function testManifestCannotRedirectResolverToAnotherEntry(): void
	{
		$id = $this->fixtureId('redirect');
		$dir = UPLOADS_DIR . '/' . $id;
		mkdir($dir, 0777, true);
		file_put_contents($dir . '/payload.bin', 'payload');
		file_put_contents($dir . '/decoy.bin', 'payload');
		file_put_contents($dir . '/' . StorageManifest::FILE_NAME, json_encode([
			'version' => 1,
			'name' => 'decoy.bin',
			'size' => 7,
			'sha256' => hash('sha256', 'payload'),
		]));
		$this->insertFile($id, null, ['original_name' => 'payload.bin', 'size' => 7]);

		$this->assertNull(FileAccess::getFile($id));
	}
}
