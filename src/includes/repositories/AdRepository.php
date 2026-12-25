<?php

final class AdRepository
{
	public const TYPES = ['image', 'html', 'adsense'];
	public const STATUSES = ['draft', 'pending', 'active', 'rejected', 'paused', 'expired'];

	private const RENDERABLE = 'active';

	public const HAS_IMAGE = "(`type` <> 'image' OR COALESCE(`image_path`, '') <> '' OR COALESCE(`image_url`, '') <> '')";

	public static function get(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $id <= 0) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('ads') . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function all(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$ads = Database::table('ads');
		$users = Database::table('users');
		$packages = Database::table('ad_packages');
		try {
			$stmt = $pdo->query("SELECT a.*, u.`username` AS owner_name, p.`name` AS package_name
				FROM `{$ads}` a
				LEFT JOIN `{$users}` u ON u.`id` = a.`owner_id`
				LEFT JOIN `{$packages}` p ON p.`id` = a.`package_id`
				ORDER BY a.`created_at` DESC");
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function forOwner(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return [];
		}
		$ads = Database::table('ads');
		$packages = Database::table('ad_packages');
		$payments = Database::table('payments');
		try {
			$stmt = $pdo->prepare("SELECT a.*, p.`name` AS package_name, p.`duration_days`,
					p.`amount_minor`, p.`currency`, p.`addon_zones`,
					pay.`ext_order_id` AS order_id, pay.`status` AS payment_status
				FROM `{$ads}` a
				LEFT JOIN `{$packages}` p ON p.`id` = a.`package_id`
				LEFT JOIN (
					SELECT paid.* FROM `{$payments}` paid
					JOIN (
						SELECT `ad_id`, MAX(`id`) AS `id`
						FROM `{$payments}`
						WHERE `status` IN ('COMPLETED', 'REFUNDED') AND `ad_id` IS NOT NULL
						GROUP BY `ad_id`
					) latest ON latest.`id` = paid.`id`
				) pay ON pay.`ad_id` = a.`id`
				WHERE a.`owner_id` = ? AND a.`parent_ad_id` IS NULL ORDER BY a.`created_at` DESC");
			$stmt->execute([$userId]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			if ($rows === []) {
				return [];
			}
			$ids = array_map('intval', array_column($rows, 'id'));
			$placeholders = implode(',', array_fill(0, count($ids), '?'));
			$children = $pdo->prepare(
				"SELECT * FROM `{$ads}` WHERE `parent_ad_id` IN ({$placeholders})
				 ORDER BY `parent_ad_id` ASC, `id` ASC"
			);
			$children->execute($ids);
			$byParent = [];
			foreach ($children->fetchAll(PDO::FETCH_ASSOC) as $child) {
				$byParent[(int) $child['parent_ad_id']][] = $child;
			}
			foreach ($rows as &$row) {
				$row['children'] = $byParent[(int) $row['id']] ?? [];
			}
			unset($row);
			return $rows;
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function childrenOf(int $adId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $adId <= 0) {
			return [];
		}
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('ads') . "` WHERE `parent_ad_id` = ? ORDER BY `id` ASC");
			$stmt->execute([$adId]);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function save(?int $id, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => 'db'];
		}
		$table = Database::table('ads');
		$now = time();
		$fields = [
			'name' => (string) ($data['name'] ?? ''),
			'type' => in_array($data['type'] ?? '', self::TYPES, true) ? $data['type'] : 'image',
			'zone' => (string) ($data['zone'] ?? ''),
			'status' => in_array($data['status'] ?? '', self::STATUSES, true) ? $data['status'] : 'paused',
			'image_url' => (string) ($data['image_url'] ?? ''),
			'target_url' => (string) ($data['target_url'] ?? ''),
			'alt_text' => (string) ($data['alt_text'] ?? ''),
			'html' => (string) ($data['html'] ?? ''),
			'adsense_slot' => (string) ($data['adsense_slot'] ?? ''),
			'weight' => max(1, (int) ($data['weight'] ?? 1)),
			'starts_at' => !empty($data['starts_at']) ? (int) $data['starts_at'] : null,
			'ends_at' => !empty($data['ends_at']) ? (int) $data['ends_at'] : null,
		];
		try {
			if ($id) {
				$sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($fields)));
				$stmt = $pdo->prepare("UPDATE `{$table}` SET {$sets}, `updated_at` = ? WHERE `id` = ?");
				$stmt->execute([...array_values($fields), $now, $id]);
			} else {
				$fields['created_at'] = $now;
				$fields['updated_at'] = $now;
				$cols = implode(', ', array_map(fn($k) => "`{$k}`", array_keys($fields)));
				$marks = implode(', ', array_fill(0, count($fields), '?'));
				$stmt = $pdo->prepare("INSERT INTO `{$table}` ({$cols}) VALUES ({$marks})");
				$stmt->execute(array_values($fields));
				$id = (int) $pdo->lastInsertId();
			}
		} catch (PDOException $e) {
			return ['success' => false, 'error' => 'db'];
		}
		self::refreshAdsenseActive();
		return ['success' => true, 'id' => $id];
	}

	public static function delete(int $id): string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 'blocked';
		}
		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$pending = $pdo->prepare(
				"SELECT `id` FROM `" . Database::table('payments') . "`
				 WHERE `ad_id` = ? AND `granted_at` IS NULL
				   AND `status` IN (?, ?, ?)
				 LIMIT 1 FOR UPDATE"
			);
			$pending->execute([
				$id,
				PaymentRepository::NEW,
				PaymentRepository::PENDING,
				PaymentRepository::PROCESSING,
			]);
			if ($pending->fetchColumn()) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return 'blocked';
			}
			$lock = $pdo->prepare(
				"SELECT `id`, `image_path` FROM `" . Database::table('ads') . "`
				 WHERE `id` = ? OR `parent_ad_id` = ? FOR UPDATE"
			);
			$lock->execute([$id, $id]);
			$rows = $lock->fetchAll(PDO::FETCH_ASSOC);
			if ($rows === []) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return 'missing';
			}
			$ids = array_map('intval', array_column($rows, 'id'));
			foreach ($rows as $row) {
				AdBanner::queueDeletion($pdo, (string) ($row['image_path'] ?? ''));
			}
			$in = implode(',', array_fill(0, count($ids), '?'));
			$pdo->prepare(
				"DELETE FROM `" . Database::table('ad_stats_daily') . "` WHERE `ad_id` IN ({$in})"
			)->execute($ids);
			$delete = $pdo->prepare(
				"DELETE FROM `" . Database::table('ads') . "` WHERE `id` IN ({$in})"
			);
			$delete->execute($ids);
			if ($delete->rowCount() !== count($ids)) {
				throw new RuntimeException('The locked ad family changed during deletion.');
			}
			if ($ownsTransaction) {
				$pdo->commit();
			}
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return 'blocked';
		}
		if ($ownsTransaction) {
			AdBanner::processDeletionQueue(100);
		}
		self::refreshAdsenseActive();
		return 'deleted';
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, int>
	 */
	public static function paidCounts(array $userIds): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userIds === []) {
			return [];
		}
		try {
			$stmt = $pdo->prepare("SELECT `owner_id`, COUNT(*) FROM `" . Database::table('ads') . "`
				WHERE `owner_id` IN (" . implode(',', array_fill(0, count($userIds), '?')) . ")
				  AND `parent_ad_id` IS NULL AND `status` IN ('pending', 'active', 'paused') GROUP BY `owner_id`");
			$stmt->execute(array_values($userIds));
			return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function ownsAny(int $userId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("SELECT 1 FROM `" . Database::table('ads') . "` WHERE `owner_id` = ? LIMIT 1");
			$stmt->execute([$userId]);
			return (bool) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function effectiveWeight(array $ad, ?int $now = null): int
	{
		$now = $now ?? time();
		$boost = (!empty($ad['boost_until']) && (int) $ad['boost_until'] > $now)
			? (int) ($ad['boost_weight'] ?? 0) : 0;
		return max(1, (int) $ad['weight'] + $boost);
	}

	/** @param array<string, mixed> $ad */
	public static function activeBoost(array $ad): int
	{
		return !empty($ad['boost_until']) && (int) $ad['boost_until'] > time() ? (int) ($ad['boost_weight'] ?? 0) : 0;
	}

	public static function pickForZone(string $zone): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$now = time();
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('ads') . "`
				WHERE `zone` = ? AND `status` = '" . self::RENDERABLE . "' AND `self_paused` = 0 AND " . self::HAS_IMAGE . "
				AND (`starts_at` IS NULL OR `starts_at` <= ?)
				AND (`ends_at` IS NULL OR `ends_at` > ?)");
			$stmt->execute([$zone, $now, $now]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return null;
		}
		if (!$rows) {
			return null;
		}
		if (count($rows) === 1) {
			return $rows[0];
		}
		$total = 0;
		foreach ($rows as $row) {
			$total += self::effectiveWeight($row, $now);
		}
		$hit = random_int(1, $total);
		foreach ($rows as $row) {
			$hit -= self::effectiveWeight($row, $now);
			if ($hit <= 0) {
				return $row;
			}
		}
		return $rows[0];
	}

	public static function activeCountInZone(string $zone, int $excludeId = 0): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$now = time();
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `" . Database::table('ads') . "`
				WHERE `zone` = ? AND `id` != ? AND (`parent_ad_id` IS NULL OR `parent_ad_id` != ?)
				AND ((`status` = 'active' AND (`starts_at` IS NULL OR `starts_at` <= ?) AND (`ends_at` IS NULL OR `ends_at` > ?))
				  OR (`status` = 'pending' AND `ends_at` > ?))");
			$stmt->execute([$zone, $excludeId, $excludeId, $now, $now, $now]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function refreshAdsenseActive(): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$active = Database::getSetting('ads_adsense_auto', '0') === '1';
		if (!$active) {
			try {
				$stmt = $pdo->query("SELECT 1 FROM `" . Database::table('ads') . "`
					WHERE `type` = 'adsense' AND `status` = 'active' LIMIT 1");
				$active = (bool) $stmt->fetchColumn();
			} catch (PDOException $e) {
				return;
			}
		}
		Database::setSetting('ads_adsense_active', $active ? '1' : '0');
	}
}
