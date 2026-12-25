<?php

final class AdLifecycle
{
	public const DAY = 86400;

	/** @return list<array<string, mixed>> */
	public static function refundableOrders(int $rootId): array
	{
		$pdo = Database::getInstance();
		$root = AdRepository::get($rootId);
		if (!$pdo || !$root || !empty($root['parent_ad_id'])) {
			return [];
		}
		$fresh = [];
		foreach (AdRepository::childrenOf($rootId) as $child) {
			if ($child['status'] === 'pending' && empty($child['approved_at'])) {
				$fresh[] = (int) $child['id'];
			}
		}
		$neverRan = $root['status'] === 'pending' && empty($root['approved_at']) && $root['ends_at'] === null;
		try {
			$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('payments') . "`
				WHERE `ad_id` = ? AND `status` = ? AND `kind` IN (?, ?) ORDER BY `id` ASC");
			$stmt->execute([$rootId, PaymentRepository::COMPLETED, PaymentRepository::KIND_AD, PaymentRepository::KIND_AD_ADDON]);
			$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
		return array_values(array_filter($orders, static function (array $order) use ($neverRan, $fresh): bool {
			if ($neverRan) {
				return !self::isBoostOrder($order);
			}
			if ($order['kind'] !== PaymentRepository::KIND_AD_ADDON || $fresh === []) {
				return false;
			}
			$children = PaymentRepository::meta($order)['children'] ?? null;
			return !is_array($children) || array_intersect(array_map('intval', $children), $fresh) !== [];
		}));
	}

	/** @param array<string, mixed> $order */
	public static function isBoostOrder(array $order): bool
	{
		return (PaymentRepository::product($order)['kind'] ?? 'placement') === 'boost';
	}

	public static function createDraft(int $userId, array $package, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => 'db'];
		}
		$now = time();
		try {
			$pdo->beginTransaction();
			$pdo->prepare("SELECT `id` FROM `" . Database::table('users') . "` WHERE `id` = ? FOR UPDATE")->execute([$userId]);
			$limit = max(0, (int) Database::getSetting('ads_max_drafts', 5));
			$open = $pdo->prepare("SELECT COUNT(*) FROM `" . Database::table('ads') . "`
				WHERE `owner_id` = ? AND `parent_ad_id` IS NULL AND `status` = 'draft'");
			$open->execute([$userId]);
			if ($limit > 0 && (int) $open->fetchColumn() >= $limit) {
				$pdo->rollBack();
				return ['success' => false, 'error' => 'too_many_drafts'];
			}
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('ads') . "`
				(`name`, `type`, `zone`, `owner_id`, `status`, `image_url`, `target_url`, `alt_text`,
				 `weight`, `package_id`, `purchase_duration_days`, `parent_ad_id`, `banner_inherited`, `created_at`, `updated_at`)
				VALUES (?, 'image', ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
			$stmt->execute([
				(string) ($data['name'] ?? ''),
				(string) $package['zone'],
				$userId,
				(string) ($data['image_url'] ?? ''),
				(string) ($data['target_url'] ?? ''),
				(string) ($data['alt_text'] ?? ''),
				max(1, min(100, (int) ($package['priority'] ?? 10))),
				(int) $package['id'],
				max(1, (int) ($package['duration_days'] ?? 30)),
				null,
				0,
				$now,
				$now,
			]);
			$primaryId = (int) $pdo->lastInsertId();

			$allowed = json_decode((string) ($package['addon_zones'] ?? ''), true) ?: [];
			$seen = [(string) $package['zone']];
			foreach ((array) ($data['addons'] ?? []) as $zone) {
				$zone = (string) $zone;
				if (!isset($allowed[$zone]) || in_array($zone, $seen, true) || !isset(AdRenderer::ZONES[$zone])) {
					continue;
				}
				$seen[] = $zone;
				$stmt->execute([
					(string) ($data['name'] ?? ''),
					$zone,
					$userId,
					'',
					(string) ($data['target_url'] ?? ''),
					(string) ($data['alt_text'] ?? ''),
					max(1, min(100, (int) ($package['priority'] ?? 10))),
					(int) $package['id'],
					max(1, (int) ($package['duration_days'] ?? 30)),
					$primaryId,
					1,
					$now,
					$now,
				]);
			}
			$pdo->commit();
			return ['success' => true, 'id' => $primaryId];
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => 'db'];
		}
	}

	public static function updateOwn(int $adId, int $userId, array $data): array
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad || (int) $ad['owner_id'] !== $userId || !empty($ad['parent_ad_id'])) {
			return ['success' => false, 'error' => 'not_found'];
		}
		if (in_array($ad['status'], ['expired', 'paused'], true)) {
			return ['success' => false, 'error' => (string) $ad['status']];
		}
		$backToReview = in_array($ad['status'], ['pending', 'active'], true)
			|| ($ad['status'] === 'rejected' && AdPricing::hasStandingPurchase($adId));
		$restarted = $ad['status'] === 'active' || ($ad['status'] === 'rejected' && $ad['ends_at'] !== null);
		$paidChildren = $ad['status'] === 'rejected' ? AdPricing::paidChildIds($adId) : [];
		$table = Database::table('ads');
		try {
			$now = time();
			$pdo->beginTransaction();
			$pdo->prepare("UPDATE `{$table}`
				SET `name` = ?, `image_url` = ?, `target_url` = ?, `alt_text` = ?, `updated_at` = ?
				WHERE (`id` = ? OR `parent_ad_id` = ?) AND `owner_id` = ?")
				->execute([
					(string) ($data['name'] ?? $ad['name']),
					(string) ($data['image_url'] ?? ''),
					(string) ($data['target_url'] ?? ''),
					(string) ($data['alt_text'] ?? ''),
					$now,
					$adId,
					$adId,
					$userId,
				]);
			if ($backToReview) {
				$pdo->prepare("UPDATE `{$table}`
					SET `status` = 'pending', `reject_reason` = NULL,
						`resubmitted_at` = COALESCE(`resubmitted_at`, ?)
					WHERE `id` = ? AND `owner_id` = ?")
					->execute([$restarted ? $now : null, $adId, $userId]);
				$pdo->prepare("UPDATE `{$table}`
					SET `status` = 'pending', `resubmitted_at` = COALESCE(`resubmitted_at`, ?)
					WHERE `parent_ad_id` = ? AND `owner_id` = ? AND `status` IN ('pending', 'active')")
					->execute([$restarted ? $now : null, $adId, $userId]);
				if ($paidChildren !== []) {
					$only = $paidChildren === null ? '' : ' AND `id` IN (' . implode(',', array_fill(0, count($paidChildren), '?')) . ')';
					$pdo->prepare("UPDATE `{$table}`
						SET `status` = 'pending', `reject_reason` = NULL, `resubmitted_at` = COALESCE(`resubmitted_at`, ?)
						WHERE `parent_ad_id` = ? AND `owner_id` = ? AND `status` = 'rejected'{$only}")
						->execute([$restarted ? $now : null, $adId, $userId, ...($paidChildren ?? [])]);
				}
			}
			$pdo->commit();
			return ['success' => true, 'pending' => $backToReview];
		} catch (PDOException $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => 'db'];
		}
	}

	/** @return array<int, string> */
	public static function addPlacements(int $adId, array $package, array $zones): array
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad || !empty($ad['parent_ad_id'])) {
			return [];
		}
		$allowed = json_decode((string) ($package['addon_zones'] ?? ''), true) ?: [];
		$created = [];
		$now = time();
		try {
			$pdo->beginTransaction();
			$lock = $pdo->prepare(
				"SELECT `id`, `zone` FROM `" . Database::table('ads') . "`
				 WHERE `id` = ? OR `parent_ad_id` = ? FOR UPDATE"
			);
			$lock->execute([$adId, $adId]);
			$lockedRows = $lock->fetchAll(PDO::FETCH_ASSOC);
			if ($lockedRows === []) {
				$pdo->rollBack();
				return [];
			}
			$taken = array_map(static fn(array $row): string => (string) $row['zone'], $lockedRows);
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('ads') . "`
				(`name`, `type`, `zone`, `owner_id`, `status`, `image_url`, `target_url`, `alt_text`,
				 `weight`, `package_id`, `purchase_duration_days`, `parent_ad_id`, `banner_inherited`, `self_paused`,
				 `created_at`, `updated_at`)
				VALUES (?, 'image', ?, ?, 'draft', '', ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)");
			foreach (array_unique(array_map('strval', $zones)) as $zone) {
				if (!isset($allowed[$zone]) || in_array($zone, $taken, true) || !isset(AdRenderer::ZONES[$zone])) {
					continue;
				}
				$taken[] = $zone;
				$stmt->execute([
					(string) $ad['name'], $zone, (int) $ad['owner_id'],
					(string) $ad['target_url'], (string) $ad['alt_text'],
					max(1, (int) $ad['weight']), (int) $package['id'],
					max(1, (int) ($ad['purchase_duration_days'] ?? $package['duration_days'] ?? 30)),
					$adId, !empty($ad['self_paused']) ? 1 : 0, $now, $now,
				]);
				$created[(int) $pdo->lastInsertId()] = $zone;
			}
			$pdo->commit();
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return [];
		}
		return $created;
	}

	/** @param list<int>|null $childIds */
	public static function markAddonsPaid(int $adId, ?array $childIds = null, ?int $paidUntil = null): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		if ($childIds !== null) {
			$childIds = array_values(array_unique(array_filter(array_map('intval', $childIds), fn($id) => $id > 0)));
			if ($childIds === []) {
				return false;
			}
		}
		try {
			$params = [$paidUntil, time(), $adId];
			$only = '';
			if ($childIds !== null) {
				$only = ' AND `id` IN (' . implode(',', array_fill(0, count($childIds), '?')) . ')';
				$params = array_merge($params, $childIds);
			}
			$stmt = $pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'pending', `ends_at` = ?, `updated_at` = ? WHERE `parent_ad_id` = ? AND `status` = 'draft'{$only}");
			$stmt->execute($params);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function setSelfPaused(int $adId, int $userId, bool $paused): bool
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad || (int) $ad['owner_id'] !== $userId || !empty($ad['parent_ad_id'])
			|| $ad['status'] !== 'active') {
			return false;
		}
		try {
			$pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `self_paused` = ?, `updated_at` = ? WHERE `id` = ? OR `parent_ad_id` = ?")
				->execute([$paused ? 1 : 0, time(), $adId, $adId]);
			return true;
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @param list<int>|null $childIds */
	public static function renew(int $adId, array $package, ?array $childIds = null): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$now = time();
		$days = max(1, (int) ($package['duration_days'] ?? 30)) * 86400;
		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$lock = $pdo->prepare(
				"SELECT `status`, `ends_at` FROM `" . Database::table('ads') . "`
				 WHERE `id` = ? AND `parent_ad_id` IS NULL FOR UPDATE"
			);
			$lock->execute([$adId]);
			$ad = $lock->fetch(PDO::FETCH_ASSOC);
			if (!$ad || $ad['ends_at'] === null || $ad['status'] === 'draft') {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return false;
			}
			$family = '(`id` = ? OR `parent_ad_id` = ?)';
			$params = [$adId, $adId];
			if ($childIds !== null) {
				$childIds = array_values(array_unique(array_filter(array_map('intval', $childIds), fn($id) => $id > 0)));
				$family = $childIds === []
					? '`id` = ?'
					: '(`id` = ? OR (`parent_ad_id` = ? AND `id` IN (' . implode(',', array_fill(0, count($childIds), '?')) . ')))';
				$params = $childIds === [] ? [$adId] : array_merge([$adId, $adId], $childIds);
			}
			$period = max(1, (int) ($package['duration_days'] ?? 30));
			if ($ad['status'] === 'expired') {
				$pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `status` = 'active', `ends_at` = ?, `purchase_duration_days` = ?, `updated_at` = ?
					WHERE {$family} AND `status` = 'expired'")
					->execute(array_merge([$now + $days, $period, $now], $params));
			} else {
				$pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `ends_at` = GREATEST(?, COALESCE(`ends_at`, ?)) + ?, `purchase_duration_days` = ?, `updated_at` = ?
					WHERE {$family} AND `status` IN ('active', 'pending', 'paused', 'rejected')")
					->execute(array_merge([$now, (int) $ad['ends_at'], $days, $period, $now], $params));
			}
			if ($ownsTransaction) {
				$pdo->commit();
			}
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
		AdRepository::refreshAdsenseActive();
		return true;
	}

	public static function purgeExpired(int $graceDays): int
	{
		if ($graceDays <= 0) {
			return 0;
		}
		$ads = Database::table('ads');
		return self::purgeWhere(
			"a.`status` = 'expired' AND (a.`owner_id` IS NOT NULL OR a.`former_owner` = 1)
			 AND a.`ends_at` IS NOT NULL AND a.`ends_at` <= ?
			 AND NOT EXISTS (SELECT 1 FROM `{$ads}` c WHERE c.`parent_ad_id` = a.`id` AND c.`status` = 'pending')",
			[time() - $graceDays * self::DAY],
			'ad_purged'
		);
	}

	public static function purgeStaleDrafts(int $days): int
	{
		if ($days <= 0) {
			return 0;
		}
		return self::purgeWhere("a.`status` = 'draft' AND a.`owner_id` IS NOT NULL AND a.`updated_at` <= ?", [time() - $days * self::DAY], 'ad_draft_purged');
	}

	/** @param list<int|string> $params */
	private static function purgeWhere(string $where, array $params, string $audit): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("SELECT a.`id`, a.`name`, a.`zone`, a.`owner_id`,
					COALESCE(SUM(s.`impressions`), 0) AS impressions, COALESCE(SUM(s.`clicks`), 0) AS clicks
				FROM `" . Database::table('ads') . "` a
				LEFT JOIN `" . Database::table('ad_stats_daily') . "` s ON s.`ad_id` = a.`id`
				WHERE a.`parent_ad_id` IS NULL AND {$where} GROUP BY a.`id` LIMIT 500");
			$stmt->execute($params);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return 0;
		}
		$purged = 0;
		foreach ($rows as $row) {
			if (AdRepository::delete((int) $row['id']) !== 'deleted') {
				continue;
			}
			$purged++;
			Database::logAudit(
				$audit,
				'#' . $row['id'] . ' ' . $row['name'] . ', ' . $row['zone'] . ', ' . $row['impressions'] . ' views, ' . $row['clicks'] . ' clicks',
				(int) ($row['owner_id'] ?? 0) ?: null
			);
		}
		return $purged;
	}

	public static function removePlacement(int $childId, int $userId): bool
	{
		$child = AdRepository::get($childId);
		$rootId = (int) ($child['parent_ad_id'] ?? 0);
		if (!$child || $rootId < 1 || (int) ($child['owner_id'] ?? 0) !== $userId
			|| !in_array($child['status'], ['draft', 'rejected'], true)) {
			return false;
		}
		$paid = AdPricing::paidChildIds($rootId);
		if ($child['status'] === 'rejected' && ($paid === null || in_array($childId, $paid, true))) {
			return false;
		}
		$open = PaymentRepository::openOrderForAd($rootId, 7 * self::DAY);
		if ($open !== null && in_array($childId, array_map('intval', (array) (PaymentRepository::meta($open)['children'] ?? [])), true)) {
			return false;
		}
		return AdRepository::delete($childId) === 'deleted';
	}

	public static function reopen(int $adId, int $userId): bool
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad || (int) ($ad['owner_id'] ?? 0) !== $userId || !empty($ad['parent_ad_id'])
			|| $ad['status'] !== 'rejected' || AdPricing::hasStandingPurchase($adId)) {
			return false;
		}
		try {
			$pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'draft', `reject_reason` = NULL, `ends_at` = NULL, `approved_at` = NULL,
				    `approved_by` = NULL, `resubmitted_at` = NULL, `updated_at` = ?
				WHERE (`id` = ? OR `parent_ad_id` = ?) AND `status` = 'rejected'")
				->execute([time(), $adId, $adId]);
			return true;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function releaseOwner(PDO $pdo, int $userId): void
	{
		$ads = Database::table('ads');
		$drop = $pdo->prepare("SELECT a.`id` FROM `{$ads}` a
			WHERE a.`owner_id` = ? AND a.`parent_ad_id` IS NULL AND a.`status` IN ('draft', 'rejected', 'expired')");
		$drop->execute([$userId]);
		foreach (array_map('intval', $drop->fetchAll(PDO::FETCH_COLUMN)) as $id) {
			AdRepository::delete($id);
		}
		$pdo->prepare("UPDATE `{$ads}` SET `former_owner` = 1, `updated_at` = ? WHERE `owner_id` = ?")
			->execute([time(), $userId]);
	}

	/** @param list<int>|null $childIds */
	public static function markPaid(int $adId, array $package = [], ?array $childIds = null): bool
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
			$lock = $pdo->prepare(
				"SELECT `status`, `purchase_duration_days` FROM `" . Database::table('ads') . "`
				 WHERE `id` = ? AND `parent_ad_id` IS NULL FOR UPDATE"
			);
			$lock->execute([$adId]);
			$ad = $lock->fetch(PDO::FETCH_ASSOC);
			if (!$ad || $ad['status'] !== 'draft') {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return false;
			}
			$duration = max(
				1,
				(int) ($package['duration_days'] ?? $ad['purchase_duration_days'] ?? 30)
			);
			$now = time();
			$stmt = $pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'pending', `purchase_duration_days` = ?, `updated_at` = ?
				WHERE `id` = ? AND `status` = 'draft'");
			$stmt->execute([$duration, $now, $adId]);
			$paid = $stmt->rowCount() > 0;
			if ($paid && $childIds !== null) {
				$childIds = array_values(array_unique(array_filter(
					array_map('intval', $childIds),
					fn($id) => $id > 0
				)));
			}
			if ($paid && ($childIds === null || $childIds !== [])) {
				$params = [$duration, $now, $adId];
				$only = '';
				if ($childIds !== null) {
					$only = ' AND `id` IN (' . implode(',', array_fill(0, count($childIds), '?')) . ')';
					$params = array_merge($params, $childIds);
				}
				$pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `status` = 'pending', `purchase_duration_days` = ?, `updated_at` = ?
					WHERE `parent_ad_id` = ? AND `status` = 'draft'{$only}")
					->execute($params);
			}
			if ($ownsTransaction) {
				$pdo->commit();
			}
			return $paid;
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	public static function setPaused(int $adId, bool $paused): bool
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad) {
			return false;
		}
		$bought = !empty($ad['owner_id']) || !empty($ad['former_owner']);
		$rootId = $bought ? ((int) ($ad['parent_ad_id'] ?? 0) ?: $adId) : $adId;
		$which = $bought ? '(`id` = ? OR `parent_ad_id` = ?)' : '`id` = ?';
		$params = $bought ? [$rootId, $rootId] : [$adId];
		$now = time();
		$pausedAt = $bought && !$paused ? (int) (AdRepository::get($rootId)['paused_at'] ?? 0) : 0;
		try {
			$stmt = $paused
				? $pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `status` = 'paused', `paused_at` = ?, `updated_at` = ? WHERE {$which} AND `status` = 'active'")
				: $pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `status` = 'active',
					    `ends_at` = IF(? AND `ends_at` IS NOT NULL AND `paused_at` IS NOT NULL, `ends_at` + (? - `paused_at`), `ends_at`),
					    `paused_at` = NULL, `updated_at` = ? WHERE {$which} AND `status` = 'paused'");
			$stmt->execute($paused ? [$now, $now, ...$params] : [$bought ? 1 : 0, $now, $now, ...$params]);
			if ($stmt->rowCount() === 0) {
				return false;
			}
			if ($pausedAt > 0) {
				$pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `ends_at` = `ends_at` + ? WHERE `parent_ad_id` = ? AND `status` = 'pending' AND `ends_at` IS NOT NULL")
					->execute([$now - $pausedAt, $rootId]);
			}
		} catch (PDOException $e) {
			return false;
		}
		AdRepository::refreshAdsenseActive();
		return true;
	}

	public static function expireEnded(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("SELECT `id` FROM `" . Database::table('ads') . "`
				WHERE `status` = 'active' AND `ends_at` IS NOT NULL AND `ends_at` <= ?
				ORDER BY (`parent_ad_id` IS NOT NULL) ASC, `id` ASC");
			$stmt->execute([time()]);
			$ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		} catch (PDOException $e) {
			return 0;
		}
		$expired = 0;
		foreach ($ids as $id) {
			$expired += self::expire($id) ? 1 : 0;
		}
		if ($expired > 0) {
			AdRepository::refreshAdsenseActive();
		}
		return $expired;
	}

	public static function expire(int $adId): bool
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad) {
			return false;
		}
		$now = time();
		try {
			$stmt = $pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `status` = 'expired', `updated_at` = ?
				WHERE `id` = ? AND `status` = 'active' AND `ends_at` IS NOT NULL AND `ends_at` <= ?");
			$stmt->execute([$now, $adId, $now]);
			if ($stmt->rowCount() !== 1) {
				return false;
			}
		} catch (PDOException $e) {
			return false;
		}
		$rootId = (int) ($ad['parent_ad_id'] ?? 0);
		if ($rootId > 0) {
			$root = AdRepository::get($rootId);
			if ($root && $root['ends_at'] !== null && (int) $root['ends_at'] > $now && $root['status'] !== 'expired') {
				AdStats::fold($adId, $rootId);
				AdRepository::delete($adId);
			}
		} elseif (!empty($ad['owner_id'])) {
			Notifications::send((int) $ad['owner_id'], 'ad.expired', [
				'subject' => (string) $ad['name'],
				'data' => ['days' => (int) Database::getSetting('ads_grace_days', 14)],
				'link' => filehostUrl('/panel.php?tab=myads'),
			]);
		}
		return true;
	}

	public static function warnExpiring(int $daysAhead): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $daysAhead <= 0) {
			return 0;
		}
		$now = time();
		try {
			$stmt = $pdo->prepare("SELECT `id`, `owner_id`, `name`, `ends_at` FROM `" . Database::table('ads') . "`
				WHERE `status` = 'active' AND `owner_id` IS NOT NULL AND `parent_ad_id` IS NULL
				AND `ends_at` IS NOT NULL AND `ends_at` > ? AND `ends_at` <= ?
				AND (`purchase_duration_days` = 0 OR `ends_at` - ? <= `purchase_duration_days` * 28800)");
			$stmt->execute([$now, $now + ($daysAhead * self::DAY), $now]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return 0;
		}
		foreach ($rows as $row) {
			$ends = (int) $row['ends_at'];
			Notifications::send((int) $row['owner_id'], 'ad.expiring', [
				'subject' => (string) $row['name'],
				'data' => [
					'date' => ['day' => $ends],
					'days' => max(1, (int) ceil(($ends - $now) / 86400)),
				],
				'group' => 'ad.expiring:' . $row['id'] . ':' . $ends,
				'once' => true,
				'link' => filehostUrl('/panel.php?tab=myads'),
			]);
		}
		return count($rows);
	}

	public static function applyBoost(int $adId, array $package): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$now = time();
		$bonus = max(1, (int) ($package['weight_bonus'] ?? 0));
		$days = max(1, (int) ($package['duration_days'] ?? 1));
		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			$lock = $pdo->prepare(
				"SELECT `boost_until`, `boost_weight` FROM `" . Database::table('ads') . "`
				 WHERE `id` = ? AND `parent_ad_id` IS NULL FOR UPDATE"
			);
			$lock->execute([$adId]);
			$ad = $lock->fetch(PDO::FETCH_ASSOC);
			if (!$ad) {
				if ($ownsTransaction) {
					$pdo->rollBack();
				}
				return false;
			}
			$active = !empty($ad['boost_until']) && (int) $ad['boost_until'] > $now;
			$running = $active ? (int) $ad['boost_until'] - $now : 0;
			$weight = $active ? max((int) $ad['boost_weight'], $bonus) : $bonus;
			$until = $now
				+ (int) round($running * max(1, (int) $ad['boost_weight']) / $weight)
				+ (int) round($days * self::DAY * $bonus / $weight);
			$pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `boost_weight` = ?, `boost_until` = ?, `updated_at` = ? WHERE `id` = ? OR `parent_ad_id` = ?")
				->execute([$weight, $until, $now, $adId, $adId]);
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
}
