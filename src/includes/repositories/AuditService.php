<?php

final class AuditService
{
	public static function log(string $action, string $details = '', ?int $userId = null, ?string $username = null): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		if ($userId === null && isset($_SESSION['user_id'])) {
			$userId = (int) $_SESSION['user_id'];
			$username = $username ?? ($_SESSION['user_name'] ?? null);
		}
		$table = Database::table('audit_log');
		$ip = function_exists('getClientIP') ? getClientIP() : 'cli';
		try {
			$stmt = $pdo->prepare("INSERT INTO `{$table}` (`user_id`, `username`, `action`, `details`, `ip_address`, `created_at`) VALUES (?, ?, ?, ?, ?, ?)");
			$stmt->execute([$userId, $username, $action, mb_substr($details, 0, 512), $ip, time()]);
		} catch (Throwable $e) {
		}
		try {
			self::autoPrune();
		} catch (Throwable $e) {
		}
	}

	public static function logOncePerWindow(string $action, string $details): void
	{
		$subject = filehostThrottleKey(function_exists('getClientIP') ? getClientIP() : '');
		$seen = Database::getSecurityEvent($subject, $action);
		Database::incrementSecurityEvent($subject, $action);
		if ($seen === 0) {
			self::log($action, $details);
		}
	}

	public static function prune(int $days): int
	{
		if ($days <= 0) {
			return 0;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('audit_log');
		try {
			$stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE `created_at` < ?");
			$stmt->execute([time() - $days * 86400]);
			return $stmt->rowCount();
		} catch (PDOException $e) {
			return 0;
		}
	}

	private static function autoPrune(): void
	{
		$retention = (int) Database::getSetting('audit_retention_days', 30);
		if ($retention <= 0) {
			return;
		}
		$today = (int) floor(time() / 86400);
		if ((int) Database::getSetting('audit_last_prune_day', 0) >= $today) {
			return;
		}
		Database::setSetting('audit_last_prune_day', $today);
		self::prune($retention);
	}

	public static function getLog(int $page = 1, int $perPage = 30): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['entries' => [], 'total' => 0];
		}
		$table = Database::table('audit_log');
		$offset = ($page - 1) * $perPage;
		try {
			$total = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` ORDER BY `created_at` DESC LIMIT ? OFFSET ?");
			$stmt->execute([$perPage, $offset]);
			return ['entries' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
		} catch (PDOException $e) {
			return ['entries' => [], 'total' => 0];
		}
	}
}
