<?php

require_once PROJECT_ROOT . '/src/includes/PlanCard.php';

final class UploadRefusalTest extends RepoTestCase
{
	private const GUEST = '203.0.113.9';

	/** @var array<string, string|null> */
	private array $settings = [];
	/** @var array<int, array<string, mixed>> */
	private array $groups = [];

	protected function setUp(): void
	{
		self::truncate('files', 'upload_storage_reservations', 'upload_tokens', 'traffic_logs', 'users');
		foreach (['system_max_file_size_mb', 'max_upload_folder_mb', 'min_free_disk_mb', 'guest_daily_upload_mb', 'recaptcha_max_files_per_session_auth'] as $key) {
			$this->settings[$key] = Database::getSetting($key);
		}
		foreach ([GroupRepository::getBySlug('guest'), GroupRepository::getDefault()] as $group) {
			$this->groups[(int) $group['id']] = $group;
			$this->group((int) $group['id'], ['max_file_size_mb' => 0, 'storage_quota_mb' => 0, 'max_files_per_session' => 0]);
		}
		$this->set(['system_max_file_size_mb' => 32, 'max_upload_folder_mb' => 0, 'min_free_disk_mb' => 0, 'guest_daily_upload_mb' => 0]);
	}

	protected function tearDown(): void
	{
		foreach ($this->settings as $key => $value) {
			Database::getInstance()->prepare('DELETE FROM `' . Database::table('settings') . '` WHERE `setting_key` = ?')->execute([$key]);
			if ($value !== null) {
				Database::setSetting($key, $value);
			}
		}
		Database::invalidateSettingsCache();
		foreach ($this->groups as $id => $group) {
			$this->group($id, array_intersect_key($group, ['max_file_size_mb' => 1, 'storage_quota_mb' => 1, 'max_files_per_session' => 1]));
		}
	}

	/** @param array<string, int|string> $values */
	private function set(array $values): void
	{
		foreach ($values as $key => $value) {
			Database::setSetting($key, (string) $value);
		}
		Database::invalidateSettingsCache();
	}

	/** @param array<string, mixed> $columns */
	private function group(int $id, array $columns): void
	{
		foreach ($columns as $column => $value) {
			Database::getInstance()->prepare('UPDATE `' . Database::table('groups') . "` SET `{$column}` = ? WHERE `id` = ?")->execute([$value, $id]);
		}
	}

	/** @return iterable<string, array{0: array<string, mixed>}> */
	public static function cases(): iterable
	{
		$fixture = json_decode((string) file_get_contents(PROJECT_ROOT . '/tests/fixtures/upload-refusals.json'), true, 512, JSON_THROW_ON_ERROR);
		foreach ($fixture['cases'] as $case) {
			yield $case['case'] => [$case];
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('cases')]
	public function testThePageSaysWhatTheUploadServerWould(array $case): void
	{
		$user = isset($case['user']) ? self::makeUser() : null;
		foreach ($case['user'] ?? [] as $column => $value) {
			Database::getInstance()->prepare('UPDATE `' . Database::table('users') . "` SET `{$column}` = ? WHERE `id` = ?")->execute([$value, $user]);
		}
		$this->set($case['settings'] ?? []);
		$this->group(array_keys($this->groups)[$user === null ? 0 : 1], $case['group'] ?? []);
		foreach ($case['files'] ?? [] as $owner => $size) {
			$this->insertFile('stored' . $owner, $owner === 'user' ? $user : null, ['size' => $size]);
		}
		foreach ($case['held'] ?? [] as $owner => $size) {
			self::insertRow('upload_storage_reservations', [
				'id' => str_repeat('a', 32), 'user_id' => $owner === 'user' ? $user : null, 'size' => $size,
				'expires_at' => time() + 60, 'created_at' => time(),
			]);
		}
		foreach ($case['sent'] ?? [] as $address => $size) {
			$this->insertTraffic((string) $address, $size, 'upload');
		}
		$token = (string) Database::createUploadToken(self::GUEST, $user);
		Database::getInstance()->prepare('UPDATE `' . Database::table('upload_tokens') . '` SET `files_count` = ?')->execute([$case['session_files'] ?? 0]);

		$info = Database::getTokenInfo($token, self::GUEST, $case['size']);
		$this->assertSame(
			$case['expected'] === null ? null : ['status' => $case['expected'][0], 'detail' => $case['expected'][1]],
			$info['refused']
		);
		$this->assertNull(Database::getTokenInfo($token, self::GUEST)['refused'], 'nobody asked about a file');
	}

	public function testTheSizeLimitIsTheOneTheServerApplies(): void
	{
		[$guest, $default] = array_keys($this->groups);
		$group = (int) Database::saveGroup(null, ['name' => 'Paid ' . bin2hex(random_bytes(3))])['id'];
		$user = self::makeUser();
		try {
			$this->group($guest, ['max_file_size_mb' => 5]);
			$this->group($default, ['max_file_size_mb' => 10]);
			$this->assertSame([5, 10], [UploadRefusal::maxSize(null) >> 20, UploadRefusal::maxSize($user) >> 20]);

			$this->assertTrue(Database::setUserGroup($user, $group));
			$this->assertSame(32, UploadRefusal::maxSize($user) >> 20, 'a paid group left at zero is not cut to the ordinary one');
			$this->assertContains('32 MiB', array_column(PlanCard::limits($group), 'value'));
		} finally {
			Database::setUserGroup($user, null);
			Database::deleteGroup($group);
		}
	}

	public function testAModeratorKeepsTheLargerNumberOfFiles(): void
	{
		$this->set(['recaptcha_max_files_per_session_auth' => 20]);
		$files = static fn(int $own, int $staff): int => GroupRepository::filesPerSessionFor(
			GroupRepository::mergeLimits(['max_files_per_session' => $own], ['max_files_per_session' => $staff]),
			true
		);
		$this->assertSame([100, 20, 50, 20], [$files(0, 100), $files(0, 0), $files(50, 0), $files(10, 0)]);
		$this->set(['recaptcha_max_files_per_session_auth' => 0]);
		$this->assertSame([0, 7], [$files(0, 100), $files(5, 7)], 'zero without a general number is no limit');
	}
}
