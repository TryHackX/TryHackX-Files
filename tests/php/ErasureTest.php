<?php

use PHPUnit\Framework\Attributes\DataProvider;

final class ErasureTest extends SalesTestCase
{
	/** @var array<string, string> */
	private array $settings = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->truncate(
			'mail_outbox', 'email_reservations', 'file_quarantine', 'file_deletion_queue', 'files',
			'transfer_quota_usage', 'webhook_deliveries', 'webhooks'
		);
		$this->settings = Database::getAllSettings();
		Database::setSetting('email_from', 'noreply@example.test');
	}

	protected function tearDown(): void
	{
		unset($_SESSION['user_id']);
		self::emptyTables('settings');
		Database::setSettings($this->settings);
		$this->removeTree(UPLOADS_DIR . '/' . FileQuarantine::FOLDER);
		foreach (['byowner', 'byrule', 'byadmin', 'restored', 'other'] as $id) {
			$this->removeTree(UPLOADS_DIR . '/' . $id);
		}
		parent::tearDown();
	}

	/** @return list<string> */
	private static function tablesWith(string $text): array
	{
		$pdo = Database::getInstance();
		return array_values(array_filter(
			$pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
			static fn(string $table): bool => array_filter(
				$pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC),
				static fn(array $row): bool => str_contains(mb_strtolower(implode("\n", array_map('strval', $row))), $text)
			) !== []
		));
	}

	/** @return array<string, mixed>|null */
	private function buyerOf(string $ext): ?array
	{
		return json_decode((string) $this->row($ext)['product_snapshot'], true)['invoice']['buyer'] ?? null;
	}

	public function testADeletedAccountLeavesItsAddressOnlyWithPaidOrders(): void
	{
		Database::setSetting('email_release_days', '30');
		$this->changeBuyer(['email' => 'gone@person.example']);
		$paid = $this->bought();
		$unpaid = $this->order();
		$canceled = $this->order();
		$this->change($canceled, ['status' => PaymentRepository::CANCELED]);
		MailService::send('gone@person.example', 'First', 'a link with a token');
		MailService::processBatch('worker', 1, 120, static fn(): bool => true);
		MailService::send('Gone@Person.example', 'Second', 'still waiting');
		MailService::send('someone@else.example', 'Third', 'of another account');
		RegistrationGuard::reserve('before@person.example', $this->userId);
		$this->assertContains(Database::table('mail_outbox'), self::tablesWith('person.example'));
		$this->assertContains(Database::table('email_reservations'), self::tablesWith('person.example'));

		$this->assertTrue(Database::deleteUser($this->userId));

		$this->assertSame([Database::table('payments')], self::tablesWith('person.example'));
		$this->assertSame('gone@person.example', $this->buyerOf($paid)['email'] ?? null, 'tax rules want the buyer of a sale');
		$this->assertNull($this->buyerOf($unpaid));
		$this->assertNull($this->buyerOf($canceled));
		$this->assertNotSame('', (string) (json_decode((string) $this->row($unpaid)['product_snapshot'], true)['product']['name'] ?? ''), 'the rest of the order stays');
		$this->assertContains(Database::table('mail_outbox'), self::tablesWith('someone@else.example'));
	}

	/** @return array<string, array{0: bool, 1: list<string>}> */
	public static function whoDeletes(): array
	{
		return [
			'the owner' => [true, ['byadmin', 'other']],
			'an administrator' => [false, ['byadmin', 'byowner', 'byrule', 'other', 'restored']],
		];
	}

	/** @param list<string> $left */
	#[DataProvider('whoDeletes')]
	public function testCopiesOfFilesDeletedEarlierGoWithTheAccountOfTheirOwner(bool $byOwner, array $left): void
	{
		Database::setSetting('file_quarantine_days', '14');
		foreach (['byowner', 'byrule', 'byadmin', 'restored', 'other'] as $id) {
			mkdir(UPLOADS_DIR . '/' . $id);
			file_put_contents(UPLOADS_DIR . '/' . $id . '/a.txt', $id);
			$this->insertFile($id, $id === 'other' ? $this->adminId : $this->userId, ['original_name' => 'a.txt', 'size' => strlen($id)]);
		}
		FileDeletion::deleteOwned('byowner', $this->userId);
		FileDeletion::deleteOwned('restored', $this->userId);
		FileDeletion::deleteOwned('other', $this->adminId);
		FileDeletion::deleteFileIds(['byrule'], null, 'retention', 'system');
		FileDeletion::deleteFileAdmin('byadmin');
		FileDeletion::processDeletionQueue(100);
		$this->assertTrue(FileQuarantine::restore('restored'));

		$_SESSION['user_id'] = $byOwner ? $this->userId : $this->adminId;
		$this->assertTrue(Database::deleteUser($this->userId));
		unset($_SESSION['user_id']);
		FileDeletion::processDeletionQueue(100);
		FileQuarantine::purgeExpired(100);

		$rows = Database::getInstance()->query(
			'SELECT `file_id` FROM `' . Database::table('file_quarantine') . '` ORDER BY `file_id`'
		)->fetchAll(PDO::FETCH_COLUMN);
		$this->assertSame($left, $rows);
		foreach (['byowner', 'byrule', 'byadmin', 'restored', 'other'] as $id) {
			$copy = UPLOADS_DIR . '/' . FileQuarantine::FOLDER . '/' . $id;
			$this->assertSame(in_array($id, $left, true), is_dir($copy), $id);
			$this->assertDirectoryDoesNotExist(UPLOADS_DIR . '/' . $id);
		}
	}

	/** @return array<string, array{0: array<string, mixed>, 1: bool}> */
	public static function waitingAccounts(): array
	{
		$link = static fn(int $days): array => ['is_active' => 0, 'activation_token' => bin2hex(random_bytes(32)), 'activation_expires_at' => time() - $days * 86400];
		return [
			'the link ran out 8 days ago' => [$link(8), true],
			'the link ran out yesterday' => [$link(1), false],
			'banned with an old link' => [$link(8) + ['banned_at' => time() - 100], false],
			'waits for an administrator' => [['is_active' => 0], false],
			'confirmed long ago' => [['is_active' => 1] + $link(400), false],
			'a moderator' => [$link(8) + ['role' => 'moderator'], false],
			'has a file' => [$link(8) + ['file' => true], false],
			'has an order' => [$link(8) + ['order' => true], false],
		];
	}

	/** @param array<string, mixed> $fields */
	#[DataProvider('waitingAccounts')]
	public function testOnlyAccountsNobodyConfirmedAreRemoved(array $fields, bool $removed): void
	{
		$id = self::makeUser(array_diff_key($fields, ['file' => 1, 'order' => 1]));
		if (isset($fields['file'])) {
			$this->insertFile('other', $id);
		}
		if (isset($fields['order'])) {
			$this->change($this->order(), ['user_id' => $id]);
		}
		$this->assertSame(0, AccountRegistration::deleteUnconfirmed(0), 'zero keeps them for good');
		$this->assertSame($removed ? 1 : 0, AccountRegistration::deleteUnconfirmed(7));
		$this->assertSame($removed, Database::getUserById($id) === null);
	}

	public function testBuyersOfSalesAreForgottenAfterTheirYears(): void
	{
		$old = $this->bought();
		$this->change($old, ['granted_at' => strtotime('-6 years -1 day'), 'created_at' => strtotime('-7 years')]);
		$young = $this->bought();
		$this->change($young, ['granted_at' => strtotime('-6 years +1 day'), 'created_at' => strtotime('-7 years')]);
		$waiting = $this->order();
		$left = $this->order();
		$this->change($left, ['user_id' => null]);

		$this->assertSame(1, PaymentRepository::forgetOldBuyers(0), 'only the order whose account is gone');
		$this->assertNull($this->buyerOf($left));
		$this->assertNotNull($this->buyerOf($old));
		$this->assertSame(1, PaymentRepository::forgetOldBuyers(6));
		$this->assertNull($this->buyerOf($old));
		$this->assertNotNull($this->buyerOf($young));
		$this->assertNotNull($this->buyerOf($waiting), 'the account may still pay');
		$this->assertSame(0, PaymentRepository::forgetOldBuyers(6));
	}

	public function testTransferCountersGoSoonAfterTheirPeriod(): void
	{
		$rows = [
			['day', 10, false], ['week', 40, false], ['month', 100, false], ['year', 500, true],
			['day', 1, true], ['week', 8, true], ['month', 40, true], ['year', 740, false],
		];
		foreach ($rows as $i => [$period, $daysAgo]) {
			self::insertRow('transfer_quota_usage', [
				'subject_type' => 'ip', 'subject_key' => "203.0.113.{$i}", 'period' => $period,
				'period_start' => time() - $daysAgo * self::DAY, 'used_bytes' => 1, 'updated_at' => time() - $daysAgo * self::DAY,
			]);
		}
		Database::cleanupExpired();
		$kept = Database::getInstance()->query(
			'SELECT `subject_key` FROM `' . Database::table('transfer_quota_usage') . '` ORDER BY `subject_key`'
		)->fetchAll(PDO::FETCH_COLUMN);
		$this->assertSame(['203.0.113.3', '203.0.113.4', '203.0.113.5', '203.0.113.6'], $kept);
	}

	public function testReservedAddressesGoAfterTheirTermAndTheirOwnerMayReturn(): void
	{
		Database::setSetting('email_release_days', '30');
		foreach (['old@person.example' => 31, 'held@person.example' => 29] as $email => $daysAgo) {
			self::insertRow('email_reservations', ['email' => $email, 'user_id' => $this->userId, 'released_at' => time() - $daysAgo * self::DAY]);
		}
		Database::cleanupExpired();
		$this->assertSame([Database::table('email_reservations')], self::tablesWith('held@person.example'));
		$this->assertSame([], self::tablesWith('old@person.example'));
		$this->assertNotNull(RegistrationGuard::checkEmail('held@person.example'), 'nobody new may take it');
		$this->assertNotNull(RegistrationGuard::checkEmail('held@person.example', $this->adminId));
		$this->assertNull(RegistrationGuard::checkEmail('Held@person.example', $this->userId));

		Database::setSetting('email_release_days', '0');
		Database::cleanupExpired();
		$this->assertSame([], self::tablesWith('held@person.example'));
	}

	public function testFinishedWebhookDeliveriesAreNotKeptForever(): void
	{
		foreach ([1 => 1, 2 => 0] as $id => $active) {
			self::insertRow('webhooks', ['id' => $id, 'user_id' => $this->userId, 'url' => 'https://hook.example/' . $id, 'secret' => 's', 'is_active' => $active, 'created_at' => time()]);
		}
		$expected = [];
		foreach ([
			['delivered', 1, 31, false], ['failed', 1, 31, false], ['delivered', 1, 29, true], ['pending', 1, 31, true],
			['pending', 2, 8, false], ['pending', 2, 6, true],
		] as $i => [$status, $hook, $daysAgo, $stays]) {
			self::insertRow('webhook_deliveries', [
				'id' => $i + 1, 'webhook_id' => $hook, 'event_id' => md5((string) $i), 'event' => 'upload', 'payload' => '{}',
				'status' => $status, 'next_attempt_at' => 0, 'created_at' => time() - $daysAgo * self::DAY,
			]);
			if ($stays) {
				$expected[] = $i + 1;
			}
		}
		Database::cleanupExpired();
		$this->assertSame($expected, array_map('intval', Database::getInstance()->query(
			'SELECT `id` FROM `' . Database::table('webhook_deliveries') . '` ORDER BY `id`'
		)->fetchAll(PDO::FETCH_COLUMN)));
	}
}
