<?php

require_once PROJECT_ROOT . '/src/includes/StorageSettings.php';

final class RetentionTest extends RepoTestCase
{
	private int $groupId = 0;
	private int $userId = 0;
	private int $planId = 0;

	protected function setUp(): void
	{
		$this->truncate('files', 'payments');
		Database::setSetting('auto_delete_days', 0);
		Database::invalidateSettingsCache();

		$res = Database::saveGroup(null, ['name' => 'Ret ' . bin2hex(random_bytes(3))]);
		$this->groupId = (int) $res['id'];

		$this->userId = self::makeUser();
		$savedPlan = PlanRepository::save(null, [
			'name' => 'Retention payment fixture',
			'group_id' => $this->groupId,
			'duration_days' => 30,
			'enabled' => 1,
		]);
		$this->planId = (int) ($savedPlan['id'] ?? 0);
	}

	protected function tearDown(): void
	{
		$this->truncate('payments', 'files', 'notifications');
		Database::setSetting('auto_delete_since', '0');
		Database::setSetting('retention_warn_cursor', '');
		Database::setSetting('retention_delete_cursor', '');
		if ($this->planId > 0) {
			PlanRepository::delete($this->planId);
		}
		Database::deleteGroup($this->groupId);
		Database::setSetting('auto_delete_days', 0);
		Database::invalidateSettingsCache();
	}

	private function setOldRetention(int $days): void
	{
		$this->setRetention($days);
		$this->moveRulesBack(9999);
	}

	private function setRetention(int $days): array
	{
		Database::saveGroup($this->groupId, ['name' => 'Ret ' . $this->groupId, 'auto_delete_days' => $days]);
		return Database::getGroupById($this->groupId);
	}

	public function testZeroFollowsTheInstallationDefault(): void
	{
		$group = $this->setRetention(0);
		$this->assertSame(0, GroupRepository::retentionDays($group), 'default is 0 → keep forever');

		Database::setSetting('auto_delete_days', 30);
		Database::invalidateSettingsCache();
		$this->assertSame(30, GroupRepository::retentionDays($group));
	}

	public function testOwnValueBeatsTheDefault(): void
	{
		Database::setSetting('auto_delete_days', 30);
		Database::invalidateSettingsCache();
		$this->assertSame(7, GroupRepository::retentionDays($this->setRetention(7)));
	}

	public function testNeverBeatsTheDefault(): void
	{
		Database::setSetting('auto_delete_days', 30);
		Database::invalidateSettingsCache();
		$group = $this->setRetention(GroupRepository::RETENTION_NEVER);
		$this->assertSame(-1, (int) $group['auto_delete_days'], 'stored verbatim');
		$this->assertSame(0, GroupRepository::retentionDays($group), 'resolves to "keep forever"');
	}

	private function moveRulesBack(int $days): void
	{
		$groups = Database::table('groups');
		Database::getInstance()->exec("UPDATE `{$groups}` SET `retention_since` = `retention_since` - {$days} * 86400");
		Database::setSetting('auto_delete_since', max(0, (int) Database::getSetting('auto_delete_since', 0) - $days * 86400));
	}

	private function warnings(): array
	{
		return Database::getInstance()->query(
			'SELECT `subject`, `count`, `data` FROM `' . Database::table('notifications') . "` WHERE `type` = 'file.expiring' ORDER BY `id`"
		)->fetchAll(PDO::FETCH_NUM);
	}

	/** @return array<string, array{0: string}> */
	public static function whereTheRuleIsSet(): array
	{
		return ['in the group' => ['group'], 'in Settings, for a group that follows them' => ['settings'], 'by another default group' => ['default']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('whereTheRuleIsSet')]
	public function testAShorterPeriodGivesOldFilesTheFullNewOne(string $where): void
	{
		$this->truncate('notifications');
		if ($where !== 'default') {
			Database::setUserGroup($this->userId, $this->groupId);
			$this->backdateGroupChange(2000);
		}
		$this->insertFile('old_1', $this->userId, ['uploaded_at' => time() - 365 * 86400, 'original_name' => 'album.zip']);
		$this->assertSame(0, Retention::deleteExpired());

		$formerDefault = (int) GroupRepository::getDefault()['id'];
		if ($where === 'group') {
			$this->setRetention(30);
		} elseif ($where === 'settings') {
			$form = new StorageSettings(['auto_delete_days' => '30', 'system_max_file_size_mb' => '10240', 'system_max_unit' => 'MB']);
			$this->assertSame('', $form->error);
			foreach (['auto_delete_days', 'auto_delete_since'] as $key) {
				Database::setSetting($key, $form->values[$key]);
			}
		} else {
			Database::saveGroup($this->groupId, ['name' => 'Ret ' . $this->groupId, 'auto_delete_days' => 30]);
			Database::getInstance()->exec('UPDATE `' . Database::table('groups') . '` SET `retention_since` = NULL');
			Database::saveGroup($this->groupId, ['name' => 'Ret ' . $this->groupId, 'auto_delete_days' => 30, 'is_default' => 1]);
		}
		try {
			$this->assertSame([0, 0], [Retention::deleteExpired(), Retention::warn(3)], 'today nothing happens');
			$this->moveRulesBack(26);
			$this->assertSame([0, 0], [Retention::deleteExpired(), Retention::warn(3)], 'nor after 26 days');
			$this->moveRulesBack(2);
			$this->assertSame([0, 1, 0], [Retention::deleteExpired(), Retention::warn(3), Retention::warn(3)]);
			$this->assertSame(['album.zip', 1], [$this->warnings()[0][0], (int) $this->warnings()[0][1]]);
			$this->moveRulesBack(3);
			$this->assertSame(1, Retention::deleteExpired());
			$this->assertFalse($this->fileRowExists('old_1'));
		} finally {
			if ($where === 'default') {
				$name = (string) Database::getGroupById($formerDefault)['name'];
				Database::getInstance()->exec('UPDATE `' . Database::table('groups') . "` SET `is_default` = (`id` = {$formerDefault})");
				$this->assertSame($name, GroupRepository::getDefault()['name']);
			}
		}
	}

	public function testALongerPeriodDoesNotRestartTheClock(): void
	{
		$since = (int) $this->setRetention(10)['retention_since'];
		$this->assertEqualsWithDelta(time(), $since, 5);
		$this->moveRulesBack(8);

		$this->assertSame($since - 8 * 86400, (int) $this->setRetention(20)['retention_since']);
		$this->assertSame($since - 8 * 86400, (int) $this->setRetention(GroupRepository::RETENTION_NEVER)['retention_since']);
		$this->assertEqualsWithDelta(time(), (int) $this->setRetention(15)['retention_since'], 5, 'from never to 15 days is stricter');
	}

	public function testAFormerModeratorGetsTheFullPeriodOfTheirGroup(): void
	{
		$this->setRetention(7);
		Database::setUserGroup($this->userId, $this->groupId);
		$this->moveRulesBack(400);
		$this->backdateGroupChange(400);
		Database::adminUpdateUser($this->userId, ['role' => 'moderator']);
		$this->insertFile('staff1', $this->userId, ['uploaded_at' => time() - 300 * 86400]);
		$this->assertSame(0, Retention::deleteExpired(), 'moderators keep files for ever here');

		Database::adminUpdateUser($this->userId, ['role' => 'user']);
		$this->assertSame(0, Retention::deleteExpired());
		$this->backdateGroupChange(8);
		$this->assertSame(1, Retention::deleteExpired());
	}

	public function testAnAccountThatUploadsEveryDayGetsOneListOfDates(): void
	{
		$this->truncate('notifications');
		$this->setRetention(30);
		Database::setUserGroup($this->userId, $this->groupId);
		$this->moveRulesBack(400);
		$this->backdateGroupChange(400);
		$noon = strtotime('today 12:00');
		foreach (range(2, 14) as $left) {
			$this->insertFile("day{$left}", $this->userId, [
				'original_name' => "file{$left}.txt", 'uploaded_at' => $noon - (30 - $left) * 86400,
			]);
		}
		$date = static fn(int $left): string => date('Y-m-d', strtotime("+{$left} days", $noon));

		$this->assertSame(1, Retention::warn(3));
		[$subject, $count, $data] = $this->warnings()[0];
		['days' => $days, 'more' => $more] = json_decode($data, true)['date'];
		$dates = array_map(static fn(array $day): array => [date('Y-m-d', $day[0]), $day[1]], $days);
		$this->assertSame('file2.txt', $subject);
		$this->assertSame([[$date(2), 1], [$date(3), 1]], array_slice($dates, 0, 2));
		$this->assertNotContains($date(11), array_column($dates, 0));
		$this->assertSame(count($days) < (int) $count, $more);
		$this->assertContains((int) $count, [8, 9], 'three days ahead and the week after');
		$this->assertSame(0, Retention::warn(3), 'said once');

		Database::setSetting('notify_expiry_batch_days', '0');
		Database::getInstance()->exec('UPDATE `' . Database::table('files') . '` SET `uploaded_at` = `uploaded_at` - 86400, `retention_warned` = `retention_warned` - 86400');
		$this->assertSame(0, Retention::warn(3), 'the next day nothing new is due soon');
		Database::setSetting('notify_expiry_batch_days', '7');
	}

	public function testEveryAccountIsReachedInSmallSteps(): void
	{
		$this->truncate('notifications');
		$this->setRetention(1);
		$batch = (new ReflectionClassConstant(Retention::class, 'BATCH'))->getValue();
		$users = [$this->userId, self::makeUser(), self::makeUser()];
		foreach ($users as $number => $user) {
			Database::setUserGroup($user, $this->groupId);
			$rows = [];
			foreach (range(1, intdiv($batch, 2) + 1) as $i) {
				$rows[] = "('b{$number}_{$i}', 'x', 1, 'x', " . time() . ", {$user})";
			}
			Database::getInstance()->exec('INSERT INTO `' . Database::table('files') . '`
				(`id`, `original_name`, `size`, `delete_token`, `uploaded_at`, `user_id`) VALUES ' . implode(',', $rows));
		}

		$this->assertSame([1, 1, 1], [Retention::warn(3), Retention::warn(3), Retention::warn(3)]);
		$this->assertCount(3, $this->warnings());
		$this->assertSame([0, 0, 0, 0], [Retention::warn(3), Retention::warn(3), Retention::warn(3), Retention::warn(3)]);
	}

	public function testSweepDeletesOnlyWhatIsPastItsGroupsRetention(): void
	{
		$this->setOldRetention(7);
		Database::setUserGroup($this->userId, $this->groupId);
		$this->backdateGroupChange(60);

		$this->insertFile('rold', $this->userId, ['uploaded_at' => time() - 30 * 86400]);
		$this->insertFile('rnew', $this->userId, ['uploaded_at' => time() - 2 * 86400]);

		$this->assertSame(1, Retention::deleteExpired());
		$this->assertFalse($this->fileRowExists('rold'));
		$this->assertTrue($this->fileRowExists('rnew'));
	}

	public function testNeverKeepsEverything(): void
	{
		$this->setRetention(GroupRepository::RETENTION_NEVER);
		Database::setUserGroup($this->userId, $this->groupId);
		$this->backdateGroupChange(9999);

		$this->insertFile('rancient', $this->userId, ['uploaded_at' => time() - 5000 * 86400]);
		$this->assertSame(0, Retention::deleteExpired());
		$this->assertTrue($this->fileRowExists('rancient'));
	}

	public function testGroupChangeRestartsTheClock(): void
	{
		$this->setOldRetention(7);
		Database::setUserGroup($this->userId, $this->groupId);

		$this->insertFile('rmoved', $this->userId, ['uploaded_at' => time() - 400 * 86400]);

		$this->assertSame(0, Retention::deleteExpired());
		$this->assertTrue($this->fileRowExists('rmoved'));

		$this->backdateGroupChange(10);
		$this->assertSame(1, Retention::deleteExpired());
		$this->assertFalse($this->fileRowExists('rmoved'));
	}

	// Not FileAccess::getFile(): it also wants the bytes, which these rows never had.
	private function fileRowExists(string $id): bool
	{
		$stmt = Database::getInstance()
			->prepare('SELECT 1 FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$stmt->execute([$id]);
		return (bool) $stmt->fetchColumn();
	}

	private function backdateGroupChange(int $days): void
	{
		Database::getInstance()
			->prepare('UPDATE `' . Database::table('users') . '` SET `group_changed_at` = ? WHERE `id` = ?')
			->execute([time() - $days * 86400, $this->userId]);
	}
}
