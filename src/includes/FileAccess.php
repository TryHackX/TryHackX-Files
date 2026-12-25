<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ClientIp.php';
require_once __DIR__ . '/StorageManifest.php';

final class FileAccess
{
	private const DOWNLOAD_EVENT = 'download';

	private const PREVIEWS = [
		'image/jpeg' => ['image', 'image/jpeg'], 'image/png' => ['image', 'image/png'], 'image/gif' => ['image', 'image/gif'],
		'image/webp' => ['image', 'image/webp'], 'image/avif' => ['image', 'image/avif'],
		'video/mp4' => ['video', 'video/mp4'], 'video/webm' => ['video', 'video/webm'], 'video/ogg' => ['video', 'video/ogg'],
		'audio/mpeg' => ['audio', 'audio/mpeg'], 'audio/ogg' => ['audio', 'audio/ogg'], 'audio/opus' => ['audio', 'audio/ogg'],
		'audio/wav' => ['audio', 'audio/wav'], 'audio/x-wav' => ['audio', 'audio/wav'], 'audio/flac' => ['audio', 'audio/flac'],
		'audio/aac' => ['audio', 'audio/aac'], 'audio/webm' => ['audio', 'audio/webm'], 'audio/mp4' => ['audio', 'audio/mp4'],
		'audio/m4a' => ['audio', 'audio/mp4'], 'audio/x-m4a' => ['audio', 'audio/mp4'], 'audio/mp4a-latm' => ['audio', 'audio/mp4'],
		'application/pdf' => ['pdf', 'application/pdf'],
		'text/plain' => ['text', 'text/plain'],
	];

	private const TEXT_EXTENSIONS = [
		'txt', 'md', 'markdown', 'log', 'nfo', 'csv', 'tsv', 'srt', 'vtt', 'json', 'yml', 'yaml', 'toml', 'ini', 'conf', 'cfg',
		'js', 'mjs', 'ts', 'jsx', 'tsx', 'css', 'scss', 'less', 'php', 'py', 'rb', 'pl', 'lua', 'r', 'sql', 'sh', 'bash', 'ps1', 'bat', 'cmd',
		'c', 'h', 'cc', 'cpp', 'hpp', 'cs', 'java', 'kt', 'go', 'rs', 'swift', 'dart', 'tex', 'diff', 'patch',
	];

	private const EMBED_IMAGE_MIME_TYPES = [
		'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
	];

	public static function isValidFileId(string $id): bool
	{
		return preg_match('/\A[A-Za-z0-9_-]{1,32}\z/D', $id) === 1;
	}

	private static function normaliseMime(string $mime): string
	{
		return strtolower(trim(explode(';', $mime, 2)[0]));
	}

	/** @return array{0: string, 1: string}|null */
	public static function preview(string $name, string $mime): ?array
	{
		$known = self::PREVIEWS[self::normaliseMime($mime)] ?? null;
		return $known ?? (in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::TEXT_EXTENSIONS, true) ? ['text', 'text/plain'] : null);
	}

	public static function isEmbeddableImage(string $mime): bool
	{
		return in_array(self::normaliseMime($mime), self::EMBED_IMAGE_MIME_TYPES, true);
	}

	/** @return array{status:int,start:int,end:int} */
	public static function parseByteRange(?string $header, int $size): array
	{
		$full = ['status' => 200, 'start' => 0, 'end' => max(0, $size - 1)];
		$header = trim((string) $header);
		if ($header === '' || str_contains($header, ',')) {
			return $full;
		}
		if ($size < 1
			|| preg_match('/\Abytes=(\d*)-(\d*)\z/D', $header, $matches) !== 1
			|| ($matches[1] === '' && $matches[2] === '')) {
			return ['status' => 416, 'start' => 0, 'end' => max(0, $size - 1)];
		}

		if ($matches[1] === '') {
			$suffix = (int) $matches[2];
			if ($suffix < 1) {
				return ['status' => 416, 'start' => 0, 'end' => $size - 1];
			}
			return [
				'status' => 206,
				'start' => max(0, $size - $suffix),
				'end' => $size - 1,
			];
		}

		$start = (int) $matches[1];
		$end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
		if ($start >= $size || $start > $end) {
			return ['status' => 416, 'start' => 0, 'end' => $size - 1];
		}
		return ['status' => 206, 'start' => $start, 'end' => $end];
	}

	/** @return array{allowed:bool,status:int,message:string} */
	public static function authorizeFileRead(string $id, bool $embed, bool $passwordAuthorized = false): array
	{
		if (!self::isValidFileId($id)) {
			return ['allowed' => false, 'status' => 400, 'message' => 'Invalid file request'];
		}

		$state = Database::getFileSharingState($id);
		if ($state === []) {
			return ['allowed' => false, 'status' => 503, 'message' => 'File policy unavailable'];
		}
		if (empty($state['found'])) {
			return ['allowed' => false, 'status' => 404, 'message' => 'File not found'];
		}
		if (!empty($state['expires_at']) && (int) $state['expires_at'] < time()) {
			return ['allowed' => false, 'status' => 410, 'message' => 'This link has expired'];
		}
		if (!empty($state['max_downloads'])
			&& (int) $state['downloads'] >= (int) $state['max_downloads']) {
			return ['allowed' => false, 'status' => 410, 'message' => 'Download limit reached'];
		}
		if (!empty($state['one_time']) && $state['consumed_at'] !== null) {
			return ['allowed' => false, 'status' => 410, 'message' => 'This one-time link has already been used'];
		}
		if (!empty($state['password_hash']) && !$passwordAuthorized) {
			return ['allowed' => false, 'status' => 403, 'message' => 'Password required'];
		}
		if (!$embed && self::previewWithheldBy($state) !== '') {
			return ['allowed' => false, 'status' => 403, 'message' => 'Preview withheld for this file'];
		}
		if ($embed && self::isCountLimited($state)) {
			return ['allowed' => false, 'status' => 403, 'message' => 'This link cannot be embedded'];
		}
		return ['allowed' => true, 'status' => 200, 'message' => ''];
	}

	/**
	 * @param list<array<string, mixed>> $files
	 * @return array<string, string>
	 */
	public static function closedMembers(array $files, ?int $viewerId): array
	{
		$closed = [];
		foreach ($files as $file) {
			$own = $viewerId !== null && (int) ($file['user_id'] ?? 0) === $viewerId;
			$reason = $own ? null : self::linkClosedReason($file);
			if ($reason !== null) {
				$closed[(string) $file['id']] = $reason;
			}
		}
		return $closed;
	}

	/** @param array<string, mixed> $row */
	public const CLOSED_LINK_TEXTS = [
		'expired' => 'download.err_expired',
		'used' => 'download.err_used',
		'limit' => 'download.err_limit',
	];

	public static function linkClosedReason(array $row, ?int $now = null): ?string
	{
		$now ??= time();
		if (!empty($row['expires_at']) && (int) $row['expires_at'] < $now) {
			return 'expired';
		}
		if (!empty($row['one_time']) && !empty($row['consumed_at'])) {
			return 'used';
		}
		if (!empty($row['max_downloads']) && (int) ($row['downloads'] ?? 0) >= (int) $row['max_downloads']) {
			return 'limit';
		}
		return null;
	}

	/**
	 * A preview is the whole file and counts as no download, so it is refused wherever downloads are counted.
	 * @param array{id?: string, size?: int} $file
	 * @return array{allowed: bool, reason: string}
	 */
	public static function previewPolicy(array $file, ?int $userId, string $ip, int $bytes = 0): array
	{
		$state = Database::getFileSharingState((string) ($file['id'] ?? ''));
		if (empty($state['found'])) {
			return ['allowed' => false, 'reason' => 'missing'];
		}
		$reason = self::previewWithheldBy($state);
		if ($reason === '' && TransferQuotaRepository::wouldExceed(
			$userId,
			$ip,
			self::downloaderGroup($userId),
			$bytes > 0 ? $bytes : (int) ($file['size'] ?? 0)
		)) {
			$reason = 'transfer_quota';
		}
		return ['allowed' => $reason === '', 'reason' => $reason];
	}

	public static function isCountLimited(array $state): bool
	{
		return !empty($state['one_time']) || !empty($state['max_downloads']);
	}

	private static function previewWithheldBy(array $state): string
	{
		if (!empty($state['one_time'])) {
			return 'one_time';
		}
		if (!empty($state['max_downloads'])) {
			return 'download_cap';
		}
		if (self::downloadCaptchaDue()) {
			return 'captcha';
		}
		return '';
	}

	public static function downloadCaptchaDue(): bool
	{
		if (!Database::isRecaptchaEnabled()) {
			return false;
		}
		$threshold = (int) Database::getSetting('recaptcha_download_threshold', 0);
		if ($threshold === -1) {
			return false;
		}
		if ($threshold <= 0) {
			return true;
		}
		return (Database::getSecurityEvent(filehostThrottleKey(getClientIP()), self::DOWNLOAD_EVENT) + 1) % $threshold === 0;
	}

	public static function countDownloadForCaptcha(): void
	{
		if ((int) Database::getSetting('recaptcha_download_threshold', 0) > 0 && Database::isRecaptchaEnabled()) {
			Database::incrementSecurityEvent(filehostThrottleKey(getClientIP()), self::DOWNLOAD_EVENT);
		}
	}

	public static function embedNeedsCaptcha(): bool
	{
		return Database::getSetting('embed_without_captcha', '1') !== '1'
			&& Database::isRecaptchaEnabled()
			&& (int) Database::getSetting('recaptcha_download_threshold', 0) === 0;
	}

	public static function downloaderGroup(?int $userId): ?array
	{
		return $userId
			? GroupRepository::effectiveForUser($userId)
			: GroupRepository::getBySlug('guest');
	}

	public static function getFile(string $id): ?array
	{
		if (!self::isValidFileId($id)) {
			return null;
		}

		$pdo = Database::getInstance();
		if (!$pdo)
			return null;

		$table = Database::table('files');

		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `id` = ?");
			$stmt->execute([$id]);
			$file = $stmt->fetch();

			if (!$file)
				return null;

			$stored = StorageManifest::resolve(
				UPLOADS_DIR,
				$id,
				(string) $file['original_name'],
				(int) $file['size']
			);
			if ($stored === null)
				return null;

			$preview = self::preview((string) $file['original_name'], (string) $file['mime_type']);

			return [
				'id' => $file['id'],
				'name' => $file['original_name'],
				'mimeType' => $file['mime_type'],
				'size' => (int) $file['size'],
				'deleteToken' => $file['delete_token'],
				'uploadedAt' => (int) $file['uploaded_at'],
				'downloads' => (int) $file['downloads'],
				'path' => $stored['path'],
				'storageSha256' => $stored['sha256'],
				'previewType' => $preview[0] ?? 'file',
				'previewMime' => $preview[1] ?? '',
			];
		} catch (PDOException $e) {
			return null;
		}
	}
}
