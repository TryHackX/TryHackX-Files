<?php

final class HttpOutageTest extends HttpTestCase
{
	private static string $sidecar = '';

	protected static function serverEnvironment(): array
	{
		self::$sidecar = TEST_HTTP_DATA . '/sidecar';
		mkdir(self::$sidecar);
		$port = self::reserveFreePort();
		self::startProcess('sidecar', [
			PHP_BINARY, '-S', '127.0.0.1:' . $port, PROJECT_ROOT . '/tests/php/fixtures/fake_upload_server.php',
		], PROJECT_ROOT . '/tests/php/fixtures', ['FAKE_UPLOAD_SERVER' => self::$sidecar]);
		return ['TEST_UPLOAD_SERVER' => 'http://127.0.0.1:' . $port];
	}

	private static function sidecarAnswers(int $status, array $body): void
	{
		file_put_contents(self::$sidecar . '/state.json', json_encode(['status' => $status, 'body' => $body]));
	}

	/** @return list<string> */
	private static function sidecarWasAsked(): array
	{
		$asked = @file(self::$sidecar . '/asked.txt', FILE_IGNORE_NEW_LINES) ?: [];
		@unlink(self::$sidecar . '/asked.txt');
		return $asked;
	}

	public function testHealthFailsWhenEitherHalfDoes(): void
	{
		$health = static function (): array {
			$answer = self::request('GET', '/api.php?action=health');
			return [$answer['status']] + ['json' => json_decode($answer['body'], true)];
		};
		$up = ['status' => 'ok', 'database_connected' => true];
		self::sidecarAnswers(200, $up);
		$this->assertSame([0 => 200, 'json' => [
			'success' => true, 'php' => ['database_connected' => true], 'python' => $up, 'python_running' => true,
		]], $health());

		$down = ['status' => 'unavailable', 'database_connected' => true];
		self::sidecarAnswers(503, $down + ['detail' => 'Upload storage is not writable', 'version' => '9']);
		$this->assertSame([0 => 503, 'json' => [
			'success' => false, 'php' => ['database_connected' => true], 'python' => $down, 'python_running' => true,
		]], $health());

		self::sidecarAnswers(404, []);
		$this->assertSame([0 => 503, 'json' => [
			'success' => false, 'php' => ['database_connected' => true], 'python' => null, 'python_running' => false,
		]], $health());
		$this->assertSame([503, ''], [($head = self::request('HEAD', '/api.php?action=health'))['status'], $head['body']], 'many monitors ask this way');
		self::sidecarAnswers(200, $up);
		$this->assertSame(200, self::request('HEAD', '/api.php?action=health')['status']);
		self::setting('maintenance_mode', '1');
		$this->assertSame(200, $health()[0], 'a planned break is no alarm');
	}

	public function testAMonitorMayAlsoWatchThePartsTheHousekeepingFoundDown(): void
	{
		$up = ['status' => 'ok', 'database_connected' => true];
		self::sidecarAnswers(200, $up);
		$ask = static fn(string $address = '&all=1'): int => self::request('GET', '/api.php?action=health' . $address)['status'];
		$mail = static fn(int $minutes): string => (string) json_encode(['mail' => ['since' => time() - $minutes * 60, 'told' => false]]);
		self::setting('cron_last_run', time());
		self::setting('health_state', '');
		$this->assertSame(200, $ask());
		self::setting('health_state', '{"uploads":{"since":5,"told":false}}');
		$this->assertSame(200, $ask(), 'the upload server is asked right now');
		self::setting('health_state', $mail(16));
		self::setting('health_alert_minutes', '30');
		$this->assertSame(200, $ask(), 'a short break is no news');
		self::setting('health_alert_minutes', '0');
		$this->assertSame([503, 200], [$ask(), $ask('')], 'the site itself works');
		self::setting('health_state', $mail(5));
		$this->assertSame(200, $ask());
		self::setting('health_state', $mail(16));
		$this->assertSame([
			'success' => false, 'php' => ['database_connected' => true], 'python' => $up, 'python_running' => true,
		], json_decode(self::request('GET', '/api.php?action=health&all=1')['body'], true), 'strangers do not learn what is wrong');
		self::setting('maintenance_mode', '1');
		$this->assertSame(200, $ask(), 'a planned break is no alarm');
		self::setting('maintenance_mode', '0');
		self::setting('health_state', '');
		self::setting('cron_last_run', time() - 2 * 86400);
		$this->assertSame(503, $ask(), 'the housekeeping itself');
		self::setting('cron_last_run', time());
		self::setting('safe_browsing_key', 'x');
		self::setting('safe_browsing_state', '{"checked_at":5,"threats":["MALWARE"]}');
		$this->assertSame(503, $ask(), 'browsers warn about the site');
	}

	public function testTheDashboardSaysWhatStoppedAndWhatToDo(): void
	{
		self::signInAdmin();
		$uploads = static fn(): array => array_column(self::getJson('/api.php?action=admin_health&lang=en')['checks'], null, 'name')['File server'];
		self::sidecarAnswers(200, ['uploads_dir' => TEST_HTTP_UPLOADS]);
		$this->assertSame(['ok', self::english('panel.health.works')], [$uploads()['state'], $uploads()['text']]);
		self::sidecarAnswers(503, ['detail' => 'Upload storage is not writable', 'storage' => ['path' => '/srv/files', 'reason' => 'EROFS', 'hint' => 'Mount it.']]);
		$this->assertSame('down', $uploads()['state']);
		$this->assertStringContainsString('/srv/files EROFS. Mount it.', $uploads()['text']);
		$this->assertSame('?tab=settings&stab=storage', $uploads()['link']);
		self::sidecarAnswers(200, ['status' => 'ok', 'database_connected' => true]);

		self::signInFresh('httpcurious');
		$this->assertSame(403, self::getJson('/api.php?action=admin_health')['status']);
	}

	public function testMaintenanceIsToldToTheUploadServerAtOnce(): void
	{
		self::signInAdmin();
		$save = static function (array $switch): void {
			self::sidecarWasAsked();
			self::postForm('/panel.php?tab=settings&stab=general', [
				'action' => 'save_settings', 'setting_group' => 'general', 'app_name' => 'FileHostTest',
				'default_language' => 'pl', 'audit_retention_days' => '30',
			] + $switch);
		};
		$save(['maintenance_mode' => 'on']);
		$this->assertContains('/reload', self::sidecarWasAsked());
		$save(['maintenance_mode' => 'on']);
		$this->assertNotContains('/reload', self::sidecarWasAsked(), 'nothing changed');
		$save([]);
		$this->assertContains('/reload', self::sidecarWasAsked());
	}

	// PHP's own server remembers a path for two minutes, so a broken one gets a server of its own.
	private static function onAServerOfItsOwn(string $name, string $password, callable $check): void
	{
		$working = self::$base;
		$port = self::reserveFreePort();
		self::$base = 'http://127.0.0.1:' . $port;
		self::startProcess($name, [
			PHP_BINARY, '-d', 'error_log=' . self::phpLog(), '-S', '127.0.0.1:' . $port, '-t', PROJECT_ROOT . '/public',
			PROJECT_ROOT . '/tests/php/http-router.php',
		], PROJECT_ROOT . '/public', [
			'FH_TEST_MODE' => '1', 'TEST_HTTP_NONCE' => TEST_HTTP_NONCE, 'TEST_DB_HOST' => DB_HOST, 'TEST_DB_USER' => DB_USER,
			'TEST_DB_PASS' => $password, 'TEST_DB_NAME' => DB_NAME, 'FILEHOST_CANONICAL_URL' => self::$base,
			'TEST_TRUSTED_PROXIES' => '127.0.0.1', 'TEST_UPLOAD_SERVER' => 'http://127.0.0.1:9',
		]);
		try {
			for ($i = 0; $i < 200 && self::request('GET', '/adstxt.php')['status'] === 0; $i++) {
				usleep(50000);
			}
			$check();
		} finally {
			self::$base = $working;
		}
	}

	public function testWithoutTheDatabaseNothingClaimsThatAFileIsGone(): void
	{
		$file = self::storeFile('there.txt', 'content');
		self::onAServerOfItsOwn('nodatabase', 'wrong', function () use ($file): void {
			$text = self::english('error.away_message');
			foreach ([
				'/download.php?lang=en&id=' . $file, '/collection.php?lang=en&id=abc', '/index.php?lang=en', '/premium.php?lang=en',
				'/panel.php?lang=en', '/adstxt.php?lang=en',
			] as $page) {
				$answer = self::request('GET', $page);
				$this->assertSame([503, '30', 'no-store'], [$answer['status'], $answer['fields']['retry-after'] ?? '', $answer['fields']['cache-control'] ?? ''], $page);
				$this->assertStringContainsString($text, $answer['body'], $page);
				$this->assertNotSame('', $answer['fields']['content-security-policy'] ?? '', $page);
			}
			foreach (['/api.php?lang=en&action=session', '/api/v1/files?lang=en'] as $address) {
				$answer = self::request('GET', $address, null, ['Authorization: Bearer fh_key']);
				$this->assertSame(503, $answer['status'], $address);
				$this->assertSame(['success' => false, 'error' => $text, 'code' => 'unavailable'], json_decode($answer['body'], true), $address);
			}
			$health = self::request('GET', '/api.php?action=health');
			$this->assertSame(503, $health['status']);
			$this->assertSame(['database_connected' => false], json_decode($health['body'], true)['php'] ?? null);
		});
		$this->assertSame(200, self::request('GET', '/download.php?id=' . $file)['status']);
		$this->assertSame(404, self::request('GET', '/download.php?id=nosuchfile')['status']);
	}

	public function testAVisitorIsNotToldWhereTheFilesAreKept(): void
	{
		self::storeFile('any.txt', 'content');
		$away = TEST_HTTP_UPLOADS . '_away';
		self::onAServerOfItsOwn('nostorage', DB_PASS, function () use ($away): void {
			$this->assertTrue(rename(TEST_HTTP_UPLOADS, $away));
			file_put_contents(TEST_HTTP_UPLOADS, 'a file where the directory should be');
			try {
				$answer = self::request('GET', '/index.php');
			} finally {
				unlink(TEST_HTTP_UPLOADS);
				rename($away, TEST_HTTP_UPLOADS);
			}
			$this->assertSame(500, $answer['status']);
			$this->assertStringContainsString('storage is not available', $answer['body']);
			$this->assertStringNotContainsString(basename(TEST_HTTP_UPLOADS), $answer['body']);
		});
		$this->assertSame(200, self::request('GET', '/index.php')['status']);
	}

	/** @param callable(): void $check */
	private static function whileMissing(string $table, callable $check): void
	{
		$name = Database::table($table);
		$pdo = Database::getInstance();
		$pdo->exec("RENAME TABLE `{$name}` TO `{$name}_away`");
		try {
			$check();
		} finally {
			$pdo->exec("RENAME TABLE `{$name}_away` TO `{$name}`");
		}
	}

	public function testAListTheDatabaseRefusesIsNotAnEmptyList(): void
	{
		$user = self::signInFresh('httpoutage');
		$file = self::storeFile('mine.txt', 'content', ['user_id' => $user]);
		$key = 'fh_' . bin2hex(random_bytes(24));
		Database::createApiKey($user, hash('sha256', $key), substr($key, 0, 11), 'outage');
		$refused = ['status' => 503, 'success' => false, 'error' => self::english('api.unavailable')];
		self::whileMissing('files', function () use ($refused, $key): void {
			foreach (['user_files', 'user_collections'] as $action) {
				$answer = self::getJson('/api.php?lang=en&action=' . $action);
				$this->assertSame($refused, array_intersect_key($answer, $refused), $action);
			}
			$this->assertSame(503, self::request('GET', '/api/v1/files', null, ['Authorization: Bearer ' . $key])['status']);
		});
		self::whileMissing('api_keys', function () use ($key): void {
			$this->assertSame(503, self::request('GET', '/api/v1/files', null, ['Authorization: Bearer ' . $key])['status'], 'the key is not wrong');
		});

		$delete = static fn(): array => self::postJson('/api.php?lang=en&action=user_delete_files', ['password' => self::USER_PASSWORD]);
		self::whileMissing('file_deletion_queue', function () use ($delete): void {
			$answer = $delete();
			$this->assertSame([503, false, self::english('panel.acct.del_files_failed')], [$answer['status'], $answer['success'], $answer['error']]);
		});
		$this->assertSame(200, self::request('GET', '/download.php?id=' . $file)['status'], 'nothing was deleted');
		$this->assertSame([true, 1], [($answer = $delete())['success'], $answer['deleted']]);
		$this->assertSame([true, 0], [($answer = $delete())['success'], $answer['deleted']]);

		self::signInAdmin();
		self::whileMissing('files', function () use ($refused): void {
			foreach (['list', 'admin_collections'] as $action) {
				$answer = self::getJson('/api.php?lang=en&action=' . $action);
				$this->assertSame($refused, array_intersect_key($answer, $refused), $action);
			}
		});
	}
}
