<?php

require_once PROJECT_ROOT . '/src/includes/api/ReportController.php';

final class DomainHttpTest extends HttpTestCase
{
	private static array $ids = [];

	protected static function prepareScenario(): void
	{
		$pdo = Database::getInstance();
		Database::setSetting('ads_enabled', '1');
		Database::setSetting('ads_zones_disabled', '');
		Database::setSetting('concurrent_downloads_guest', '1');
		Database::setSetting('previews_by_server', '0');

		$owner = ['id' => self::freshUser('httpowner', 'HttpOwner1!')];
		$res = Database::adminUpdateUser(self::freshUser('httpmod', 'HttpMod1!x'), ['role' => 'moderator']);
		if (empty($res['success'])) {
			self::fail('Could not make the HTTP moderator: ' . json_encode($res));
		}

		self::$ids['plain'] = self::storeFile('a+b %41.png', 'plain-bytes', ['mime_type' => 'image/png']);
		self::$ids['once'] = self::storeFile('once.png', 'one-time-bytes', ['mime_type' => 'image/png', 'one_time' => 1]);
		self::$ids['big'] = self::storeFile('big.mp4', str_repeat('v', FileStreamer::STREAM_RANGE_CAP + 4096), ['mime_type' => 'video/mp4']);
		self::$ids['locked'] = self::storeFile('locked.png', 'locked-bytes', [
			'mime_type' => 'image/png',
			'password_hash' => password_hash('right-password', PASSWORD_BCRYPT, ['cost' => 4]),
		]);
		self::$ids['owned'] = self::storeFile('owned.bin', 'owned-bytes', [
			'mime_type' => 'application/octet-stream',
			'user_id' => (int) $owner['id'],
		]);
		self::$ids['locked2'] = self::storeFile('locked2.png', 'locked2-bytes', [
			'mime_type' => 'image/png',
			'password_hash' => password_hash('own-password', PASSWORD_BCRYPT, ['cost' => 4]),
		]);
		self::$ids['locked3'] = self::storeFile('locked3.png', 'locked3-bytes', [
			'mime_type' => 'image/png',
			'password_hash' => password_hash('third-password', PASSWORD_BCRYPT, ['cost' => 4]),
		]);
		self::$ids['capped'] = self::storeFile('capped.png', 'capped-bytes', ['mime_type' => 'image/png', 'max_downloads' => 5]);
		self::$ids['quota'] = self::storeFile('quota.txt', str_repeat('q', 600000), ['mime_type' => 'text/plain']);
		self::freshUser('httpboss', 'HttpBoss1!x', ['role' => 'admin']);
		self::$ids['collection'] = 'c' . bin2hex(random_bytes(6));
		$made = Database::createCollectionWithFiles(
			self::$ids['collection'],
			'Open collection',
			(int) $owner['id'],
			self::TOKEN_HASH,
			[self::$ids['plain'], self::$ids['once']],
			null,
			[],
			2
		);
		if (empty($made['success'])) {
			self::fail('Could not create the HTTP collection');
		}
		AdRepository::save(null, [
			'name' => 'Collection footer ad',
			'type' => 'image',
			'zone' => 'collection_bottom',
			'status' => 'active',
			'image_url' => 'https://ads.example.test/banner.png',
			'target_url' => 'https://ads.example.test/',
			'alt_text' => 'COLLECTION-BOTTOM-AD',
		]);

		Database::setSetting('premium_enabled', '1');
		Database::setSetting('invoice_enabled', '1');
		Database::setSetting('ads_selling_enabled', '1');
		Database::setSetting('payment_builtin_provider', 'payu');
		PaymentPlugins::save('payu', [
			'pos_id' => '300746',
			'client_id' => '300746',
			'client_secret' => 'fake-client-secret',
			'md5' => 'fake-md5-key',
			'currency' => 'PLN',
			'environment' => 'production',
		]);
		$group = GroupRepository::save(null, ['name' => 'HTTP premium ' . bin2hex(random_bytes(2))]);
		$plan = PlanRepository::save(null, [
			'name' => 'HTTP plan',
			'kind' => 'paid',
			'group_id' => (int) ($group['id'] ?? 0),
			'amount_minor' => 1900,
			'currency' => 'PLN',
			'duration_days' => 30,
			'checkout_type' => 'builtin',
			'enabled' => 1,
		]);
		$package = AdPackageRepository::save(null, [
			'name' => 'HTTP banner',
			'zone' => 'home_top',
			'amount_minor' => 1000,
			'currency' => 'PLN',
			'duration_days' => 30,
			'enabled' => 1,
		]);
		$draft = AdLifecycle::createDraft((int) $owner['id'], AdPackageRepository::get((int) ($package['id'] ?? 0)) ?? [], [
			'name' => 'HTTP campaign',
			'target_url' => 'https://ads.example.test/campaign',
			'alt_text' => 'HTTP campaign',
		]);
		if (empty($group['success']) || empty($plan['success']) || empty($package['success']) || empty($draft['success'])) {
			self::fail('Could not prepare the checkout fixtures');
		}
		$pdo->prepare("UPDATE `" . Database::table('ads') . "` SET `image_path` = ?, `image_mime` = 'image/png' WHERE `id` = ?")
			->execute([bin2hex(random_bytes(16)) . '.png', (int) $draft['id']]);
		self::$ids['plan'] = (string) $plan['id'];
		self::$ids['group'] = (string) $group['id'];
		self::$ids['ad'] = (string) $draft['id'];
	}

	protected static function serverEnvironment(): array
	{
		$port = self::reserveFreePort();
		self::startProcess('payu', [
			PHP_BINARY, '-S', '127.0.0.1:' . $port, PROJECT_ROOT . '/tests/php/fixtures/fake_payments.php',
		], PROJECT_ROOT . '/tests/php/fixtures');
		return ['TEST_PAYU_HOST' => 'http://127.0.0.1:' . $port];
	}

	public function testDownloadPageShowsTheStoredNameUntouched(): void
	{
		$res = self::request('GET', '/download.php?id=' . self::$ids['plain']);
		$this->assertSame(200, $res['status']);
		$this->assertStringContainsString('<title>a+b %41.png', $res['body']);
		$this->assertStringNotContainsString('a b A.png', $res['body']);
	}

	public function testOneTimeFileGetsNoInlinePreviewOnThePageOrTheApi(): void
	{
		$plain = self::request('GET', '/download.php?id=' . self::$ids['plain']);
		$this->assertStringContainsString('action=preview&id=' . self::$ids['plain'] . '" alt=', $plain['body']);

		$once = self::request('GET', '/download.php?id=' . self::$ids['once']);
		$this->assertStringContainsString('preview-withheld', $once['body']);
		$this->assertStringNotContainsString('data-thumb-fallback', $once['body'], 'a thumbnail would already show the picture');
		$this->assertStringNotContainsString('<img src="' . self::$base . '/api.php?action=preview', $once['body']);

		$api = self::json('GET', '/api.php?action=preview&id=' . self::$ids['once']);
		$this->assertSame(403, $api['status']);
		$this->assertSame('one_time', $api['preview_withheld'] ?? null);

		$bytes = self::request('GET', '/api.php?action=preview&id=' . self::$ids['plain'], null, ['X-Forwarded-For: 203.0.113.11']);
		$this->assertSame(200, $bytes['status']);
		$this->assertSame('plain-bytes', $bytes['body']);
	}

	public function testLargePreviewsAreSlicedAndGiveTheirSlotBack(): void
	{
		self::emptyTables('active_downloads');
		for ($i = 0; $i < 3; $i++) {
			$res = self::request('GET', '/api.php?action=preview&id=' . self::$ids['big'], null, [
				'X-Forwarded-For: 203.0.113.12',
				'Range: bytes=0-',
			]);
			$this->assertSame(206, $res['status']);
			$this->assertSame(FileStreamer::STREAM_RANGE_CAP, strlen($res['body']));
		}
		$this->assertSame(0, (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('active_downloads') . "`"
		)->fetchColumn(), 'previews are not listed as downloads the upload server would count');
	}

	public function testPreviewUnlockSharesTheFailedPasswordBudget(): void
	{
		self::freshSession();
		$ip = '203.0.113.77';
		for ($i = 0; $i < 20; $i++) {
			$wrong = self::json('POST', '/api.php?action=preview_auth', ['id' => self::$ids['locked'], 'pw' => 'guess-' . $i], $ip);
			$this->assertFalse($wrong['success'] ?? true);
			$this->assertTrue($wrong['require_password'] ?? false);
		}
		$blocked = self::json('POST', '/api.php?action=preview_auth', ['id' => self::$ids['locked'], 'pw' => 'right-password'], $ip);
		$this->assertSame(429, $blocked['status'], 'the right password no longer helps once the budget is spent');

		$other = self::json('POST', '/api.php?action=preview_auth', ['id' => self::$ids['locked'], 'pw' => 'right-password'], '203.0.113.78');
		$this->assertTrue($other['success'] ?? false, json_encode($other));
	}

	public function testModeratorsReachTheCollectionsTheyMayManage(): void
	{
		self::freshSession();
		$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpmod', 'password' => 'HttpMod1!x']);
		$this->assertTrue($login['success'] ?? false, json_encode($login));

		$list = self::json('GET', '/api.php?action=admin_collections');
		$this->assertSame(200, $list['status'], json_encode($list));
		$this->assertTrue($list['success'] ?? false);
		$this->assertSame(200, self::json('GET', '/api.php?action=collection_facets')['status']);
	}

	public function testCollectionFooterAdRendersOnAnOpenCollection(): void
	{
		self::$cookies = [];
		$res = self::request('GET', '/collection.php?id=' . self::$ids['collection']);
		$this->assertSame(200, $res['status']);
		$this->assertSame(1, substr_count($res['body'], 'COLLECTION-BOTTOM-AD'));
	}

	public function testCleaningAnAccountRemovesRowsAndBytesTogether(): void
	{
		self::freshSession();
		$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpboss', 'password' => 'HttpBoss1!x'], '203.0.113.50');
		$this->assertTrue($login['success'] ?? false, json_encode($login));
		$owner = Database::getUserByEmailOrUsername('httpowner');

		$res = self::json('POST', '/api.php?action=admin_user_action', [
			'user_id' => (int) $owner['id'],
			'action' => 'clean',
		], '203.0.113.50');
		$this->assertTrue($res['success'] ?? false, json_encode($res));
		$this->assertSame(0, (int) (Database::getUserStats((int) $owner['id'])['files_count'] ?? -1));
		$this->assertDirectoryDoesNotExist(TEST_HTTP_UPLOADS . '/' . self::$ids['owned']);
	}

	public function testReportValidationIsLabelledByKindNotByWording(): void
	{
		self::freshSession();
		$res = self::json('POST', '/api.php?action=report_file', ['file_id' => self::$ids['plain'], 'name' => 'Jan'], '203.0.113.90');
		$this->assertFalse($res['success'] ?? true);
		$this->assertSame('validation', $res['error_kind'] ?? null);
	}

	public function testACorrectPasswordForAnotherFileDoesNotResetTheBudget(): void
	{
		self::freshSession();
		$ip = '203.0.113.120';
		$blockedAt = null;
		for ($i = 0; $i < 30; $i++) {
			$own = $i % 5 === 4;
			$res = self::json('POST', '/api.php?action=preview_auth', [
				'id' => self::$ids[$own ? 'locked2' : 'locked'],
				'pw' => $own ? 'own-password' : 'guess-' . $i,
			], $ip);
			if ($res['status'] === 429) {
				$blockedAt = $i;
				break;
			}
			$this->assertSame($own, $res['success'] ?? null, json_encode($res));
		}
		$this->assertSame(24, $blockedAt, 'twenty wrong guesses take 24 attempts with every fifth one right');
	}

	public function testAddressesOfOneIpv6NetworkShareThePasswordBudget(): void
	{
		self::freshSession();
		for ($i = 1; $i <= 20; $i++) {
			$wrong = self::json('POST', '/api.php?action=preview_auth', [
				'id' => self::$ids['locked3'],
				'pw' => 'guess-' . $i,
			], '2001:db8:77:1::' . dechex($i));
			$this->assertTrue($wrong['require_password'] ?? false, json_encode($wrong));
		}
		$blocked = self::json('POST', '/api.php?action=preview_auth', [
			'id' => self::$ids['locked3'],
			'pw' => 'third-password',
		], '2001:db8:77:1:ffff:ffff:ffff:1');
		$this->assertSame(429, $blocked['status']);

		$neighbour = self::json('POST', '/api.php?action=preview_auth', [
			'id' => self::$ids['locked3'],
			'pw' => 'third-password',
		], '2001:db8:77:2::1');
		$this->assertTrue($neighbour['success'] ?? false, json_encode($neighbour));
	}

	private static function reportPayload(string $fileId, string $info = 'Details of the problem'): array
	{
		return [
			'file_id' => $fileId,
			'name' => 'Jan Kowalski',
			'email' => 'jan@example.pl',
			'entity' => 'Rights holder',
			'org' => 'Example Ltd',
			'title' => 'Copyright',
			'info' => $info,
		];
	}

	public function testReportsAreCappedPerNetworkDeduplicatedAndBounded(): void
	{
		self::freshSession();
		$pdo = Database::getInstance();
		$pdo->prepare(
			"INSERT INTO `" . Database::table('security_events') . "` (`ip_address`, `event_type`, `counter`, `last_updated_at`)
			 VALUES (?, 'report_sent', ?, ?)"
		)->execute(['2001:db8:88:1::/64', ReportRepository::NETWORK_HARD_LIMIT, time()]);
		$capped = self::json('POST', '/api.php?action=report_file', self::reportPayload(self::$ids['plain']), '2001:db8:88:1::99');
		$this->assertSame(429, $capped['status'], json_encode($capped));
		$this->assertSame('rate', $capped['error_kind'] ?? null);

		$reports = static fn(): int => (int) $pdo->query(
			"SELECT COUNT(*) FROM `" . Database::table('reports') . "`"
		)->fetchColumn();
		$before = $reports();
		$first = self::json('POST', '/api.php?action=report_file', self::reportPayload(self::$ids['plain'], str_repeat('ż', 6000)), '203.0.113.130');
		$this->assertTrue($first['success'] ?? false, json_encode($first));
		$again = self::json('POST', '/api.php?action=report_file', self::reportPayload(self::$ids['plain']), '203.0.113.130');
		$this->assertTrue($again['success'] ?? false);
		$this->assertTrue($again['duplicate'] ?? false);
		$this->assertSame($before + 1, $reports(), 'the repeat is not stored');

		$info = (string) $pdo->query(
			"SELECT `additional_info` FROM `" . Database::table('reports') . "` ORDER BY `id` DESC LIMIT 1"
		)->fetchColumn();
		$this->assertSame(ReportController::INFO_MAX, mb_strlen($info));
	}

	public function testOneTimeAndCappedLinksCannotBeEmbedded(): void
	{
		foreach (['once', 'capped'] as $key) {
			$res = self::json('GET', '/api.php?action=embed&id=' . self::$ids[$key], null, '203.0.113.135');
			$this->assertSame(403, $res['status'], $key);
			$this->assertFalse($res['success'] ?? true, $key);
		}
		$state = Database::getFileSharingState(self::$ids['once']);
		$this->assertNull($state['consumed_at']);
		$this->assertSame(0, (int) Database::getFileSharingState(self::$ids['capped'])['downloads']);
	}

	public function testABigPictureShowsWhileAFileIsBeingDownloaded(): void
	{
		$ip = '203.0.113.137';
		$picture = self::storeFile('photo.jpg', str_repeat('j', 3000000), ['mime_type' => 'image/jpeg']);
		foreach (['one', 'two'] as $file) {
			self::insertRow('active_downloads', [
				'ip_address' => $ip, 'file_id' => $file, 'started_at' => time(), 'instance_id' => 'upload', 'heartbeat_at' => time(),
			]);
		}
		$answer = self::request('GET', '/api.php?action=embed&id=' . $picture, null, ['X-Forwarded-For: ' . $ip]);
		$this->assertSame([200, 3000000], [$answer['status'], strlen($answer['body'])]);

		self::setting('php_stream_max_per_ip', '1');
		$film = FileStreamer::acquireStreamSlot($ip);
		$this->assertTrue($film['ok']);
		$status = static fn(string $address): int => self::request('GET', $address, null, ['X-Forwarded-For: ' . $ip])['status'];
		$this->assertSame(429, $status('/api.php?action=preview&id=' . self::$ids['big']), 'the place of this visitor is taken');
		$this->assertSame(200, $status('/api.php?action=embed&id=' . $picture), 'a picture has its own');
		FileStreamer::releaseStreamSlot($film['locks']);
	}

	public function testTheBrowserKeepsAnEmbeddedPictureForAWhile(): void
	{
		$picture = self::storeFile('kept.png', 'picture', ['mime_type' => 'image/png']);
		$embed = static fn(array $headers = []): array => self::request('GET', '/api.php?action=embed&id=' . $picture, null, $headers);
		$count = static fn(): int => (int) Database::getInstance()->query(
			'SELECT `downloads` FROM `' . Database::table('files') . "` WHERE `id` = '{$picture}'"
		)->fetchColumn();
		self::signInAdmin();

		$first = $embed();
		$tag = '"' . hash('sha256', 'picture') . '"';
		$this->assertSame([200, 'picture', 1], [$first['status'], $first['body'], $count()]);
		$headers = implode("\n", $first['headers']);
		$this->assertStringContainsString('ETag: ' . $tag, $headers);
		$this->assertStringContainsString('Cache-Control: private, max-age=600', $headers);
		$this->assertDoesNotMatchRegularExpression('/^(Set-Cookie|Pragma|Expires):/mi', $headers);
		foreach ([$tag, 'W/' . $tag, '"other", ' . $tag] as $known) {
			$again = $embed(['If-None-Match: ' . $known]);
			$this->assertSame([304, '', 1], [$again['status'], $again['body'], $count()], $known);
		}
		$this->assertSame(200, $embed(['If-None-Match: "other"'])['status']);

		Database::getInstance()->exec('UPDATE `' . Database::table('files') . "` SET `expires_at` = 5 WHERE `id` = '{$picture}'");
		$this->assertSame(410, $embed(['If-None-Match: ' . $tag])['status']);
		Database::getInstance()->exec('UPDATE `' . Database::table('files') . "` SET `expires_at` = NULL WHERE `id` = '{$picture}'");

		self::setting('embed_cache_minutes', '0');
		$never = $embed(['If-None-Match: ' . $tag]);
		$this->assertSame(200, $never['status']);
		$this->assertStringContainsString('Cache-Control: no-store', implode("\n", $never['headers']));
		$this->assertStringContainsString(self::english('download.embed_note'), self::request('GET', '/download.php?lang=en&id=' . $picture)['body']);
	}

	public function testAFilmIsCheckedAgainstTheAllowancePieceByPiece(): void
	{
		$ip = '203.0.113.138';
		$guest = (int) GroupRepository::getBySlug('guest')['id'];
		$groups = Database::table('groups');
		Database::getInstance()->exec("UPDATE `{$groups}` SET `transfer_quota_bytes` = 1000000, `transfer_quota_period` = 'year' WHERE `id` = {$guest}");
		try {
			self::insertRow('transfer_quota_usage', [
				'subject_type' => 'ip', 'subject_key' => $ip, 'period' => 'year', 'used_bytes' => 700000, 'reserved_bytes' => 0,
				'period_start' => TransferQuotaRepository::periodWindow('year')['start'], 'updated_at' => time(),
			]);
			$film = static fn(array $headers): array => self::request('GET', '/api.php?action=preview&id=' . self::$ids['quota'], null, ['X-Forwarded-For: ' . $ip, ...$headers]);
			$this->assertSame(403, $film([])['status']);
			$piece = $film(['Range: bytes=450000-']);
			$this->assertSame([206, 150000], [$piece['status'], strlen($piece['body'])]);
		} finally {
			Database::getInstance()->exec("UPDATE `{$groups}` SET `transfer_quota_bytes` = 0 WHERE `id` = {$guest}");
		}
	}

	public function testSmallEmbedsAreNotRefusedByTheConcurrentDownloadLimit(): void
	{
		$ip = '203.0.113.140';
		$active = (int) Database::addActiveDownload($ip, self::$ids['big']);
		try {
			$res = self::request('GET', '/api.php?action=embed&id=' . self::$ids['plain'], null, ['X-Forwarded-For: ' . $ip]);
			$this->assertSame(200, $res['status']);
			$this->assertSame('plain-bytes', $res['body']);
		} finally {
			Database::removeActiveDownload($active);
		}
	}

	public function testSmallPreviewsAreCountedAgainstTheNetworkCap(): void
	{
		$ip = '2001:db8:66:1::1';
		$held = [];
		$limit = FileStreamer::streamLimits()['smallPerIp'];
		for ($i = 0; $i < $limit; $i++) {
			Database::resetInstance();
			$held[] = Database::getInstance();
			$this->assertTrue(FileStreamer::acquireStreamSlot('2001:db8:66:1::' . dechex($i + 10), true)['ok']);
		}
		Database::resetInstance();
		try {
			$refused = self::request('GET', '/api.php?action=preview&id=' . self::$ids['plain'], null, ['X-Forwarded-For: ' . $ip]);
			$this->assertSame(429, $refused['status']);
		} finally {
			$held = [];
			Database::resetInstance();
		}
		$served = self::request('GET', '/api.php?action=preview&id=' . self::$ids['plain'], null, ['X-Forwarded-For: ' . $ip]);
		$this->assertSame(200, $served['status'], 'the slots come back with their workers');
		$this->assertSame([], $held);
	}

	public function testPreviewsAreChargedToTheTransferAllowance(): void
	{
		$guest = GroupRepository::getBySlug('guest');
		$this->assertNotNull($guest);
		$pdo = Database::getInstance();
		$setQuota = $pdo->prepare(
			"UPDATE `" . Database::table('groups') . "` SET `transfer_quota_bytes` = ?, `transfer_quota_period` = 'day' WHERE `id` = ?"
		);
		$setQuota->execute([1000000, (int) $guest['id']]);
		$ip = '203.0.113.150';
		try {
			$first = self::request('GET', '/api.php?action=preview&id=' . self::$ids['quota'], null, ['X-Forwarded-For: ' . $ip]);
			$this->assertSame(200, $first['status']);
			$this->assertSame(600000, strlen($first['body']));
			$used = $pdo->prepare(
				"SELECT `used_bytes`, `reserved_bytes` FROM `" . Database::table('transfer_quota_usage') . "`
				 WHERE `subject_type` = 'ip' AND `subject_key` = ?"
			);
			$used->execute([$ip]);
			$this->assertSame(['used_bytes' => 600000, 'reserved_bytes' => 0], array_map('intval', $used->fetch(PDO::FETCH_ASSOC) ?: []));

			$second = self::json('GET', '/api.php?action=preview&id=' . self::$ids['quota'], null, $ip);
			$this->assertSame(403, $second['status']);
			$this->assertSame('transfer_quota', $second['preview_withheld'] ?? null);
		} finally {
			$setQuota->execute([0, (int) $guest['id']]);
		}
	}

	public function testCheckoutsHandTheBuyerOverWithoutACrossOriginRedirect(): void
	{
		self::freshSession();
		$ip = '203.0.113.160';
		$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpowner', 'password' => 'HttpOwner1!'], $ip);
		$this->assertTrue($login['success'] ?? false, json_encode($login));

		foreach ([
			'/api.php?action=checkout&plan=' . self::$ids['plan'],
			'/api.php?action=ad_checkout&ad=' . self::$ids['ad'],
		] as $path) {
			$res = self::request('POST', $path, '', [
				'X-Forwarded-For: ' . $ip,
				'X-CSRF-Token: ' . self::$csrf,
				'Idempotency-Key: ' . bin2hex(random_bytes(12)),
				'Content-Type: application/x-www-form-urlencoded',
			], false);
			$this->assertSame(200, $res['status'], $path . ': ' . substr($res['body'], 0, 300));
			$this->assertArrayNotHasKey('location', $res['fields'], $path);
			$this->assertMatchesRegularExpression(
				'#<a class="btn" id="checkoutContinue" href="http://127\.0\.0\.1:\d+/pay\?orderId=FAKE[0-9A-F]+&amp;extOrderId=fh-#',
				$res['body'],
				$path
			);
			$this->assertStringContainsString('/assets/js/checkout-continue.js', $res['body']);
			$this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $res['body'], 'no inline script');
			$this->assertStringContainsString("form-action 'self'", $res['fields']['content-security-policy'] ?? '');
		}
		$pending = (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('payments') . "` WHERE `status` = 'PENDING'
			 AND `provider_order_id` LIKE 'FAKE%'"
		)->fetchColumn();
		$this->assertSame(2, $pending, 'both orders reached the provider and wait for its verdict');
	}

	public function testAPromoCodeUsedAtCheckoutIsRefusedWithTheReason(): void
	{
		PromoCodeRepository::save(null, ['code' => 'HTTPUSED', 'percent_off' => 10, 'max_uses' => 5, 'enabled' => 1]);
		PromoCodeRepository::save(null, ['code' => 'HTTPFRESH', 'percent_off' => 10, 'max_uses' => 5, 'enabled' => 1]);
		$used = PromoCodeRepository::findByCode('HTTPUSED');
		$fresh = PromoCodeRepository::findByCode('HTTPFRESH');
		$owner = Database::getUserByEmailOrUsername('httpowner');
		$ext = PaymentRepository::start('payu', (int) self::$ids['plan'], (int) $owner['id'], 1710, 'PLN', $used);
		$this->assertNotNull($ext);
		PaymentRepository::setStatus((string) $ext, PaymentRepository::CANCELED);

		self::freshSession();
		$ip = '203.0.113.170';
		$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpboss', 'password' => 'HttpBoss1!x'], $ip);
		$this->assertTrue($login['success'] ?? false, json_encode($login));

		$refused = self::json('POST', '/api.php?action=admin_promo_code_delete&lang=en', ['id' => (int) $used['id']], $ip);
		$this->assertFalse($refused['success'] ?? true);
		$this->assertSame(self::english('panel.promo.err_used'), $refused['error'] ?? null);
		$this->assertNotNull(PromoCodeRepository::findByCode('HTTPUSED'));

		$deleted = self::json('POST', '/api.php?action=admin_promo_code_delete&lang=en', ['id' => (int) $fresh['id']], $ip);
		$this->assertTrue($deleted['success'] ?? false, json_encode($deleted));
		$this->assertNull(PromoCodeRepository::findByCode('HTTPFRESH'));
	}

	public function testANewKeyOrWebhookIsAnnouncedToTheOwner(): void
	{
		self::freshSession();
		$ip = '203.0.113.173';
		$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpowner', 'password' => 'HttpOwner1!'], $ip);
		$this->assertTrue($login['success'] ?? false, json_encode($login));
		$owner = (int) Database::getUserByEmailOrUsername('httpowner')['id'];
		$notices = Database::getInstance()->prepare(
			"SELECT `subject` FROM `" . Database::table('notifications') . "` WHERE `user_id` = ? AND `type` = ?"
		);

		$key = self::json('POST', '/api.php?action=user_create_api_key', ['label' => 'Laptop', 'scopes' => ['upload', 'read']], $ip);
		$this->assertTrue($key['success'] ?? false, json_encode($key));
		$notices->execute([$owner, 'security.api_key']);
		$this->assertSame(['Laptop'], $notices->fetchAll(PDO::FETCH_COLUMN));

		$hook = self::json('POST', '/api.php?action=user_create_webhook', ['url' => 'https://1.1.1.1/hook', 'events' => ['upload']], $ip);
		$this->assertTrue($hook['success'] ?? false, json_encode($hook));
		$notices->execute([$owner, 'security.webhook']);
		$this->assertSame(['1.1.1.1'], $notices->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testAReviewerSeesTheCreativeTheyAreAskedToApprove(): void
	{
		$pdo = Database::getInstance();
		$staff = GroupRepository::getBySlug('moderator');
		$this->assertNotNull($staff);
		$permissions = (string) ($staff['permissions'] ?? '');
		$this->assertNotContains('ads.manage', Permissions::parse($permissions));
		$owner = Database::getUserByEmailOrUsername('httpowner');
		$saved = AdRepository::save(null, [
			'name' => 'Queued creative',
			'type' => 'image',
			'zone' => 'home_top',
			'status' => 'pending',
			'target_url' => 'https://ads.example.test/queued',
			'alt_text' => 'Queued',
		]);
		$this->assertTrue($saved['success'] ?? false);
		$adId = (int) $saved['id'];
		$banner = bin2hex(random_bytes(16)) . '.png';
		$dir = TEST_HTTP_DATA . '/ads';
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		file_put_contents($dir . '/' . $banner, 'queued-banner-bytes');
		$setAd = $pdo->prepare("UPDATE `" . Database::table('ads') . "` SET `owner_id` = ?, `image_path` = ?, `image_mime` = 'image/png', `status` = ? WHERE `id` = ?");
		$setAd->execute([(int) $owner['id'], $banner, 'pending', $adId]);
		$setPerms = $pdo->prepare("UPDATE `" . Database::table('groups') . "` SET `permissions` = ? WHERE `id` = ?");
		$setPerms->execute([Permissions::serialize(array_merge(Permissions::parse($permissions), ['ads.approve'])), (int) $staff['id']]);
		try {
			self::freshSession();
			$ip = '203.0.113.174';
			$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpmod', 'password' => 'HttpMod1!x'], $ip);
			$this->assertTrue($login['success'] ?? false, json_encode($login));

			$queued = self::request('GET', '/api.php?action=ad_banner&id=' . $adId, null, ['X-Forwarded-For: ' . $ip]);
			$this->assertSame(200, $queued['status']);
			$this->assertSame('queued-banner-bytes', $queued['body']);

			$setAd->execute([(int) $owner['id'], $banner, 'draft', $adId]);
			$draft = self::request('GET', '/api.php?action=ad_banner&id=' . $adId, null, ['X-Forwarded-For: ' . $ip]);
			$this->assertSame(404, $draft['status'], "the buyer's unfinished draft stays the buyer's");
		} finally {
			$setPerms->execute([$permissions, (int) $staff['id']]);
		}
	}

	public function testAnAdministratorsGrantHasNoReceipt(): void
	{
		$owner = Database::getUserByEmailOrUsername('httpowner');
		$boss = Database::getUserByEmailOrUsername('httpboss');
		$pdo = Database::getInstance();
		$sale = (string) PaymentRepository::start('payu', (int) self::$ids['plan'], (int) $owner['id'], 1900, 'PLN');
		$pdo->prepare("UPDATE `" . Database::table('payments') . "` SET `status` = ?, `granted_at` = ? WHERE `ext_order_id` = ?")
			->execute([PaymentRepository::COMPLETED, time(), $sale]);
		PaymentRepository::recordAdminAction(PaymentRepository::KIND_ADMIN_GRANT, (int) self::$ids['plan'], (int) $owner['id'], (int) $boss['id']);
		$grant = (string) $pdo->query(
			"SELECT `ext_order_id` FROM `" . Database::table('payments') . "` WHERE `kind` = 'admin_grant' ORDER BY `id` DESC LIMIT 1"
		)->fetchColumn();
		$this->assertNotSame('', $grant);

		self::freshSession();
		$ip = '203.0.113.171';
		$login = self::json('POST', '/api.php?action=user_login', ['username' => 'httpboss', 'password' => 'HttpBoss1!x'], $ip);
		$this->assertTrue($login['success'] ?? false, json_encode($login));

		$receipt = self::request('GET', '/api.php?action=invoice&order=' . rawurlencode($sale), null, ['X-Forwarded-For: ' . $ip]);
		$this->assertSame(200, $receipt['status'], substr($receipt['body'], 0, 300));
		$ledger = self::request('GET', '/api.php?action=invoice&order=' . rawurlencode($grant), null, ['X-Forwarded-For: ' . $ip]);
		$this->assertSame(404, $ledger['status']);
	}
}
