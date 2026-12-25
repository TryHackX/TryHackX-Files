<?php

require_once __DIR__ . '/../ClientIp.php';

final class ReportRepository
{
	public const NETWORK_HARD_LIMIT = 20;

	public const OPEN = 'open';
	public const REJECTED = 'rejected';
	public const REMOVED = 'removed';
	public const GONE = 'gone';

	private const SENT_EVENT = 'report_sent';
	private const UNVERIFIED_EVENT = 'report_unverified';

	private static function fileEvent(string $fileId): string
	{
		return 'rpt:' . substr(sha1($fileId), 0, 24);
	}

	public static function sentFromNetwork(string $ip): int
	{
		return Database::getSecurityEvent(filehostThrottleKey($ip), self::SENT_EVENT);
	}

	public static function alreadyReported(string $ip, string $fileId): bool
	{
		return Database::getSecurityEvent(filehostThrottleKey($ip), self::fileEvent($fileId)) > 0;
	}

	public static function add(string $fileId, array $data): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}

		$reportsTable = Database::table('reports');
		$stmt = $pdo->prepare('SELECT `original_name`, `user_id` FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$stmt->execute([$fileId]);
		$file = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$file) {
			return ['success' => false, 'error' => __('api.report_file_missing')];
		}

		try {
			$stmt = $pdo->prepare("INSERT INTO `{$reportsTable}`
				(`file_id`, `file_name`, `file_owner_id`, `reporter_name`, `reporter_email`, `reporter_entity`, `reporter_org`, `report_title`, `report_link`, `additional_info`, `created_at`, `ip_address`)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

			$ip = getClientIP();
			$stmt->execute([
				$fileId,
				$file['original_name'],
				$file['user_id'],
				$data['name'],
				$data['email'],
				$data['entity'] ?? '',
				$data['org'] ?? '',
				$data['title'],
				$data['link'] ?? '',
				$data['info'] ?? '',
				time(),
				$ip
			]);
			$reportId = $pdo->lastInsertId();

			$network = filehostThrottleKey($ip);
			Database::incrementSecurityEvent($network, self::SENT_EVENT);
			Database::incrementSecurityEvent($network, self::UNVERIFIED_EVENT);
			Database::incrementSecurityEvent($network, self::fileEvent($fileId));

			return ['success' => true, 'report_id' => $reportId];
		} catch (PDOException $e) {
			error_log("Report error: " . $e->getMessage());
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	/** @return array{reports: list<array<string, mixed>>, total: int} */
	public static function page(bool $open, int $page = 1, int $limit = 20): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['reports' => [], 'total' => 0];
		}
		$reports = Database::table('reports');
		$files = Database::table('files');
		$where = $open ? "r.`status` = 'open'" : "r.`status` <> 'open'";
		$order = $open ? 'r.`created_at`' : 'r.`resolved_at`';
		$stmt = $pdo->prepare(
			"SELECT r.`id`, r.`file_id`, COALESCE(f.`original_name`, r.`file_name`) AS `original_name`,
			        r.`reporter_name`, r.`reporter_email`, r.`report_title`, r.`created_at`, r.`status`,
			        r.`resolved_at`, r.`resolved_name`
			 FROM `{$reports}` r LEFT JOIN `{$files}` f ON f.`id` = r.`file_id`
			 WHERE {$where} ORDER BY {$order} DESC, r.`id` DESC LIMIT ? OFFSET ?"
		);
		$stmt->bindValue(1, max(1, $limit), PDO::PARAM_INT);
		$stmt->bindValue(2, max(0, $page - 1) * $limit, PDO::PARAM_INT);
		$stmt->execute();
		return [
			'reports' => $stmt->fetchAll(PDO::FETCH_ASSOC),
			'total' => (int) $pdo->query("SELECT COUNT(*) FROM `{$reports}` r WHERE {$where}")->fetchColumn(),
		];
	}

	/** @return array<string, mixed>|null */
	public static function details(int $reportId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$stmt = $pdo->prepare(
			'SELECT r.*, COALESCE(f.`original_name`, r.`file_name`) AS `original_name`, f.`size`, f.`mime_type`,
			        f.`uploaded_at` AS `file_uploaded_at`
			 FROM `' . Database::table('reports') . '` r LEFT JOIN `' . Database::table('files') . '` f ON f.`id` = r.`file_id`
			 WHERE r.`id` = ?'
		);
		$stmt->execute([$reportId]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
	}

	/** @return list<array<string, mixed>> */
	public static function openFor(string $fileId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$stmt = $pdo->prepare(
			'SELECT * FROM `' . Database::table('reports') . "` WHERE `file_id` = ? AND `status` = 'open' ORDER BY `id`"
		);
		$stmt->execute([$fileId]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	public static function resolve(int $reportId, string $status, int $userId, string $userName, string $note = ''): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$stmt = $pdo->prepare(
			'UPDATE `' . Database::table('reports') . "`
			 SET `status` = ?, `resolved_at` = ?, `resolved_by` = ?, `resolved_name` = ?, `resolution_note` = ?
			 WHERE `id` = ? AND `status` = 'open'"
		);
		$stmt->execute([$status, time(), $userId, mb_substr($userName, 0, 64), $note !== '' ? $note : null, $reportId]);
		return $stmt->rowCount() === 1;
	}

	public static function forgetReporters(int $months): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $months < 1) {
			return 0;
		}
		$stmt = $pdo->prepare(
			'UPDATE `' . Database::table('reports') . "`
			 SET `reporter_name` = '', `reporter_email` = '', `reporter_entity` = '', `reporter_org` = '',
			     `additional_info` = NULL, `ip_address` = ''
			 WHERE `status` <> 'open' AND `resolved_at` < ? AND `reporter_email` <> ''"
		);
		$stmt->execute([strtotime("-{$months} months")]);
		return $stmt->rowCount();
	}

	public static function markVerified(string $ip): void
	{
		Database::clearSecurityEvent(filehostThrottleKey($ip), self::UNVERIFIED_EVENT);
	}

	public static function countForIP(string $ip): int
	{
		return Database::getSecurityEvent(filehostThrottleKey($ip), self::UNVERIFIED_EVENT);
	}
}
