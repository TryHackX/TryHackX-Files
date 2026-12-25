<?php

final class AdReview
{
	public static function pending(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$ads = Database::table('ads');
		$users = Database::table('users');
		$packages = Database::table('ad_packages');
		try {
			$stmt = $pdo->query("SELECT a.*, u.`username` AS owner_name, p.`name` AS package_name,
					p.`amount_minor`, p.`currency`
				FROM `{$ads}` a
				LEFT JOIN `{$users}` u ON u.`id` = a.`owner_id`
				LEFT JOIN `{$packages}` p ON p.`id` = a.`package_id`
				WHERE a.`status` = 'pending' ORDER BY a.`updated_at` ASC");
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function pendingCount(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->query("SELECT COUNT(DISTINCT COALESCE(`parent_ad_id`, `id`))
				FROM `" . Database::table('ads') . "` WHERE `status` = 'pending'");
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function approve(int $adId, int $adminId, string &$problem = '', ?string $version = null): ?array
	{
		$problem = 'not_pending';
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$pdo->beginTransaction();
			$family = self::lockFamily($pdo, $adId);
			$ad = $family[$adId] ?? null;
			if (!$ad || $ad['status'] !== 'pending' || !empty($ad['parent_ad_id'])) {
				$pdo->rollBack();
				return null;
			}
			if ($version !== null && !hash_equals(self::version($family), $version)) {
				$pdo->rollBack();
				$problem = 'changed';
				return null;
			}
			$paidChildren = null;
			if (!empty($ad['owner_id']) || !empty($ad['former_owner'])) {
				$paidChildren = AdPricing::paidChildIds($adId);
				if (!AdPricing::hasStandingPurchase($adId)) {
					$pdo->rollBack();
					$problem = 'not_paid';
					return null;
				}
			}
			$covered = '';
			$family = [$adId, $adId];
			if ($paidChildren !== null) {
				$covered = ' AND (`id` = ?' . ($paidChildren !== []
					? ' OR `id` IN (' . implode(',', array_fill(0, count($paidChildren), '?')) . ')'
					: '') . ')';
				$family = array_merge($family, [$adId], $paidChildren);
			}
			$which = "(`id` = ? OR `parent_ad_id` = ?) AND `status` = 'pending'{$covered}";
			$bare = $pdo->prepare("SELECT 1 FROM `" . Database::table('ads') . "` WHERE {$which} AND NOT " . AdRepository::HAS_IMAGE . ' LIMIT 1');
			$bare->execute($family);
			if ($bare->fetchColumn()) {
				$pdo->rollBack();
				$problem = 'no_image';
				return null;
			}

			$now = time();
			$endsAt = $ad['ends_at'] !== null ? (int) $ad['ends_at'] : null;
			$credit = 0;
			if ($endsAt === null) {
				$days = (int) ($ad['purchase_duration_days'] ?? 0);
				$endsAt = $days > 0 ? $now + ($days * AdLifecycle::DAY) : null;
			} elseif (!empty($ad['resubmitted_at'])) {
				$credit = self::credit((int) $ad['resubmitted_at'], $endsAt, $now);
				$endsAt += $credit;
			}
			$stmt = $pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'active', `approved_at` = ?, `approved_by` = ?,
					`ends_at` = IF(`id` = ? OR `ends_at` IS NULL, ?, `ends_at` + ?),
					`reject_reason` = NULL, `resubmitted_at` = NULL, `updated_at` = ?
				WHERE {$which}");
			$stmt->execute(array_merge([$now, $adminId, $adId, $endsAt, $credit, $now], $family));
			if ($stmt->rowCount() === 0) {
				$pdo->rollBack();
				return null;
			}
			if ($paidChildren !== null) {
				self::returnUnpaidChildrenToDraft($pdo, $adId, $paidChildren);
			}
			$pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `ends_at` = ?, `updated_at` = ? WHERE `parent_ad_id` = ? AND `status` = 'active' AND `ends_at` IS NULL")
				->execute([$endsAt, $now, $adId]);
			$pdo->commit();
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return null;
		}
		$problem = '';
		AdRepository::refreshAdsenseActive();
		return AdRepository::get($adId);
	}

	/** @return array<int, array<string, mixed>> */
	private static function lockFamily(PDO $pdo, int $rootId): array
	{
		$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('ads') . "` WHERE `id` = ? OR `parent_ad_id` = ? ORDER BY `id` FOR UPDATE");
		$stmt->execute([$rootId, $rootId]);
		return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
	}

	/** @param array<int, array<string, mixed>> $family */
	public static function version(array $family): string
	{
		$seen = [];
		foreach ($family as $row) {
			if (empty($row['parent_ad_id']) || $row['status'] === 'pending') {
				$seen[(int) $row['id']] = [
					(string) $row['name'],
					(string) $row['target_url'],
					(string) $row['alt_text'],
					empty($row['banner_inherited']) ? (string) $row['image_path'] . '|' . $row['image_url'] : '',
				];
			}
		}
		ksort($seen);
		return hash('sha256', (string) json_encode($seen));
	}

	private static function credit(int $since, int $endsAt, int $now): int
	{
		$threshold = (int) Database::getSetting('ads_review_comp_days', 3) * AdLifecycle::DAY;
		$delay = max(0, $now - $since);
		return $threshold > 0 && ($delay > $threshold || $endsAt <= $now) ? $delay : 0;
	}

	private static function returnUnpaidChildrenToDraft(PDO $pdo, int $parentId, array $paidChildren): void
	{
		$params = [time(), $parentId];
		$notPaid = '';
		if ($paidChildren !== []) {
			$notPaid = ' AND `id` NOT IN (' . implode(',', array_fill(0, count($paidChildren), '?')) . ')';
			$params = array_merge($params, $paidChildren);
		}
		$pdo->prepare("UPDATE `" . Database::table('ads') . "`
			SET `status` = 'draft', `updated_at` = ? WHERE `parent_ad_id` = ? AND `status` = 'pending'{$notPaid}")
			->execute($params);
	}

	public static function approveChildren(int $parentId, int $adminId, string &$problem = '', ?string $version = null): ?array
	{
		$problem = 'not_pending';
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$pdo->beginTransaction();
			$locked = self::lockFamily($pdo, $parentId);
			$parent = empty($locked[$parentId]['parent_ad_id']) ? ($locked[$parentId] ?? null) : null;
			$now = time();
			$bought = $parent && (!empty($parent['owner_id']) || !empty($parent['former_owner']));
			$refusal = match (true) {
				!$parent => 'not_pending',
				$parent['status'] !== 'active' || ($bought && $parent['ends_at'] === null) => 'parent_not_active',
				$parent['ends_at'] !== null && (int) $parent['ends_at'] <= $now => 'parent_ended',
				$bought && !AdPricing::hasStandingPurchase($parentId) => 'not_paid',
				$version !== null && !hash_equals(self::version($locked), $version) => 'changed',
				default => '',
			};
			if ($refusal !== '') {
				$pdo->rollBack();
				$problem = $refusal;
				return null;
			}
			$paidChildren = $bought ? AdPricing::paidChildIds($parentId) : null;
			$covered = '';
			$family = [$parentId];
			if ($paidChildren !== null) {
				if ($paidChildren === []) {
					self::returnUnpaidChildrenToDraft($pdo, $parentId, []);
					$pdo->commit();
					return null;
				}
				$covered = ' AND `id` IN (' . implode(',', array_fill(0, count($paidChildren), '?')) . ')';
				$family = array_merge($family, $paidChildren);
			}
			$which = "`parent_ad_id` = ? AND `status` = 'pending'{$covered}";
			$bare = $pdo->prepare("SELECT 1 FROM `" . Database::table('ads') . "` WHERE {$which} AND NOT " . AdRepository::HAS_IMAGE . ' LIMIT 1');
			$bare->execute($family);
			if ($bare->fetchColumn()) {
				$pdo->rollBack();
				$problem = 'no_image';
				return null;
			}
			$stmt = $pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'active', `approved_at` = ?, `approved_by` = ?, `ends_at` = COALESCE(`ends_at`, ?),
					`reject_reason` = NULL, `resubmitted_at` = NULL, `updated_at` = ?
				WHERE {$which}");
			$stmt->execute(array_merge([$now, $adminId, $parent['ends_at'], $now], $family));
			$activated = $stmt->rowCount();
			if ($paidChildren !== null) {
				self::returnUnpaidChildrenToDraft($pdo, $parentId, $paidChildren);
			}
			$pdo->commit();
			if ($activated === 0) {
				return null;
			}
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return null;
		}
		$problem = '';
		AdRepository::refreshAdsenseActive();
		return AdRepository::get($parentId);
	}

	public static function rejectChildren(int $parentId, string $reason): bool
	{
		return self::rejectWhere('`parent_ad_id` = ?', [$parentId], $reason);
	}

	public static function reject(int $adId, string $reason): bool
	{
		return self::rejectWhere('(`id` = ? OR `parent_ad_id` = ?)', [$adId, $adId], $reason);
	}

	/** @param list<int> $params */
	private static function rejectWhere(string $which, array $params, string $reason): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$now = time();
		$threshold = (int) Database::getSetting('ads_review_comp_days', 3) * AdLifecycle::DAY;
		try {
			$stmt = $pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'rejected', `reject_reason` = ?, `updated_at` = ?,
				    `ends_at` = IF(`ends_at` IS NOT NULL AND `resubmitted_at` IS NOT NULL AND ? > 0 AND ? - `resubmitted_at` > ?,
				                   `ends_at` + (? - `resubmitted_at`), `ends_at`),
				    `resubmitted_at` = NULL
				WHERE {$which} AND `status` = 'pending'");
			$stmt->execute([mb_substr($reason, 0, 255), $now, $threshold, $now, $threshold, $now, ...$params]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}
}
