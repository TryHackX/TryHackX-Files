<?php

final class AdStats
{
	public static function fold(int $fromId, int $intoId): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$stats = Database::table('ad_stats_daily');
		try {
			$pdo->prepare("INSERT INTO `{$stats}` (`ad_id`, `day`, `impressions`, `clicks`)
				SELECT ?, s.`day`, s.`impressions`, s.`clicks` FROM `{$stats}` s WHERE s.`ad_id` = ?
				ON DUPLICATE KEY UPDATE
					`impressions` = `{$stats}`.`impressions` + VALUES(`impressions`),
					`clicks` = `{$stats}`.`clicks` + VALUES(`clicks`)")->execute([$intoId, $fromId]);
		} catch (PDOException $e) {
			error_log('Ad statistics could not be merged: ' . $e->getMessage());
		}
	}

	public static function bump(int $adId, int $impressions = 0, int $clicks = 0): void
	{
		if ($adId <= 0 || ($impressions <= 0 && $clicks <= 0)) {
			return;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('ad_stats_daily') . "`
				(`ad_id`, `day`, `impressions`, `clicks`) VALUES (?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					`impressions` = `impressions` + VALUES(`impressions`),
					`clicks` = `clicks` + VALUES(`clicks`)");
			$stmt->execute([$adId, date('Y-m-d'), max(0, $impressions), max(0, $clicks)]);
		} catch (PDOException $e) {
		}
	}

	public static function totals(int $days = 30): array
	{
		$out = ['impressions' => 0, 'clicks' => 0, 'ctr' => 0.0, 'active' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $out;
		}
		try {
			$stmt = $pdo->prepare("SELECT COALESCE(SUM(`impressions`), 0), COALESCE(SUM(`clicks`), 0)
				FROM `" . Database::table('ad_stats_daily') . "` WHERE `day` >= ?");
			$stmt->execute([Clock::lastDays($days)[0]]);
			[$imps, $clicks] = $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
			$out['impressions'] = (int) $imps;
			$out['clicks'] = (int) $clicks;
			$out['ctr'] = $out['impressions'] > 0 ? round($out['clicks'] / $out['impressions'] * 100, 2) : 0.0;

			$now = time();
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `" . Database::table('ads') . "`
				WHERE `status` = 'active'
				AND (`starts_at` IS NULL OR `starts_at` <= ?)
				AND (`ends_at` IS NULL OR `ends_at` > ?)");
			$stmt->execute([$now, $now]);
			$out['active'] = (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
		}
		return $out;
	}

	/** @param list<int>|null $adIds */
	public static function series(int $days = 30, ?array $adIds = null): array
	{
		$days = max(1, min(365, $days));
		$labels = Clock::lastDays($days);
		$impressions = $clicks = array_fill(0, $days, 0);
		$index = array_flip($labels);
		$empty = ['days' => $labels, 'impressions' => $impressions, 'clicks' => $clicks];
		$args = [$labels[0]];
		$only = '';
		if ($adIds !== null) {
			$adIds = array_values(array_filter(array_map('intval', $adIds), static fn(int $n): bool => $n > 0));
			if ($adIds === []) {
				return $empty;
			}
			$only = ' AND `ad_id` IN (' . implode(',', array_fill(0, count($adIds), '?')) . ')';
			$args = array_merge($args, $adIds);
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $empty;
		}
		try {
			$stmt = $pdo->prepare("SELECT `day`, SUM(`impressions`) AS i, SUM(`clicks`) AS c
				FROM `" . Database::table('ad_stats_daily') . "` WHERE `day` >= ?{$only} GROUP BY `day`");
			$stmt->execute($args);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$key = (string) $row['day'];
				if (isset($index[$key])) {
					$impressions[$index[$key]] = (int) $row['i'];
					$clicks[$index[$key]] = (int) $row['c'];
				}
			}
		} catch (PDOException $e) {
		}
		return ['days' => $labels, 'impressions' => $impressions, 'clicks' => $clicks];
	}

	public static function perAd(int $days = 30): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$ads = Database::table('ads');
		$stats = Database::table('ad_stats_daily');
		try {
			$stmt = $pdo->prepare("SELECT a.`id`, a.`name`, a.`type`, a.`zone`, a.`status`,
					COALESCE(SUM(s.`impressions`), 0) AS impressions,
					COALESCE(SUM(s.`clicks`), 0) AS clicks
				FROM `{$ads}` a
				LEFT JOIN `{$stats}` s ON s.`ad_id` = a.`id` AND s.`day` >= ?
				GROUP BY a.`id` ORDER BY impressions DESC, a.`created_at` DESC");
			$stmt->execute([Clock::lastDays($days)[0]]);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
		foreach ($rows as &$row) {
			$imps = (int) $row['impressions'];
			$row['impressions'] = $imps;
			$row['clicks'] = (int) $row['clicks'];
			$row['ctr'] = $imps > 0 ? round($row['clicks'] / $imps * 100, 2) : 0.0;
		}
		return $rows;
	}

	public static function forAd(int $adId, int $days = 30): array
	{
		$ids = array_merge([$adId], array_map(fn($c) => (int) $c['id'], AdRepository::childrenOf($adId)));
		$out = ['impressions' => 0, 'clicks' => 0, 'ctr' => 0.0, 'series' => self::series($days, $ids)];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $out;
		}
		try {
			$marks = implode(',', array_fill(0, count($ids), '?'));
			$stmt = $pdo->prepare("SELECT COALESCE(SUM(`impressions`), 0), COALESCE(SUM(`clicks`), 0)
				FROM `" . Database::table('ad_stats_daily') . "` WHERE `ad_id` IN ({$marks})");
			$stmt->execute($ids);
			[$imps, $clicks] = $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
			$out['impressions'] = (int) $imps;
			$out['clicks'] = (int) $clicks;
			$out['ctr'] = $out['impressions'] > 0 ? round($out['clicks'] / $out['impressions'] * 100, 2) : 0.0;
		} catch (PDOException $e) {
		}
		return $out;
	}
}
