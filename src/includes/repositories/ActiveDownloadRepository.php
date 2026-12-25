<?php

final class ActiveDownloadRepository
{
	public static function add(string $ip, string $fileId): ?int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('active_downloads');
		try {
			$now = time();
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}`
				 (`ip_address`, `file_id`, `started_at`, `instance_id`, `heartbeat_at`)
				 VALUES (?, ?, ?, ?, ?)"
			);
			$stmt->execute([$ip, $fileId, $now, 'php-' . getmypid(), $now]);
			return (int) $pdo->lastInsertId();
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function heartbeat(int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return true;
		}
		$table = Database::table('active_downloads');
		try {
			$stmt = $pdo->prepare("UPDATE `{$table}` SET `heartbeat_at` = ? WHERE `id` = ?");
			$stmt->execute([time(), $id]);
			if ($stmt->rowCount() > 0) {
				return true;
			}
			$exists = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE `id` = ?");
			$exists->execute([$id]);
			return (bool) $exists->fetchColumn();
		} catch (PDOException $e) {
			return true;
		}
	}

	public static function remove(int $id): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$table = Database::table('active_downloads');
		try {
			$stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE `id` = ?");
			$stmt->execute([$id]);
		} catch (PDOException $e) {
		}
	}

	/** @return array{0: int, 1: int} */
	public static function running(string $ip, string $resource): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [0, 0];
		}
		[$sameClient, $params] = self::sameClientCondition('ip_address', $ip);
		try {
			$stmt = $pdo->prepare(
				"SELECT COALESCE(SUM(`file_id` = ?), 0), COUNT(DISTINCT NULLIF(`file_id`, ?))
				 FROM `" . Database::table('active_downloads') . "`
				 WHERE {$sameClient} AND `heartbeat_at` >= ? AND `instance_id` NOT LIKE 'php-%'"
			);
			$stmt->execute(array_merge([$resource, $resource], $params, [time() - 3600]));
			$row = $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
			return [(int) $row[0], (int) $row[1]];
		} catch (PDOException $e) {
			return [0, 0];
		}
	}

	/** @return array{0: string, 1: list<string>} */
	private static function sameClientCondition(string $column, string $ip): array
	{
		$key = filehostThrottleKey($ip);
		$packed = @inet_pton($ip);
		if ($packed === false || strlen($packed) !== 16 || !str_ends_with($key, '/64')) {
			$values = array_values(array_unique([$ip, $key]));
			return ['`' . $column . '` IN (' . implode(', ', array_fill(0, count($values), '?')) . ')', $values];
		}
		return [
			'(`' . $column . '` IN (?, ?) OR CASE WHEN IS_IPV6(`' . $column . '`)'
				. ' THEN HEX(LEFT(INET6_ATON(`' . $column . '`), 8)) END = ?)',
			[$ip, $key, strtoupper(bin2hex(substr($packed, 0, 8)))],
		];
	}

	public static function count(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('active_downloads');
		try {
			$stmt = $pdo->prepare(
				"SELECT COUNT(*) FROM `{$table}` WHERE `heartbeat_at` >= ?"
			);
			$stmt->execute([time() - 3600]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function listActiveUploads(int $limit = 100): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$table = Database::table('active_uploads');
		$users = Database::table('users');
		$limit = max(1, min(500, $limit));
		$fresh = time() - 120;
		try {
			$stmt = $pdo->prepare("SELECT a.`id`, a.`ip_address`, a.`filename`, a.`size`, a.`received`,
					a.`started_at`, a.`updated_at`, u.`username`
				FROM `{$table}` a LEFT JOIN `{$users}` u ON u.`id` = a.`user_id`
				WHERE a.`status` = 'active' AND a.`updated_at` >= ?
				ORDER BY a.`started_at` ASC LIMIT {$limit}");
			$stmt->execute([$fresh]);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function killUpload(int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$stmt = $pdo->prepare(
				"UPDATE `" . Database::table('active_uploads') . "`
				 SET `status` = 'cancelled', `updated_at` = ?
				 WHERE `id` = ? AND `status` = 'active'"
			);
			$stmt->execute([time(), $id]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function uploadStatus(string $clientId): ?string
	{
		if (!preg_match('/\A[a-f0-9]{32}\z/', $clientId)) {
			return null;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT `status` FROM `" . Database::table('active_uploads') . "`
				 WHERE `client_id` = ? AND `updated_at` >= ?
				 ORDER BY `id` DESC LIMIT 1"
			);
			$stmt->execute([$clientId, time() - 3600]);
			$status = $stmt->fetchColumn();
			return in_array($status, ['active', 'cancelled'], true) ? (string) $status : null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function pruneUploads(int $olderThan = 3600): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("DELETE FROM `" . Database::table('active_uploads') . "` WHERE `updated_at` < ?");
			$stmt->execute([time() - max(60, $olderThan)]);
			return $stmt->rowCount();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function listActive(int $limit = 100): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$a = Database::table('active_downloads');
		$f = Database::table('files');
		$limit = max(1, min(500, $limit));
		try {
			$sql = "SELECT a.`id`, a.`ip_address`, a.`file_id`, a.`started_at`,
						a.`instance_id`, a.`heartbeat_at`, f.`original_name`, f.`size`
					FROM `{$a}` a LEFT JOIN `{$f}` f ON a.`file_id` = f.`id`
					WHERE a.`heartbeat_at` >= ?
					ORDER BY a.`started_at` ASC LIMIT {$limit}";
			$stmt = $pdo->prepare($sql);
			$stmt->execute([time() - 3600]);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function kill(int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("DELETE FROM `" . Database::table('active_downloads') . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			return $stmt->rowCount() === 1;
		} catch (PDOException $e) {
			return false;
		}
	}
}
