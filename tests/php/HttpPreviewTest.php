<?php

final class HttpPreviewTest extends HttpTestCase
{
	protected function tearDown(): void
	{
		Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` = 'previews_by_server'");
		self::serverSettingsChanged();
		parent::tearDown();
	}

	/** @return array{status: int, fields: array<string, string>, headers: array<string, string>, body: string} */
	private static function ask(string $action, string $file, ?string $range = null): array
	{
		$answer = self::request('GET', "/api.php?action={$action}&id={$file}", null, $range === null ? [] : ['Range: ' . $range], false);
		$location = $answer['fields']['location'] ?? '';
		parse_str((string) parse_url($location, PHP_URL_QUERY), $fields);
		return [
			'status' => $answer['status'], 'fields' => str_starts_with($location, self::$base . '/api/preview?') ? $fields : [],
			'headers' => $answer['fields'], 'body' => $answer['body'],
		];
	}

	private static function counted(string $file): int
	{
		return (int) Database::getInstance()->query('SELECT `downloads` FROM `' . Database::table('files') . "` WHERE `id` = '{$file}'")->fetchColumn();
	}

	public function testFilmsAndLargePicturesGoToTheUploadServer(): void
	{
		$film = self::storeFile('film.mp4', str_repeat('f', 2000), ['mime_type' => 'video/mp4']);
		$large = self::storeFile('large.png', str_repeat('p', FileStreamer::SMALL_STREAM_BYTES + 1), ['mime_type' => 'image/png']);
		$small = self::storeFile('small.png', 'picture', ['mime_type' => 'image/png']);
		foreach ([[$film, null, 'video/mp4'], [$film, 'bytes=0-1', 'video/mp4'], [$large, null, 'image/png']] as [$file, $range, $type]) {
			$answer = self::ask('preview', $file, $range);
			$this->assertSame([302, $file, 'preview', '0', $type], [
				$answer['status'], $answer['fields']['id'] ?? null, $answer['fields']['mode'] ?? null, $answer['fields']['user'] ?? null, $answer['fields']['type'] ?? null,
			]);
			$this->assertStringContainsString('no-store', $answer['headers']['cache-control']);
		}
		$this->assertSame([200, 'picture'], [($answer = self::ask('preview', $small))['status'], $answer['body']]);
		$this->assertSame(206, self::ask('preview', $large, 'bytes=0-9')['status'], 'a small piece of a picture is quicker from here');
		$this->assertSame([0, 0], [self::counted($film), self::counted($large)]);

		$user = self::signInFresh('httpwatcher');
		$this->assertSame((string) $user, self::ask('preview', $film)['fields']['user'] ?? null, 'whose allowance it is');

		self::setting('previews_by_server', '0');
		$this->assertSame([200, str_repeat('f', 2000)], [($answer = self::ask('preview', $film))['status'], $answer['body']]);
	}

	public function testALargeEmbeddedPictureStillCounts(): void
	{
		$picture = self::storeFile('forum.png', str_repeat('p', 8 * 1048576 + 1), ['mime_type' => 'image/png']);
		$answer = self::ask('embed', $picture);
		$this->assertSame([302, 'embed', 1], [$answer['status'], $answer['fields']['mode'] ?? null, self::counted($picture)]);
		$this->assertSame('private, max-age=600', $answer['headers']['cache-control']);
	}

	public function testWithoutThePasswordThereIsNoAddress(): void
	{
		$file = self::storeFile('secret.mp4', 'film', ['mime_type' => 'video/mp4', 'password_hash' => self::USER_PASSWORD_HASH]);
		$this->assertSame([403, []], [($answer = self::ask('preview', $file))['status'], $answer['fields']]);
		self::refreshCsrf();
		self::postJson('/api.php?action=preview_auth', ['id' => $file, 'pw' => self::USER_PASSWORD]);
		$answer = self::ask('preview', $file);
		$this->assertSame(302, $answer['status']);
		$until = (int) $answer['fields']['until'];
		$expected = PreviewAddress::of($file, 'video/mp4', 'preview', 0, self::$ip, self::USER_PASSWORD_HASH, $until);
		$this->assertStringEndsWith('&sign=' . $answer['fields']['sign'], $expected, 'it ends with the password it was given for');
	}
}
