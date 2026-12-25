<?php

final class TrafficRepository
{
	public static function stats(string $period = 'day'): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('traffic_logs');
		$daily = Database::table('traffic_daily');
		switch ($period) {
			case 'year':
				$startTime = strtotime('-1 year');
				break;
			case 'month':
				$startTime = strtotime('-1 month');
				break;
			case 'week':
				$startTime = strtotime('-1 week');
				break;
			case 'day':
			default:
				$startTime = strtotime('-24 hours');
				break;
		}
		try {
			$stmt = $pdo->prepare("SELECT COALESCE(SUM(`transfer_size`), 0) FROM `{$table}` WHERE `created_at` > ?");
			$stmt->execute([$startTime]);
			$total = (int) $stmt->fetchColumn();
			$stmt = $pdo->prepare(
				"SELECT COALESCE(SUM(`transfer_size`), 0) FROM `{$daily}` WHERE `day` >= ?"
			);
			$stmt->execute([date('Y-m-d', $startTime)]);
			return $total + (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function topIPs(int $hours = 24, int $limit = 50): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$table = Database::table('traffic_logs');
		$startTime = time() - ($hours * 3600);
		try {
			$stmt = $pdo->prepare("SELECT `ip_address`, SUM(`transfer_size`) as total_traffic, COUNT(*) as request_count FROM `{$table}` WHERE `created_at` > ? GROUP BY `ip_address` ORDER BY total_traffic DESC LIMIT " . (int) $limit);
			$stmt->execute([$startTime]);
			return $stmt->fetchAll();
		} catch (PDOException $e) {
			return [];
		}
	}

	public const HOURLY_DAYS = 7;

	private const BUCKETS = [
		'hour'  => ['Y-m-d H:00', '+1 hour'],
		'day'   => ['Y-m-d', '+1 day'],
		'month' => ['Y-m', '+1 month'],
	];

	public static function hourly(int $from, int $to): bool
	{
		return $to - $from <= self::HOURLY_DAYS * 86400 + 3600
			&& $from >= Clock::startOf(self::detailDays() + 1);
	}

	public static function seriesRange(int $from, int $to, string $bucket = 'day'): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		if (!isset(self::BUCKETS[$bucket])) {
			$bucket = 'day';
		}
		[$phpFmt, $stepExpr] = self::BUCKETS[$bucket];
		if ($to <= $from) {
			$to = $from + 1;
		}

		$table = Database::table('traffic_logs');
		try {
			$stmt = $pdo->prepare('SELECT FLOOR(`created_at` / ' . Clock::QUARTER . ") AS quarter, `transfer_type`, SUM(`transfer_size`) AS bytes
				FROM `{$table}` WHERE `created_at` >= ? AND `created_at` <= ? GROUP BY quarter, `transfer_type`");
			$stmt->execute([$from, $to]);

			$slots = [];
			$anchor = $bucket === 'month' ? date('Y-m-01', $from) : date($phpFmt, $from);
			$cursor = strtotime($anchor) ?: $from;
			$guard = 0;
			while ($cursor <= $to && $guard++ < 2000) {
				$key = date($phpFmt, $cursor);
				$slots[$key] = ['date' => $key, 'upload' => 0, 'download' => 0];
				$next = strtotime($stepExpr, $cursor);
				if (!$next || $next <= $cursor) {
					break;
				}
				$cursor = $next;
			}

			while ($row = $stmt->fetch()) {
				$slot = date($phpFmt, (int) $row['quarter'] * Clock::QUARTER);
				if (isset($slots[$slot]) && in_array($row['transfer_type'], ['upload', 'download'], true)) {
					$slots[$slot][$row['transfer_type']] += (int) $row['bytes'];
				}
			}
			if ($bucket !== 'hour') {
				$daily = Database::table('traffic_daily');
				$dailyFormat = $bucket === 'month' ? '%Y-%m' : '%Y-%m-%d';
				$aggregate = $pdo->prepare(
					"SELECT DATE_FORMAT(`day`, ?) AS slot, `transfer_type`,
					        SUM(`transfer_size`) AS bytes
					 FROM `{$daily}` WHERE `day` >= ? AND `day` <= ?
					 GROUP BY slot, `transfer_type`"
				);
				$aggregate->execute([
					$dailyFormat,
					date('Y-m-d', $from),
					date('Y-m-d', $to),
				]);
				while ($row = $aggregate->fetch(PDO::FETCH_ASSOC)) {
					$slot = (string) $row['slot'];
					if (isset($slots[$slot])
						&& in_array($row['transfer_type'], ['upload', 'download'], true)) {
						$slots[$slot][$row['transfer_type']] += (int) $row['bytes'];
					}
				}
			}
			return array_values($slots);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function topFiles(int $limit = 5, ?int $from = null, ?int $to = null): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$files = Database::table('files');
		$limit = max(1, min(50, $limit));

		try {
			if ($from === null && $to === null) {
				$stmt = $pdo->query("SELECT `id`, `original_name`, `size`, `downloads` FROM `{$files}` ORDER BY `downloads` DESC LIMIT {$limit}");
				return $stmt->fetchAll(PDO::FETCH_ASSOC);
			}

			$logs = Database::table('traffic_logs');
			$where = ["t.`transfer_type` = 'download'", "t.`file_id` IS NOT NULL"];
			$params = [];
			if ($from !== null) {
				$where[] = 't.`created_at` >= ?';
				$params[] = $from;
			}
			if ($to !== null) {
				$where[] = 't.`created_at` <= ?';
				$params[] = $to;
			}

			$sql = "SELECT f.`id`, f.`original_name`, f.`size`,
						FLOOR(SUM(t.`transfer_size`) / GREATEST(f.`size`, 1) + 0.1) AS `downloads`
					FROM `{$logs}` t
					JOIN `{$files}` f ON f.`id` = t.`file_id`
					WHERE " . implode(' AND ', $where) . "
					GROUP BY f.`id`, f.`original_name`, f.`size`
					HAVING `downloads` > 0
					ORDER BY `downloads` DESC
					LIMIT {$limit}";
			$stmt = $pdo->prepare($sql);
			$stmt->execute($params);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function detailDays(): int
	{
		return max(1, (int) Database::getSetting('traffic_detail_days', 30));
	}

	/** @return array<string, int> */
	public static function rankablePeriods(): array
	{
		$detailDays = self::detailDays();
		return array_filter(
			['week' => 7, 'month' => 31, '3months' => 92, '6months' => 183, 'year' => 366],
			static fn(int $days): bool => $days <= $detailDays + 1
		);
	}

	public const SUSPICIOUS_LIMIT = 200;

	public static function countSuspiciousIPs(int $thresholdBytes, int $hours = 24): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$stmt = $pdo->prepare('SELECT COUNT(*) FROM (SELECT `ip_address` FROM `' . Database::table('traffic_logs') . '`
			WHERE `created_at` > ? GROUP BY `ip_address` HAVING SUM(`transfer_size`) > ?) AS over_threshold');
		$stmt->execute([time() - $hours * 3600, $thresholdBytes]);
		return (int) $stmt->fetchColumn();
	}

	public static function suspiciousIPs(int $thresholdBytes, int $hours = 24): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$table = Database::table('traffic_logs');
		$startTime = time() - ($hours * 3600);
		try {
			$stmt = $pdo->prepare("SELECT `ip_address`, SUM(`transfer_size`) as total_traffic, COUNT(*) as request_count FROM `{$table}` WHERE `created_at` > ? GROUP BY `ip_address` HAVING total_traffic > ? ORDER BY total_traffic DESC LIMIT " . self::SUSPICIOUS_LIMIT);
			$stmt->execute([$startTime, $thresholdBytes]);
			return $stmt->fetchAll();
		} catch (PDOException $e) {
			return [];
		}
	}

	/** @return array{aggregated:int,deleted:int,daily_pruned:int} */
	public static function aggregateAndPrune(int $detailDays = 30, int $dailyDays = 730): array
	{
		$out = ['aggregated' => 0, 'deleted' => 0, 'daily_pruned' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $out;
		}
		$logs = Database::table('traffic_logs');
		$daily = Database::table('traffic_daily');
		$detailCutoff = strtotime('today') - max(1, $detailDays) * 86400;
		try {
			$pdo->beginTransaction();
			$oldest = $pdo->prepare("SELECT MIN(`created_at`) FROM `{$logs}` WHERE `created_at` < ?");
			$oldest->execute([$detailCutoff]);
			$oldestAt = $oldest->fetchColumn();
			if ($oldestAt !== false && $oldestAt !== null) {
				$day = date('Y-m-d', (int) $oldestAt);
				$dayStart = (int) strtotime($day . ' 00:00:00');
				$dayEnd = (int) strtotime($day . ' 00:00:00 +1 day');
				$aggregate = $pdo->prepare(
					"INSERT INTO `{$daily}`
					 (`day`, `transfer_type`, `transfer_size`, `transfer_count`)
					 SELECT ?, `transfer_type`, SUM(`transfer_size`), COUNT(*)
					 FROM `{$logs}`
					 WHERE `created_at` >= ? AND `created_at` < ?
					 GROUP BY `transfer_type`
					 ON DUPLICATE KEY UPDATE
					  `transfer_size` = VALUES(`transfer_size`),
					  `transfer_count` = VALUES(`transfer_count`)"
				);
				$aggregate->execute([$day, $dayStart, $dayEnd]);
				$out['aggregated'] = $aggregate->rowCount();
				$delete = $pdo->prepare(
					"DELETE FROM `{$logs}` WHERE `created_at` >= ? AND `created_at` < ?"
				);
				$delete->execute([$dayStart, $dayEnd]);
				$out['deleted'] = $delete->rowCount();
			}
			$prune = $pdo->prepare("DELETE FROM `{$daily}` WHERE `day` < ?");
			$prune->execute([date('Y-m-d', strtotime('today') - max(30, $dailyDays) * 86400)]);
			$out['daily_pruned'] = $prune->rowCount();
			$pdo->commit();
			return $out;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return $out;
		}
	}
}
