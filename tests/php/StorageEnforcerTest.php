<?php

final class StorageEnforcerTest extends RepoTestCase
{
	private int $groupId;
	private int $userId;

	protected function setUp(): void
	{
		$this->truncate('files', 'users', 'notifications');
		Database::setSetting('storage_enforce', '1');
		Database::setSetting('storage_enforce_file_size', '1');
		Database::setSetting('storage_grace_days', 15);

		$res = Database::saveGroup(null, [
			'name' => 'Small ' . bin2hex(random_bytes(3)),
			'storage_quota_mb' => 10,
			'max_file_size_mb' => 2,
		]);
		$this->groupId = (int) $res['id'];

		$this->userId = self::makeUser();
		Database::setUserGroup($this->userId, $this->groupId);
	}

	protected function tearDown(): void
	{
		Database::deleteGroup($this->groupId);
		Database::setSetting('storage_enforce', '1');
		Database::setSetting('storage_enforce_file_size', '0');
	}

	private const MIB = 1048576;

	/** @return list<array{0: string, 1: string, 2: int, 3: array<string, mixed>}> */
	private function told(): array
	{
		return array_map(
			static fn(array $row): array => [$row[0], $row[1], (int) $row[2], (array) json_decode((string) $row[3], true)],
			Database::getInstance()->query(
				'SELECT `type`, `subject`, `count`, `data` FROM `' . Database::table('notifications') . '` ORDER BY `id`'
			)->fetchAll(PDO::FETCH_NUM)
		);
	}

	private function file(string $id, int $sizeMib, int $ageDays = 0): void
	{
		$this->insertFile($id, $this->userId, [
			'size' => $sizeMib * self::MIB,
			'original_name' => $id . '.bin',
			'uploaded_at' => time() - ($ageDays * 86400),
		]);
	}

	private function fileIds(): array
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT `id` FROM `' . Database::table('files') . '` WHERE `user_id` = ? ORDER BY `uploaded_at` ASC'
		);
		$stmt->execute([$this->userId]);
		return $stmt->fetchAll(PDO::FETCH_COLUMN);
	}

	private function backdateClock(int $days): void
	{
		Database::getInstance()
			->prepare('UPDATE `' . Database::table('users') . '` SET `limits_over_since` = ? WHERE `id` = ?')
			->execute([time() - ($days * 86400), $this->userId]);
	}

	public function testAccountWithinItsLimitsIsLeftAlone(): void
	{
		$this->file('se_ok1', 1);
		$this->file('se_ok2', 1);

		$status = StorageEnforcer::status($this->userId);
		$this->assertFalse($status['over']);

		$res = StorageEnforcer::enforce($this->userId);
		$this->assertSame('ok', $res['state']);
		$this->assertCount(2, $this->fileIds());
	}

	public function testOverQuotaStartsAClockButDeletesNothing(): void
	{
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_q' . $i, 2, 10 - $i);
		}

		$res = StorageEnforcer::enforce($this->userId);
		$this->assertSame('grace', $res['state']);
		$this->assertSame(0, $res['deleted']);
		$this->assertCount(6, $this->fileIds());

		$status = StorageEnforcer::status($this->userId);
		$this->assertTrue($status['over']);
		$this->assertNotNull($status['since']);
		$this->assertSame(2 * self::MIB, $status['overBy']);
	}

	public function testOldestGoFirstOnceTheGraceHasPassed(): void
	{
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_g' . $i, 2, 10 - $i);
		}
		StorageEnforcer::enforce($this->userId);
		$this->backdateClock(20);

		$res = StorageEnforcer::enforce($this->userId);
		$this->assertSame('enforced', $res['state']);
		$this->assertSame(1, $res['deleted']);
		$this->assertSame(2 * self::MIB, $res['freed']);

		$left = $this->fileIds();
		$this->assertCount(5, $left);
		$this->assertNotContains('se_g0', $left);
		$this->assertContains('se_g5', $left);

		$this->assertNull(StorageEnforcer::status($this->userId)['since']);
	}

	public function testAPolicyRemovalTellsTheOwnersWebhooks(): void
	{
		$this->truncate('webhook_deliveries', 'webhooks');
		Database::createWebhook($this->userId, 'https://example.com/del', 'sec', 'delete');
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_w' . $i, 2, 10 - $i);
		}
		StorageEnforcer::enforce($this->userId);
		$this->backdateClock(20);
		$this->assertSame(1, StorageEnforcer::enforce($this->userId)['deleted']);

		$payload = json_decode((string) Database::getInstance()->query(
			"SELECT `payload` FROM `" . Database::table('webhook_deliveries') . "` WHERE `event` = 'delete'"
		)->fetchColumn(), true);
		$this->assertSame('se_w0', $payload['file']['id'] ?? null);
		$this->assertSame('storage_policy', $payload['reason'] ?? null);
	}

	public function testOversizeFileIsReportedAndRemovedFirst(): void
	{
		$this->file('se_big', 5, 1);
		$this->file('se_small', 1, 9);

		$status = StorageEnforcer::status($this->userId);
		$this->assertTrue($status['over']);
		$this->assertSame(0, $status['overBy']);
		$this->assertCount(1, $status['oversize']);
		$this->assertSame('se_big', $status['oversize'][0]['id']);

		StorageEnforcer::enforce($this->userId);
		$this->backdateClock(20);
		$res = StorageEnforcer::enforce($this->userId);

		$this->assertSame('enforced', $res['state']);
		$this->assertSame(['se_small'], $this->fileIds());

		StorageEnforcer::enforce($this->userId);
		[$warning, $done] = $this->told();
		$this->assertCount(2, $this->told());
		$this->assertSame(['storage.large_files', 'se_big.bin', 1], array_slice($warning, 0, 3));
		$this->assertEqualsWithDelta(time() + 15 * 86400, $warning[3]['date']['day'], 60);
		$this->assertSame([15, ['size' => 2 * self::MIB]], [$warning[3]['days'], $warning[3]['max']]);
		$this->assertSame(['storage.reclaimed', 'se_big.bin', 1, ['files' => 1, 'size' => ['size' => 5 * self::MIB]]], $done);
	}

	public function testLargeFilesStayUnlessTheSwitchIsOn(): void
	{
		Database::setSetting('storage_enforce_file_size', '0');
		$this->file('se_big', 5, 1);

		$this->assertFalse(StorageEnforcer::status($this->userId)['over']);
		$this->backdateClock(20);
		$this->assertSame('ok', StorageEnforcer::enforce($this->userId)['state']);
		$this->assertSame(['se_big'], $this->fileIds());
	}

	public function testSwitchingTheRemovalOnAgainStartsTheGracePeriodAnew(): void
	{
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_n' . $i, 2, 10 - $i);
		}
		StorageEnforcer::enforce($this->userId);
		$this->backdateClock(40);
		Database::setSetting('storage_enforce', '0');
		StorageEnforcer::enforce($this->userId);
		Database::setSetting('storage_enforce', '1');
		self::truncate('notifications');

		$this->assertSame('grace', StorageEnforcer::enforce($this->userId)['state']);
		$this->assertCount(6, $this->fileIds());
		$this->assertEqualsWithDelta(time() + 15 * 86400, $this->told()[0][3]['date']['day'], 60, 'and warns again, with the new date');
	}

	public function testANewReasonGetsAGracePeriodOfItsOwn(): void
	{
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_r' . $i, 2, 10 - $i);
		}
		StorageEnforcer::enforce($this->userId);
		$this->backdateClock(14);
		$this->file('se_large', 3);

		$this->assertSame('grace', StorageEnforcer::enforce($this->userId)['state']);
		$this->backdateClock(14);
		$this->assertSame('grace', StorageEnforcer::enforce($this->userId)['state']);
		$this->assertCount(7, $this->fileIds());
		$this->assertSame(['storage.quota', 'storage.large_files'], array_column($this->told(), 0), 'each said once');
	}

	public function testOpeningThePageOnlyKeepsTheClock(): void
	{
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_p' . $i, 2, 10 - $i);
		}
		$this->assertSame('grace', StorageEnforcer::enforce($this->userId, false)['state']);
		$this->backdateClock(20);

		$this->assertSame(0, StorageEnforcer::enforce($this->userId, false)['deleted']);
		$this->assertCount(6, $this->fileIds());
		$this->assertSame(1, StorageEnforcer::enforce($this->userId)['deleted']);
	}

	public function testEnforcementCanBeSwitchedOff(): void
	{
		Database::setSetting('storage_enforce', '0');
		for ($i = 0; $i < 6; $i++) {
			$this->file('se_off' . $i, 2, 10 - $i);
		}

		$res = StorageEnforcer::enforce($this->userId);
		$this->assertSame('disabled', $res['state']);
		$this->assertCount(6, $this->fileIds());

		Database::setSetting('storage_enforce', '1');
	}

	public function testSweepVisitsAccountsThatHoldFiles(): void
	{
		$this->file('se_sw1', 2, 3);
		$out = StorageEnforcer::sweep();
		$this->assertGreaterThanOrEqual(1, $out['checked']);
		$this->assertSame(0, $out['deleted']);
	}
}
