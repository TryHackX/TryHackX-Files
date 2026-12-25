<?php

final class ApiKeyRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('api_keys', 'upload_tokens', 'download_tokens', 'recovery_tokens', 'users');
		Database::invalidateSettingsCache();
	}

	private function makeKey(int $userId, string $raw, string $label = 'k'): int
	{
		$id = Database::createApiKey($userId, hash('sha256', $raw), substr($raw, 0, 11), $label);
		$this->assertIsInt($id);
		return $id;
	}

	public function testCreateListCount(): void
	{
		$userId = $this->makeUser();
		$this->makeKey($userId, 'fh_' . str_repeat('a', 48), 'laptop');
		$this->assertSame(1, Database::countUserApiKeys($userId));
		$keys = Database::getUserApiKeys($userId);
		$this->assertCount(1, $keys);
		$this->assertSame('laptop', $keys[0]['label']);
	}

	public function testResolveAcceptsRawAndBearer(): void
	{
		$userId = $this->makeUser();
		$raw = 'fh_' . bin2hex(random_bytes(24));
		$this->makeKey($userId, $raw);
		$this->assertSame($userId, ApiKeyRepository::resolve($raw));
		$this->assertSame($userId, ApiKeyRepository::resolve('Bearer ' . $raw));
		$this->assertNull(ApiKeyRepository::resolve('fh_not_a_real_key'));
		$this->assertNull(ApiKeyRepository::resolve(''));
	}

	public function testRevokeIsScopedToOwner(): void
	{
		$userId = $this->makeUser();
		$raw = 'fh_' . bin2hex(random_bytes(24));
		$id = $this->makeKey($userId, $raw);

		$this->assertFalse(Database::revokeApiKey($id, 999));
		$this->assertTrue(Database::revokeApiKey($id, $userId));
		$this->assertNull(ApiKeyRepository::resolve($raw));
	}

	public function testResolveRejectsInactiveOwnerEvenIfKeyRowStillExists(): void
	{
		$userId = $this->makeUser();
		$raw = 'fh_' . bin2hex(random_bytes(24));
		$this->makeKey($userId, $raw);

		$pdo = Database::getInstance();
		$pdo->prepare("UPDATE `" . Database::table('users') . "` SET `is_active` = 0 WHERE `id` = ?")
			->execute([$userId]);

		$this->assertNull(ApiKeyRepository::resolve($raw));
	}
	public function testAKeyIsForgottenAMonthAfterItsDate(): void
	{
		$userId = $this->makeUser();
		foreach (['long over' => time() - 31 * 86400, 'just over' => time() - 60, 'no date' => null] as $label => $until) {
			Database::createApiKey($userId, hash('sha256', $label), 'fh_x', $label, ['upload'], $until);
		}
		$this->assertSame(1, ExpiredRows::delete()['api_keys']);
		$this->assertEqualsCanonicalizing(['just over', 'no date'], array_column(Database::getUserApiKeys($userId), 'label'));
		$this->assertNull(ApiKeyRepository::resolveIdentity('just over'));
		$this->assertSame(['upload'], ApiKeyRepository::resolveIdentity('Bearer no date')['scopes']);
	}
}
