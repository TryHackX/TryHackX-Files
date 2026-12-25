<?php

final class UploadRefusal
{
	private const MIB = 1048576;

	/** @return array<string, mixed>|null */
	private static function group(?int $userId): ?array
	{
		return $userId !== null ? GroupRepository::effectiveForUser($userId) : GroupRepository::getBySlug('guest');
	}

	public static function maxSize(?int $userId): int
	{
		return GroupRepository::maxFileSizeMb(self::group($userId)) * self::MIB;
	}

	/** @return list<string> */
	public static function blockedExtensions(): array
	{
		return array_values(array_filter(array_map('trim', explode(',', strtolower((string) Database::getSetting('blocked_extensions', ''))))));
	}

	/** @return array{status: int, detail: string}|null */
	public static function find(?int $userId, int $size, string $ip, int $sessionLimit, int $sessionFiles): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$user = $userId !== null ? Database::getUserById($userId) : null;
		if ($userId !== null && empty($user['is_active'])) {
			return ['status' => 403, 'detail' => 'User is inactive'];
		}
		$largest = self::maxSize($userId);
		if ($size > $largest) {
			return ['status' => 413, 'detail' => 'File too large (Max ' . intdiv($largest, self::MIB) . ' MiB)'];
		}
		$reserved = self::stored('upload_storage_reservations', '`expires_at` >= ?', time());
		$folder = (int) Database::getSetting('max_upload_folder_mb', 0) * self::MIB;
		$keptFree = (int) Database::getSetting('min_free_disk_mb', FILEHOST_FREE_DISK_MB) * self::MIB;
		$free = $keptFree > 0 && defined('UPLOADS_DIR') ? @disk_free_space(UPLOADS_DIR) : false;
		if (($folder > 0 && self::stored('files') + $reserved + $size > $folder)
			|| ($free !== false && $free - $reserved - $size < $keptFree)) {
			return ['status' => 507, 'detail' => 'Server storage limit reached'];
		}
		if ($userId === null) {
			$daily = (int) Database::getSetting('guest_daily_upload_mb', FILEHOST_GUEST_DAILY_MB) * self::MIB;
			if ($daily > 0 && self::sentToday($pdo, $ip) + $size > $daily) {
				return ['status' => 507, 'detail' => 'Daily guest limit reached'];
			}
		} else {
			$quota = (int) ($user['storage_limit'] ?? 0) ?: (int) (self::group($userId)['storage_quota_mb'] ?? 0) * self::MIB;
			$used = $quota > 0
				? self::stored('files', '`user_id` = ?', $userId) + self::stored('upload_storage_reservations', '`user_id` = ?', $userId)
				: 0;
			if ($quota > 0 && $used + $size > $quota) {
				return ['status' => 507, 'detail' => 'Storage quota exceeded'];
			}
		}
		return $sessionLimit > 0 && $sessionFiles >= $sessionLimit
			? ['status' => 429, 'detail' => 'Upload session file limit reached']
			: null;
	}

	private static function stored(string $table, string $where = '1 = ?', int $value = 1): int
	{
		$stmt = Database::getInstance()->prepare('SELECT COALESCE(SUM(`size`), 0) FROM `' . Database::table($table) . "` WHERE {$where}");
		$stmt->execute([$value]);
		return (int) $stmt->fetchColumn();
	}

	private static function sentToday(PDO $pdo, string $ip): int
	{
		$stmt = $pdo->prepare(
			'SELECT `ip_address`, SUM(`transfer_size`) FROM `' . Database::table('traffic_logs') . "`
			 WHERE `created_at` > ? AND `transfer_type` = 'upload' AND `user_id` IS NULL GROUP BY `ip_address`"
		);
		$stmt->execute([time() - 86400]);
		$network = filehostThrottleKey($ip);
		return (int) array_sum(array_filter(
			$stmt->fetchAll(PDO::FETCH_KEY_PAIR),
			static fn($address): bool => filehostThrottleKey((string) $address) === $network,
			ARRAY_FILTER_USE_KEY
		));
	}
}
