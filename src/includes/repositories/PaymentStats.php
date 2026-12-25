<?php

final class PaymentStats
{
	/**
	 * @return array{revenue: list<array{currency: string, minor: int, orders: int}>,
	 *               orders: int, pending: int, canceled: int, buyers: int, active: int}
	 */
	public static function totals(int $days = 30): array
	{
		$out = ['revenue' => [], 'orders' => 0, 'pending' => 0, 'canceled' => 0, 'buyers' => 0, 'active' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $out;
		}
		$payments = Database::table('payments');
		$users = Database::table('users');
		$plans = Database::table('plans');
		$since = $days > 0 ? Clock::startOf($days) : 0;

		try {
			$stmt = $pdo->prepare("SELECT `currency`, SUM(`amount_minor`) AS minor, COUNT(*) AS orders
				FROM `{$payments}` WHERE `status` = ? AND `kind` = ? AND `is_test` = 0 AND `created_at` >= ?
				GROUP BY `currency` ORDER BY minor DESC");
			$stmt->execute([PaymentRepository::COMPLETED, PaymentRepository::KIND_PURCHASE, $since]);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$out['revenue'][] = [
					'currency' => (string) $row['currency'],
					'minor' => (int) $row['minor'],
					'orders' => (int) $row['orders'],
				];
				$out['orders'] += (int) $row['orders'];
			}

			$stmt = $pdo->prepare("SELECT `status`, COUNT(*) AS n FROM `{$payments}`
				WHERE `kind` = ? AND `is_test` = 0 AND `created_at` >= ? GROUP BY `status`");
			$stmt->execute([PaymentRepository::KIND_PURCHASE, $since]);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				if (in_array($row['status'], [PaymentRepository::NEW, PaymentRepository::PENDING, PaymentRepository::PROCESSING], true)) {
					$out['pending'] += (int) $row['n'];
				} elseif ($row['status'] === PaymentRepository::CANCELED) {
					$out['canceled'] = (int) $row['n'];
				}
			}

			$stmt = $pdo->prepare("SELECT COUNT(DISTINCT `user_id`) FROM `{$payments}`
				WHERE `status` = ? AND `kind` = ? AND `is_test` = 0 AND `created_at` >= ?");
			$stmt->execute([PaymentRepository::COMPLETED, PaymentRepository::KIND_PURCHASE, $since]);
			$out['buyers'] = (int) $stmt->fetchColumn();

			$stmt = $pdo->prepare(
				"SELECT COUNT(DISTINCT u.`id`) FROM `{$users}` u
				 JOIN `{$plans}` p ON p.`group_id` = u.`group_id` AND p.`kind` = 'paid'
				 WHERE u.`is_active` = 1
				  AND (u.`group_expires_at` IS NULL OR u.`group_expires_at` > ?)"
			);
			$stmt->execute([time()]);
			$out['active'] = (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return $out;
		}
		return $out;
	}

	/** @return array{days: list<string>, revenue: list<float>, orders: list<int>, currency: string} */
	public static function series(int $days = 30): array
	{
		$days = max(1, min(365, $days));
		$labels = Clock::lastDays($days);
		$minor = $orders = array_fill_keys($labels, 0);

		$stats = self::totals($days);
		$currency = $stats['revenue'][0]['currency'] ?? 'PLN';

		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['days' => $labels, 'revenue' => array_fill(0, $days, 0.0), 'orders' => array_values($orders), 'currency' => $currency];
		}

		try {
			$stmt = $pdo->prepare('SELECT FLOOR(`created_at` / ' . Clock::QUARTER . ") AS quarter,
					SUM(`amount_minor`) AS minor, COUNT(*) AS n
				FROM `" . Database::table('payments') . "`
				WHERE `status` = ? AND `kind` = ? AND `is_test` = 0 AND `currency` = ? AND `created_at` >= ?
				GROUP BY quarter");
			$stmt->execute([PaymentRepository::COMPLETED, PaymentRepository::KIND_PURCHASE, $currency, Clock::startOf($days)]);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$day = date('Y-m-d', (int) $row['quarter'] * Clock::QUARTER);
				if (isset($minor[$day])) {
					$minor[$day] += (int) $row['minor'];
					$orders[$day] += (int) $row['n'];
				}
			}
		} catch (PDOException $e) {
		}

		return [
			'days' => $labels,
			'revenue' => array_map(static fn(int $amount): float => round($amount / 100, 2), array_values($minor)),
			'orders' => array_values($orders),
			'currency' => $currency,
		];
	}

	public static function browse(array $opts = []): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['payments' => [], 'total' => 0];
		}
		$users = Database::table('users');

		$page = max(1, (int) ($opts['page'] ?? 1));
		$perPage = min(100, max(5, (int) ($opts['per_page'] ?? 20)));

		$where = [];
		$params = [];
		$status = (string) ($opts['status'] ?? '');
		$stuck = "(p.`granted_at` IS NULL AND p.`status` IN (?, ?, ?) AND COALESCE(p.`fulfillment_last_error`, '') LIKE ?)";
		$stuckParams = [PaymentRepository::NEW, PaymentRepository::PENDING, PaymentRepository::CANCELED, PaymentReconciler::PERMANENT . '%'];
		if ($status === 'STUCK') {
			$where[] = $stuck;
			$params = $stuckParams;
		} elseif (in_array($status, [PaymentRepository::NEW, PaymentRepository::PENDING, PaymentRepository::PROCESSING, PaymentRepository::COMPLETED, PaymentRepository::CANCELED, PaymentRepository::REFUNDING, PaymentRepository::REFUNDED], true)) {
			$where[] = 'p.`status` = ? AND NOT ' . $stuck;
			$params = [$status, ...$stuckParams];
		}
		$search = trim((string) ($opts['search'] ?? ''));
		if ($search !== '') {
			$like = Database::likeContains($search);
			$where[] = "(p.`ext_order_id` LIKE ? ESCAPE '!' OR p.`provider_order_id` LIKE ? ESCAPE '!'
				OR u.`username` LIKE ? ESCAPE '!' OR u.`email` LIKE ? ESCAPE '!')";
			array_push($params, $like, $like, $like, $like);
		}
		$kind = (string) ($opts['kind'] ?? '');
		$kinds = $kind === 'ads' ? [PaymentRepository::KIND_AD, PaymentRepository::KIND_AD_ADDON] : array_values(array_intersect(PaymentRepository::KINDS, [$kind]));
		if ($kinds !== []) {
			$where[] = 'p.`kind` IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')';
			array_push($params, ...$kinds);
		}
		$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
		$from = "FROM `" . Database::table('payments') . "` p
			LEFT JOIN `{$users}` u ON u.`id` = p.`user_id`
			LEFT JOIN `" . Database::table('plans') . "` pl ON pl.`id` = p.`plan_id`
			LEFT JOIN `" . Database::table('ad_packages') . "` pk ON pk.`id` = p.`package_id`
			LEFT JOIN `" . Database::table('ads') . "` ad ON ad.`id` = p.`ad_id`
			LEFT JOIN `{$users}` a ON a.`id` = p.`actor_id` {$whereSql}";

		try {
			$countStmt = $pdo->prepare("SELECT COUNT(*) {$from}");
			$countStmt->execute($params);
			$total = (int) $countStmt->fetchColumn();

			$stmt = $pdo->prepare("SELECT p.`id`, p.`ext_order_id`, p.`provider`, p.`provider_order_id`, p.`plan_id`,
					p.`user_id`, p.`amount_minor`, p.`currency`, p.`status`, p.`kind`, p.`is_test`, p.`created_at`,
					p.`granted_at`, p.`fulfillment_last_error`, p.`product_snapshot`, u.`username`, u.`email`,
					pl.`name` AS plan_name, pk.`name` AS package_name, ad.`name` AS ad_name, a.`username` AS actor_name
				{$from} ORDER BY p.`created_at` DESC, p.`id` DESC LIMIT ? OFFSET ?");
			$bound = array_merge($params, [$perPage, ($page - 1) * $perPage]);
			foreach ($bound as $i => $v) {
				$stmt->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
			}
			$stmt->execute();
			$rows = array_map(static function (array $row): array {
				$error = $row['fulfillment_last_error'] !== null ? (string) $row['fulfillment_last_error'] : null;
				$stuck = $row['granted_at'] === null && PaymentReconciler::isPermanentError($error)
					&& in_array($row['status'], [PaymentRepository::NEW, PaymentRepository::PENDING, PaymentRepository::CANCELED], true);
				$name = PaymentRepository::itemName($row);
				unset($row['product_snapshot'], $row['package_name'], $row['fulfillment_last_error']);
				return [
					'plan_name' => $name,
					'stuck' => $stuck,
					'stuck_reason' => $stuck ? substr((string) $error, strlen(PaymentReconciler::PERMANENT)) : '',
				] + $row;
			}, $stmt->fetchAll(PDO::FETCH_ASSOC));
			return ['payments' => $rows, 'total' => $total];
		} catch (PDOException $e) {
			return ['payments' => [], 'total' => 0];
		}
	}

	public static function subscribers(int $page = 1, int $perPage = 20, string $search = ''): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['subscribers' => [], 'total' => 0];
		}
		$users = Database::table('users');
		$groups = Database::table('groups');
		$payments = Database::table('payments');
		$plans = Database::table('plans');
		$where = "WHERE u.`is_active` = 1
				  AND (u.`group_expires_at` IS NULL OR u.`group_expires_at` > ?)
				  AND EXISTS (
					SELECT 1 FROM `{$plans}` p WHERE p.`group_id` = u.`group_id` AND p.`kind` = 'paid'
				  )";
		$params = [time()];
		$search = trim($search);
		if ($search !== '') {
			$where .= " AND (u.`username` LIKE ? ESCAPE '!' OR u.`email` LIKE ? ESCAPE '!')";
			$like = Database::likeContains($search);
			array_push($params, $like, $like);
		}
		try {
			$count = $pdo->prepare("SELECT COUNT(*) FROM `{$users}` u JOIN `{$groups}` g ON g.`id` = u.`group_id` {$where}");
			$count->execute($params);
			$total = (int) $count->fetchColumn();
			$perPage = max(1, min(100, $perPage));
			$offset = (max(1, $page) - 1) * $perPage;
			$stmt = $pdo->prepare("SELECT u.`id`, u.`username`, u.`email`, u.`group_id`, u.`group_expires_at`,
					g.`name` AS group_name,
					COALESCE(pay.`purchases`, 0) AS purchases, pay.`last_paid`
				FROM `{$users}` u
				JOIN `{$groups}` g ON g.`id` = u.`group_id`
				LEFT JOIN (
					SELECT `user_id`, COUNT(*) AS purchases, MAX(`created_at`) AS last_paid
					FROM `{$payments}` WHERE `status` = ? AND `kind` = 'purchase' AND `is_test` = 0
					GROUP BY `user_id`
				) pay ON pay.`user_id` = u.`id`
				{$where}
				ORDER BY (u.`group_expires_at` IS NULL) ASC, u.`group_expires_at` ASC, u.`id` ASC
				LIMIT {$perPage} OFFSET {$offset}");
			$stmt->execute([PaymentRepository::COMPLETED, ...$params]);
			return ['subscribers' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
		} catch (PDOException $e) {
			return ['subscribers' => [], 'total' => 0];
		}
	}

	public static function bulkGrantCandidates(array $criteria, int $limit = 2001): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$users = Database::table('users');
		$groups = Database::table('groups');
		$plans = Database::table('plans');
		$payments = Database::table('payments');
		$source = (string) ($criteria['source'] ?? 'active_subscribers');
		$limit = max(1, min(2001, $limit));
		$params = [];
		if ($source === 'group') {
			$groupId = (int) ($criteria['group_id'] ?? 0);
			$implicit = (int) (GroupRepository::getDefault()['id'] ?? 0) === $groupId
				? " OR (u.`role` != 'admin' AND (u.`group_id` IS NULL OR u.`group_expires_at` <= ?))"
				: '';
			$sql = "SELECT DISTINCT u.`id` FROM `{$users}` u
				WHERE u.`is_active` = 1 AND (
					(u.`group_id` = ? AND (u.`group_expires_at` IS NULL OR u.`group_expires_at` > ?))
					OR u.`staff_group_id` = ?{$implicit}
				)
				ORDER BY u.`id` LIMIT {$limit}";
			$params = [$groupId, time(), $groupId, ...($implicit !== '' ? [time()] : [])];
		} elseif ($source === 'buyers') {
			$where = ["u.`is_active` = 1", "p.`status` = ?", "p.`kind` = 'purchase'", "p.`created_at` >= ?", "p.`created_at` < ?"];
			$params = [PaymentRepository::COMPLETED, (int) ($criteria['from'] ?? 0), (int) ($criteria['to'] ?? PHP_INT_MAX)];
			if (!empty($criteria['purchased_plan_id'])) {
				$where[] = 'p.`plan_id` = ?';
				$params[] = (int) $criteria['purchased_plan_id'];
			}
			$sql = "SELECT DISTINCT u.`id` FROM `{$payments}` p
				JOIN `{$users}` u ON u.`id` = p.`user_id`
				WHERE " . implode(' AND ', $where) . " ORDER BY u.`id` LIMIT {$limit}";
		} else {
			$sql = "SELECT DISTINCT u.`id` FROM `{$users}` u
				WHERE u.`is_active` = 1
				  AND (u.`group_expires_at` IS NULL OR u.`group_expires_at` > ?)
				  AND u.`group_id` = ?
				  AND EXISTS (SELECT 1 FROM `{$plans}` p WHERE p.`group_id` = u.`group_id` AND p.`kind` = 'paid')
				ORDER BY u.`id` LIMIT {$limit}";
			$params = [time(), (int) ($criteria['plan_group_id'] ?? 0)];
		}
		try {
			$stmt = $pdo->prepare($sql);
			$stmt->execute($params);
			return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		} catch (PDOException $e) {
			return [];
		}
	}
}
