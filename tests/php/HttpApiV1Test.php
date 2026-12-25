<?php

final class HttpApiV1Test extends HttpTestCase
{
	/** @return array{0: string, 1: int} */
	private static function key(int $userId, string $label = 'HTTP key'): array
	{
		$key = 'fh_' . bin2hex(random_bytes(24));
		return [$key, (int) Database::createApiKey($userId, hash('sha256', $key), substr($key, 0, 11), $label)];
	}

	private static function call(string $key, string $path, string $method = 'GET', ?array $fields = null): array
	{
		return self::request(
			$method,
			'/api/v1/' . $path,
			$fields === null ? null : (string) json_encode($fields),
			['Authorization: Bearer ' . $key, 'Content-Type: application/json']
		);
	}

	/** @return array<string, mixed> */
	private static function ask(string $key, string $path, string $method = 'GET', ?array $fields = null): array
	{
		$answer = self::call($key, $path, $method, $fields);
		return ['status' => $answer['status']] + (json_decode($answer['body'], true) ?? []);
	}

	public function testApiV1UsesPublicRouteAndRejectsSurplusOrEmptySegments(): void
	{
		[$key] = self::key(self::freshUser('httpapiuser'));
		$whoami = self::call($key, 'whoami');
		$this->assertSame(200, $whoami['status']);
		$this->assertSame('httpapiuser', json_decode($whoami['body'], true)['user']['username'] ?? null);

		foreach (['files//anything', 'files/valid-file-id/extra', 'whoami/extra'] as $path) {
			$res = self::call($key, $path);
			$this->assertSame(404, $res['status'], $path);
			$this->assertSame('Unknown resource', json_decode($res['body'], true)['error'] ?? null, $path);
		}
	}

	public function testAKeyReachesOnlyTheFilesOfItsAccount(): void
	{
		$owner = self::freshUser('httpapiowner');
		$stranger = self::freshUser('httpapistranger');
		[$mine] = self::key($owner);
		[$theirs] = self::key($stranger);
		$file = self::storeFile('mine.txt', 'content', ['user_id' => $owner]);
		self::storeFile('theirs.txt', 'content', ['user_id' => $stranger]);
		$listed = static fn(string $key): array => array_column(json_decode(self::call($key, 'files')['body'], true)['files'], 'name');
		$this->assertSame([['mine.txt'], ['theirs.txt']], [$listed($mine), $listed($theirs)]);

		$this->assertSame([404, 404], [self::call($theirs, 'files/' . $file)['status'], self::call($theirs, 'files/' . $file, 'DELETE')['status']]);
		$this->assertNotNull(Database::getUserFileById($owner, $file));
		$this->assertSame([200, 200], [self::call($mine, 'files/' . $file)['status'], self::call($mine, 'files/' . $file, 'DELETE')['status']]);
		$this->assertNull(Database::getUserFileById($owner, $file));
	}

	public function testAKeyDoesOnlyWhatItWasMadeForAndOnlyUntilItsDate(): void
	{
		$owner = self::signInFresh('httpkeyrights');
		$file = self::storeFile('mine.txt', 'content', ['user_id' => $owner]);
		$make = static fn(array $fields): array => self::postJson('/api.php?action=user_create_api_key', $fields);
		$this->assertFalse($make(['label' => 'nothing', 'scopes' => ['everything']])['success']);
		$reader = $make(['label' => 'reader', 'scopes' => ['read', 'nonsense'], 'days' => 30]);
		$this->assertSame(['read'], $reader['scopes'], json_encode($reader));
		$sender = $make(['label' => 'sender', 'scopes' => ['upload']])['key'];
		$status = static fn(string $key, string $path, string $method = 'GET'): int => self::call($key, $path, $method)['status'];

		$this->assertSame([200, 200, 200, 200, 403], [
			$status($reader['key'], 'whoami'), $status($reader['key'], 'files'), $status($reader['key'], 'files/' . $file),
			$status($reader['key'], 'stats'), $status($reader['key'], 'files/' . $file, 'DELETE'),
		]);
		$refused = self::call($sender, 'files');
		$this->assertSame([403, 'read'], [$refused['status'], json_decode($refused['body'], true)['needs'] ?? null]);
		$this->assertSame(['scopes' => ['upload'], 'expires_at' => 0], json_decode(self::call($sender, 'whoami')['body'], true)['key']);
		$this->assertNotNull(Database::getUserFileById($owner, $file));

		$listed = array_column(self::getJson('/api.php?action=user_api_keys')['keys'], null, 'label');
		$this->assertEqualsWithDelta(time() + 30 * 86400, $listed['reader']['expiresAt'], 5);
		$this->assertSame([['read'], ['upload'], false], [$listed['reader']['scopes'], $listed['sender']['scopes'], $listed['reader']['expired']]);

		Database::getInstance()->exec('UPDATE `' . Database::table('api_keys') . '` SET `expires_at` = ' . time() . " WHERE `label` = 'reader'");
		$late = self::call($reader['key'], 'files');
		$this->assertSame([401, 'This API key has expired'], [$late['status'], json_decode($late['body'], true)['error']]);
		$this->assertSame('Invalid or missing API key', json_decode(self::call('fh_unknown', 'files')['body'], true)['error']);
		$this->assertTrue(array_column(self::getJson('/api.php?action=user_api_keys')['keys'], null, 'label')['reader']['expired']);
	}

	public function testAKeyFromBeforeTheUpgradeKeepsAllItsRights(): void
	{
		$owner = self::signInFresh('httpoldkey');
		$file = self::storeFile('mine.txt', 'content', ['user_id' => $owner]);
		[$key] = self::key($owner, 'old');
		$this->assertSame(200, self::call($key, 'files')['status']);
		$this->assertNull(self::getJson('/api.php?action=user_api_keys')['keys'][0]['scopes'], 'shown as full access');
		$this->assertSame(200, self::call($key, 'files/' . $file, 'DELETE')['status']);
	}

	public function testTheOptionsOfAFileAreChangedOneByOneAndAMistakeIsNamed(): void
	{
		$owner = self::freshUser('httpapioptions');
		[$key] = self::key($owner);
		$file = self::storeFile('mine.txt', 'content', ['user_id' => $owner, 'downloads' => 3]);
		$patch = static fn(array $fields, ?string $id = null, ?string $by = null): array => self::ask($by ?? $key, 'files/' . ($id ?? $file), 'PATCH', $fields);

		$changed = $patch(['password' => 'correct horse', 'expiry_days' => 7, 'max_downloads' => 5, 'on_limit_action' => 'delete', 'one_time' => true]);
		$this->assertSame([200, true, 5, 'delete', true], [$changed['status'], $changed['has_password'], $changed['max_downloads'], $changed['on_limit_action'], $changed['one_time']]);
		$this->assertEqualsWithDelta(time() + 7 * 86400, $changed['expires_at'], 5);
		$this->assertTrue(password_verify('correct horse', Database::getFileSharingState($file)['password_hash']));

		$changed = $patch(['password' => null]);
		$this->assertSame([false, 5, true], [$changed['has_password'], $changed['max_downloads'], $changed['one_time']], 'the rest stays');

		$before = Database::getFileSharingState($file);
		foreach ([
			[['colour' => 'red'], 'Unknown field: colour'], [['expiry_days' => '7'], 'expiry_days takes a whole number'],
			[['max_downloads' => -1], 'max_downloads takes a whole number'], [['one_time' => 1], 'one_time takes true or false'],
			[['on_limit_action' => 'burn'], 'on_limit_action takes'], [['password' => ''], 'password takes at least 8'],
			[['password' => 'short'], self::english('api.pw_short')], [['max_downloads' => 2], 'Already downloaded 3 times'],
			[['expiry_days' => 1, 'password' => 'short'], self::english('api.pw_short')], [[], 'at least one field'],
		] as [$fields, $reason]) {
			$refused = $patch($fields);
			$this->assertSame(400, $refused['status'], json_encode($fields));
			$this->assertStringContainsString($reason, $refused['error']);
		}
		$this->assertSame($before, Database::getFileSharingState($file), 'a refused change changes nothing');

		$theirs = self::storeFile('theirs.txt', 'content', ['user_id' => self::freshUser('httpapiother')]);
		$this->assertSame([404, 404], [$patch(['one_time' => true], $theirs)['status'], $patch(['one_time' => true], 'nosuchfile')['status']]);
		$reader = 'fh_' . bin2hex(random_bytes(24));
		Database::createApiKey($owner, hash('sha256', $reader), 'fh_x', 'reader', ['read', 'upload', 'delete']);
		$this->assertSame([403, 'edit'], [$patch(['one_time' => false], null, $reader)['status'], $patch(['one_time' => false], null, $reader)['needs']]);
	}

	public function testACollectionIsMadeAndFilledByAScript(): void
	{
		$owner = self::freshUser('httpapialbums');
		[$key] = self::key($owner);
		$own = static fn(string $name, array $extra = []): string => self::storeFile($name, 'content', ['user_id' => $owner] + $extra);
		[$one, $two, $later] = [$own('one.txt'), $own('two.txt'), $own('later.txt')];
		$locked = $own('locked.txt', ['password_hash' => password_hash('its password', PASSWORD_BCRYPT, ['cost' => 4])]);
		$theirs = self::storeFile('theirs.txt', 'content', ['user_id' => self::freshUser('httpapineighbour')]);
		$make = static fn(array $fields): array => self::ask($key, 'collections', 'POST', $fields);

		$made = $make(['name' => 'Holiday', 'file_ids' => [$one, $two, $locked, $theirs], 'password' => 'correct horse', 'expiry_days' => 30]);
		$this->assertSame([201, 'Holiday', 2, true], [$made['status'], $made['name'], $made['file_count'], $made['has_password']], json_encode($made));
		$this->assertEqualsCanonicalizing(['locked.txt', $theirs], $made['skipped'], 'without its password and not of this account');

		$wrong = $make(['file_ids' => [$one, $locked], 'passwords' => [$locked => 'guess']]);
		$this->assertSame([403, [$locked]], [$wrong['status'], $wrong['wrong']]);
		$this->assertSame(2, $make(['file_ids' => [$one, $locked], 'passwords' => [$locked => 'its password']])['file_count']);
		foreach ([[$one], [], 'text', [1, 2], array_fill(0, 201, $one)] as $i => $ids) {
			$this->assertSame($i === 4 ? 413 : 400, $make(['file_ids' => $ids])['status'], (string) $i);
		}

		$added = self::ask($key, 'collections/' . $made['id'] . '/files', 'POST', ['file_ids' => [$later, $one, $locked]]);
		$this->assertSame([200, 1, ['locked.txt']], [$added['status'], $added['added'], $added['skipped']], 'one was there already');
		$shown = self::ask($key, 'collections/' . $made['id']);
		$this->assertSame(['one.txt', 'two.txt', 'later.txt'], array_column($shown['files'], 'name'));
		$this->assertCount(2, self::ask($key, 'collections')['collections']);

		$this->insertCollection('neighbours', 'Not mine', (int) Database::getUserByEmailOrUsername('httpapineighbour')['id']);
		$this->assertSame([404, 404, 404], [
			self::ask($key, 'collections/neighbours')['status'],
			self::ask($key, 'collections/neighbours/files', 'POST', ['file_ids' => [$one]])['status'],
			self::ask($key, 'collections/' . $made['id'] . '/members')['status'],
		]);

		self::setting('collection_protected_file_policy', 'require_collection_password');
		$open = $make(['file_ids' => [$one, $locked], 'passwords' => [$locked => 'its password']]);
		$this->assertSame([400, self::english('api.collection_password_required_for_protected')], [$open['status'], $open['error']]);
	}

	public function testAGroupWithoutCollectionsHasNoneInTheApiEither(): void
	{
		$groups = Database::table('groups');
		$pdo = Database::getInstance();
		$group = $pdo->query("SELECT `id`, `permissions` FROM `{$groups}` WHERE `is_default` = 1")->fetch(PDO::FETCH_ASSOC);
		$owner = self::freshUser('httpapigroup');
		[$key] = self::key($owner);
		$files = [self::storeFile('one.txt', 'x', ['user_id' => $owner]), self::storeFile('two.txt', 'x', ['user_id' => $owner])];
		$set = static fn(string $rights): bool => $pdo->prepare("UPDATE `{$groups}` SET `permissions` = ? WHERE `id` = ?")->execute([$rights, $group['id']]);
		$rights = Permissions::parse($group['permissions']);
		try {
			$set(implode(',', array_diff($rights, ['myfiles.coll_create'])));
			$this->assertSame([200, 403], [self::ask($key, 'collections')['status'], self::ask($key, 'collections', 'POST', ['file_ids' => $files])['status']]);
			$set(implode(',', array_filter($rights, static fn(string $right): bool => !str_starts_with($right, 'myfiles.coll'))));
			$this->assertSame(403, self::ask($key, 'collections')['status']);
		} finally {
			$set((string) $group['permissions']);
		}
	}

	public function testScriptsOfOtherPagesMayReadWhatTheyNeed(): void
	{
		$asked = self::request('OPTIONS', '/api/v1/files');
		$this->assertSame(204, $asked['status']);
		$headers = implode("\n", $asked['headers']);
		$this->assertMatchesRegularExpression('/^Access-Control-Allow-Methods: .*PATCH/mi', $headers);
		foreach (['X-RateLimit-Remaining', 'Retry-After'] as $name) {
			$this->assertMatchesRegularExpression('/^Access-Control-Expose-Headers: .*' . $name . '/mi', $headers);
		}
	}

	public function testApiV1RateLimitsEachKeyIndependently(): void
	{
		$owner = self::freshUser('httpapitwokeys');
		[$one, $oneId] = self::key($owner);
		[$two, $twoId] = self::key($owner);
		$this->assertSame(200, self::call($one, 'stats')['status']);
		$this->assertSame(200, self::request('GET', '/api/v1/stats', null, ['X-API-Key: ' . $two])['status']);

		$expected = ['key:' . $oneId . '|api', 'key:' . $twoId . '|api'];
		$stmt = Database::getInstance()->prepare(
			'SELECT `bucket` FROM `' . Database::table('rate_limits') . '` WHERE `bucket` IN (?, ?)'
		);
		$stmt->execute($expected);
		$this->assertEqualsCanonicalizing($expected, $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testTheKeyAuthenticatedApiSetsNoSessionCookie(): void
	{
		$owner = self::freshUser('httpapicookie');
		[$key] = self::key($owner);
		$accepted = self::call($key, 'whoami');
		$this->assertSame(200, $accepted['status']);
		$this->assertSame([], preg_grep('/^Set-Cookie:/i', $accepted['headers']));

		$this->assertTrue(Database::updateUserStatus($owner, 0));
		$refused = self::call($key, 'whoami');
		$this->assertSame(401, $refused['status']);
		$this->assertSame([], preg_grep('/^Set-Cookie:/i', $refused['headers']));
	}

	public function testHeadAnswersLikeGetAndCountsNothing(): void
	{
		$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
		$id = self::storeFile('pixel.png', $png, ['mime_type' => 'image/png']);
		$count = static fn(): int => (int) Database::getInstance()->query(
			'SELECT `downloads` FROM `' . Database::table('files') . "` WHERE `id` = '{$id}'"
		)->fetchColumn();
		foreach (['embed', 'preview'] as $action) {
			$head = self::request('HEAD', "/api.php?action={$action}&id={$id}");
			$this->assertSame(200, $head['status'], $action);
			$this->assertSame('image/png', $head['fields']['content-type'] ?? null);
			$this->assertSame((string) strlen($png), $head['fields']['content-length'] ?? null);
			$this->assertSame('', $head['body']);
		}
		$this->assertSame(0, $count());
		$this->assertSame($png, self::request('GET', "/api.php?action=embed&id={$id}")['body']);
		$this->assertSame(1, $count());
		$this->assertSame(404, self::request('HEAD', '/api.php?action=embed&id=doesnotexist1')['status']);

		[$key] = self::key(self::freshUser('httphead'));
		$this->assertSame(200, self::call($key, 'stats', 'HEAD')['status']);
		$this->assertSame(405, self::request('HEAD', '/api.php?action=verify_email&token=' . str_repeat('a', 64), null, [], false)['status'], 'a link checker activates nothing');
	}

	public function testTheDescribedAddressesWork(): void
	{
		$userId = self::freshUser('httpdocs');
		[$key] = self::key($userId);
		$id = self::storeFile('doc.txt', 'content', ['user_id' => $userId]);
		$page = (string) file_get_contents(PROJECT_ROOT . '/docs/API.md');
		$this->assertSame(10, preg_match_all('#^\| `(GET|POST|PATCH|DELETE) /api/v1/(\S+)` \|#m', $page, $rows, PREG_SET_ORDER));
		$other = self::storeFile('other.txt', 'content', ['user_id' => $userId]);
		$third = self::storeFile('third.txt', 'content', ['user_id' => $userId]);
		$this->insertCollection('docalbum', 'Album', $userId);
		$fields = [
			'PATCH files/{id}' => ['expiry_days' => 7],
			'POST collections' => ['name' => 'Holiday', 'file_ids' => [$id, $other]],
			'POST collections/{id}/files' => ['file_ids' => [$third]],
		];
		usort($rows, static fn(array $a, array $b): int => ($a[1] === 'DELETE') <=> ($b[1] === 'DELETE'));
		foreach ($rows as [, $method, $path]) {
			$real = str_replace('{id}', str_starts_with($path, 'collections') ? 'docalbum' : $id, $path);
			$answer = self::ask($key, $real, $method, $fields["{$method} {$path}"] ?? null);
			$this->assertSame("{$method} {$path}" === 'POST collections' ? 201 : 200, $answer['status'], $method . ' ' . $path);
			if ($method === 'POST' && $path === 'collections') {
				preg_match('/```json\n(\{\n  "id".*?)```/s', $page, $sample);
				unset($answer['status']);
				$this->assertSame(array_keys(json_decode($sample[1], true)), array_keys($answer));
			}
		}
		$this->assertSame(404, self::call($key, 'files/' . $id)['status'], 'deleted by the example');

		preg_match('/```json\n(\{\n.*?)```/s', $page, $sample);
		$listed = json_decode(str_replace('…', '', $sample[1]), true);
		self::storeFile('second.txt', 'content', ['user_id' => $userId]);
		$real = json_decode(self::call($key, 'files?per_page=1')['body'], true);
		$this->assertSame(array_keys($listed), array_keys($real));
		$this->assertSame(array_keys($listed['files'][0]), array_keys($real['files'][0]));
	}

	public function testEveryAccountCanReadTheDescriptionWithTheAddressOfThisSite(): void
	{
		$this->assertFalse(self::getJson('/api.php?action=user_doc&name=api')['success'] ?? true, 'not for a guest');
		self::signInFresh('httpdocreader');
		$doc = self::getJson('/api.php?action=user_doc&name=api');
		$this->assertTrue($doc['success'] ?? false, json_encode($doc));
		$this->assertStringContainsString(self::$base . '/api/sharex', $doc['markdown']);
		$this->assertStringNotContainsString('files.example.com', $doc['markdown']);
		foreach (['storage', '../README', ''] as $name) {
			$this->assertFalse(self::getJson('/api.php?action=user_doc&name=' . urlencode($name))['success'] ?? true, $name);
		}
		$this->assertStringContainsString("openDocModal('api')", self::request('GET', '/panel.php?tab=myfiles')['body']);
	}
}
