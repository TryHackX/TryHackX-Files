<?php

require_once PROJECT_ROOT . '/src/includes/FilePasswords.php';

final class HttpFilePasswordsTest extends HttpTestCase
{
	private const PASSWORD = 'right-password';

	protected static function serverEnvironment(): array
	{
		return self::startCaptchaProvider();
	}

	private static function protect(string $name, array $extra = [], string $password = self::PASSWORD): string
	{
		return self::storeFile($name, 'bytes of ' . $name, $extra + [
			'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
		]);
	}

	private static function download(string $id, string $password, string $ip = '', array $extra = []): array
	{
		return self::json('POST', '/api.php?action=get_download_token', ['id' => $id, 'pw' => $password] + $extra, $ip);
	}

	private static function guessed(string $target, int $times): void
	{
		Database::getInstance()->prepare(
			'REPLACE INTO `' . Database::table('security_events') . '` (`ip_address`, `event_type`, `counter`, `last_updated_at`)
			 VALUES (?, \'password_fail_all\', ?, ?)'
		)->execute([$target, $times, time()]);
	}

	private static function notices(int $userId): int
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT COUNT(*) FROM `' . Database::table('notifications') . "` WHERE `user_id` = ? AND `type` = 'file.guessed'"
		);
		$stmt->execute([$userId]);
		return (int) $stmt->fetchColumn();
	}

	public function testGuessingSlowsAFileDownButNeverClosesIt(): void
	{
		$owner = self::freshUser('httpguessed');
		$id = self::protect('guessed.zip', ['user_id' => $owner]);
		self::freshSession();
		self::guessed('file:' . $id, 98);
		$this->assertTrue(self::download($id, 'wrong-1', '203.0.113.1')['wrong_password'] ?? false);
		$this->assertSame(0, self::notices($owner));
		self::download($id, 'wrong-2', '203.0.113.1');
		$this->assertSame(1, self::notices($owner), 'the owner hears about it once');

		$this->assertTrue(self::download($id, self::PASSWORD, '198.51.100.6')['success'] ?? false, 'the password still opens it');
		for ($i = 1; $i <= 3; $i++) {
			$this->assertTrue(self::download($id, 'guess-' . $i, '198.51.100.7')['wrong_password'] ?? false);
		}
		$this->assertSame(1, self::notices($owner));
		$refused = self::download($id, self::PASSWORD, '198.51.100.7');
		$this->assertSame(429, $refused['status']);
		$this->assertMatchesRegularExpression('/\b(?:59|60)\b/', $refused['error']);
		$this->assertGreaterThan(3500, $refused['retry_after']);
		$this->assertTrue(self::download($id, self::PASSWORD, '198.51.100.8')['success'] ?? false);

		foreach (['2001:db8:9:1::1', '2001:db8:9:2::1', '2001:db8:9:3::1'] as $address) {
			self::download($id, 'guess', $address);
		}
		$this->assertSame(429, self::download($id, self::PASSWORD, '2001:db8:9:4::1')['status'], 'one home has one set of tries');
		$this->assertTrue(self::download($id, self::PASSWORD, '2001:db8:a:1::1')['success'] ?? false);
	}

	public function testANetworkThatUsedUpItsMistakesStaysRefused(): void
	{
		self::setting('file_password_attempts', 4);
		$first = self::protect('first.zip');
		$second = self::protect('second.zip');
		self::freshSession();
		foreach ([$first, $first, $second, $second] as $id) {
			$this->assertTrue(self::download($id, 'nope')['wrong_password'] ?? false);
		}
		$this->assertSame(429, self::download($second, self::PASSWORD)['status']);
		$this->assertTrue(self::download($second, self::PASSWORD, '198.51.100.9')['success'] ?? false);
	}

	public function testWithACaptchaEveryTryAtAGuessedFileNeedsOne(): void
	{
		self::switchCaptchaOn();
		self::setting('recaptcha_download_threshold', '-1');
		$id = self::protect('captcha.zip');
		self::freshSession();
		self::guessed('file:' . $id, 100);
		$proof = static fn(): string => (string) (self::postJson('/api.php?action=verify_captcha', ['captcha_response' => 'solved'])['token'] ?? '');
		$this->assertTrue(self::download($id, self::PASSWORD)['require_captcha'] ?? false);
		$wrong = self::download($id, 'nope', '', ['captcha_proof' => $proof()]);
		$this->assertTrue($wrong['wrong_password'] ?? false, json_encode($wrong));
		$this->assertTrue(self::download($id, self::PASSWORD)['require_captcha'] ?? false);
		$this->assertTrue(self::download($id, self::PASSWORD, '', ['captcha_proof' => $proof()])['success'] ?? false);
	}

	/** @return array{0: string, 1: list<string>} */
	private static function collection(int $owner, array $files, array $options = []): array
	{
		$id = 'c' . bin2hex(random_bytes(6));
		$made = Database::createCollectionWithFiles($id, 'Protected set', $owner, FilePasswords::tokenHash('x'), $files, null, $options, 2);
		self::assertTrue($made['success'] ?? false);
		return [$id, $files];
	}

	private static function zip(string $id, ?array $passwords = null): array
	{
		return self::postJson('/api.php?action=collection_zip_token', ['id' => $id]
			+ ($passwords !== null ? ['passwords' => $passwords, 'confirm_member_passwords' => true] : []));
	}

	public function testManyPasswordsAreCheckedInStepsThatTheSessionRemembers(): void
	{
		$owner = self::freshUser('httpmanylocked');
		$files = [];
		for ($i = 0; $i < 35; $i++) {
			$files[] = self::protect("many-$i.bin", ['user_id' => $owner]);
		}
		[$id] = self::collection($owner, $files);
		self::freshSession();
		$passwords = array_fill_keys($files, self::PASSWORD);
		$first = self::zip($id, $passwords);
		$this->assertTrue($first['continue'] ?? false, json_encode($first));
		$this->assertSame([30, 5], [$first['checked'], $first['left']]);
		$second = self::zip($id, $passwords);
		$this->assertTrue($second['success'] ?? false, json_encode($second));
		$this->assertSame([], $second['skipped']);

		self::setting('password_checks_per_minute', 10);
		self::freshSession();
		self::truncate('rate_limits');
		self::awaitFreshWindow(60, 10);
		$limited = self::zip($id, $passwords);
		$this->assertSame(429, $limited['status']);
		$this->assertTrue($limited['continue'] ?? false);
		$this->assertSame([10, 25], [$limited['checked'], $limited['left']]);
		$this->assertGreaterThan(0, (int) ($limited['retry_after'] ?? 0));
		$this->assertSame(429, self::download($files[0], self::PASSWORD)['status'], 'one file counts against the same limit');
	}

	public function testATypoNeitherShortensTheArchiveNorSpendsAOneTimeLink(): void
	{
		$owner = self::freshUser('httptypo');
		$good = self::protect('good.pdf', ['user_id' => $owner]);
		$other = self::protect('other.pdf', ['user_id' => $owner], 'other-password');
		[$id] = self::collection($owner, [$good, $other], ['one_time' => 1]);
		self::freshSession();
		$ask = self::zip($id);
		$this->assertTrue($ask['require_member_passwords'] ?? false);
		$this->assertSame([$good, $other], array_column($ask['protected'], 'id'));

		$typo = self::zip($id, [$good => self::PASSWORD, $other => 'othre-password']);
		$this->assertFalse($typo['success'] ?? true);
		$this->assertArrayNotHasKey('token', $typo);
		$this->assertSame([['id' => $other, 'name' => 'other.pdf']], $typo['wrong']);
		$this->assertNull(Database::getCollection($id)['consumed_at']);

		$without = self::zip($id, [$good => self::PASSWORD]);
		$this->assertTrue($without['success'] ?? false);
		$this->assertSame(['other.pdf'], $without['skipped']);
		$this->assertTrue(self::zip($id, [$good => self::PASSWORD, $other => 'other-password'])['success'] ?? false);
	}

	public function testAPasswordSetAfterwardsIsAskedForEvenWhenCollectionsAreTrusted(): void
	{
		self::setting('collection_protected_file_policy', 'remember_access');
		$owner = self::freshUser('httptrusted');
		$proved = self::protect('proved.pdf', ['user_id' => $owner]);
		$open = self::storeFile('open.pdf', 'open', ['user_id' => $owner]);
		[$id] = self::collection($owner, [$proved, $open]);
		[$locked] = self::collection($owner, [$proved, $open], ['password_hash' => password_hash('set-password', PASSWORD_BCRYPT, ['cost' => 4])]);
		self::freshSession();
		$this->assertTrue(self::zip($id)['success'] ?? false, 'its password was proved while it was added');

		FileRepository::setPasswordHash([$open], password_hash('set later', PASSWORD_BCRYPT, ['cost' => 4]));
		$ask = self::zip($id);
		$this->assertSame([$open], array_column($ask['protected'] ?? [], 'id'), json_encode($ask));
		$this->assertTrue(self::zip($id, [$open => 'set later'])['success'] ?? false);

		$hidden = self::zip($locked);
		$this->assertTrue($hidden['require_password'] ?? false);
		$this->assertArrayNotHasKey('protected', $hidden, 'names stay hidden until the collection is opened');
		$opened = self::postJson('/api.php?action=verify_collection_password', ['id' => $locked, 'password' => 'set-password']);
		$this->assertTrue($opened['success'] ?? false);
		$this->assertSame([$open], array_column(self::zip($locked)['protected'] ?? [], 'id'));

		FileRepository::setPasswordHash([$proved], password_hash('changed', PASSWORD_BCRYPT, ['cost' => 4]));
		self::freshSession();
		$this->assertEqualsCanonicalizing([$proved, $open], array_column(self::zip($id)['protected'] ?? [], 'id'));
	}

	public function testBuildingACollectionChecksThePasswordsBeforeItCreatesAnything(): void
	{
		$owner = self::signInFresh('httpbuilder');
		$locked = self::protect('locked.pdf', ['user_id' => $owner]);
		$open = self::storeFile('plain.pdf', 'plain', ['user_id' => $owner]);
		$build = static fn(array $passwords, bool $only): array => self::postJson('/api.php?action=user_create_collection', [
			'name' => 'Set', 'file_ids' => [$locked, $open], 'passwords' => $passwords, 'check_only' => $only,
		]);
		$count = static fn(): int => count(Database::getUserCollections($owner));
		$this->assertSame([$locked], array_column($build([$locked => 'typo'], true)['wrong'] ?? [], 'id'));
		$this->assertSame([$locked], array_column($build([$locked => 'typo'], false)['wrong'] ?? [], 'id'));
		$this->assertTrue($build([$locked => self::PASSWORD], true)['success'] ?? false);
		$this->assertSame(0, $count());
		$made = $build([$locked => self::PASSWORD], false);
		$this->assertSame(2, $made['added'] ?? 0, json_encode($made));
		$this->assertSame(1, $count());
	}

	public function testOnePasswordForManyFilesSaysWhichWereLeftWithoutIt(): void
	{
		$ids = [];
		foreach (['a', 'b', 'c'] as $name) {
			$ids[$name] = self::storeFile($name . '.txt', $name, ['delete_token' => FilePasswords::tokenHash('token-' . $name)]);
		}
		self::freshSession();
		$send = static fn(array $fields): array => self::postJson('/api.php?action=set_file_password', $fields);
		$pairs = static fn(array $tokens): array => array_map(static fn(string $name, string $token): array => ['id' => $ids[$name], 'token' => $token], array_keys($tokens), $tokens);
		$answer = $send(['password' => 'one for all', 'files' => $pairs(['a' => 'token-a', 'b' => 'token-x', 'c' => 'token-c'])]);
		$this->assertFalse($answer['success']);
		$this->assertSame([$ids['b']], $answer['failed']);
		$this->assertTrue(password_verify('one for all', FileRepository::passwordHash($ids['a'])));
		$this->assertSame('', FileRepository::passwordHash($ids['b']));
		$this->assertNotSame('', FileRepository::passwordHash($ids['c']));
		$this->assertTrue($send(['clear' => true, 'files' => $pairs(['a' => 'token-a', 'c' => 'token-c'])])['success'] ?? false);
		$this->assertSame('', FileRepository::passwordHash($ids['c']));
		$this->assertTrue($send(['id' => $ids['b'], 'token' => 'token-b', 'password' => 'just this one'])['success'] ?? false);
		$this->assertFalse($send(['password' => 'one for all', 'files' => []])['success'] ?? true);
		$this->assertSame(413, $send(['password' => 'one for all', 'files' => array_map(
			static fn(int $i): array => ['id' => 'f' . $i, 'token' => 't'],
			range(1, 201)
		)])['status']);
	}

	public function testDeleteTokensOfEveryAgeStillWork(): void
	{
		foreach ([
			'new' => FilePasswords::tokenHash('secret'),
			'bcrypt' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]),
			'plain' => 'secret',
		] as $kind => $stored) {
			$id = self::storeFile($kind . '.txt', 'x', ['delete_token' => $stored]);
			self::freshSession();
			$delete = static fn(string $token): array => self::postForm('/api.php?action=delete', ['id' => $id, 'token' => $token]);
			$delete($stored === 'secret' ? 'other' : $stored);
			$this->assertNotSame([], FileRepository::deleteTokens([$id]), $kind . ': what the database holds is not the token');
			$this->assertStringContainsString('"success":true', $delete('secret')['body'], $kind);
			$this->assertSame([], FileRepository::deleteTokens([$id]), $kind);
		}
	}

	public function testSecretsAreNotReadFromTheAddress(): void
	{
		self::freshSession();
		$token = (string) (self::postJson('/api.php?action=verify_captcha', [])['token'] ?? '');
		$this->assertNotSame('', $token);
		$this->assertFalse(self::getJson('/api.php?action=token_info&token=' . $token)['success'] ?? true);
		$byHeader = self::request('GET', '/api.php?action=token_info', null, ['X-Upload-Token: ' . $token]);
		$this->assertTrue(json_decode($byHeader['body'], true)['valid'] ?? false);

		$id = self::protect('address.zip');
		$answer = self::postJson('/api.php?action=get_download_token&pw=' . self::PASSWORD, ['id' => $id]);
		$this->assertTrue($answer['require_password'] ?? false);
	}

	public function testALockedPictureIsShownOnlyWhereThePasswordWasTyped(): void
	{
		$id = self::storeFile('locked.png', 'picture', ['mime_type' => 'image/png', 'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);
		$look = static fn(): array => array_map(
			static fn(string $action): int => self::request('GET', "/api.php?action={$action}&id={$id}")['status'],
			['preview', 'embed']
		);
		self::freshSession();
		$this->assertSame([403, 403], $look());
		$this->assertFalse(self::postJson('/api.php?action=preview_auth', ['id' => $id, 'pw' => 'wrong'])['success'] ?? false);
		$this->assertSame([403, 403], $look());
		$this->assertTrue(self::postJson('/api.php?action=preview_auth', ['id' => $id, 'pw' => self::PASSWORD])['success'] ?? false);
		$this->assertSame([200, 403], $look(), 'an embed is for pages of others and never opens');
		self::freshSession();
		$this->assertSame([403, 403], $look(), 'another browser typed nothing');
	}

	public function testWatchingKeepsThePermitAndANewPasswordEndsIt(): void
	{
		$id = self::protect('film.png', ['mime_type' => 'image/png']);
		self::freshSession();
		$watch = static fn(): int => self::request('GET', '/api.php?action=preview&id=' . $id)['status'];
		$this->assertSame(403, $watch());
		$this->assertTrue(self::postJson('/api.php?action=preview_auth', ['id' => $id, 'pw' => self::PASSWORD])['success'] ?? false);
		foreach ([1, 2] as $_) {
			self::ageSessionTime('at', 2400);
			$this->assertSame(200, $watch(), 'every piece of a film counts as watching');
		}
		self::ageSessionTime('at', 3601);
		$this->assertSame(403, $watch(), 'an hour without watching ends it');

		$this->assertTrue(self::postJson('/api.php?action=preview_auth', ['id' => $id, 'pw' => self::PASSWORD])['success'] ?? false);
		$this->assertSame(200, $watch());
		FileRepository::setPasswordHash([$id], password_hash('another', PASSWORD_BCRYPT, ['cost' => 4]));
		$this->assertSame(403, $watch());
	}

	public function testTheNameOfAProtectedFileWaitsForThePassword(): void
	{
		$id = self::protect('Umowa Zxywicz.png', ['mime_type' => 'image/png']);
		self::freshSession();
		$page = static fn(): array => self::request('GET', '/download.php?id=' . $id);
		$info = static fn(): string => self::getJson('/api.php?action=info&id=' . $id)['data']['name'] ?? '';
		$this->assertStringNotContainsString('Zxywicz', $page()['body']);
		$this->assertMatchesRegularExpression('/<meta name="robots" content="noindex/', $page()['body']);
		$this->assertStringNotContainsString('Zxywicz', $info());

		$unlocked = self::postJson('/api.php?action=preview_auth', ['id' => $id, 'pw' => self::PASSWORD]);
		$this->assertSame('Umowa Zxywicz.png', $unlocked['name'] ?? '');
		$this->assertStringContainsString('Umowa Zxywicz.png', $page()['body']);
		$this->assertSame('Umowa Zxywicz.png', $info());

		self::freshSession();
		self::setting('hide_protected_names', '0');
		$this->assertStringContainsString('Umowa Zxywicz.png', $page()['body']);
	}

	public function testAClosedLinkTellsNothingAboutItsFile(): void
	{
		$used = self::storeFile('umowa.pdf', 'x', ['one_time' => 1, 'consumed_at' => time()]);
		$expired = self::storeFile('umowa2.pdf', 'x', ['expires_at' => time() - 5]);
		foreach ([$used, $expired] as $id) {
			$answer = self::request('GET', '/api.php?action=info&id=' . $id);
			$this->assertSame(410, $answer['status']);
			$this->assertStringNotContainsString('umowa', $answer['body']);
		}
	}
}
