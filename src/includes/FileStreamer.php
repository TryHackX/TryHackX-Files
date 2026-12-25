<?php

require_once __DIR__ . '/FileAccess.php';
require_once __DIR__ . '/PreviewAddress.php';

final class FileStreamer
{
	/**
	 * Both site-wide limits together have to stay below pm.max_children of the PHP pool.
	 * @return array{global: int, perIp: int, smallGlobal: int, smallPerIp: int, maxSeconds: int, wait: int}
	 */
	public static function streamLimits(): array
	{
		return [
			'global' => max(1, (int) Database::getSetting('php_stream_max_global', 4)),
			'perIp' => max(1, (int) Database::getSetting('php_stream_max_per_ip', 2)),
			'smallGlobal' => max(1, (int) Database::getSetting('php_small_stream_max_global', 8)),
			'smallPerIp' => max(1, (int) Database::getSetting('php_small_stream_max_per_ip', 6)),
			'maxSeconds' => max(30, (int) Database::getSetting('php_stream_max_seconds', 300)),
			'wait' => max(0, min(10, (int) Database::getSetting('php_stream_wait_seconds', 3))),
		];
	}

	public static function countEmbed(string $id): void
	{
		$pdo = Database::getInstance();
		if (!$pdo)
			return;

		$table = Database::table('files');

		try {
			$stmt = $pdo->prepare("UPDATE `{$table}` SET `downloads` = `downloads` + 1, `last_download_at` = ? WHERE `id` = ?");
			$stmt->execute([time(), $id]);
		} catch (PDOException $e) {
		}

		self::notifyOwnerOfEmbed($id);
	}

	private static function notifyOwnerOfEmbed(string $id): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$stmt = $pdo->prepare("SELECT `user_id`, `original_name` FROM `" . Database::table('files') . "` WHERE `id` = ?");
			$stmt->execute([$id]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return;
		}
		$ownerId = (int) ($row['user_id'] ?? 0);
		if (!$ownerId || $ownerId === (int) ($_SESSION['user_id'] ?? 0)) {
			return;
		}
		Notifications::send($ownerId, 'file.embedded', [
			'subject' => (string) ($row['original_name'] ?? $id),
			'link' => ShareLinks::file($id),
			'group' => 'file.embedded:' . $id,
		]);
	}

	private static function refuseStream(int $status, string $message, int $retryAfter = 0): never
	{
		http_response_code($status);
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');
		if ($retryAfter > 0) {
			header('Retry-After: ' . $retryAfter);
		}
		exit($message);
	}

	/**
	 * @param array<string, mixed> $file
	 * @param array{status: int, start: int, end: int} $range
	 * @return array{0: int, 1: int}
	 */
	private static function sendFileHeaders(array $file, array $range): array
	{
		$mimeType = (string) ($file['previewMime'] ?? '');
		$inline = $mimeType !== '';

		$start = $range['start'];
		$end = $range['end'];
		if ($range['status'] === 206) {
			$end = min($end, $start + self::STREAM_RANGE_CAP - 1);
			http_response_code(206);
			header("Content-Range: bytes {$start}-{$end}/{$file['size']}");
		}

		header('X-Content-Type-Options: nosniff');
		header('Content-Type: ' . ($inline ? $mimeType : 'application/octet-stream'));
		header('Content-Length: ' . ($end - $start + 1));
		header('Accept-Ranges: bytes');

		$safeName = basename(str_replace('\\', '/', (string) $file['name']));
		$safeName = preg_replace('/[\x00-\x1f\x7f"\\\\]/', '_', $safeName) ?: 'download';
		$safeName = preg_replace('/[^\x20-\x7e]/', '_', $safeName) ?: 'download';
		$disposition = $inline ? 'inline' : 'attachment';
		header(
			"Content-Disposition: {$disposition}; filename=\"{$safeName}\"; filename*=UTF-8''"
			. rawurlencode((string) $file['name'])
		);
		if ($inline) {
			header("Content-Security-Policy: sandbox; default-src 'none'; img-src data: blob:; media-src blob:; style-src 'unsafe-inline'");
		}
		return [$start, $end - $start + 1];
	}

	public static function streamInline(string $id, bool $embed, bool $passwordAuthorized = false): void
	{
		$file = FileAccess::getFile($id);

		if (!$file || !file_exists($file['path'])) {
			self::refuseStream(404, 'File not found');
		}
		$range = FileAccess::parseByteRange($_SERVER['HTTP_RANGE'] ?? null, (int) $file['size']);
		if ($range['status'] === 416) {
			http_response_code(416);
			header('Accept-Ranges: bytes');
			header('Content-Range: bytes */' . (int) $file['size']);
			header('Content-Length: 0');
			exit;
		}

		$authorization = FileAccess::authorizeFileRead($id, $embed, $passwordAuthorized);
		if (!$authorization['allowed']) {
			self::refuseStream($authorization['status'], $authorization['message']);
		}
		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
			self::sendFileHeaders($file, $range);
			return;
		}
		if ($embed && self::browserHasEmbed((string) ($file['storageSha256'] ?? ''))) {
			http_response_code(304);
			exit;
		}

		$ip = getClientIP();

		$user = getCurrentUser();
		$userId = $user ? (int) ($user['id'] ?? 0) : 0;
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}

		$plannedLength = $range['status'] === 206
			? min($range['end'], $range['start'] + self::STREAM_RANGE_CAP - 1) - $range['start'] + 1
			: (int) $file['size'];
		$small = $plannedLength <= ($embed ? self::SMALL_EMBED_BYTES : self::SMALL_STREAM_BYTES);
		$mimeType = (string) $file['previewMime'];
		if ($mimeType !== '' && PreviewAddress::on() && (!$small || PreviewAddress::isMedia($mimeType))) {
			if ($embed) {
				self::countEmbed($id);
			} else {
				header('Cache-Control: no-store');
			}
			$address = PreviewAddress::of($id, $mimeType, $embed ? 'embed' : 'preview', $userId, $ip, FileRepository::passwordHash($id));
			header('Location: ' . $address, true, 302);
			exit;
		}

		$limits = self::streamLimits();
		$slot = self::acquireStreamSlot($ip, $small);
		if (!$slot['ok']) {
			self::refuseStream($slot['status'], 'Too many files are being streamed right now. Try again in a moment.', $small ? 2 : 5);
		}
		$slotLocks = $slot['locks'];
		$group = FileAccess::downloaderGroup($userId ?: null);
		$rate = $small ? 0 : max(0, (int) ($group['limit_download'] ?? 0));

		$quota = TransferQuotaRepository::reserve(
			$userId ?: null,
			$ip,
			$group,
			min($plannedLength, self::QUOTA_STEP_BYTES)
		);
		if ($quota === null) {
			self::releaseStreamSlot($slotLocks);
			self::refuseStream(429, 'Transfer allowance exceeded for the current period.');
		}
		$progress = 0;
		$allowChunk = null;
		if ($quota !== []) {
			$allowChunk = static function (int $sent, int $next) use (&$quota, &$progress, $plannedLength): bool {
				$progress = $sent;
				$needed = $sent + $next - (int) $quota['reserved_bytes'];
				if ($needed <= 0) {
					return true;
				}
				$step = max($needed, min(self::QUOTA_STEP_BYTES, $plannedLength - (int) $quota['reserved_bytes']));
				return TransferQuotaRepository::extend($quota, $step);
			};
		}

		$activeId = $embed ? Database::addActiveDownload($ip, $id) : null;
		$settled = false;
		$settle = static function (int $sent) use (&$settled, &$quota, $activeId, $slotLocks): void {
			if ($settled) {
				return;
			}
			$settled = true;
			if ($quota !== []) {
				TransferQuotaRepository::commit($quota, $sent);
			}
			if ($activeId) {
				Database::removeActiveDownload($activeId);
			}
			self::releaseStreamSlot($slotLocks);
		};
		register_shutdown_function(static function () use ($settle, &$progress): void {
			$settle($progress);
		});
		if (function_exists('set_time_limit')) {
			@set_time_limit($limits['maxSeconds'] + 30);
		}

		$sent = 0;
		try {
			if ($embed) {
				self::countEmbed($id);
			}

			[$start, $length] = self::sendFileHeaders($file, $range);

			$handle = fopen($file['path'], 'rb');
			if ($handle !== false) {
				if ($start > 0) {
					fseek($handle, $start);
				}
				$sent = self::pumpBytes(
					$handle,
					$length,
					$rate,
					$activeId,
					microtime(true) + $limits['maxSeconds'],
					$allowChunk
				);
				fclose($handle);
			}
		} finally {
			$settle($sent);
		}
		exit;
	}

	public static function embedCacheMinutes(): int
	{
		return max(0, min(1440, (int) Database::getSetting('embed_cache_minutes', 10)));
	}

	private static function browserHasEmbed(string $checksum): bool
	{
		$minutes = self::embedCacheMinutes();
		if ($minutes === 0 || $checksum === '') {
			header('Cache-Control: no-store');
			return false;
		}
		$tag = '"' . $checksum . '"';
		header('Cache-Control: private, max-age=' . $minutes * 60);
		header('ETag: ' . $tag);
		$known = array_map('trim', explode(',', str_replace('W/', '', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))));
		return in_array($tag, $known, true);
	}

	private const STREAM_CHUNK = 65536;
	private const STREAM_HEARTBEAT_SECONDS = 5;
	public const STREAM_RANGE_CAP = 8388608;
	public const SMALL_STREAM_BYTES = 1048576;
	private const SMALL_EMBED_BYTES = 8388608;
	private const STREAM_WAITERS = 2;
	public const QUOTA_STEP_BYTES = 8388608;

	/**
	 * Slots are named locks: the database frees them when the PHP worker's connection ends.
	 * @return array{ok: bool, locks: list<string>, status: int}
	 */
	public static function acquireStreamSlot(string $ip, bool $small = false): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['ok' => false, 'locks' => [], 'status' => 503];
		}
		$limits = self::streamLimits();
		$site = 'fh:ps:' . substr(sha1((defined('DB_NAME') ? DB_NAME : '') . ':' . Database::table('files')), 0, 12);
		$base = $site . ($small ? ':s' : '');
		try {
			$perIp = self::takeNamedSlot(
				$pdo,
				$base . ':i:' . substr(sha1(filehostThrottleKey($ip)), 0, 16) . ':',
				$small ? $limits['smallPerIp'] : $limits['perIp']
			);
			if ($perIp === null) {
				return ['ok' => false, 'locks' => [], 'status' => 429];
			}
			$slots = $small ? $limits['smallGlobal'] : $limits['global'];
			$global = self::takeNamedSlot($pdo, $base . ':g:', $slots)
				?? self::waitForSlot($pdo, $site . ':w:', $base . ':g:', $slots, $limits['wait']);
			if ($global === null) {
				self::releaseStreamSlot([$perIp]);
				return ['ok' => false, 'locks' => [], 'status' => 429];
			}
		} catch (PDOException $e) {
			return ['ok' => false, 'locks' => [], 'status' => 503];
		}
		return ['ok' => true, 'locks' => [$perIp, $global], 'status' => 200];
	}

	private static function waitForSlot(PDO $pdo, string $queue, string $prefix, int $slots, int $seconds): ?string
	{
		$place = $seconds > 0 ? self::takeNamedSlot($pdo, $queue, self::STREAM_WAITERS) : null;
		if ($place === null) {
			return null;
		}
		$until = microtime(true) + $seconds;
		do {
			usleep(100000);
			$slot = self::takeNamedSlot($pdo, $prefix, $slots);
		} while ($slot === null && microtime(true) < $until);
		self::releaseStreamSlot([$place]);
		return $slot;
	}

	private static function takeNamedSlot(PDO $pdo, string $prefix, int $slots): ?string
	{
		$stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
		for ($i = 1; $i <= $slots; $i++) {
			$stmt->execute([$prefix . $i]);
			if ((int) $stmt->fetchColumn() === 1) {
				return $prefix . $i;
			}
		}
		return null;
	}

	/** @param list<string> $locks */
	public static function releaseStreamSlot(array $locks): void
	{
		$pdo = Database::getInstance();
		if (!$pdo || $locks === []) {
			return;
		}
		try {
			$stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
			foreach ($locks as $lock) {
				$stmt->execute([$lock]);
			}
		} catch (PDOException $e) {
		}
	}

	/**
	 * @param resource $handle
	 * @param (callable(int, int): bool)|null $allowChunk
	 */
	public static function pumpBytes(
		$handle,
		int $length,
		int $rate,
		?int $activeId,
		float $deadline,
		?callable $allowChunk = null
	): int {
		$chunk = $rate > 0 ? max(4096, min(self::STREAM_CHUNK, intdiv($rate, 4))) : self::STREAM_CHUNK;
		$started = microtime(true);
		$lastBeat = $started;
		$sent = 0;
		$remaining = $length;
		while ($remaining > 0 && !feof($handle)) {
			if (connection_aborted() || microtime(true) > $deadline) {
				break;
			}
			if ($activeId !== null && microtime(true) - $lastBeat >= self::STREAM_HEARTBEAT_SECONDS) {
				if (!ActiveDownloadRepository::heartbeat($activeId)) {
					break;
				}
				$lastBeat = microtime(true);
			}
			$next = min($chunk, $remaining);
			if ($allowChunk !== null && !$allowChunk($sent, $next)) {
				break;
			}
			$data = fread($handle, $next);
			if ($data === false || $data === '') {
				break;
			}
			echo $data;
			flush();
			$sent += strlen($data);
			$remaining -= strlen($data);
			if ($rate > 0) {
				$wait = ($started + $sent / $rate) - microtime(true);
				if ($wait > 0) {
					usleep((int) min(1000000, $wait * 1000000));
				}
			}
		}
		return $sent;
	}
}
