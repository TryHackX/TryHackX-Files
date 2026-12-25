<?php

final class TokenRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('upload_tokens', 'download_tokens');
	}

	public function testUploadTokenIsIpBound(): void
	{
		$token = Database::createUploadToken('192.0.2.1', null);
		$this->assertNotEmpty($token);
		$this->assertTrue(Database::verifyUploadToken($token, '192.0.2.1'));
		$this->assertFalse(Database::verifyUploadToken($token, '192.0.2.99'));
		$this->assertFalse(Database::verifyUploadToken('bogus', '192.0.2.1'));
	}

	public function testAnUploadTokenWorksInTheWholeNetwork(): void
	{
		$token = (string) Database::createUploadToken('2001:db8:5:6::1', null);
		foreach (['2001:db8:5:6::1' => true, '2001:db8:5:6:aaaa::9' => true, '2001:db8:5:7::1' => false, '192.0.2.1' => false] as $ip => $valid) {
			$this->assertSame($valid, Database::verifyUploadToken($token, $ip), $ip);
			$this->assertSame($valid, Database::getTokenInfo($token, $ip) !== null, $ip);
		}
		Database::getInstance()->exec('UPDATE `' . Database::table('upload_tokens') . '` SET `created_at` = 1');
		$this->assertFalse(Database::verifyUploadToken($token, '2001:db8:5:6::1'));
	}

	public function testUploadTokenFollowsTheAccountSignedInInTheTab(): void
	{
		$ids = [];
		foreach (['tokenowner', 'tokennext'] as $name) {
			$suffix = bin2hex(random_bytes(3));
			$this->assertTrue(Database::registerUser($name . $suffix, $name . $suffix . '@example.test', 'Str0ng!pass')['success']);
			$ids[] = (int) Database::getUserByEmailOrUsername($name . $suffix)['id'];
		}
		[$first, $next] = $ids;
		$owner = static function (string $token): ?int {
			$stmt = Database::getInstance()->prepare(
				"SELECT `user_id` FROM `" . Database::table('upload_tokens') . "` WHERE `token` = ?"
			);
			$stmt->execute([$token]);
			$value = $stmt->fetchColumn();
			return $value === false || $value === null ? null : (int) $value;
		};

		$guest = Database::createUploadToken('192.0.2.7', null);
		$this->assertNull(TokenRepository::handOverOnLogin($guest, $first, '192.0.2.7'));
		$this->assertSame($first, $owner($guest));
		$this->assertNull(TokenRepository::handOverOnLogin($guest, $first, '192.0.2.7'), 'already this account\'s');

		Database::getInstance()->exec(
			"UPDATE `" . Database::table('upload_tokens') . "` SET `files_count` = 3 WHERE `token` = '" . $guest . "'"
		);
		$handed = TokenRepository::handOverOnLogin($guest, $next, '192.0.2.7');
		$this->assertIsArray($handed);
		$this->assertNotSame($guest, $handed['token']);
		$this->assertSame($next, $owner($handed['token']));
		$this->assertSame($first, $owner($guest), 'the previous account keeps its own token');
		$this->assertSame(3, (int) Database::getTokenInfo($handed['token'], '192.0.2.7')['files_uploaded']);
		$this->assertGreaterThan(time(), $handed['expires_at']);

		$this->assertNull(TokenRepository::handOverOnLogin($guest, $next, '192.0.2.99'));
		$this->assertNull(TokenRepository::handOverOnLogin('bogus', $next, '192.0.2.7'));

		$this->assertFalse(TokenRepository::forgetForUser($handed['token'], $first));
		$this->assertTrue(TokenRepository::forgetForUser($handed['token'], $next));
		$this->assertNull($owner($handed['token']));
		$this->assertSame($first, $owner($guest));
	}

	public function testTokenInfoReflectsSession(): void
	{
		$token = Database::createUploadToken('192.0.2.5', null);
		$info = Database::getTokenInfo($token, '192.0.2.5');
		$this->assertIsArray($info);
		$this->assertArrayHasKey('files_remaining', $info);
	}

	public function testDownloadTokenIsIssuedUnusedForOneFileAndAddress(): void
	{
		$this->insertFile('tok_file_1');
		$token = (string) Database::createDownloadToken('tok_file_1', '198.51.100.7', null);
		$this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token);
		$stmt = Database::getInstance()->prepare(
			"SELECT `file_id`, `ip_address`, `used` FROM `" . Database::table('download_tokens') . "` WHERE `token` = ?"
		);
		$stmt->execute([$token]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		$this->assertSame('tok_file_1', $row['file_id']);
		$this->assertSame('198.51.100.7', $row['ip_address']);
		$this->assertSame(0, (int) $row['used']);
		$this->assertNotSame($token, Database::createDownloadToken('tok_file_1', '198.51.100.7', null));
	}
}
