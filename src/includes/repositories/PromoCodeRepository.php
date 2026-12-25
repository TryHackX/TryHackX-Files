<?php

final class PromoCodeRepository
{
	private const MAX_PERCENT = 90;

	private static function table(): string
	{
		return Database::table('promo_codes');
	}

	public static function normalize(string $code): string
	{
		return mb_strtoupper(trim($code));
	}

	public static function all(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		try {
			$promos = self::table();
			$plans = Database::table('plans');
			$stmt = $pdo->query(
				"SELECT pc.*, p.`name` AS `plan_name`
				 FROM `{$promos}` pc
				 LEFT JOIN `{$plans}` p ON p.`id` = pc.`plan_id`
				 ORDER BY pc.`created_at` DESC"
			);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function findByCode(string $code): ?array
	{
		$pdo = Database::getInstance();
		$code = self::normalize($code);
		if (!$pdo || $code === '') {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . self::table() . "` WHERE `code` = ?");
			$stmt->execute([$code]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function validate(string $code, ?int $planId = null, int $userId = 0, bool &$busy = false): ?array
	{
		$busy = false;
		$row = self::findByCode($code);
		if (!$row || empty($row['enabled'])) {
			return null;
		}
		if (!empty($row['expires_at']) && (int) $row['expires_at'] < time()) {
			return null;
		}
		if (($row['scope'] ?? 'all') === 'plan') {
			$scopePlanId = (int) ($row['plan_id'] ?? 0);
			if ($scopePlanId <= 0 || ($planId !== null && $scopePlanId !== $planId)) {
				return null;
			}
		}
		$free = (int) $row['max_uses'] - (int) $row['used_count'];
		if ((int) $row['max_uses'] > 0 && $free <= (int) $row['reserved_count'] - self::reservedBy((int) $row['id'], $userId)) {
			$busy = $free > 0;
			return null;
		}
		return $row;
	}

	private static function reservedBy(int $promoId, int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT COUNT(*) FROM `" . Database::table('promo_reservations') . "` r
				 JOIN `" . Database::table('payments') . "` p ON p.`ext_order_id` = r.`ext_order_id`
				 WHERE r.`promo_id` = ? AND r.`status` = 'reserved' AND p.`user_id` = ?"
			);
			$stmt->execute([$promoId, $userId]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function discountedAmount(array $codeRow, int $amountMinor): int
	{
		$pct = max(1, min(self::MAX_PERCENT, (int) $codeRow['percent_off']));
		return max(1, (int) round($amountMinor * (100 - $pct) / 100));
	}

	public static function reserveForPayment(
		PDO $pdo,
		string $extOrderId,
		string $code,
		int $planId
	): ?array
	{
		if (!$pdo->inTransaction() || $extOrderId === '' || $planId <= 0) {
			return null;
		}
		$code = self::normalize($code);
		try {
			$stmt = $pdo->prepare(
				"SELECT * FROM `" . self::table() . "`
				 WHERE `code` = ? AND `enabled` = 1
				   AND (`expires_at` IS NULL OR `expires_at` >= ?)
				   AND (
				    `scope` = 'all'
				    OR (`scope` = 'plan' AND `plan_id` = ?)
				   )
				 FOR UPDATE"
			);
			$stmt->execute([$code, time(), $planId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				return null;
			}
			$maxUses = (int) $row['max_uses'];
			if ($maxUses > 0
				&& (int) $row['used_count'] + (int) $row['reserved_count'] >= $maxUses) {
				return null;
			}

			$update = $pdo->prepare(
				"UPDATE `" . self::table() . "`
				 SET `reserved_count` = `reserved_count` + 1
				 WHERE `id` = ?
				   AND (`max_uses` = 0 OR `used_count` + `reserved_count` < `max_uses`)"
			);
			$update->execute([(int) $row['id']]);
			if ($update->rowCount() !== 1) {
				return null;
			}
			$now = time();
			$pdo->prepare(
				"INSERT INTO `" . Database::table('promo_reservations') . "`
				 (`ext_order_id`, `promo_id`, `status`, `created_at`, `updated_at`)
				 VALUES (?, ?, 'reserved', ?, ?)"
			)->execute([$extOrderId, (int) $row['id'], $now, $now]);
			return [
				'code' => (string) $row['code'],
				'percent_off' => (int) $row['percent_off'],
				'scope' => (string) ($row['scope'] ?? 'all'),
				'plan_id' => isset($row['plan_id']) ? (int) $row['plan_id'] : null,
			];
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function commitReservation(string $extOrderId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || !$pdo->inTransaction()) {
			return false;
		}
		$reservations = Database::table('promo_reservations');
		try {
			$stmt = $pdo->prepare(
				"SELECT `promo_id`, `status` FROM `{$reservations}`
				 WHERE `ext_order_id` = ? FOR UPDATE"
			);
			$stmt->execute([$extOrderId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				return false;
			}
			if ($row['status'] === 'redeemed') {
				return true;
			}
			if ($row['status'] === 'released') {
				$late = $pdo->prepare(
					"UPDATE `" . self::table() . "` SET `used_count` = `used_count` + 1 WHERE `id` = ?"
				);
				$late->execute([(int) $row['promo_id']]);
				if ($late->rowCount() !== 1) {
					return false;
				}
				$done = $pdo->prepare(
					"UPDATE `{$reservations}` SET `status` = 'redeemed', `updated_at` = ?
					 WHERE `ext_order_id` = ? AND `status` = 'released'"
				);
				$done->execute([time(), $extOrderId]);
				return $done->rowCount() === 1;
			}
			if ($row['status'] !== 'reserved') {
				return false;
			}
			$promo = $pdo->prepare(
				"UPDATE `" . self::table() . "`
				 SET `reserved_count` = `reserved_count` - 1,
				     `used_count` = `used_count` + 1
				 WHERE `id` = ? AND `reserved_count` > 0"
			);
			$promo->execute([(int) $row['promo_id']]);
			if ($promo->rowCount() !== 1) {
				return false;
			}
			$done = $pdo->prepare(
				"UPDATE `{$reservations}` SET `status` = 'redeemed', `updated_at` = ?
				 WHERE `ext_order_id` = ? AND `status` = 'reserved'"
			);
			$done->execute([time(), $extOrderId]);
			return $done->rowCount() === 1;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function releaseReservation(string $extOrderId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$reservations = Database::table('promo_reservations');
			$stmt = $pdo->prepare(
				"SELECT `promo_id`, `status` FROM `{$reservations}`
				 WHERE `ext_order_id` = ? FOR UPDATE"
			);
			$stmt->execute([$extOrderId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row || $row['status'] !== 'reserved') {
				if ($ownsTransaction) {
					$pdo->commit();
				}
				return $row !== false;
			}
			$promo = $pdo->prepare(
				"UPDATE `" . self::table() . "`
				 SET `reserved_count` = `reserved_count` - 1
				 WHERE `id` = ? AND `reserved_count` > 0"
			);
			$promo->execute([(int) $row['promo_id']]);
			if ($promo->rowCount() !== 1) {
				throw new RuntimeException('Promo reservation counter is inconsistent.');
			}
			$pdo->prepare(
				"UPDATE `{$reservations}` SET `status` = 'released', `updated_at` = ?
				 WHERE `ext_order_id` = ? AND `status` = 'reserved'"
			)->execute([time(), $extOrderId]);
			if ($ownsTransaction) {
				$pdo->commit();
			}
			return true;
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	/** @return array{success: bool, id?: int, error?: string} */
	public static function save(?int $id, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => 'db'];
		}
		$code = self::normalize((string) ($data['code'] ?? ''));
		if ($code === '' || mb_strlen($code) > 40 || !preg_match('/^[A-Z0-9_-]+$/u', $code)) {
			return ['success' => false, 'error' => 'code'];
		}
		$existing = self::findByCode($code);
		if ($existing && (int) $existing['id'] !== (int) $id) {
			return ['success' => false, 'error' => 'duplicate'];
		}
		$scope = ($data['scope'] ?? 'all') === 'plan' ? 'plan' : 'all';
		$planId = $scope === 'plan' ? max(0, (int) ($data['plan_id'] ?? 0)) : 0;
		if ($scope === 'plan') {
			$plan = $planId > 0 ? PlanRepository::get($planId) : null;
			if (!$plan || ($plan['kind'] ?? 'paid') !== 'paid') {
				return ['success' => false, 'error' => 'plan'];
			}
		}
		$percent = filter_var($data['percent_off'] ?? null, FILTER_VALIDATE_INT);
		if ($percent === false || $percent < 1 || $percent > self::MAX_PERCENT) {
			return ['success' => false, 'error' => 'percent'];
		}
		$fields = [
			'code' => $code,
			'scope' => $scope,
			'plan_id' => $planId > 0 ? $planId : null,
			'percent_off' => $percent,
			'max_uses' => max(0, (int) ($data['max_uses'] ?? 0)),
			'expires_at' => !empty($data['expires_at']) ? (int) $data['expires_at'] : null,
			'enabled' => !empty($data['enabled']) ? 1 : 0,
		];
		try {
			if ($id) {
				$sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($fields)));
				$stmt = $pdo->prepare("UPDATE `" . self::table() . "` SET {$sets} WHERE `id` = ?");
				$stmt->execute([...array_values($fields), $id]);
			} else {
				$fields['used_count'] = 0;
				$fields['created_at'] = time();
				$cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($fields)));
				$marks = implode(', ', array_fill(0, count($fields), '?'));
				$pdo->prepare("INSERT INTO `" . self::table() . "` ({$cols}) VALUES ({$marks})")
					->execute(array_values($fields));
				$id = (int) $pdo->lastInsertId();
			}
			return ['success' => true, 'id' => (int) $id];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => 'db'];
		}
	}

	public static function delete(int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $id <= 0) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("DELETE FROM `" . self::table() . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function wasUsed(int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $id <= 0) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("SELECT 1 FROM `" . Database::table('promo_reservations') . "` WHERE `promo_id` = ? LIMIT 1");
			$stmt->execute([$id]);
			return (bool) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return false;
		}
	}
}
