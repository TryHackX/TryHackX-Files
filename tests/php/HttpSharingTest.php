<?php

final class HttpSharingTest extends HttpTestCase
{
	private static function fileRowExists(string $id): bool
	{
		$stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$stmt->execute([$id]);
		return (int) $stmt->fetchColumn() === 1;
	}

	/** @return array<string, array{0: bool}> */
	public static function storedDeleteTokens(): array
	{
		return ['hashed' => [true], 'plain, from an old version' => [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('storedDeleteTokens')]
	public function testDeleteCapabilityGetOnlyRendersNoStorePostForm(bool $hashed): void
	{
		$token = 'delete-capability-' . bin2hex(random_bytes(12));
		$id = self::storeFile('delete-me.bin', 'delete-link fixture', [
			'delete_token' => $hashed ? password_hash($token, PASSWORD_BCRYPT, ['cost' => 4]) : $token,
		]);

		$get = self::request('GET', '/api.php?action=delete_link&id=' . $id . '&token=' . rawurlencode($token));
		$this->assertSame(200, $get['status']);
		$this->assertContains('Cache-Control: no-store, private, max-age=0', $get['headers']);
		$this->assertStringContainsString('<form method="post"', $get['body']);
		$this->assertStringNotContainsString('confirm=1', $get['body']);
		$this->assertSame(1, preg_match('/name="nonce" value="([a-f0-9]{64})"/', $get['body'], $match));
		$this->assertTrue(self::fileRowExists($id), 'GET/prefetch must never delete');

		$form = ['Content-Type: application/x-www-form-urlencoded'];
		self::$cookies = ['lang' => 'en'];
		$late = self::request('POST', '/api.php?action=delete_link', http_build_query(['id' => $id, 'token' => $token, 'nonce' => $match[1]]), $form);
		$this->assertSame(409, $late['status']);
		$this->assertStringContainsString(explode(':name', self::english('dellink.expired_body'))[0], html_entity_decode($late['body'], ENT_QUOTES, 'UTF-8'));
		$this->assertTrue(self::fileRowExists($id), 'an old question deletes nothing');
		$this->assertSame(1, preg_match('/name="nonce" value="([a-f0-9]{64})"/', $late['body'], $match), 'and is asked again at once');
		$fields = http_build_query(['id' => $id, 'token' => $token, 'nonce' => $match[1]]);
		$this->assertSame(200, self::request('POST', '/api.php?action=delete_link', $fields, $form)['status']);
		$this->assertFalse(self::fileRowExists($id));
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/' . $id);
		$this->assertNotSame(200, self::request('POST', '/api.php?action=delete_link', $fields, $form)['status']);
	}

	/** @return array<string, array{0: string}> */
	public static function sharedThings(): array
	{
		return ['a file' => ['file'], 'a collection' => ['collection']];
	}

	/** @return array{0: callable(array<string, mixed>): array<string, mixed>, 1: callable(): array<string, mixed>, 2: callable(): array<string, mixed>} */
	private static function shared(string $kind, int $owner, array $fields): array
	{
		if ($kind === 'file') {
			$id = self::storeFile('mine.txt', 'content', $fields + ['user_id' => $owner]);
			$row = static fn(): array => Database::getInstance()->query('SELECT * FROM `' . Database::table('files') . "` WHERE `id` = '{$id}'")->fetch(PDO::FETCH_ASSOC);
			return [
				static fn(array $input): array => self::postJson('/api.php?action=user_set_file_options&lang=en', ['file_id' => $id] + $input),
				$row,
				static fn(): array => self::postJson('/api.php?action=get_download_token&lang=en', ['id' => $id]),
			];
		}
		$id = bin2hex(random_bytes(8));
		self::insertRow('collections', $fields + [
			'id' => $id, 'name' => 'Trip', 'user_id' => $owner, 'delete_token' => self::TOKEN_HASH, 'created_at' => time(),
		]);
		self::insertRow('collection_files', ['collection_id' => $id, 'file_id' => self::storeFile('mine.txt', 'content', ['user_id' => $owner])]);
		return [
			static fn(array $input): array => self::postJson('/api.php?action=user_update_collection&lang=en', ['id' => $id, 'name' => 'Trip'] + $input),
			static fn(): array => Database::getInstance()->query('SELECT * FROM `' . Database::table('collections') . "` WHERE `id` = '{$id}'")->fetch(PDO::FETCH_ASSOC),
			static fn(): array => self::postJson('/api.php?action=collection_zip_token&lang=en', ['id' => $id]),
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('sharedThings')]
	public function testChangingOneOptionLeavesAClosedLinkClosed(string $kind): void
	{
		$owner = self::signInFresh('sharing' . $kind);
		$past = time() - 86400;
		[$change, $row] = self::shared($kind, $owner, [
			'expires_at' => $past, 'one_time' => 1, 'consumed_at' => $past, 'max_downloads' => 9, 'on_limit_action' => 'delete',
		]);

		$this->assertTrue($change(['password' => 'Tajne-haslo-1'])['success']);
		$after = $row();
		$this->assertTrue(password_verify('Tajne-haslo-1', $after['password_hash']));
		$this->assertSame(
			[$past, 1, $past, 9, 'delete'],
			[(int) $after['expires_at'], (int) $after['one_time'], (int) $after['consumed_at'], (int) $after['max_downloads'], $after['on_limit_action']]
		);
		$this->assertTrue($change(['one_time' => true])['success']);
		$this->assertNotNull($row()['consumed_at'], 'ticked already: nothing changes');

		$this->assertTrue($change(['rearm' => true])['success']);
		$this->assertSame([$past, null], [(int) $row()['expires_at'], $row()['consumed_at']]);
		$this->assertTrue($change(['expiry_days' => 3])['success']);
		$this->assertEqualsWithDelta(time() + 3 * 86400, (int) $row()['expires_at'], 30);
		$this->assertTrue($change(['expiry_days' => 0, 'one_time' => false, 'max_downloads' => 0, 'clear_password' => true])['success']);
		$open = $row();
		$this->assertSame([null, 0, null, null], [$open['expires_at'], (int) $open['one_time'], $open['max_downloads'], $open['password_hash']]);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('sharedThings')]
	public function testALimitBelowTheCounterIsRefused(string $kind): void
	{
		$owner = self::signInFresh('counted' . $kind);
		[$change, $row] = self::shared($kind, $owner, ['downloads' => 5]);

		$refused = $change(['max_downloads' => 5, 'password' => 'Tajne-haslo-1']);
		$this->assertFalse($refused['success']);
		$this->assertStringContainsString('5 times', $refused['error']);
		$this->assertSame([null, null], [$row()['max_downloads'], $row()['password_hash']], 'and nothing is half saved');
		$this->assertTrue($change(['max_downloads' => 6])['success']);
		$this->assertSame(6, (int) $row()['max_downloads']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('sharedThings')]
	public function testTheOwnerMayFetchWhatIsClosedToOthers(string $kind): void
	{
		$owner = self::signInFresh('closed' . $kind);
		$closed = [
			'expired' => ['expires_at' => time() - 10], 'already' => ['one_time' => 1, 'consumed_at' => 5],
			'limit' => ['max_downloads' => 2, 'downloads' => 2],
		];
		$things = array_map(static fn(array $fields): array => self::shared($kind, $owner, $fields), $closed);
		foreach ($things as $why => [, , $token]) {
			$this->assertTrue($token()['success'] ?? false, $why);
		}
		self::signInFresh('stranger' . $kind);
		foreach ($things as $why => [, , $token]) {
			$answer = $token();
			$this->assertFalse($answer['success'], $why);
			$this->assertStringContainsString($why, $answer['error']);
		}
	}

	public function testACollectionNamesTheFilesItCannotGiveOut(): void
	{
		$owner = self::freshUser('httpzipowner');
		$past = time() - 10;
		$files = [
			self::storeFile('plain.txt', 'content'),
			self::storeFile('late.txt', 'content', ['expires_at' => $past]),
			self::storeFile('single.txt', 'content', ['one_time' => 1, 'consumed_at' => $past]),
			self::storeFile('capped.txt', 'content', ['max_downloads' => 2, 'downloads' => 2, 'user_id' => $owner]),
		];
		$collection = static function (array $ids): string {
			$id = bin2hex(random_bytes(8));
			self::insertRow('collections', ['id' => $id, 'name' => 'Trip', 'delete_token' => self::TOKEN_HASH, 'created_at' => time()]);
			foreach ($ids as $position => $file) {
				self::insertRow('collection_files', ['collection_id' => $id, 'file_id' => $file, 'position' => $position]);
			}
			return $id;
		};
		$all = $collection($files);
		$dead = $collection(array_slice($files, 1));
		$token = static fn(string $id): array => self::postJson('/api.php?action=collection_zip_token&lang=en', ['id' => $id]);

		self::freshSession();
		$page = self::request('GET', '/collection.php?lang=en&id=' . $all)['body'];
		$this->assertSame(3, substr_count($page, 'coll-file is-closed'));
		$this->assertStringContainsString('no longer be downloaded: 3', $page);
		foreach (['expired', 'used', 'limit'] as $reason) {
			$this->assertStringContainsString('<span class="cs">' . self::english('collection.closed_' . $reason) . '</span>', $page);
		}
		$this->assertSame(['late.txt', 'single.txt', 'capped.txt'], $token($all)['skipped'] ?? null);
		$this->assertSame(self::english('collection.none_available'), $token($dead)['error'] ?? null);

		self::signIn('httpzipowner');
		$this->assertSame(['late.txt', 'single.txt'], $token($all)['skipped'] ?? null, 'their own file needs no link');
		$this->assertTrue($token($dead)['success'] ?? false);
	}

	public function testCollectionZipTokenForMissingCollection(): void
	{
		self::freshSession();
		$answer = self::postJson('/api.php?action=collection_zip_token', ['id' => 'deadbeefdeadbeef']);
		$this->assertSame(200, $answer['status']);
		$this->assertFalse($answer['success'] ?? true);
		$this->assertArrayNotHasKey('token', $answer);
	}

	public function testAFileWhoseDiskIsAwayIsNotCalledDeleted(): void
	{
		$id = self::storeFile('away.txt', 'content');
		$collection = bin2hex(random_bytes(8));
		self::insertRow('collections', ['id' => $collection, 'name' => 'Trip', 'delete_token' => self::TOKEN_HASH, 'created_at' => time()]);
		self::insertRow('collection_files', ['collection_id' => $collection, 'file_id' => $id]);
		$pages = ['/download.php?id=' . $id => 'download.err_unavailable', '/collection.php?id=' . $collection => 'collection.err_unavailable'];
		foreach (array_keys($pages) as $path) {
			$this->assertSame(200, self::request('GET', $path)['status'], $path);
		}
		$disk = TEST_HTTP_DATA . '/disk';
		rename(TEST_HTTP_UPLOADS, $disk);
		mkdir(TEST_HTTP_UPLOADS);
		try {
			foreach ($pages as $path => $text) {
				$page = self::request('GET', $path . '&lang=en');
				$this->assertSame(503, $page['status'], $path);
				$this->assertSame('600', $page['fields']['retry-after'] ?? null);
				$this->assertStringContainsString(self::english($text), $page['body']);
			}
			$this->assertSame(404, self::request('GET', '/download.php?id=0000000000000000')['status']);
			$this->assertStringContainsString("File {$id} is in the database", (string) file_get_contents(self::phpLog()));
		} finally {
			self::removeTree(TEST_HTTP_UPLOADS);
			rename($disk, TEST_HTTP_UPLOADS);
		}
		foreach (array_keys($pages) as $path) {
			$this->assertSame(200, self::request('GET', $path)['status'], $path);
		}
	}

	public function testDeadLinksAnswerNotFoundOrGone(): void
	{
		$noindex = '<meta name="robots" content="noindex">';
		foreach ([
			'/download.php',
			'/download.php?id=not-an-id',
			'/download.php?id=0000000000000000',
			'/collection.php',
			'/collection.php?id=not-an-id',
			'/collection.php?id=0000000000000000',
		] as $path) {
			$page = self::request('GET', $path);
			$this->assertSame(404, $page['status'], $path);
			$this->assertStringContainsString($noindex, $page['body'], $path);
		}

		$suffix = bin2hex(random_bytes(4));
		$collection = static function (string $id, array $fields = []) use ($suffix): string {
			self::insertRow('collections', $fields + [
				'id' => $id . $suffix,
				'name' => $id,
				'delete_token' => self::TOKEN_HASH,
				'downloads' => 0,
				'created_at' => time() - 7200,
			]);
			return $id . $suffix;
		};
		self::setting('search_engines', '1');
		$live = self::request('GET', '/collection.php?id=' . $collection('httplive'));
		$this->assertSame(200, $live['status']);
		$this->assertStringNotContainsString($noindex, $live['body']);

		$gone = [
			$collection('httpexpired', ['expires_at' => time() - 60]) => ['collection', 'collection.err_expired'],
			$collection('httpusedup', ['one_time' => 1, 'consumed_at' => time() - 60]) => ['collection', 'collection.err_used'],
			$collection('httpcapped', ['max_downloads' => 1, 'downloads' => 1]) => ['collection', 'collection.err_limit'],
			self::storeFile('expired.txt', 'expired', ['expires_at' => time() - 60]) => ['download', 'download.err_expired'],
			self::storeFile('once.txt', 'once', ['one_time' => 1, 'consumed_at' => time() - 60]) => ['download', 'download.err_used'],
			self::storeFile('capped.txt', 'capped', ['max_downloads' => 2, 'downloads' => 2]) => ['download', 'download.err_limit'],
		];
		foreach ($gone as $id => [$page, $key]) {
			$res = self::request('GET', '/' . $page . '.php?id=' . $id . '&lang=en');
			$this->assertSame(410, $res['status'], $key);
			$this->assertStringContainsString($noindex, $res['body'], $key);
			$this->assertStringContainsString('<p>' . self::english($key) . '</p>', $res['body'], $key);
			$this->assertStringContainsString('<h1>' . self::english($page . '.gone_title') . '</h1>', $res['body'], $key);
			$this->assertStringNotContainsString('data-download-action="download"', $res['body'], $key);
			$this->assertStringNotContainsString('data-collection-download', $res['body'], $key);
		}
		$liveFile = self::request('GET', '/download.php?id=' . self::storeFile('live.txt', 'live') . '&lang=en');
		$this->assertSame(200, $liveFile['status']);
		$this->assertStringContainsString('data-download-action="download"', $liveFile['body']);
	}

	public function testEmbedCodesAreNotOfferedForOneTimeOrCappedImages(): void
	{
		$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
		$pages = [];
		foreach (['plain' => [], 'once' => ['one_time' => 1], 'capped' => ['max_downloads' => 5]] as $label => $options) {
			$id = self::storeFile('pixel.png', $png, $options + ['mime_type' => 'image/png']);
			$pages[$label] = self::request('GET', '/download.php?id=' . $id);
		}

		$this->assertSame(200, $pages['plain']['status']);
		$this->assertStringContainsString('id="embedToggleBtn"', $pages['plain']['body']);
		foreach (['once', 'capped'] as $label) {
			$this->assertSame(200, $pages[$label]['status'], $label);
			$this->assertStringNotContainsString('id="embedToggleBtn"', $pages[$label]['body'], $label);
			$this->assertStringNotContainsString('action=embed', $pages[$label]['body'], $label);
		}
	}
}
