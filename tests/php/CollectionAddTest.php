<?php

final class CollectionAddTest extends RepoTestCase
{
    private int $userId = 0;
    private int $otherId = 0;
    private string $collectionId = '';

    protected function setUp(): void
    {
        $this->truncate('files', 'collections', 'collection_files');

        $this->userId = $this->makeUser();
        $this->otherId = $this->makeUser();

        $this->collectionId = 'c' . bin2hex(random_bytes(6));
        $this->insertCollection($this->collectionId, 'Test', $this->userId);
    }

    public function testAddingTheSameFileTwiceLeavesOneMember(): void
    {
        $this->insertFile('addf1', $this->userId);

        $this->assertSame(1, Database::addFilesToCollection($this->collectionId, ['addf1'], $this->userId));
        $this->assertSame(0, Database::addFilesToCollection($this->collectionId, ['addf1'], $this->userId),
            'a second add reports nothing added');
        $this->assertSame(1, $this->memberCount(), 'and really does not add a second row');
    }

    public function testANewOrderNamesExactlyTheMembers(): void
    {
        foreach (['ordera', 'orderb', 'orderc'] as $id) {
            $this->insertFile($id, $this->userId);
        }
        Database::addFilesToCollection($this->collectionId, ['ordera', 'orderb', 'orderc'], $this->userId);
        $order = fn(): array => array_column(Database::getCollection($this->collectionId)['files'], 'id');
        $reorder = fn(array $ids, ?int $owner): bool => CollectionRepository::reorder($this->collectionId, $ids, $owner);

        $this->assertTrue($reorder(['orderc', 'ordera', 'orderb'], $this->userId));
        $this->assertSame(['orderc', 'ordera', 'orderb'], $order());
        foreach ([['ordera', 'orderb'], ['ordera', 'orderb', 'orderc', 'stranger'], ['ordera', 'orderb', 'stranger'], []] as $ids) {
            $this->assertFalse($reorder($ids, $this->userId), implode(',', $ids));
        }
        $this->assertFalse($reorder(['ordera', 'orderb', 'orderc'], $this->userId + 1), 'somebody else');
        $this->assertSame(['orderc', 'ordera', 'orderb'], $order());
    }

    public function testARefusalOfTheDatabaseIsNotAMember(): void
    {
        $this->insertFile('addf9', $this->userId);
        $links = Database::table('collection_files');
        Database::getInstance()->exec("ALTER TABLE `{$links}` RENAME COLUMN `position` TO `position_away`");
        try {
            $this->assertSame(CollectionRepository::FAILED, Database::addFilesToCollection($this->collectionId, ['addf9'], $this->userId));
        } finally {
            Database::getInstance()->exec("ALTER TABLE `{$links}` RENAME COLUMN `position_away` TO `position`");
        }
        $this->assertSame(0, $this->memberCount());
    }

    public function testAFullCollectionTakesNoMoreMembers(): void
    {
        $pdo = Database::getInstance();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $ins = $pdo->prepare('INSERT INTO `' . Database::table('collection_files') . '` (`collection_id`, `file_id`, `position`) VALUES (?, ?, ?)');
        for ($i = 0; $i < CollectionRepository::MAX_MEMBERS - 1; $i++) {
            $ins->execute([$this->collectionId, 'member' . $i, $i]);
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $this->insertFile('lastslot', $this->userId);
        $this->insertFile('overflow', $this->userId);

        $this->assertSame(1, Database::addFilesToCollection($this->collectionId, ['lastslot'], $this->userId));
        $this->assertSame(CollectionRepository::FULL, Database::addFilesToCollection($this->collectionId, ['overflow'], $this->userId));
        $this->assertSame(0, Database::addFilesToCollection($this->collectionId, ['lastslot'], $this->userId),
            'a file that is already a member is "already there", not "full"');
        $this->assertSame(CollectionRepository::MAX_MEMBERS, $this->memberCount());
    }

    public function testOwnerScopeRefusesSomeoneElsesFile(): void
    {
        $this->insertFile('addf2', $this->otherId);

        $this->assertSame(0, Database::addFilesToCollection($this->collectionId, ['addf2'], $this->userId),
            'scoped to the owner, so another account\'s file is not collected');
        $this->assertSame(0, $this->memberCount());

        $this->assertSame(1, Database::addFilesToCollection($this->collectionId, ['addf2'], null));
        $this->assertSame(1, $this->memberCount());
    }

    public function testPositionsKeepAppending(): void
    {
        $this->insertFile('addf3', $this->userId);
        $this->insertFile('addf4', $this->userId);

        Database::addFilesToCollection($this->collectionId, ['addf3'], $this->userId);
        Database::addFilesToCollection($this->collectionId, ['addf4'], $this->userId);

        $stmt = Database::getInstance()->prepare(
            'SELECT `file_id`, `position` FROM `' . Database::table('collection_files') . '`
             WHERE `collection_id` = ? ORDER BY `position` ASC'
        );
        $stmt->execute([$this->collectionId]);
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(['addf3' => 0, 'addf4' => 1], array_map('intval', $rows));
    }

    public function testAtomicCreateRollsBackWhenTooFewOwnedFilesRemain(): void
    {
        $this->insertFile('atomic-own', $this->userId);
        $this->insertFile('atomic-other', $this->otherId);

        $result = Database::createCollectionWithFiles(
            'atomic-fail',
            'Atomic',
            $this->userId,
            password_hash('delete-token', PASSWORD_DEFAULT),
            ['atomic-own', 'atomic-other'],
            $this->userId,
            ['one_time' => 1],
            2
        );

        $this->assertFalse($result['success']);
        $this->assertSame(
            0,
            (int) Database::getInstance()->query(
                "SELECT COUNT(*) FROM `" . Database::table('collections') . "`
                 WHERE `id` = 'atomic-fail'"
            )->fetchColumn()
        );
    }

    public function testAtomicCreateCommitsMembersAndOptionsTogether(): void
    {
        $this->insertFile('atomic-a', $this->userId);
        $this->insertFile('atomic-b', $this->userId);

        $result = Database::createCollectionWithFiles(
            'atomic-ok',
            'Atomic',
            $this->userId,
            password_hash('delete-token', PASSWORD_DEFAULT),
            ['atomic-b', 'atomic-a'],
            $this->userId,
            ['one_time' => 1, 'max_downloads' => 3, 'on_limit_action' => 'delete'],
            2
        );

        $this->assertTrue($result['success']);
        $this->assertSame(2, $result['added']);
        $collection = Database::getCollection('atomic-ok');
        $this->assertSame(1, (int) $collection['one_time']);
        $this->assertSame(3, (int) $collection['max_downloads']);
        $this->assertSame('delete', $collection['on_limit_action']);
        $this->assertSame(['atomic-b', 'atomic-a'], array_column($collection['files'], 'id'));
    }

    public function testOwnCollectionPermissionsNeedTheirMaster(): void
    {
        $this->assertSame([], Permissions::normalize(['myfiles.coll_add']),
            'adding to a collection means nothing without the collections surface');
        $this->assertSame([], Permissions::normalize(['myfiles.coll_create']));
        $this->assertSame(['myfiles.collections', 'myfiles.coll_add'],
            Permissions::normalize(['myfiles.collections', 'myfiles.coll_add']));
    }

    public function testOwnCollectionFiltersNeedTheirOwnMaster(): void
    {
        $this->assertSame(['myfiles.collections'],
            Permissions::normalize(['myfiles.collections', 'mcfilter.size']),
            'a criterion without "own collection filters" is dropped');
        $this->assertContains('mcfilter.size',
            Permissions::normalize(['myfiles.collections', 'myfiles.coll_filters', 'mcfilter.size']));
    }

    public function testCollectingOthersFilesNeedsTheAllFilesBrowser(): void
    {
        $this->assertSame([], Permissions::normalize(['files.coll_add']));
        $this->assertSame(['files.view_all', 'files.coll_add'],
            Permissions::normalize(['files.view_all', 'files.coll_add']));
    }

    public function testOwnAndForeignAddAreSeparate(): void
    {
        $own = Permissions::normalize(['myfiles.collections', 'myfiles.coll_add']);
        $this->assertNotContains('files.coll_add', $own);

        $foreign = Permissions::normalize(['files.view_all', 'files.coll_add']);
        $this->assertNotContains('myfiles.coll_add', $foreign);
    }

    private function memberCount(): int
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT COUNT(*) FROM `' . Database::table('collection_files') . '` WHERE `collection_id` = ?'
        );
        $stmt->execute([$this->collectionId]);
        return (int) $stmt->fetchColumn();
    }
}
