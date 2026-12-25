<?php

final class FileRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('files', 'users');
		$stmt = Database::getInstance()->prepare(
			'INSERT INTO `' . Database::table('users') . '`
			 (`id`,`username`,`email`,`password_hash`,`role`,`is_active`,`created_at`)
			 VALUES (?,?,?,?,?,?,?)'
		);
		$stmt->execute([5, 'file-owner-5', 'file5@example.test', 'x', 'user', 1, time()]);
		$stmt->execute([6, 'file-owner-6', 'file6@example.test', 'x', 'user', 1, time()]);
	}

	public function testPasswordProtection(): void
	{
		$this->insertFile('f_pw');
		$this->assertFalse(Database::fileIsProtected('f_pw'));

		$this->insertFile('f_other');
		$this->assertTrue(FileRepository::setPasswordHash(['f_pw'], PasswordPolicy::hash('Secret123')));
		$this->assertTrue(Database::fileIsProtected('f_pw'));
		$this->assertTrue(password_verify('Secret123', FileRepository::passwordHash('f_pw')));
		$this->assertFalse(Database::fileIsProtected('f_other'));

		$this->assertTrue(FileRepository::setPasswordHash(['f_pw'], null));
		$this->assertFalse(Database::fileIsProtected('f_pw'));
	}

	public function testSetOptionsScopedToOwner(): void
	{
		$this->insertFile('f_opt', 5);
		$this->assertFalse(Database::setFileOptions('f_opt', 999, ['max_downloads' => 3]));
		$this->assertFalse(Database::setFileOptions('f_opt', 999, []));
		$this->assertTrue(Database::setFileOptions('f_opt', 5, ['max_downloads' => 3, 'on_limit_action' => 'delete']));
		$this->assertTrue(Database::setFileOptions('f_opt', 5, ['password_hash' => 'x', 'user_id' => 6]));
		$this->assertTrue(Database::setFileOptions('f_opt', 5, []));
		$state = Database::getFileSharingState('f_opt');
		$this->assertSame([3, 'delete', 'x', 5], [(int) $state['max_downloads'], $state['on_limit_action'], $state['password_hash'], (int) $state['user_id']]);
	}

	public function testAOneTimeFileIsNeitherShownNorEmbeddedAndAskingDoesNotUseItUp(): void
	{
		$this->insertFile('f_policy', 5, ['downloads' => 2]);
		Database::setFileOptions('f_policy', 5, [
			'expires_at' => time() + 3600, 'max_downloads' => 3, 'password_hash' => 'x', 'one_time' => 1,
		]);
		$answer = static fn(bool $embed, bool $unlocked): array
			=> array_slice(FileAccess::authorizeFileRead('f_policy', $embed, $unlocked), 0, 2);

		$this->assertSame(['allowed' => false, 'status' => 403], $answer(false, false), 'the password is missing');
		$this->assertSame(['allowed' => false, 'status' => 403], $answer(false, true));
		$this->assertSame(['allowed' => false, 'status' => 403], $answer(true, true));
		$this->assertNull(Database::getFileSharingState('f_policy')['consumed_at']);

		Database::getInstance()->exec('UPDATE `' . Database::table('files') . "` SET `consumed_at` = 1 WHERE `id` = 'f_policy'");
		$this->assertSame(['allowed' => false, 'status' => 410], $answer(false, true), 'used up');
	}

	public function testReadPolicyRefusesExpiredAndSpentFiles(): void
	{
		$this->insertFile('f_expired', 5);
		Database::setFileOptions('f_expired', 5, ['expires_at' => time() - 1]);
		$this->assertSame(
			410,
			FileAccess::authorizeFileRead('f_expired', false, true)['status']
		);

		$this->insertFile('f_spent', 5, ['downloads' => 4]);
		Database::setFileOptions('f_spent', 5, ['max_downloads' => 4]);
		$this->assertSame(
			410,
			FileAccess::authorizeFileRead('f_spent', false, true)['status']
		);
	}

	public function testUserFilesAndStats(): void
	{
		$this->insertFile('f_a', 5, ['size' => 100, 'downloads' => 2]);
		$this->insertFile('f_b', 5, ['size' => 250, 'downloads' => 3]);
		$this->insertFile('f_c', 6, ['size' => 999]);

		$this->assertCount(2, Database::getUserFilesPage(5, 100)['files']);
		$this->assertSame('f_a', Database::getUserFileById(5, 'f_a')['id']);
		$this->assertNull(Database::getUserFileById(5, 'f_c'));

		$stats = Database::getUserStats(5);
		$this->assertSame(2, $stats['files_count']);
		$this->assertSame(350.0, $stats['total_size']);
		$this->assertSame(5, $stats['total_downloads']);
	}
	public function testNoWayOfReadingAFileGetsAroundItsPassword(): void
	{
		$this->insertFile('f_locked', null, ['password_hash' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4])]);
		foreach (['preview', 'embed', 'download'] as $mode) {
			$this->assertSame([false, 403, 'Password required'], array_values(FileAccess::authorizeFileRead('f_locked', $mode)), $mode);
			$this->assertTrue(FileAccess::authorizeFileRead('f_locked', $mode, true)['allowed'], $mode);
		}
	}
}
