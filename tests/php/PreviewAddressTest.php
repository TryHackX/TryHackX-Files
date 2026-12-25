<?php

final class PreviewAddressTest extends RepoTestCase
{
	private static string $key = '';

	protected function setUp(): void
	{
		self::$key = (string) Database::getSetting('preview_key');
		Database::setSetting('previews_by_server', '1');
	}

	protected function tearDown(): void
	{
		Database::setSetting('preview_key', self::$key);
		Database::setSetting('previews_by_server', '1');
	}

	/** @return array<string, string> */
	private static function fields(string $address): array
	{
		parse_str((string) parse_url($address, PHP_URL_QUERY), $fields);
		return $fields;
	}

	public function testBothServersReadTheAddressTheSameWay(): void
	{
		$shared = json_decode((string) file_get_contents(PROJECT_ROOT . '/tests/fixtures/preview-address.json'), true, 512, JSON_THROW_ON_ERROR);
		Database::setSetting('preview_key', $shared['key']);
		$f = $shared['fields'];
		$address = PreviewAddress::of($f['id'], $f['type'], $f['mode'], $f['user'], $shared['address'], $shared['password_hash'], $f['until']);
		$this->assertStringStartsWith(APP_URL . '/api/preview?', $address);
		$this->assertSame(array_map('strval', $f) + ['sign' => $shared['sign']], self::fields($address));
	}

	public function testAnAddressStaysTheSameForAWhileAndOutlastsAFilm(): void
	{
		$address = static fn(string $ip = '203.0.113.1', string $hash = ''): array => self::fields(PreviewAddress::of('film', 'video/mp4', 'preview', 0, $ip, $hash));
		$first = $address();
		$this->assertSame($first, $address());
		$left = (int) $first['until'] - time();
		$this->assertTrue($left >= 6 * 3600 - 5 && $left <= 12 * 3600, (string) $left);
		$this->assertNotSame($first['sign'], $address('203.0.113.2')['sign']);
		$this->assertNotSame($first['sign'], $address('203.0.113.1', 'hash')['sign']);
	}

	public function testItIsOnFromTheStartAndCanBeSwitchedOff(): void
	{
		$this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', self::$key, 'the upgrade makes the key');
		$this->assertTrue(PreviewAddress::on());
		Database::setSetting('previews_by_server', '0');
		$this->assertFalse(PreviewAddress::on());
		Database::setSetting('previews_by_server', '1');
		Database::setSetting('preview_key', '');
		$this->assertFalse(PreviewAddress::on(), 'without a key nobody could check the address');
	}
}
