<?php

final class RecoveryRepository
{
	public static function logAttempt(string $ip): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$table = Database::table('recovery_attempts');
		try {
			$stmt = $pdo->prepare("INSERT INTO `{$table}` (`ip_address`, `attempted_at`) VALUES (?, ?)");
			$stmt->execute([$ip, time()]);
		} catch (PDOException $e) {
		}
	}

	public static function attemptsCount(string $ip, int $hours = 48): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('recovery_attempts');
		$since = time() - ($hours * 3600);
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `ip_address` = ? AND `attempted_at` > ?");
			$stmt->execute([$ip, $since]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function hoursUntilFree(string $ip, int $hours): int
	{
		$pdo = Database::getInstance();
		$window = $hours * 3600;
		try {
			$stmt = $pdo?->prepare(
				"SELECT MIN(`attempted_at`) FROM `" . Database::table('recovery_attempts') . "` WHERE `ip_address` = ? AND `attempted_at` > ?"
			);
			$stmt?->execute([$ip, time() - $window]);
			$oldest = (int) $stmt?->fetchColumn();
		} catch (PDOException $e) {
			$oldest = 0;
		}
		return $oldest > 0 ? max(1, (int) ceil(($oldest + $window - time()) / 3600)) : $hours;
	}

	public static function issuedWithin(int $userId, int $seconds): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return false;
		}
		$table = Database::table('recovery_tokens');
		$now = time();
		try {
			$stmt = $pdo->prepare(
				"SELECT 1 FROM `{$table}` WHERE `user_id` = ? AND `created_at` > ? AND `expires_at` > ?"
			);
			$stmt->execute([$userId, $now - $seconds, $now]);
			return (bool) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function createToken(int $userId): ?string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('recovery_tokens');
		$token = bin2hex(random_bytes(32));
		$tokenHash = hash('sha256', $token);
		$createdAt = time();
		$expiresAt = $createdAt + (15 * 60);

		try {
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}` (`token`, `user_id`, `created_at`, `expires_at`)
				 VALUES (?, ?, ?, ?)
				 ON DUPLICATE KEY UPDATE
				 `token` = VALUES(`token`),
				 `created_at` = VALUES(`created_at`),
				 `expires_at` = VALUES(`expires_at`)"
			);
			$stmt->execute([$tokenHash, $userId, $createdAt, $expiresAt]);
			return $token;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function consumeAndResetPassword(string $token, string $newPassword): int
	{
		if (!PasswordPolicy::isValid($newPassword)) {
			return 0;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('recovery_tokens');
		$tokenHash = hash('sha256', $token);
		try {
			$pdo->beginTransaction();
			$stmt = $pdo->prepare(
				"SELECT `user_id` FROM `{$table}`
				 WHERE `token` = ? AND `expires_at` > ? FOR UPDATE"
			);
			$stmt->execute([$tokenHash, time()]);
			$userId = (int) ($stmt->fetchColumn() ?: 0);
			if ($userId < 1) {
				$pdo->rollBack();
				return 0;
			}

			if (!AccountCredentials::replacePasswordHashInTransaction(
				$pdo,
				$userId,
				PasswordPolicy::hash($newPassword)
			)) {
				$pdo->rollBack();
				return 0;
			}

			$pdo->commit();
			return $userId;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return 0;
		}
	}
}
