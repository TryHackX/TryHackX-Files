<?php

final class ThumbnailCacheTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('reports', 'collection_files', 'files');
		@mkdir(ThumbnailCache::directory(), 0700, true);
		array_map('unlink', glob(ThumbnailCache::directory() . '/*') ?: []);
	}

	private function write(string ...$names): void
	{
		foreach ($names as $name) {
			file_put_contents(ThumbnailCache::directory() . '/' . $name, 'x');
		}
	}

	/** @return list<string> */
	private function left(): array
	{
		return array_map('basename', glob(ThumbnailCache::directory() . '/*') ?: []);
	}

	public function testDeletingAFileTakesItsThumbnailAndTheMarkOfAFailedOne(): void
	{
		$this->write('abc1.jpg', 'abc1.brak', 'abc1.tmp', 'abc12.jpg');
		$this->insertFile('abc1');

		$this->assertTrue(FileDeletion::deleteFileAdmin('abc1'));

		$this->assertSame(['abc12.jpg'], $this->left());
	}

	public function testAnotherSizeRemovesEveryPictureButNotOneBeingWritten(): void
	{
		$this->write('a.jpg', 'b.jpg', 'c.brak', 'd.tmp', 'notes.txt');

		$this->assertSame(2, ThumbnailCache::clear());

		$this->assertSame(['d.tmp', 'notes.txt'], $this->left());
	}

	public function testOnlyThumbnailsOfMissingFilesAreSwept(): void
	{
		$this->insertFile('kept');
		$this->write('kept.jpg', 'kept.brak', 'gone.jpg', 'gone.tmp', '123.brak', 'notes.txt');

		$this->assertSame(0, ThumbnailCache::removeOrphans(Database::getInstance()), 'they may still be in the making');
		$this->assertSame(3, ThumbnailCache::removeOrphans(Database::getInstance(), 0));

		$this->assertSame(['kept.brak', 'kept.jpg', 'notes.txt'], $this->left());
	}
}
