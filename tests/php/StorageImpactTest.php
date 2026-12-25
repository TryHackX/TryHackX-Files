<?php

require_once PROJECT_ROOT . '/src/includes/StorageImpact.php';
require_once PROJECT_ROOT . '/src/includes/StorageSettings.php';

final class StorageImpactTest extends RepoTestCase
{
	private const MIB = 1048576;
	private int $group = 0;
	private int $user = 0;

	protected function setUp(): void
	{
		self::truncate('files', 'users', 'plans', 'reports', 'collection_files');
		self::restoreSystemGroups();
		$this->group = (int) Database::saveGroup(null, [
			'name' => 'Paid', 'storage_quota_mb' => 100, 'max_file_size_mb' => 0,
		])['id'];
		$this->user = self::makeUser(['group_id' => $this->group]);
		$this->insertFile('paid_1', $this->user, ['size' => 60 * self::MIB]);
		$this->insertFile('paid_2', $this->user, ['size' => 5 * self::MIB]);
		$other = self::makeUser();
		$this->insertFile('free_1', $other, ['size' => 7 * self::MIB]);
		$this->insertFile('guest_1', null, ['size' => 9 * self::MIB]);
		$this->switches('1', '0');
	}

	protected function tearDown(): void
	{
		self::restoreSystemGroups();
		$this->switches('1', '0');
	}

	private function switches(string $quota, string $largeFiles): void
	{
		Database::setSetting('storage_enforce', $quota);
		Database::setSetting('storage_enforce_file_size', $largeFiles);
		Database::setSetting('auto_delete_days', '0');
	}

	/** @param array<string, mixed> $changes */
	private function ofGroup(array $changes): array
	{
		return StorageImpact::ofGroup($this->group, $changes + [
			'name' => 'Paid', 'storage_quota_mb' => 100, 'max_file_size_mb' => 0, 'auto_delete_days' => 0,
		]);
	}

	private static function said(string $key, array $values): string
	{
		return __('panel.impact.' . $key, $values);
	}

	public function testAShorterPeriodCountsTheFilesItReaches(): void
	{
		$this->assertSame([], $this->ofGroup([]));
		$this->assertSame(
			[self::said('retention', ['time' => Lang::days(30), 'files' => 2, 'size' => '65 MiB', 'accounts' => 1])],
			$this->ofGroup(['auto_delete_days' => 30])
		);
		$this->assertSame([], $this->ofGroup(['auto_delete_days' => -1]));
		$this->assertSame(
			[self::said('retention', ['time' => Lang::days(90), 'files' => 4, 'size' => '81 MiB', 'accounts' => 2])],
			StorageImpact::ofSettings((new StorageSettings(['auto_delete_days' => 90]))->values),
			'the setting reaches guests and every group that follows it'
		);
	}

	public function testASmallerQuotaCountsAccountsOnlyWhenFilesAreRemoved(): void
	{
		$this->assertSame([], $this->ofGroup(['storage_quota_mb' => 65]));
		$this->assertSame([self::said('quota', ['accounts' => 1, 'time' => Lang::days(15)])], $this->ofGroup(['storage_quota_mb' => 64]));
		$this->switches('0', '0');
		$this->assertSame([], $this->ofGroup(['storage_quota_mb' => 64]));
	}

	public function testASmallerFileLimitCountsFilesOnlyWithItsSwitch(): void
	{
		$this->assertSame([], $this->ofGroup(['max_file_size_mb' => 10]));
		$this->switches('1', '1');
		$large = self::said('large_files', ['files' => 1, 'size' => '60 MiB', 'accounts' => 1, 'time' => Lang::days(15)]);
		$this->assertSame([$large], $this->ofGroup(['max_file_size_mb' => 10]));

		$saved = Database::getSetting('system_max_file_size_mb', 5120);
		foreach (Database::getGroups() as $group) {
			Database::getInstance()->exec('UPDATE `' . Database::table('groups') . '` SET `max_file_size_mb` = 0');
		}
		try {
			$this->assertSame(
				[$large],
				StorageImpact::ofSettings(['system_max_file_size_mb' => 20] + (new StorageSettings(['storage_enforce' => 1, 'storage_enforce_file_size' => 1]))->values),
				'a group without a limit of its own follows the system one'
			);
			$this->switches('1', '0');
			$this->assertSame(
				[self::said('large_files', ['files' => 1, 'size' => '60 MiB', 'accounts' => 1, 'time' => Lang::days(15)])],
				StorageImpact::ofSettings(['system_max_file_size_mb' => 20, 'storage_enforce_file_size' => '1']),
				'turning the switch on counts as well'
			);
		} finally {
			Database::setSetting('system_max_file_size_mb', $saved);
		}
	}

	public function testMovingAnAccountToASmallerGroup(): void
	{
		$small = (int) Database::saveGroup(null, ['name' => 'Small', 'storage_quota_mb' => 50, 'auto_delete_days' => 7])['id'];
		$both = [
			self::said('retention', ['time' => Lang::days(7), 'files' => 2, 'size' => '65 MiB', 'accounts' => 1]),
			self::said('quota', ['accounts' => 1, 'time' => Lang::days(15)]),
		];
		$this->assertSame($both, StorageImpact::ofMove($this->user, $small));
		$this->assertSame([], StorageImpact::ofMove($this->user, $this->group));

		Database::saveGroup($small, ['name' => 'Small', 'storage_quota_mb' => 50, 'auto_delete_days' => 7, 'is_default' => 1]);
		$this->assertSame($both, StorageImpact::ofGroupRemoval($this->group));
	}

	public function testMakingAnotherGroupTheDefaultReachesAccountsWithoutAGroup(): void
	{
		$this->assertSame([], StorageImpact::ofGroup(null, ['name' => 'New', 'auto_delete_days' => 5]));
		$this->assertSame(
			[self::said('retention', ['time' => Lang::days(5), 'files' => 1, 'size' => '7 MiB', 'accounts' => 1])],
			StorageImpact::ofGroup(null, ['name' => 'New', 'auto_delete_days' => 5, 'is_default' => 1])
		);
	}

	public function testTheSystemLimitCannotGoBelowAnyGroup(): void
	{
		Database::saveGroup($this->group, ['name' => 'Paid', 'max_file_size_mb' => 3072]);
		$form = new StorageSettings(['system_max_file_size_mb' => '1', 'system_max_unit' => 'GB']);
		$this->assertStringContainsString('Paid', $form->error . json_encode(array_column(Database::getGroups(), 'max_file_size_mb', 'name')));
		$this->assertSame(1024, $form->values['system_max_file_size_mb'], 'the refused form is drawn again from what was typed');
		$this->assertSame('', (new StorageSettings(['system_max_file_size_mb' => '6', 'system_max_unit' => 'GB']))->error);
	}
}
