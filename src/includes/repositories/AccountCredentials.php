<?php

final class AccountCredentials
{
	public static function revokeAuthenticationArtifacts(PDO $pdo, int $userId): void
	{
		foreach ([
			'api_keys', 'upload_tokens', 'download_tokens', 'recovery_tokens', 'remember_tokens',
		] as $name) {
			$table = Database::table($name);
			$pdo->prepare("DELETE FROM `{$table}` WHERE `user_id` = ?")->execute([$userId]);
		}
		EmailChange::clearEmailChange($pdo, $userId);
	}

	private static function strengthenPasswordHash(PDO $pdo, int $userId, string $password, string $hash): void
	{
		if (!PasswordPolicy::needsRehash($hash)) {
			return;
		}
		try {
			$pdo->prepare(
				"UPDATE `" . Database::table('users') . "` SET `password_hash` = ? WHERE `id` = ? AND `password_hash` = ?"
			)->execute([PasswordPolicy::hash($password), $userId, $hash]);
		} catch (Throwable $e) {
			error_log('Password hash could not be renewed: ' . $e->getMessage());
		}
	}

	public static function advanceSessionVersion(PDO $pdo, int $userId): bool
	{
		$users = Database::table('users');
		$stmt = $pdo->prepare(
			"UPDATE `{$users}` SET `session_version` = `session_version` + 1 WHERE `id` = ?"
		);
		$stmt->execute([$userId]);
		SignInRepository::endAll($pdo, $userId);
		return $stmt->rowCount() === 1;
	}

	// The caller already owns a transaction.
	public static function invalidateAccessInTransaction(PDO $pdo, int $userId): bool
	{
		if (!self::advanceSessionVersion($pdo, $userId)) {
			return false;
		}
		self::revokeAuthenticationArtifacts($pdo, $userId);
		return true;
	}

	public static function verifyPassword(int $userId, string $password): bool
	{
		if (strlen($password) > InputLimits::HARD_PASSWORD_MAX) {
			return false;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT `password_hash` FROM `{$table}` WHERE `id` = ?");
			$stmt->execute([$userId]);
			$row = $stmt->fetch();
			return $row && password_verify($password, $row['password_hash']);
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function updatePassword(int $userId, string $newPassword): bool
	{
		if (!PasswordPolicy::isValid($newPassword)) {
			return false;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('users');
		try {
			$hash = PasswordPolicy::hash($newPassword);
			$pdo->beginTransaction();
			if (!self::replacePasswordHashInTransaction($pdo, $userId, $hash)) {
				$pdo->rollBack();
				return false;
			}
			$pdo->commit();
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log('A new password could not be saved: ' . $e->getMessage());
			return false;
		}
	}

	public static function replacePasswordHashInTransaction(
		PDO $pdo,
		int $userId,
		string $passwordHash
	): bool {
		$table = Database::table('users');
		$stmt = $pdo->prepare("UPDATE `{$table}` SET `password_hash` = ? WHERE `id` = ?");
		$stmt->execute([$passwordHash, $userId]);
		if ($stmt->rowCount() !== 1 || !self::invalidateAccessInTransaction($pdo, $userId)) {
			return false;
		}
		WebhookRepository::removeAllForUserInTransaction($pdo, $userId);
		return true;
	}

	public static function login(string $username, string $password): array
	{
		if (strlen($username) > InputLimits::HARD_USERNAME_MAX || strlen($password) > InputLimits::HARD_PASSWORD_MAX) {
			return ['success' => false, 'error' => __('api.bad_credentials')];
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$usersTable = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$usersTable}` WHERE `username` = ?");
			$stmt->execute([$username]);
			$user = $stmt->fetch(PDO::FETCH_ASSOC);

			if ($user && password_verify($password, $user['password_hash'])) {
				if ((int) ($user['banned_until'] ?? 0) > 0 && (int) $user['banned_until'] <= time()
					&& self::endExpiredBans((int) $user['id']) === 1) {
					$stmt->execute([$username]);
					$user = $stmt->fetch(PDO::FETCH_ASSOC);
				}
				if (isset($user['is_active']) && $user['is_active'] == 0) {
					if (!empty($user['banned_at'])) {
						return ['success' => false, 'error' => self::banMessage($user)];
					}
					$canResend = !empty($user['activation_token']);
					$msg = $canResend ? __('api.inactive_email') : __('api.inactive_pending');

					$cooldown = (int) Database::getSetting('email_resend_cooldown', '30');
					$lastSent = $user['last_activation_email_at'] ?? 0;

					if ($canResend) {
						if (session_status() === PHP_SESSION_NONE) {
							session_start();
						}
						$_SESSION['pending_activation_user_id'] = $user['id'];
					}

					return [
						'success' => false,
						'error' => $msg,
						'inactive' => $canResend,
						'email' => null,
						'cooldown_minutes' => $cooldown,
						'last_activation_sent' => $lastSent,
						'server_time' => time()
					];
				}

				self::strengthenPasswordHash($pdo, (int) $user['id'], $password, (string) $user['password_hash']);
				$isAdmin = ($user['role'] === 'admin');

				return [
					'success' => true,
					'user' => [
						'id' => $user['id'],
						'username' => $user['username'],
						'email' => $user['email'],
						'is_admin' => $isAdmin,
						'role' => $user['role'],
						'session_version' => (int) ($user['session_version'] ?? 0),
						'language' => $user['language'] ?? null,
					]
				];
			}

			return ['success' => false, 'error' => __('api.bad_credentials'), 'reason' => 'credentials'];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	private static function banMessage(array $user): string
	{
		$message = (int) ($user['banned_until'] ?? 0) > 0
			? __('api.account_banned_until', ['until' => Clock::moment((int) $user['banned_until'])])
			: __('api.account_banned');
		return (string) ($user['ban_reason'] ?? '') !== ''
			? $message . ' ' . __('api.ip_banned_reason', ['reason' => $user['ban_reason']])
			: $message;
	}

	public static function endExpiredBans(?int $userId = null): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$stmt = $pdo->prepare(
			"UPDATE `" . Database::table('users') . "`
			 SET `is_active` = 1, `banned_at` = NULL, `banned_until` = NULL, `ban_reason` = NULL
			 WHERE `banned_until` IS NOT NULL AND `banned_until` <= ?" . ($userId !== null ? ' AND `id` = ?' : '')
		);
		$stmt->execute($userId !== null ? [time(), $userId] : [time()]);
		return $stmt->rowCount();
	}
}
