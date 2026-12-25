<?php

final class DownloadRefusal
{
	private const TEXTS = [
		'parallel' => 'download.refused_parallel',
		'same_file' => 'download.refused_same_file',
		'transfer' => 'download.refused_transfer',
		'stale' => 'download.refused_stale',
		'busy' => 'download.refused_busy',
		'locked' => 'collection.unlock_expired',
		'limit' => 'download.refused_limit',
	];

	public static function find(string $resource, int $bytes, ?int $userId, string $ip): ?string
	{
		$group = FileAccess::downloaderGroup($userId);
		[$same, $others] = ActiveDownloadRepository::running($ip, $resource);
		$connections = (int) ($group['concurrent_connections_per_file'] ?? 0);
		if ($connections > 0 && $same >= $connections) {
			return 'same_file';
		}
		$files = (int) ($group['concurrent_downloads'] ?? 0);
		if ($files > 0 && $others >= $files) {
			return 'parallel';
		}
		return TransferQuotaRepository::wouldExceed($userId, $ip, $group, $bytes) ? 'transfer' : null;
	}

	public static function text(string $code, ?int $userId): ?string
	{
		if (!isset(self::TEXTS[$code])) {
			return null;
		}
		$group = FileAccess::downloaderGroup($userId);
		return __(self::TEXTS[$code], [
			'n' => max(1, (int) ($group['concurrent_downloads'] ?? 1)),
			'when' => Clock::moment(TransferQuotaRepository::resetsAt($group)),
		]);
	}

	public static function fromAddress(): ?string
	{
		$code = $_GET['refused'] ?? '';
		return is_string($code) ? self::text($code, isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null) : null;
	}
}
