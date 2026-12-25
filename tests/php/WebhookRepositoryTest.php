<?php

final class WebhookRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('webhook_deliveries', 'webhooks', 'users');
		$stmt = Database::getInstance()->prepare(
			'INSERT INTO `' . Database::table('users') . '`
			 (`id`,`username`,`email`,`password_hash`,`role`,`is_active`,`created_at`)
			 VALUES (?,?,?,?,?,?,?)'
		);
		foreach ([3, 8, 9] as $userId) {
			$stmt->execute([
				$userId,
				'webhook-' . $userId,
				'webhook' . $userId . '@example.test',
				'x',
				'user',
				1,
				time(),
			]);
		}
	}

	public function testCreateListCount(): void
	{
		$id = Database::createWebhook(3, 'https://example.com/hook', 'secret', 'upload,download');
		$this->assertIsInt($id);
		$this->assertSame(1, Database::countUserWebhooks(3));
		$hooks = Database::getUserWebhooks(3);
		$this->assertSame('https://example.com/hook', $hooks[0]['url']);
	}

	public function testEnqueueOnlyForSubscribedEvent(): void
	{
		Database::createWebhook(8, 'https://example.com/h', 'sec', 'upload');

		$this->assertSame(1, Database::enqueueWebhookEvent(8, 'upload', ['file' => 'x']));
		$this->assertSame(0, Database::enqueueWebhookEvent(8, 'download', ['file' => 'x']));
		$this->assertSame(0, Database::enqueueWebhookEvent(8, 'not_an_event', []));

		$pdo = Database::getInstance();
		$n = (int) $pdo->query("SELECT COUNT(*) FROM `" . Database::table('webhook_deliveries') . "`")->fetchColumn();
		$this->assertSame(1, $n);
	}

	public function testDeleteRemovesHookAndDeliveries(): void
	{
		$id = Database::createWebhook(9, 'https://example.com/h', 'sec', 'upload');
		Database::enqueueWebhookEvent(9, 'upload', []);

		$this->assertFalse(Database::deleteWebhook($id, 111));
		$this->assertTrue(Database::deleteWebhook($id, 9));

		$pdo = Database::getInstance();
		$this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM `" . Database::table('webhooks') . "`")->fetchColumn());
		$this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM `" . Database::table('webhook_deliveries') . "`")->fetchColumn());
	}

	public function testEveryKindOfRemovalTellsTheOwnersWebhooks(): void
	{
		$this->truncate('file_deletion_queue', 'files');
		Database::createWebhook(3, 'https://example.com/del', 'sec', 'delete');
		Database::createWebhook(8, 'https://example.com/up', 'sec', 'upload');
		foreach (['wh3a' => 3, 'wh3b' => 3, 'wh3c' => 3, 'wh8' => 8, 'wh9' => 9, 'whguest' => null] as $id => $owner) {
			$this->insertFile($id, $owner, ['original_name' => $id . '.txt', 'mime_type' => 'text/plain', 'size' => 5]);
		}
		$events = function (): array {
			$rows = Database::getInstance()->query(
				"SELECT `payload` FROM `" . Database::table('webhook_deliveries') . "` WHERE `event` = 'delete' ORDER BY `id`"
			)->fetchAll(PDO::FETCH_COLUMN);
			return array_map(static function (string $payload): array {
				$decoded = json_decode($payload, true);
				return [$decoded['file']['id'] ?? null, $decoded['reason'] ?? null];
			}, $rows);
		};

		$this->assertSame(4, FileDeletion::deleteCleanupCandidates(['wh3a', 'wh8', 'wh9', 'whguest']));
		$this->assertSame([['wh3a', 'admin_cleanup']], $events(), 'only an owner subscribed to delete hears');

		$this->assertTrue(FileDeletion::deleteFileAdmin('wh3b'));
		$this->assertSame(1, FileDeletion::deleteAllUserFiles(3));
		$this->assertSame([
			['wh3a', 'admin_cleanup'],
			['wh3b', 'admin_delete'],
			['wh3c', 'owner_delete_all'],
		], $events());
	}

	public function testAPasswordChangeRemovesTheAccountsWebhooks(): void
	{
		Database::createWebhook(3, 'https://example.com/a', 'sec', 'upload');
		Database::createWebhook(8, 'https://example.com/b', 'sec', 'upload');
		Database::createWebhook(9, 'https://example.com/c', 'sec', 'upload');
		$this->assertSame(1, Database::enqueueWebhookEvent(3, 'upload', ['file' => 'x']));
		$pdo = Database::getInstance();

		$this->assertTrue(AccountCredentials::updatePassword(3, 'N3w!Str0ng-pass'));
		$this->assertSame(0, Database::countUserWebhooks(3));
		$this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM `" . Database::table('webhook_deliveries') . "`")->fetchColumn());

		$reset = AccountAdministration::adminUpdate(8, ['password' => 'An0ther!Str0ng-pass'], 9);
		$this->assertTrue($reset['success'], $reset['error'] ?? '');
		$this->assertSame(0, Database::countUserWebhooks(8));
		$this->assertSame(1, Database::countUserWebhooks(9));
	}
}
