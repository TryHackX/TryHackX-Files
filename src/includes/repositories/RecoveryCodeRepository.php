<?php

final class RecoveryCodeRepository
{
	public const BATCH_SIZE = 10;

	private const ALPHABET = '23456789ACDEFGHJKMNPQRTUVWXYZ';

	public static function regenerate(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return [];
		}

		try {
			$pdo->beginTransaction();
			$codes = self::replaceInTransaction($pdo, $userId);
			$pdo->commit();
			return $codes;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return [];
		}
	}

	public static function replaceInTransaction(PDO $pdo, int $userId): array
	{
		if (!$pdo->inTransaction() || $userId < 1) {
			throw new LogicException('Recovery-code replacement requires an active transaction.');
		}

		$table = Database::table('totp_recovery_codes');
		$pdo->prepare("DELETE FROM `{$table}` WHERE `user_id` = ?")->execute([$userId]);
		$stmt = $pdo->prepare(
			"INSERT INTO `{$table}` (`user_id`, `code_hash`, `created_at`) VALUES (?, ?, ?)"
		);
		$now = time();
		$codes = [];
		for ($i = 0; $i < self::BATCH_SIZE; $i++) {
			$code = self::makeCode();
			$hash = PasswordPolicy::hash(self::canonical($code));
			if ($hash === false || !$stmt->execute([$userId, $hash, $now])) {
				throw new RuntimeException('Could not persist a complete recovery-code batch.');
			}
			$codes[] = $code;
		}
		return $codes;
	}

	public static function regenerateAndInvalidateAccess(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return [];
		}
		try {
			$pdo->beginTransaction();
			$codes = self::replaceInTransaction($pdo, $userId);
			if (!AccountCredentials::invalidateAccessInTransaction($pdo, $userId)) {
				throw new RuntimeException('Could not revoke existing access.');
			}
			$pdo->commit();
			return $codes;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return [];
		}
	}

	public static function remaining(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `" . Database::table('totp_recovery_codes') . "`
				WHERE `user_id` = ? AND `used_at` IS NULL");
			$stmt->execute([$userId]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function consume(int $userId, string $code): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$canonical = self::canonical($code);
		if ($canonical === '') {
			return false;
		}
		$table = Database::table('totp_recovery_codes');

		try {
			$stmt = $pdo->prepare("SELECT `id`, `code_hash` FROM `{$table}` WHERE `user_id` = ? AND `used_at` IS NULL");
			$stmt->execute([$userId]);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				if (password_verify($canonical, $row['code_hash'])) {
					$upd = $pdo->prepare("UPDATE `{$table}` SET `used_at` = ? WHERE `id` = ? AND `used_at` IS NULL");
					$upd->execute([time(), (int) $row['id']]);
					return $upd->rowCount() > 0;
				}
			}
			return false;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function clear(int $userId): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$pdo->prepare("DELETE FROM `" . Database::table('totp_recovery_codes') . "` WHERE `user_id` = ?")
				->execute([$userId]);
		} catch (PDOException $e) {
		}
	}

	public static function looksLikeCode(string $code): bool
	{
		return strlen(self::canonical($code)) === 8;
	}

	private static function makeCode(): string
	{
		$alphabet = self::ALPHABET;
		$max = strlen($alphabet) - 1;
		$out = '';
		for ($i = 0; $i < 8; $i++) {
			if ($i === 4) {
				$out .= '-';
			}
			$out .= $alphabet[random_int(0, $max)];
		}
		return $out;
	}

	private static function canonical(string $code): string
	{
		return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($code))) ?? '';
	}
}
