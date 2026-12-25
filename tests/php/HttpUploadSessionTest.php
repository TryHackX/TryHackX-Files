<?php

final class HttpUploadSessionTest extends HttpTestCase
{
	public function testWithoutACaptchaTwelveSessionsInARowAreNotTooMany(): void
	{
		self::freshSession();
		for ($i = 1; $i <= 12; $i++) {
			$answer = self::json('POST', '/api.php?action=verify_captcha', [], '198.51.100.40');
			$this->assertSame(200, $answer['status'], 'session ' . $i);
			$this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) ($answer['token'] ?? ''));
		}
		$this->assertTrue($answer['valid']);
		$this->assertSame(0, $answer['files_uploaded']);
		$this->assertSame(GroupRepository::filesPerSession(null), $answer['files_limit']);
	}

	public function testWithACaptchaTheStrictCounterStays(): void
	{
		self::freshSession();
		self::switchCaptchaOn();
		self::awaitFreshWindow(RateLimiter::limitsFor('auth')[1], 20);
		$statuses = [];
		for ($i = 1; $i <= 11; $i++) {
			$answer = self::json('POST', '/api.php?action=verify_captcha', [], '198.51.100.41');
			$statuses[] = $answer['status'];
		}
		$this->assertSame(array_merge(array_fill(0, 10, 400), [429]), $statuses);
		$this->assertGreaterThan(0, $answer['retry_after']);
	}

	public function testTheUploadTokenIsReadFromItsHeaderOnly(): void
	{
		self::freshSession();
		$token = (string) self::postJson('/api.php?action=verify_captcha', [])['token'];
		$this->assertFalse(self::getJson('/api.php?action=token_info&token=' . $token)['success']);
		$answer = self::request('GET', '/api.php?action=token_info', null, ['X-Upload-Token: ' . $token]);
		$this->assertTrue(json_decode($answer['body'], true)['valid'] ?? false, $answer['body']);
	}

	public function testTheUploadPageKnowsTheSizeOfAPart(): void
	{
		$partSize = static function (): int {
			self::assertSame(1, preg_match('/&quot;partSize&quot;:(\d+)/', self::request('GET', '/')['body'], $found));
			return (int) $found[1];
		};
		try {
			$this->assertSame(16 * 1048576, $partSize());
			self::setting('upload_part_mb', '8');
			$this->assertSame(8 * 1048576, $partSize());
			self::setting('upload_resume_hours', '0');
			$this->assertSame(0, $partSize(), 'every file goes in one piece');
		} finally {
			Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` IN ('upload_part_mb', 'upload_resume_hours')");
			self::serverSettingsChanged();
		}
	}

	public function testTheSiteSettingsAreClampedAndReachTheUploadPage(): void
	{
		self::signInAdmin();
		$save = function (array $fields): array {
			$saved = self::postForm('/panel.php?tab=settings&stab=site', ['action' => 'save_settings', 'setting_group' => 'site'] + $fields);
			$this->assertSame(200, $saved['status']);
			$page = self::request('GET', '/index.php')['body'];
			$this->assertSame(1, preg_match('/id="indexBootstrap" hidden\s+data-config="([^"]*)"/', $page, $match));
			return json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true);
		};
		$this->assertSame(6, $save(['upload_parallel' => '99'])['parallel']);
		$this->assertSame(1, $save(['upload_parallel' => '0'])['parallel']);
		$page = $save(['upload_parallel' => '', 'upload_keep_results' => 'on']);
		$this->assertSame([1, true], [$page['parallel'], $page['keepResults']], 'an emptied field keeps its value');
		$this->assertFalse($save([])['keepResults']);
		$this->assertStringContainsString('name="upload_parallel" value="1" min="1" max="6"', self::request('GET', '/panel.php?tab=settings&stab=site')['body']);
	}

	public function testAPasswordForNewFilesIsKeptAsAHashForSomebodyWhoIsUploading(): void
	{
		self::freshSession();
		$keep = static fn(array $fields): array => self::postJson('/api.php?action=upload_password', $fields);
		$token = (string) self::postJson('/api.php?action=verify_captcha', [])['token'];

		$kept = $keep(['password' => 'a long password', 'upload_token' => $token]);
		$this->assertSame([true, UploadPasswords::LIFETIME], [$kept['success'], $kept['expires_in']]);
		$this->assertTrue(password_verify('a long password', (string) self::keptHash((string) $kept['key'])));

		foreach (['', str_repeat('0', 64)] as $wrong) {
			$refused = $keep(['password' => 'a long password', 'upload_token' => $wrong, 'part_key' => $wrong]);
			$this->assertSame([403, 'session'], [$refused['status'], $refused['code']]);
		}
		foreach (['short', '', ['x'], str_repeat('x', InputLimits::PASSWORD_MAX + 1)] as $bad) {
			$refused = $keep(['password' => $bad, 'upload_token' => $token]);
			$this->assertSame([422, false], [$refused['status'], $refused['success']]);
			$this->assertNotSame('', $refused['error']);
		}
	}

	public function testAnUploadInPartsProvesItselfWithItsOwnKey(): void
	{
		self::freshSession();
		$key = str_repeat('a1', 32);
		Database::getInstance()->prepare(
			'INSERT INTO `' . Database::table('upload_parts') . '` (`id`, `file_id`, `folder`, `file_name`, `size`, `ip_address`, `created_at`, `updated_at`)
			 VALUES (?, ?, ?, ?, 9, ?, 1, 1)'
		)->execute([hash('sha256', $key), 'part1', 'part1', 'film.mkv', '198.51.100.1']);
		$this->assertTrue(self::postJson('/api.php?action=upload_password', ['password' => 'a long password', 'part_key' => $key])['success']);
	}

	public function testOldPasswordsOfUnfinishedUploadsGo(): void
	{
		$old = UploadPasswords::keep('old');
		$new = UploadPasswords::keep('new');
		Database::getInstance()->prepare('UPDATE `' . Database::table('upload_passwords') . '` SET `created_at` = ? WHERE `password_hash` = ?')
			->execute([time() - 2 * UploadPasswords::LIFETIME - 5, 'old']);
		ExpiredRows::delete();
		$this->assertSame([null, 'new'], [self::keptHash((string) $old), self::keptHash((string) $new)]);
		$this->assertStringContainsString(
			"\nUPLOAD_PASSWORD_SECONDS = " . UploadPasswords::LIFETIME . "\n",
			(string) file_get_contents(PROJECT_ROOT . '/sidecar/uploads.py')
		);
	}

	public function testThePanelWithOptionsOffersOnlyTimesTheSiteKeeps(): void
	{
		$days = static function (): array {
			$page = self::request('GET', '/index.php')['body'];
			preg_match('/<select[^>]*id="uoDays">(.*?)<\/select>/s', $page, $select);
			preg_match_all('/value="(\d+)"/', $select[1] ?? '', $found);
			return array_map('intval', $found[1]);
		};
		self::freshSession();
		try {
			$this->assertSame([0, 1, 3, 7, 14, 30, 90, 365], $days());
			self::setting('auto_delete_days', '14');
			$this->assertSame([0, 1, 3, 7], $days());
			self::setting('upload_options', '0');
			$this->assertSame([], $days());
		} finally {
			Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` IN ('auto_delete_days', 'upload_options')");
			self::serverSettingsChanged();
		}
	}

	public function testTheBrowserAsksWhichOfItsFilesStillExist(): void
	{
		self::freshSession();
		$now = time();
		$open = self::storeFile('open.txt', 'open', ['uploaded_at' => $now]);
		$ends = self::storeFile('ends.txt', 'ends', ['uploaded_at' => $now, 'expires_at' => $now + 86400]);
		$over = self::storeFile('over.txt', 'over', ['uploaded_at' => $now, 'expires_at' => $now - 5]);
		$used = self::storeFile('used.txt', 'used', ['uploaded_at' => $now, 'one_time' => 1, 'consumed_at' => $now]);
		$ask = static fn(string $ids): array => self::getJson('/api.php?action=files_state&ids=' . $ids);

		$answer = $ask("$open,$ends,$over,$used,0000000000000000,no!such");
		$this->assertSame([
			$open => ['until' => 0, 'closed' => ''], $ends => ['until' => $now + 86400, 'closed' => ''],
			$over => ['until' => $now - 5, 'closed' => 'expired'], $used => ['until' => 0, 'closed' => 'used'],
		], array_replace(array_flip([$open, $ends, $over, $used]), $answer['files']));

		self::setting('auto_delete_days', '10');
		$answer = $ask("$open,$ends");
		$this->assertSame([$now + 10 * 86400, $now + 86400], [$answer['files'][$open]['until'], $answer['files'][$ends]['until']], 'whichever comes first');
		$this->assertSame(['success' => true, 'files' => []], array_intersect_key($ask(''), ['success' => 1, 'files' => 1]));
		$this->assertGreaterThanOrEqual(400, $ask(implode(',', array_fill(0, 101, 'a')))['status']);
	}

	private static function keptHash(string $key): ?string
	{
		$row = Database::getInstance()->prepare('SELECT `password_hash` FROM `' . Database::table('upload_passwords') . '` WHERE `id` = ?');
		$row->execute([hash('sha256', $key)]);
		return $row->fetchColumn() ?: null;
	}
}
