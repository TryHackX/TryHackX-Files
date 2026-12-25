<?php

final class TotpRepository
{

	public static function setTotpSecret(int $userId, string $secretB32): bool
	{
		if (!preg_match('/\A[A-Z2-7]{16,128}\z/D', $secretB32)) {
			return false;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("UPDATE `{$table}` SET `totp_secret` = ?, `totp_enabled` = 0 WHERE `id` = ?");
			$stmt->execute([Crypto::encrypt($secretB32), $userId]);
			return $stmt->rowCount() === 1;
		} catch (Throwable $e) {
			return false;
		}
	}

	// A secret that cannot be read means "enabled, unavailable", never "off".
	public static function getTotpState(int $userId): array
	{
		$unavailable = ['secret' => null, 'enabled' => true, 'unavailable' => true];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $unavailable;
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT `totp_secret`, `totp_enabled` FROM `{$table}` WHERE `id` = ?");
			$stmt->execute([$userId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
		} catch (Throwable $e) {
			error_log('2FA state could not be read for user #' . $userId . ': ' . $e->getMessage());
			return $unavailable;
		}
		if (!$row) {
			return ['secret' => null, 'enabled' => false, 'unavailable' => false];
		}
		$enabled = !empty($row['totp_enabled']);
		$stored = (string) ($row['totp_secret'] ?? '');
		try {
			$secret = $stored === '' ? null : Crypto::decrypt($stored);
		} catch (Throwable $e) {
			$secret = '';
		}
		if ($stored !== '' && ($secret === '' || !preg_match('/\A[A-Z2-7]{16,128}\z/D', (string) $secret))) {
			if ($enabled) {
				error_log('2FA secret of user #' . $userId . ' cannot be decrypted; refusing code sign-in.');
				return $unavailable;
			}
			return ['secret' => null, 'enabled' => false, 'unavailable' => false];
		}
		if ($enabled && $secret === null) {
			return $unavailable;
		}
		return ['secret' => $secret, 'enabled' => $enabled, 'unavailable' => false];
	}

	public static function claimTotpCounter(int $userId, int $counter): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1 || $counter < 0) {
			return false;
		}
		$table = Database::table('security_events');
		try {
			// last_updated_at first: it has to be compared with the old counter.
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}` (`ip_address`, `event_type`, `counter`, `last_updated_at`)
				 VALUES (?, 'totp_last_step', ?, ?)
				 ON DUPLICATE KEY UPDATE
				  `last_updated_at` = IF(`counter` < VALUES(`counter`), VALUES(`last_updated_at`), `last_updated_at`),
				  `counter` = IF(`counter` < VALUES(`counter`), VALUES(`counter`), `counter`)"
			);
			$stmt->execute(['user:' . $userId, $counter, time()]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			error_log('TOTP step could not be recorded: ' . $e->getMessage());
			return false;
		}
	}

	public static function enableTotpWithRecoveryCodes(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return [];
		}
		$table = Database::table('users');
		try {
			$pdo->beginTransaction();
			$stmt = $pdo->prepare(
				"UPDATE `{$table}`
				 SET `totp_enabled` = 1
				 WHERE `id` = ? AND `totp_enabled` = 0 AND `totp_secret` IS NOT NULL"
			);
			$stmt->execute([$userId]);
			if ($stmt->rowCount() !== 1) {
				throw new RuntimeException('TOTP setup state changed.');
			}
			$codes = RecoveryCodeRepository::replaceInTransaction($pdo, $userId);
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

	public static function setTotpEnabled(int $userId, bool $enabled): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('users');
		try {
			$pdo->beginTransaction();
			if ($enabled) {
				$stmt = $pdo->prepare("UPDATE `{$table}` SET `totp_enabled` = 1 WHERE `id` = ? AND `totp_secret` IS NOT NULL");
				$stmt->execute([$userId]);
				if ($stmt->rowCount() !== 1) {
					$pdo->rollBack();
					return false;
				}
			} else {
				$stmt = $pdo->prepare("UPDATE `{$table}` SET `totp_enabled` = 0, `totp_secret` = NULL WHERE `id` = ?");
				$stmt->execute([$userId]);
				if ($stmt->rowCount() !== 1) {
					$pdo->rollBack();
					return false;
				}
				$pdo->prepare(
					"DELETE FROM `" . Database::table('totp_recovery_codes') . "` WHERE `user_id` = ?"
				)->execute([$userId]);
			}
			if (!AccountCredentials::invalidateAccessInTransaction($pdo, $userId)) {
				$pdo->rollBack();
				return false;
			}
			$pdo->commit();
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}
}
