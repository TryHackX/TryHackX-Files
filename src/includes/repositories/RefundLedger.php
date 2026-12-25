<?php

final class RefundLedger
{
	private const PRECISION = 60;

	public static function claim(string $extOrderId, int $leaseSeconds = 900): ?string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$token = bin2hex(random_bytes(24));
		$now = time();
		try {
			$stmt = $pdo->prepare(
				"UPDATE `" . Database::table('payments') . "`
				 SET `status` = ?, `processing_token` = ?, `processing_started_at` = ?,
				     `processing_expires_at` = ?, `updated_at` = ?
				 WHERE `ext_order_id` = ? AND (
				   (`granted_at` IS NOT NULL AND `status` = ?)
				   OR (`granted_at` IS NULL AND `status` IN (?, ?, ?) AND `fulfillment_last_error` LIKE ?)
				 )"
			);
			$stmt->execute([
				PaymentRepository::REFUNDING,
				$token,
				$now,
				$now + max(60, min(604800, $leaseSeconds)),
				$now,
				$extOrderId,
				PaymentRepository::COMPLETED,
				PaymentRepository::NEW,
				PaymentRepository::PENDING,
				PaymentRepository::CANCELED,
				PaymentReconciler::PERMANENT . '%',
			]);
			return $stmt->rowCount() === 1 ? $token : null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function release(string $extOrderId, string $token): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$stmt = $pdo->prepare(
				"UPDATE `" . Database::table('payments') . "`
				 SET `status` = IF(`granted_at` IS NULL, ?, ?), `processing_token` = NULL, `processing_started_at` = NULL,
				     `processing_expires_at` = NULL, `updated_at` = ?
				 WHERE `ext_order_id` = ? AND `status` = ? AND `processing_token` = ?"
			);
			$stmt->execute([PaymentRepository::PENDING, PaymentRepository::COMPLETED, time(), $extOrderId, PaymentRepository::REFUNDING, $token]);
			return $stmt->rowCount() === 1;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function defer(string $extOrderId, string $token, int $seconds): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$pdo->prepare(
				"UPDATE `" . Database::table('payments') . "` SET `processing_expires_at` = ?
				 WHERE `ext_order_id` = ? AND `status` = ? AND `processing_token` = ?"
			)->execute([time() + max(60, $seconds), $extOrderId, PaymentRepository::REFUNDING, $token]);
		} catch (PDOException $e) {
		}
	}

	/** @return list<array<string, mixed>> */
	public static function toCheck(int $limit = 50): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT * FROM `" . Database::table('payments') . "`
				 WHERE `status` = ? AND (`processing_expires_at` IS NULL OR `processing_expires_at` <= ?)
				 ORDER BY `processing_expires_at` ASC LIMIT " . max(1, $limit)
			);
			$stmt->execute([PaymentRepository::REFUNDING, time()]);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function setContext(string $extOrderId, string $token, array $context): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$pdo->beginTransaction();
			$stmt = $pdo->prepare(
				"SELECT `meta` FROM `" . Database::table('payments') . "`
				 WHERE `ext_order_id` = ? AND `status` = ? AND `processing_token` = ?
				 FOR UPDATE"
			);
			$stmt->execute([$extOrderId, PaymentRepository::REFUNDING, $token]);
			$raw = $stmt->fetchColumn();
			if ($raw === false) {
				$pdo->rollBack();
				return false;
			}
			$meta = json_decode((string) $raw, true);
			$meta = is_array($meta) ? $meta : [];
			$meta['_refund'] = ['token' => $token] + $context;
			$update = $pdo->prepare(
				"UPDATE `" . Database::table('payments') . "` SET `meta` = ?, `updated_at` = ?
				 WHERE `ext_order_id` = ? AND `status` = ? AND `processing_token` = ?"
			);
			$update->execute([
				json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				time(),
				$extOrderId,
				PaymentRepository::REFUNDING,
				$token,
			]);
			if ($update->rowCount() !== 1) {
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

	public static function context(array $payment): array
	{
		$meta = json_decode((string) ($payment['meta'] ?? ''), true);
		return is_array($meta['_refund'] ?? null) ? $meta['_refund'] : [];
	}

	/** @return array{success: bool, revoked: bool, user_id: int, action: string, expires_at: ?int} */
	public static function finalize(string $extOrderId, string $token): array
	{
		$pdo = Database::getInstance();
		$out = ['success' => false, 'revoked' => false, 'user_id' => 0, 'action' => 'none', 'expires_at' => null];
		if (!$pdo) {
			return $out;
		}
		try {
			$pdo->beginTransaction();
			$paymentQuery = $pdo->prepare(
				"SELECT * FROM `" . Database::table('payments') . "`
				 WHERE `ext_order_id` = ? AND `status` = ? AND `processing_token` = ? FOR UPDATE"
			);
			$paymentQuery->execute([$extOrderId, PaymentRepository::REFUNDING, $token]);
			$payment = $paymentQuery->fetch(PDO::FETCH_ASSOC);
			if (!$payment) {
				$pdo->rollBack();
				return $out;
			}
			$out['user_id'] = (int) ($payment['user_id'] ?? 0);
			$outcome = self::outcome($pdo, $payment, time(), true);
			$out['action'] = $outcome['action'];
			$out['expires_at'] = $outcome['expires_at'];
			if ($outcome['action'] !== 'none') {
				$pdo->prepare(
					"UPDATE `" . Database::table('users') . "`
					 SET `group_id` = ?, `group_expires_at` = ?, `group_payment_ext_order_id` = ?,
					     `group_changed_at` = IF(?, ?, `group_changed_at`)
					 WHERE `id` = ?"
				)->execute([
					$outcome['group_id'],
					$outcome['expires_at'],
					$outcome['payment'],
					$outcome['action'] === 'shortened' ? 0 : 1,
					time(),
					$out['user_id'],
				]);
				$out['revoked'] = $outcome['action'] !== 'shortened';
			}

			$finish = $pdo->prepare(
				"UPDATE `" . Database::table('payments') . "`
				 SET `status` = ?, `processing_token` = NULL, `processing_started_at` = NULL,
				     `processing_expires_at` = NULL, `updated_at` = ?
				 WHERE `ext_order_id` = ? AND `status` = ? AND `processing_token` = ?"
			);
			$finish->execute([
				PaymentRepository::REFUNDED, time(), $extOrderId, PaymentRepository::REFUNDING, $token,
			]);
			if ($finish->rowCount() !== 1) {
				throw new RuntimeException('Refund lease was lost before finalization.');
			}
			if (empty($payment['granted_at'])) {
				PromoCodeRepository::releaseReservation($extOrderId);
			}
			$pdo->commit();
			$out['success'] = true;
			return $out;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log('Refund finalization failed for ' . $extOrderId . ': ' . $e->getMessage());
			return ['success' => false, 'revoked' => false, 'user_id' => $out['user_id'], 'action' => 'none', 'expires_at' => null];
		}
	}

	/**
	 * @param array<string, mixed> $payment
	 * @return array{action: string, expires_at: ?int, group_name: string}
	 */
	public static function preview(array $payment): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['action' => 'none', 'expires_at' => null, 'group_name' => ''];
		}
		$outcome = self::outcome($pdo, $payment, time(), false);
		$group = $outcome['group_id'] ? GroupRepository::getById($outcome['group_id']) : null;
		return [
			'action' => $outcome['action'],
			'expires_at' => $outcome['expires_at'],
			'group_name' => (string) ($group['name'] ?? ''),
		];
	}

	/**
	 * @param array<string, mixed> $payment
	 * @return array{action: string, expires_at: ?int, group_id: ?int, payment: ?string}
	 */
	private static function outcome(PDO $pdo, array $payment, int $now, bool $lock): array
	{
		$none = ['action' => 'none', 'expires_at' => null, 'group_id' => null, 'payment' => null];
		$userId = (int) ($payment['user_id'] ?? 0);
		if ($userId < 1 || empty($payment['granted_at']) || ($payment['kind'] ?? '') !== PaymentRepository::KIND_PURCHASE) {
			return $none;
		}
		$plan = PaymentRepository::product($payment) ?? PlanRepository::get((int) ($payment['plan_id'] ?? 0)) ?? [];
		$groupId = (int) ($plan['group_id'] ?? 0);
		$stmt = $pdo->prepare(
			"SELECT `group_id`, `group_expires_at`, `group_payment_ext_order_id`
			 FROM `" . Database::table('users') . "` WHERE `id` = ?" . ($lock ? ' FOR UPDATE' : '')
		);
		$stmt->execute([$userId]);
		$user = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$user || $groupId < 1 || (int) ($user['group_id'] ?? 0) !== $groupId) {
			return $none;
		}

		$grant = PaymentRepository::meta($payment)['_grant'] ?? null;
		$days = max(0, (int) ($plan['duration_days'] ?? 0));
		$from = is_array($grant) ? (int) ($grant['from'] ?? 0) : (int) $payment['granted_at'];
		$to = is_array($grant)
			? (isset($grant['to']) ? (int) $grant['to'] : null)
			: ($days > 0 ? $from + $days * PaymentRepository::DAY : null);
		$expires = $user['group_expires_at'] !== null ? (int) $user['group_expires_at'] : null;
		$extOrderId = (string) $payment['ext_order_id'];
		$holder = $user['group_payment_ext_order_id'] !== null ? (string) $user['group_payment_ext_order_id'] : null;

		if ($to === null) {
			if ($expires !== null || $holder !== $extOrderId) {
				return $none;
			}
		} else {
			$unused = max(0, $to - max($now, $from));
			if ($expires === null || $unused === 0) {
				return $none;
			}
			$left = $expires - $unused;
			if ($left > $now + self::PRECISION) {
				return [
					'action' => 'shortened',
					'expires_at' => $left,
					'group_id' => $groupId,
					'payment' => $holder === $extOrderId ? null : $holder,
				];
			}
		}

		$previous = is_array($grant) ? (int) ($grant['prev_group'] ?? 0) : 0;
		$previousEnd = is_array($grant) && isset($grant['prev_expires']) ? (int) $grant['prev_expires'] : null;
		$previousPayment = is_array($grant) && isset($grant['prev_payment']) ? (string) $grant['prev_payment'] : null;
		if ($previous > 0 && $previous !== $groupId
			&& ($previousEnd === null || $previousEnd > $now)
			&& GroupRepository::getById($previous) !== null
			&& self::stands($previousPayment)) {
			return [
				'action' => 'restored',
				'expires_at' => $previousEnd,
				'group_id' => $previous,
				'payment' => $previousPayment,
			];
		}
		return ['action' => 'revoked', 'expires_at' => null, 'group_id' => null, 'payment' => null];
	}

	private static function stands(?string $extOrderId): bool
	{
		$payment = $extOrderId !== null ? PaymentRepository::byExtOrderId($extOrderId) : null;
		return !$payment || !in_array((string) $payment['status'], [PaymentRepository::REFUNDING, PaymentRepository::REFUNDED], true);
	}
}
