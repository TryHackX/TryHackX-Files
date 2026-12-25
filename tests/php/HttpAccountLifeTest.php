<?php

require_once PROJECT_ROOT . '/src/includes/Totp.php';

final class HttpAccountLifeTest extends HttpTestCase
{
	private static function stored(string $id): bool
	{
		$stmt = Database::getInstance()->prepare('SELECT 1 FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$stmt->execute([$id]);
		return (bool) $stmt->fetchColumn() && is_dir(TEST_HTTP_UPLOADS . '/' . $id);
	}

	private static function signedIn(): bool
	{
		return self::getJson('/api.php?action=user_stats')['status'] === 200;
	}

	private static function answerWithCode(string $code): array
	{
		return self::postJson('/api.php?action=user_2fa_login', ['code' => $code]);
	}

	public function testThePasswordAloneIsNotEnoughWithASecondStep(): void
	{
		self::signInFresh('httpsecond');
		$secret = self::postJson('/api.php?action=user_2fa_setup', ['password' => self::USER_PASSWORD])['secret'];
		$enabled = self::postJson('/api.php?action=user_2fa_confirm', ['code' => Totp::codeAt($secret)]);
		$this->assertTrue($enabled['success'] ?? false, json_encode($enabled));
		[$spare, $other] = $enabled['recovery_codes'];

		$first = self::signIn('httpsecond');
		$this->assertSame([false, true], [$first['success'], $first['require_2fa'] ?? null]);
		$this->assertFalse(self::signedIn(), 'the password opened nothing');
		$code = Totp::codeAt($secret, time() + 30);
		$this->assertFalse(self::answerWithCode($code === '000000' ? '111111' : '000000')['success']);
		$this->assertFalse(self::signedIn());
		$this->assertTrue(self::answerWithCode($code)['success'] ?? false);
		$this->assertTrue(self::signedIn());

		self::signIn('httpsecond');
		$this->assertFalse(self::answerWithCode($code)['success'], 'a code works once');
		$this->assertTrue(self::answerWithCode($spare)['success'] ?? false, 'a spare code opens the account');
		$this->assertTrue(self::signedIn());
		self::signIn('httpsecond');
		$this->assertFalse(self::answerWithCode($spare)['success'], 'and only once');
		$this->assertTrue(self::answerWithCode($other)['success'] ?? false);

		self::freshSession();
		$this->assertFalse(self::answerWithCode(Totp::codeAt($secret, time() + 30))['success'], 'nobody typed a password here');
	}

	public function testAnAccountIsDeletedWithEverythingItOwned(): void
	{
		$stranger = self::storeFile('stays.txt', 'content', ['user_id' => self::freshUser('httpstays')]);
		$user = self::signInFresh('httpleaves');
		$files = [self::storeFile('a.txt', 'content', ['user_id' => $user]), self::storeFile('b.txt', 'content', ['user_id' => $user])];
		$delete = static fn(string $password): array => self::postJson('/api.php?action=user_delete_account', ['password' => $password]);
		$this->assertFalse($delete('not the password')['success']);
		$this->assertNotNull(Database::getUserById($user));

		$this->assertTrue($delete(self::USER_PASSWORD)['success'] ?? false);
		$this->assertNull(Database::getUserById($user));
		foreach ($files as $id) {
			$this->assertFalse(self::stored($id));
			$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/' . $id);
		}
		$this->assertFalse(self::signedIn());
		$this->assertFalse(self::signIn('httpleaves')['success']);
		$this->assertTrue(self::stored($stranger));
	}

	public function testDeletingAllFilesLeavesTheAccountAndOthersAlone(): void
	{
		$stranger = self::storeFile('stays.txt', 'content', ['user_id' => self::freshUser('httpkeeps')]);
		$user = self::signInFresh('httpempties');
		$file = self::storeFile('a.txt', 'content', ['user_id' => $user]);
		$this->assertFalse(self::postJson('/api.php?action=user_delete_files', ['password' => 'not the password'])['success']);
		$this->assertTrue(self::stored($file));
		$done = self::postJson('/api.php?action=user_delete_files', ['password' => self::USER_PASSWORD]);
		$this->assertSame([true, 1], [$done['success'] ?? false, $done['deleted'] ?? null]);
		$this->assertFalse(self::stored($file));
		$this->assertSame(404, self::getJson('/api.php?action=info&id=' . $file)['status']);
		$this->assertTrue(self::stored($stranger));
		$this->assertTrue(self::signedIn());
	}

	public function testNobodyChangesACollectionOfSomebodyElse(): void
	{
		$owner = self::freshUser('httpcollector');
		$files = [self::storeFile('a.txt', 'content', ['user_id' => $owner]), self::storeFile('b.txt', 'content', ['user_id' => $owner])];
		self::insertRow('collections', ['id' => 'ownedalbum', 'name' => 'Holiday', 'user_id' => $owner, 'delete_token' => 'x', 'created_at' => time()]);
		foreach ($files as $position => $file) {
			self::insertRow('collection_files', ['collection_id' => 'ownedalbum', 'file_id' => $file, 'position' => $position]);
		}
		$state = static fn(): array => array_map(
			static fn(string $table, string $order): array => Database::getInstance()
				->query('SELECT * FROM `' . Database::table($table) . "` ORDER BY `{$order}`")->fetchAll(PDO::FETCH_ASSOC),
			['collections', 'collection_files', 'files'],
			['id', 'position', 'id']
		);
		$stranger = self::signInFresh('httpintruder');
		$own = self::storeFile('mine.txt', 'content', ['user_id' => $stranger]);
		$before = $state();
		foreach ([
			'user_update_collection' => ['id' => 'ownedalbum', 'name' => 'Taken over', 'max_downloads' => 1],
			'user_collection_remove_file' => ['collection_id' => 'ownedalbum', 'file_id' => $files[0]],
			'user_collection_reorder' => ['collection_id' => 'ownedalbum', 'order' => array_reverse($files)],
			'add_file_to_collection' => ['collection_id' => 'ownedalbum', 'file_id' => $own],
			'user_delete_collection' => ['id' => 'ownedalbum'],
			'delete_my_collections' => ['ids' => ['ownedalbum']],
			'user_set_file_options' => ['file_id' => $files[0], 'max_downloads' => 1],
			'user_set_files_options' => ['ids' => [...$files, $own], 'options' => ['max_downloads' => 1, 'collection_id' => 'ownedalbum']],
			'delete' => ['id' => $files[0]],
			'delete_my_files' => ['ids' => $files],
		] as $action => $request) {
			$answer = self::postJson('/api.php?action=' . $action, $request);
			$this->assertNotSame(429, $answer['status'], $action);
			$this->assertSame($before, $state(), $action . ' changed nothing');
		}
		self::signIn('httpcollector');
		$this->assertTrue(self::postJson('/api.php?action=user_delete_collection', ['id' => 'ownedalbum'])['success'] ?? false);
	}

	public function testABlockedAddressOrNameOrAClosedRegistrationMakesNoAccount(): void
	{
		self::setting('registration_enabled', '1');
		self::setting('user_activation_mode', 'auto');
		$this->assertTrue(BanRepository::add('email', 'blocked@example.test', null, ''));
		$this->assertTrue(BanRepository::add('username', 'httpblocked', null, ''));
		$register = static function (string $name, string $email): array {
			self::freshSession();
			self::freshAddress();
			return self::postJson('/api.php?action=user_register', [
				'username' => $name, 'email' => $email, 'password' => self::USER_PASSWORD, 'password_confirm' => self::USER_PASSWORD,
			]);
		};
		foreach ([['httpfine', 'Blocked@example.test'], ['HttpBlocked', 'fine@example.test']] as [$name, $email]) {
			$this->assertFalse($register($name, $email)['success'], $name);
			$this->assertNull(Database::getUserByEmailOrUsername($name));
		}
		self::setting('registration_enabled', '0');
		$this->assertFalse($register('httpfine', 'fine@example.test')['success']);
		$this->assertNull(Database::getUserByEmailOrUsername('httpfine'));
		self::setting('registration_enabled', '1');
		$this->assertTrue($register('httpfine', 'fine@example.test')['success'] ?? false);
	}

	public function testEveryAnswerSaysTruthfullyWhetherItIsJson(): void
	{
		self::signInAdmin();
		$routes = require PROJECT_ROOT . '/src/includes/api/routes.php';
		$checked = 0;
		foreach ($routes as $action => $route) {
			if (!in_array('GET', $route['methods'], true)) {
				continue;
			}
			$answer = self::request('GET', '/api.php?action=' . $action, null, [], false);
			if ($answer['body'] === '') {
				continue;
			}
			$json = json_decode($answer['body']) !== null;
			$this->assertSame($json, str_starts_with($answer['fields']['content-type'] ?? '', 'application/json'), $action . ': ' . substr($answer['body'], 0, 120));
			$checked++;
		}
		$this->assertGreaterThan(50, $checked);
	}
}
