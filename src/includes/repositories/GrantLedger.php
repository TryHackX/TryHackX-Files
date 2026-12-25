<?php

final class GrantLedger
{
	public const CLAIM_ACQUIRED = 'acquired';
	public const CLAIM_COMPLETED = 'completed';
	public const CLAIM_BUSY = 'busy';
	public const CLAIM_MISSING = 'missing';
	public const CLAIM_ERROR = 'error';

	private const LEASE_SECONDS = 300;

	/** @return array{state: string, token?: string, lease_expires_at?: int} */
	public static function claim(string $extOrderId, int $leaseSeconds = self::LEASE_SECONDS): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['state' => self::CLAIM_ERROR];
		}

		$leaseSeconds = max(30, min(3600, $leaseSeconds));
		$now = time();
		$expiresAt = $now + $leaseSeconds;

		try {
			$token = bin2hex(random_bytes(32));
			$stmt = $pdo->prepare("UPDATE `" . Database::table('payments') . "`
				SET `status` = ?, `processing_token` = ?, `processing_started_at` = ?,
					`processing_expires_at` = ?,
					`fulfillment_attempts` = `fulfillment_attempts` + 1,
					`updated_at` = ?
				WHERE `ext_order_id` = ? AND `granted_at` IS NULL
				AND `status` NOT IN (?, ?)
				AND (`status` <> ? OR `processing_expires_at` IS NULL OR `processing_expires_at` <= ?)");
			$stmt->execute([
				PaymentRepository::PROCESSING,
				$token,
				$now,
				$expiresAt,
				$now,
				$extOrderId,
				PaymentRepository::COMPLETED,
				PaymentRepository::REFUNDED,
				PaymentRepository::PROCESSING,
				$now,
			]);
			if ($stmt->rowCount() > 0) {
				return [
					'state' => self::CLAIM_ACQUIRED,
					'token' => $token,
					'lease_expires_at' => $expiresAt,
				];
			}

			$read = $pdo->prepare("SELECT `status`, `granted_at`, `processing_expires_at`
				FROM `" . Database::table('payments') . "` WHERE `ext_order_id` = ?");
			$read->execute([$extOrderId]);
			$row = $read->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				return ['state' => self::CLAIM_MISSING];
			}
			if ($row['granted_at'] !== null
				|| in_array((string) $row['status'], [PaymentRepository::COMPLETED, PaymentRepository::REFUNDED], true)) {
				return ['state' => self::CLAIM_COMPLETED];
			}
			if ((string) $row['status'] === PaymentRepository::PROCESSING
				&& (int) ($row['processing_expires_at'] ?? 0) > $now) {
				return ['state' => self::CLAIM_BUSY];
			}
			return ['state' => self::CLAIM_ERROR];
		} catch (\Throwable $e) {
			return ['state' => self::CLAIM_ERROR];
		}
	}

	public static function lock(string $extOrderId, string $token): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || !$pdo->inTransaction() || $token === '') {
			return false;
		}
		try {
			$stmt = $pdo->prepare("SELECT `status`, `granted_at`, `processing_token`
				FROM `" . Database::table('payments') . "`
				WHERE `ext_order_id` = ? FOR UPDATE");
			$stmt->execute([$extOrderId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row
				&& (string) $row['status'] === PaymentRepository::PROCESSING
				&& $row['granted_at'] === null
				&& hash_equals((string) $row['processing_token'], $token);
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function complete(string $extOrderId, string $token): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || !$pdo->inTransaction() || $token === '') {
			return false;
		}
		try {
			$now = time();
			$stmt = $pdo->prepare("UPDATE `" . Database::table('payments') . "`
				SET `status` = ?, `granted_at` = ?,
					`processing_token` = NULL, `processing_started_at` = NULL,
					`processing_expires_at` = NULL, `fulfillment_last_error` = NULL, `updated_at` = ?
				WHERE `ext_order_id` = ? AND `status` = ? AND `granted_at` IS NULL
				AND `processing_token` = ?");
			$stmt->execute([
				PaymentRepository::COMPLETED,
				$now,
				$now,
				$extOrderId,
				PaymentRepository::PROCESSING,
				$token,
			]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function fail(string $extOrderId, string $token, string $error): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $token === '') {
			return false;
		}
		$error = self::normaliseError($error);
		try {
			$now = time();
			$stmt = $pdo->prepare("UPDATE `" . Database::table('payments') . "`
				SET `status` = ?, `processing_token` = NULL, `processing_started_at` = NULL,
					`processing_expires_at` = NULL, `fulfillment_last_error` = ?, `updated_at` = ?
				WHERE `ext_order_id` = ? AND `status` = ? AND `granted_at` IS NULL
				AND `processing_token` = ?");
			$stmt->execute([
				PaymentRepository::PENDING,
				$error,
				$now,
				$extOrderId,
				PaymentRepository::PROCESSING,
				$token,
			]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function noteError(string $extOrderId, string $error): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$stmt = $pdo->prepare("UPDATE `" . Database::table('payments') . "`
				SET `fulfillment_last_error` = ?, `updated_at` = ?
				WHERE `ext_order_id` = ? AND `granted_at` IS NULL");
			$stmt->execute([self::normaliseError($error), time(), $extOrderId]);
		} catch (PDOException $e) {
		}
	}

	public static function clearError(string $extOrderId): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$pdo->prepare("UPDATE `" . Database::table('payments') . "`
				SET `fulfillment_last_error` = NULL, `status` = IF(`status` = ?, ?, `status`), `updated_at` = ?
				WHERE `ext_order_id` = ? AND `granted_at` IS NULL")
				->execute([PaymentRepository::CANCELED, PaymentRepository::PENDING, time(), $extOrderId]);
		} catch (PDOException $e) {
		}
	}

	private static function normaliseError(string $error): string
	{
		$error = preg_replace('/\s+/u', ' ', trim($error)) ?? '';
		if ($error === '') {
			$error = 'fulfillment_failed';
		}
		return mb_substr($error, 0, 1000);
	}
}
