<?php

final class HttpRefusalTest extends HttpTestCase
{
	private const PERSON = ['Sec-Fetch-Mode: navigate', 'Accept: text/html,application/xhtml+xml'];

	protected function setUp(): void
	{
		parent::setUp();
		self::freshSession();
		self::$cookies['lang'] = 'en';
	}

	/** @return array{status: int, body: string, headers: list<string>, fields: array<string, string>} */
	private static function pay(string $action, array $fields = [], bool $withCsrf = true): array
	{
		return self::request(
			'POST',
			'/api.php?action=' . $action . '&plan=1',
			http_build_query($fields + ($withCsrf ? ['_csrf' => self::$csrf] : []) + ['_idempotency_key' => bin2hex(random_bytes(12))]),
			['Content-Type: application/x-www-form-urlencoded'],
			false
		);
	}

	private function assertGoesTo(string $address, array $answer): void
	{
		$this->assertSame([303, self::$base . $address], [$answer['status'], $answer['fields']['location'] ?? '']);
	}

	private static function ban(string $ip): void
	{
		self::insertRow('blacklists', ['type' => 'ip', 'value' => $ip, 'reason' => 'test', 'created_at' => time()]);
	}

	public function testARefusedCheckoutReturnsToItsPageWithAReason(): void
	{
		$this->assertGoesTo('/premium.php?err=login', self::pay('checkout'));
		$this->assertGoesTo('/panel.php?tab=myads&aderr=login', self::pay('ad_checkout'));
		$this->assertGoesTo('/premium.php?err=csrf', self::pay('checkout', [], false));

		self::signInFresh('httprefusedbuyer');
		$key = ['_idempotency_key' => 'order-' . bin2hex(random_bytes(12))];
		self::setting('maintenance_mode', '1');
		$this->assertGoesTo('/premium.php?err=maintenance', self::pay('checkout', $key));
		self::setting('maintenance_mode', '0');
		$this->assertStringNotContainsString('err=repeat', self::pay('checkout', $key)['fields']['location'] ?? '', 'the refused try did not use the key up');
		$this->assertGoesTo('/premium.php?err=repeat', self::pay('checkout', $key));

		self::useUp(RateLimiter::bucketFor(self::$ip, 'write'), 'write');
		$this->assertGoesTo('/premium.php?err=busy', self::pay('checkout'));
		self::ban(self::$ip);
		$this->assertGoesTo('/panel.php?tab=myads&aderr=banned', self::pay('ad_checkout'));
		$this->assertGoesTo('/premium.php?err=', self::request('GET', '/api.php?action=checkout', null, [], false));

		$english = require PROJECT_ROOT . '/src/lang/en.php';
		foreach (['login', 'csrf', 'busy', 'repeat', 'maintenance', 'banned'] as $code) {
			$this->assertArrayHasKey('premium.err_' . $code, $english);
			$this->assertArrayHasKey('myads.err_' . $code, $english);
		}
	}

	public function testALinkFromAMessageOpensAPageNotRawData(): void
	{
		$link = '/api.php?action=verify_email&token=' . str_repeat('a', 64) . '';
		self::setting('maintenance_mode', '1');
		$page = self::request('GET', $link, null, self::PERSON, false);
		$this->assertSame(503, $page['status']);
		$this->assertStringContainsString('<h1>' . self::english('error.maintenance_heading') . '</h1>', $page['body']);
		$script = self::request('GET', $link, null, ['Accept: */*'], false);
		$this->assertSame([503, 'maintenance'], [$script['status'], json_decode($script['body'], true)['code'] ?? null]);
		self::setting('maintenance_mode', '0');
		$this->assertSame(302, self::request('GET', $link, null, self::PERSON, false)['status'], 'afterwards the link works again');

		foreach ([
			['/api.php?action=user_files', 401, 'error.sign_in_heading', '/?action=login'],
			['/api.php?action=no_such_thing', 404, 'error.not_found_heading', '/'],
			['/api.php?action=info&id=0000000000000000', 404, 'error.not_found_heading', '/'],
		] as [$path, $status, $heading, $onward]) {
			$page = self::request('GET', $path . '', null, self::PERSON, false);
			$this->assertSame($status, $page['status'], $path);
			$this->assertStringContainsString('<h1>' . self::english($heading) . '</h1>', $page['body'], $path);
			$this->assertStringContainsString('class="onward" href="' . self::$base . $onward . '"', $page['body'], $path);
			$this->assertStringStartsWith('{"success":false', self::request('GET', $path, null, ['Sec-Fetch-Mode: cors', 'Accept: text/html'], false)['body'], $path);
		}

		self::ban(self::$ip);
		$banned = self::request('GET', $link, null, self::PERSON, false);
		$this->assertSame(403, $banned['status']);
		$this->assertStringContainsString(self::english('error.banned_message'), $banned['body']);
	}

	public function testEveryKindOfBadRequestHasItsOwnText(): void
	{
		$log = static fn(): int => substr_count((string) file_get_contents(TEST_HTTP_DATA . '/server.err.log'), 'API failure');
		$before = $log();
		$this->assertSame([404, self::english('api.not_found')], array_values(array_intersect_key(self::getJson('/api.php?action=info&id=zzzz9'), ['status' => 1, 'error' => 1])));
		$this->assertSame(404, self::getJson('/api.php?action=preview&id=zzzz9')['status']);
		$this->assertSame([400, self::english('api.invalid_request')], array_values(array_intersect_key(self::getJson('/api.php?action=info'), ['status' => 1, 'error' => 1])));
		$this->assertSame($before, $log(), 'a mistake of the client is no failure of the server');
	}

	public function testATokenIsNotGivenForAFileThatCannotBeDownloaded(): void
	{
		$ask = static fn(string $id): array => self::postJson('/api.php?action=get_download_token', ['id' => $id]);
		$tokens = static fn(): int => (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('download_tokens') . '`')->fetchColumn();
		$before = $tokens();
		$this->assertSame(self::english('download.err_gone'), $ask('0000000000000000')['error']);
		foreach ([
			'download.err_expired' => ['expires_at' => time() - 60],
			'download.err_used' => ['one_time' => 1, 'consumed_at' => time() - 60],
			'download.err_limit' => ['max_downloads' => 1, 'downloads' => 1],
		] as $text => $columns) {
			$this->assertSame(self::english($text), $ask(self::storeFile('x.txt', 'x', $columns))['error']);
		}

		$guest = (int) GroupRepository::getBySlug('guest')['id'];
		$limit = static fn(string $column, int $value): bool => Database::getInstance()
			->prepare('UPDATE `' . Database::table('groups') . "` SET `{$column}` = ? WHERE `id` = ?")->execute([$value, $guest]);
		$file = self::storeFile('big.bin', str_repeat('x', 200));
		$limit('concurrent_downloads', 1);
		self::insertRow('active_downloads', ['ip_address' => self::$ip, 'file_id' => 'another', 'started_at' => time(), 'instance_id' => 't', 'heartbeat_at' => time()]);
		$this->assertSame(strtr(self::english('download.refused_parallel'), [':n' => '1']), $ask($file)['error']);
		$limit('concurrent_downloads', 0);
		$limit('transfer_quota_bytes', 100);
		$this->assertStringStartsWith(explode(':when', self::english('download.refused_transfer'))[0], $ask($file)['error']);
		$this->assertSame($before, $tokens(), 'none of the refusals left a token behind');
		$limit('transfer_quota_bytes', 0);
		$this->assertTrue($ask($file)['success']);
		self::insertRow('active_downloads', ['ip_address' => self::$ip, 'file_id' => $file, 'started_at' => time(), 'instance_id' => 't', 'heartbeat_at' => time()]);
		$limit('concurrent_downloads', 2);
		$this->assertTrue($ask($file)['success'], 'the same file may be asked for again');
		$limit('concurrent_connections_per_file', 1);
		$this->assertSame(self::english('download.refused_same_file'), $ask($file)['error']);
	}

	public function testALockedCollectionAsksForItsPasswordAgain(): void
	{
		self::insertRow('collections', [
			'id' => 'lockedcoll1', 'name' => 'Locked', 'delete_token' => 'secret', 'downloads' => 0, 'created_at' => time(),
			'password_hash' => password_hash('Collection1!', PASSWORD_BCRYPT, ['cost' => 4]),
		]);
		self::insertRow('collection_files', ['collection_id' => 'lockedcoll1', 'file_id' => self::storeFile('in.txt', 'in'), 'position' => 0]);
		$ask = static fn(): array => self::postJson('/api.php?action=collection_zip_token', ['id' => 'lockedcoll1']);
		$page = static fn(): string => self::request('GET', '/collection.php?id=lockedcoll1')['body'];
		$unlock = static fn(string $password): array => self::postJson('/api.php?action=verify_collection_password', ['id' => 'lockedcoll1', 'password' => $password]);
		$refused = function () use ($ask, $page): void {
			$answer = $ask();
			$this->assertSame([true, self::english('collection.unlock_expired')], [$answer['require_password'] ?? false, $answer['error']]);
			$this->assertArrayNotHasKey('token', $answer);
			$this->assertStringContainsString('id="collPwForm"', $page());
			$this->assertStringNotContainsString('in.txt', $page(), 'no file name before the password');
		};
		$refused();
		$this->assertFalse($unlock('Collection2!')['success']);
		$refused();

		$this->assertTrue($unlock('Collection1!')['success']);
		$this->assertStringContainsString('in.txt', $page());
		$this->assertStringNotContainsString('id="collPwForm"', $page());
		$answer = $ask();
		$this->assertTrue($answer['success']);
		[$until, $mac] = explode('.', $answer['unlock']);
		$this->assertSame(hash_hmac('sha256', 'lockedcoll1|' . $until, 'secret'), $mac, 'the proof the upload server checks');

		self::ageSessionTime('until', 3600);
		$refused();
		$unlock('Collection1!');
		Database::getInstance()->prepare('UPDATE `' . Database::table('collections') . '` SET `password_hash` = ? WHERE `id` = ?')
			->execute([password_hash('Changed1!', PASSWORD_BCRYPT, ['cost' => 4]), 'lockedcoll1']);
		$refused();
	}

	public function testThePagesExplainARefusalFromTheUploadServer(): void
	{
		$file = self::storeFile('page.txt', 'page');
		self::insertRow('collections', ['id' => 'refusedcoll', 'name' => 'Open', 'delete_token' => 'x', 'downloads' => 0, 'created_at' => time()]);
		foreach (['/download.php?id=' . $file, '/collection.php?id=refusedcoll'] as $page) {
			foreach (['busy', 'limit'] as $code) {
				$this->assertStringContainsString(self::english('download.refused_' . $code), self::request('GET', $page . '&refused=' . $code)['body'], $page);
			}
			$this->assertStringNotContainsString('role="alert">', explode('file-card', self::request('GET', $page . '&refused=hello')['body'])[0], $page);
		}
		$this->assertStringContainsString(self::english('download.refused_stale_home'), self::request('GET', '/index.php?msg=dl_stale')['body']);
	}

	public function testAnAbsurdPageNumberIsAnEmptyList(): void
	{
		self::signInAdmin();
		foreach (['notifications', 'list', 'admin_users', 'admin_audit_log', 'admin_collections', 'get_reported_files', 'premium_payments', 'admin_ip_bans'] as $action) {
			$answer = self::getJson('/api.php?action=' . $action . '&page=9223372036854775807');
			$this->assertSame([200, true], [$answer['status'], $answer['success'] ?? null], $action);
		}
	}
}
