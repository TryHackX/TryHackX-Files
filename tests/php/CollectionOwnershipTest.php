<?php

use PHPUnit\Framework\Attributes\DataProvider;

final class CollectionOwnershipTest extends RepoTestCase
{
	private int $owner;
	private int $stranger;

	protected function setUp(): void
	{
		$this->truncate('collection_files', 'collections', 'files', 'users');
		$this->owner = self::makeUser();
		$this->stranger = self::makeUser();
		foreach (['mine_a', 'mine_b'] as $id) {
			$this->insertFile($id, $this->owner);
		}
		$this->insertCollection('album', 'Holiday', $this->owner);
		$this->assertSame(2, Database::addFilesToCollection('album', ['mine_a', 'mine_b'], $this->owner));
	}

	/** @return array<string, mixed> */
	private static function state(): array
	{
		$pdo = Database::getInstance();
		return [
			$pdo->query('SELECT * FROM `' . Database::table('collections') . '`')->fetchAll(PDO::FETCH_ASSOC),
			$pdo->query('SELECT * FROM `' . Database::table('collection_files') . '` ORDER BY `position`')->fetchAll(PDO::FETCH_ASSOC),
		];
	}

	/** @return array<string, array{0: callable(int): mixed}> */
	public static function changes(): array
	{
		return [
			'the options' => [static fn(int $user) => CollectionRepository::setOptions('album', $user, ['max_downloads' => 7])],
			'the name' => [static fn(int $user) => CollectionRepository::rename('album', 'Taken over', $user)],
			'a file taken out' => [static fn(int $user) => CollectionRepository::removeFile('album', 'mine_a', $user)],
			'the order' => [static fn(int $user) => CollectionRepository::reorder('album', ['mine_b', 'mine_a'], $user)],
			'the whole collection' => [static fn(int $user) => CollectionRepository::delete('album', $user)],
		];
	}

	#[DataProvider('changes')]
	public function testOnlyTheOwnerChangesACollection(callable $change): void
	{
		$before = self::state();
		$change($this->stranger);
		$this->assertSame($before, self::state(), 'nothing changed for a stranger');
		$change($this->owner);
		$this->assertNotSame($before, self::state(), 'and the owner can do it');
	}
}
