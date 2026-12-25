<?php

final class HttpDownloadCaptchaTest extends HttpTestCase
{
	private static string $picture = '';

	protected static function prepareScenario(): void
	{
		self::$picture = self::storeFile('photo.png', (string) base64_decode(
			'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
		), ['mime_type' => 'image/png']);
		self::insertRow('collections', ['id' => 'captchacoll', 'name' => 'All', 'delete_token' => 'x', 'downloads' => 0, 'created_at' => time()]);
		self::insertRow('collection_files', ['collection_id' => 'captchacoll', 'file_id' => self::$picture, 'position' => 0]);
	}

	private static function every(int $threshold): void
	{
		self::freshSession();
		self::switchCaptchaOn();
		self::setting('recaptcha_download_threshold', $threshold);
	}

	private static function ask(string $kind, string $proof = ''): array
	{
		[$action, $id] = $kind === 'file' ? ['get_download_token', self::$picture] : ['collection_zip_token', 'captchacoll'];
		return self::postJson('/api.php?action=' . $action, ['id' => $id, 'captcha_proof' => $proof]);
	}

	public function testAFileAndAZipAskAlikeAndAProofWorksOnce(): void
	{
		self::every(0);
		foreach (['file', 'zip'] as $kind) {
			$this->assertTrue(self::ask($kind)['require_captcha'] ?? false, $kind);
			$this->assertTrue(self::ask($kind, 'nonsense')['require_captcha'] ?? false, $kind);
			$proof = (string) Database::createUploadToken(self::$ip, null);
			$this->assertNotSame('', self::ask($kind, $proof)['token'] ?? '', $kind);
			$this->assertTrue(self::ask($kind, $proof)['require_captcha'] ?? false, 'the same proof again: ' . $kind);
		}
		self::setting('recaptcha_download_threshold', -1);
		$this->assertTrue(self::ask('zip')['success']);
	}

	public function testEveryThirdDownloadIsCountedForTheNetworkNotForTheCookie(): void
	{
		self::every(3);
		$asked = [];
		foreach (['file', 'zip', 'file', 'file'] as $kind) {
			self::freshSession();
			$asked[] = self::ask($kind)['require_captcha'] ?? false;
		}
		$this->assertSame([false, false, true, true], $asked);
		$this->assertTrue(self::ask('file', (string) Database::createUploadToken(self::$ip, null))['success']);
		$this->assertArrayNotHasKey('require_captcha', self::ask('zip'), 'and the count starts again');
	}

	public function testEmbeddedPicturesStayVisibleUnlessTheOperatorSaysOtherwise(): void
	{
		self::every(0);
		$embed = '/api.php?action=embed&id=' . self::$picture;
		$page = static fn(): string => self::request('GET', '/download.php?id=' . self::$picture)['body'];
		$this->assertSame(200, self::request('GET', $embed)['status']);
		$this->assertStringContainsString('id="embedToggleBtn"', $page());
		self::setting('embed_without_captcha', '0');
		$this->assertSame(403, self::request('GET', $embed)['status']);
		$this->assertStringNotContainsString('id="embedToggleBtn"', $page());
		self::setting('recaptcha_download_threshold', 5);
		$this->assertSame(200, self::request('GET', $embed)['status']);
	}

	public function testAWrongPasswordAsksForThePasswordAndOnlyTheNextTryForAProof(): void
	{
		self::freshSession();
		self::switchCaptchaOn();
		self::setting('recaptcha_download_threshold', -1);
		self::setting('recaptcha_file_password_threshold', 1);
		$id = self::storeFile('locked.txt', 'x', ['password_hash' => password_hash('FilePass1!', PASSWORD_BCRYPT, ['cost' => 4])]);
		$ask = static fn(string $password, string $proof = ''): array => self::postJson('/api.php?action=get_download_token', ['id' => $id, 'pw' => $password, 'captcha_proof' => $proof]);
		$wrong = $ask('nope');
		$this->assertSame([true, false], [$wrong['require_password'] ?? false, $wrong['require_captcha'] ?? false]);
		$this->assertTrue($ask('FilePass1!')['require_captcha'] ?? false);
		$this->assertTrue($ask('FilePass1!', (string) Database::createUploadToken(self::$ip, null))['success']);
	}

	public function testThePagesCarryTheCaptchaSettingsButNoProviderScript(): void
	{
		self::every(0);
		foreach (['/index.php', '/download.php?id=' . self::$picture, '/collection.php?id=captchacoll'] as $path) {
			$body = self::request('GET', $path)['body'];
			$this->assertSame(1, preg_match('/<meta name="captcha" content="([^"]*)"/', $body, $match), $path);
			$settings = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
			$this->assertSame([true, 'turnstile', 'site-key'], [$settings['enabled'], $settings['captcha_provider'], $settings['recaptcha_site_key']], $path);
			$this->assertDoesNotMatchRegularExpression('/<script[^>]+src="https:/', $body, $path);
		}
		self::setting('recaptcha_enabled', '0');
		$this->assertStringContainsString('&quot;recaptcha_site_key&quot;:&quot;&quot;', self::request('GET', '/index.php')['body']);
	}
}
