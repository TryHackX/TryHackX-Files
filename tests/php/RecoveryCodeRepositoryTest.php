<?php

final class RecoveryCodeRepositoryTest extends RepoTestCase
{
	private int $userId;

	protected function setUp(): void
	{
		$this->truncate('totp_recovery_codes', 'users');
		$pdo = Database::getInstance();
		$pdo->prepare("INSERT INTO `" . Database::table('users') . "` (username,email,password_hash,role,is_active,created_at) VALUES (?,?,?,?,1,?)")
			->execute(['rcuser', 'rc@u.pl', 'x', 'user', time()]);
		$this->userId = (int) $pdo->lastInsertId();
	}

	public function testRegenerateIssuesABatch(): void
	{
		$codes = RecoveryCodeRepository::regenerate($this->userId);
		$this->assertCount(RecoveryCodeRepository::BATCH_SIZE, $codes);
		$this->assertSame(RecoveryCodeRepository::BATCH_SIZE, Database::countRecoveryCodes($this->userId));
		$this->assertSame(count($codes), count(array_unique($codes)), 'codes must not repeat');
	}

	public function testCodesAreStoredHashedNotInPlaintext(): void
	{
		$codes = RecoveryCodeRepository::regenerate($this->userId);
		$stored = Database::getInstance()
			->query("SELECT `code_hash` FROM `" . Database::table('totp_recovery_codes') . "`")
			->fetchAll(PDO::FETCH_COLUMN);

		foreach ($stored as $hash) {
			$this->assertNotContains($hash, $codes, 'a readable code must never reach the table');
		}
		$this->assertStringStartsWith('$2y$', $stored[0]);
	}

	public function testConsumeSpendsACodeExactlyOnce(): void
	{
		$codes = RecoveryCodeRepository::regenerate($this->userId);

		$this->assertTrue(Database::consumeRecoveryCode($this->userId, $codes[0]));
		$this->assertSame(RecoveryCodeRepository::BATCH_SIZE - 1, Database::countRecoveryCodes($this->userId));

		$this->assertFalse(Database::consumeRecoveryCode($this->userId, $codes[0]));
		$this->assertSame(RecoveryCodeRepository::BATCH_SIZE - 1, Database::countRecoveryCodes($this->userId));
	}

	public function testConsumeAcceptsSloppyFormatting(): void
	{
		$codes = RecoveryCodeRepository::regenerate($this->userId);
		$sloppy = '  ' . strtolower(str_replace('-', ' ', $codes[0])) . '  ';
		$this->assertTrue(Database::consumeRecoveryCode($this->userId, $sloppy));
	}

	public function testConsumeRejectsUnknownCode(): void
	{
		RecoveryCodeRepository::regenerate($this->userId);
		$this->assertFalse(Database::consumeRecoveryCode($this->userId, 'AAAA-BBBB'));
		$this->assertFalse(Database::consumeRecoveryCode($this->userId, ''));
	}

	public function testCodesAreScopedToTheirUser(): void
	{
		$codes = RecoveryCodeRepository::regenerate($this->userId);

		$pdo = Database::getInstance();
		$pdo->prepare("INSERT INTO `" . Database::table('users') . "` (username,email,password_hash,role,is_active,created_at) VALUES (?,?,?,?,1,?)")
			->execute(['other', 'o@u.pl', 'x', 'user', time()]);
		$otherId = (int) $pdo->lastInsertId();

		$this->assertFalse(Database::consumeRecoveryCode($otherId, $codes[0]));
	}

	public function testRegenerateInvalidatesThePreviousBatch(): void
	{
		$old = RecoveryCodeRepository::regenerate($this->userId);
		$new = RecoveryCodeRepository::regenerate($this->userId);

		$this->assertSame(RecoveryCodeRepository::BATCH_SIZE, Database::countRecoveryCodes($this->userId));
		$this->assertFalse(Database::consumeRecoveryCode($this->userId, $old[0]), 'old codes must stop working');
		$this->assertTrue(Database::consumeRecoveryCode($this->userId, $new[0]));
	}

	public function testClearRemovesEverything(): void
	{
		RecoveryCodeRepository::regenerate($this->userId);
		RecoveryCodeRepository::clear($this->userId);
		$this->assertSame(0, Database::countRecoveryCodes($this->userId));
	}
}
