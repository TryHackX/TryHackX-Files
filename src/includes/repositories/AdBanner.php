<?php

final class AdBanner
{
	private const MAX_PIXELS = 40_000_000;

	public static function queueDeletion(PDO $pdo, string $filename): void
	{
		if (preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp|gif)\z/D', $filename) !== 1) {
			return;
		}
		$pdo->prepare(
			"INSERT INTO `" . Database::table('ad_file_deletion_queue') . "`
			 (`filename`, `attempts`, `next_attempt_at`, `last_error`, `created_at`)
			 VALUES (?, 0, 0, NULL, ?)
			 ON DUPLICATE KEY UPDATE
			  `next_attempt_at` = LEAST(`next_attempt_at`, VALUES(`next_attempt_at`))"
		)->execute([$filename, time()]);
	}

	public static function dir(): string
	{
		return (defined('DATA_DIR') ? DATA_DIR : dirname(__DIR__, 3) . '/data') . '/ads';
	}

	/** @param array<string, mixed> $ad */
	private static function key(array $ad): string
	{
		return (int) $ad['id'] . ':' . $ad['image_path'];
	}

	/** @param array<string, mixed> $ad */
	public static function signatureValid(array $ad, string $signature): bool
	{
		return Crypto::verify('ad-banner', self::key($ad), $signature);
	}

	/** @param array<string, mixed> $ad */
	public static function url(array $ad): string
	{
		return APP_URL . '/api.php?action=ad_banner&id=' . (int) $ad['id']
			. '&v=' . substr((string) $ad['image_path'], 0, 12)
			. '&sig=' . Crypto::sign('ad-banner', self::key($ad));
	}

	/**
	 * @param array<string, mixed> $ad
	 * @return array{0: int, 1: int}|null
	 */
	public static function dimensions(array $ad): ?array
	{
		$name = (string) ($ad['image_path'] ?? '');
		$info = $name !== '' && basename($name) === $name ? @getimagesize(self::dir() . '/' . $name) : false;
		return $info !== false && $info[0] > 0 && $info[1] > 0 ? [$info[0], $info[1]] : null;
	}

	public static function maxBytes(): int
	{
		$configured = max(64, (int) Database::getSetting('ads_max_banner_kb', 5120)) * 1024;
		$php = self::iniBytes((string) ini_get('upload_max_filesize'));
		return $php > 0 ? min($configured, $php) : $configured;
	}

	private static function iniBytes(string $value): int
	{
		$value = trim($value);
		if ($value === '' || $value === '-1') {
			return 0;
		}
		$unit = strtolower(substr($value, -1));
		$number = (float) $value;
		return (int) round($number * match ($unit) {
			'g' => 1024 ** 3,
			'm' => 1024 ** 2,
			'k' => 1024,
			default => 1,
		});
	}

	/** @return array{success: bool, error?: string, path?: string, mime?: string} */
	public static function save(int $adId, array $file): array
	{
		$ad = AdRepository::get($adId);
		if (!$ad) {
			return ['success' => false, 'error' => 'not_found'];
		}
		if (in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
			return ['success' => false, 'error' => 'too_large'];
		}
		if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
			return ['success' => false, 'error' => 'upload'];
		}
		$actualSize = @filesize((string) $file['tmp_name']);
		if ($actualSize === false || $actualSize < 1 || $actualSize > self::maxBytes()) {
			return ['success' => false, 'error' => 'too_large'];
		}
		$info = @getimagesize($file['tmp_name']);
		$types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
		if ($info === false || !isset($types[$info[2]])) {
			return ['success' => false, 'error' => 'not_image'];
		}
		$width = (int) ($info[0] ?? 0);
		$height = (int) ($info[1] ?? 0);
		$pixels = $width * $height;
		$maxPixels = max(1_000_000, min(
			100_000_000,
			self::MAX_PIXELS
		));
		if ($width < 1 || $height < 1 || $width > 16384 || $height > 16384 || $pixels > $maxPixels) {
			return ['success' => false, 'error' => 'dimensions'];
		}

		[$targetWidth, $targetHeight] = AdRenderer::zoneDims((string) $ad['zone']);
		$willDecode = $info[2] !== IMAGETYPE_GIF
			&& $width >= $targetWidth && $height >= $targetHeight
			&& ($width !== $targetWidth || $height !== $targetHeight);
		if ($willDecode) {
			$estimatedBytes = ($pixels * 5) + (max(1, $targetWidth * $targetHeight) * 5)
				+ (int) $actualSize;
			$memoryLimit = self::iniBytes((string) ini_get('memory_limit'));
			if ($estimatedBytes > 256 * 1024 * 1024
				|| ($memoryLimit > 0
					&& memory_get_usage(true) + $estimatedBytes
						> max(0, $memoryLimit - 16 * 1024 * 1024))) {
				return ['success' => false, 'error' => 'dimensions'];
			}
		}
		$dir = self::dir();
		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			return ['success' => false, 'error' => 'storage'];
		}
		$name = bin2hex(random_bytes(16)) . '.' . $types[$info[2]];
		$dest = $dir . '/' . $name;
		$moved = is_uploaded_file($file['tmp_name'])
			? move_uploaded_file($file['tmp_name'], $dest)
			: @rename($file['tmp_name'], $dest);
		if (!$moved) {
			return ['success' => false, 'error' => 'storage'];
		}
		self::cropToZone($dest, $info[2], (string) $ad['zone']);
		$mime = $info['mime'] ?? 'application/octet-stream';
		$pdo = Database::getInstance();
		try {
			$pdo->prepare("UPDATE `" . Database::table('ads') . "`
				SET `image_path` = ?, `image_mime` = ?, `image_url` = '', `banner_inherited` = 0, `updated_at` = ? WHERE `id` = ?")
				->execute([$name, $mime, time(), $adId]);
		} catch (PDOException $e) {
			@unlink($dest);
			return ['success' => false, 'error' => 'db'];
		}
		self::deleteFile($ad['image_path'] ?? null);
		if (empty($ad['parent_ad_id'])) {
			self::copyToChildren($adId, true);
		}
		return ['success' => true, 'path' => $name, 'mime' => $mime];
	}

	private static function cropToZone(string $path, int $imageType, string $zone): void
	{
		if ($imageType === IMAGETYPE_GIF || !function_exists('imagecreatefromjpeg')) {
			return;
		}
		[$tw, $th] = AdRenderer::zoneDims($zone);
		if ($tw <= 0 || $th <= 0) {
			return;
		}
		[$sw, $sh] = @getimagesize($path) ?: [0, 0];
		if ($sw < $tw || $sh < $th || ($sw === $tw && $sh === $th)) {
			return;
		}
		$src = match ($imageType) {
			IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
			IMAGETYPE_PNG => @imagecreatefrompng($path),
			IMAGETYPE_WEBP => @imagecreatefromwebp($path),
			default => false,
		};
		if (!$src) {
			return;
		}
		$scale = max($tw / $sw, $th / $sh);
		$cw = (int) round($tw / $scale);
		$ch = (int) round($th / $scale);
		$sx = (int) max(0, ($sw - $cw) / 2);
		$sy = (int) max(0, ($sh - $ch) / 2);
		$dst = imagecreatetruecolor($tw, $th);
		if ($imageType === IMAGETYPE_PNG || $imageType === IMAGETYPE_WEBP) {
			imagealphablending($dst, false);
			imagesavealpha($dst, true);
		}
		imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $tw, $th, $cw, $ch);
		match ($imageType) {
			IMAGETYPE_JPEG => @imagejpeg($dst, $path, 88),
			IMAGETYPE_PNG => @imagepng($dst, $path),
			IMAGETYPE_WEBP => @imagewebp($dst, $path, 88),
		};
		unset($src, $dst);
	}

	public static function copyToChildren(int $primaryId, bool $replace = false): void
	{
		$pdo = Database::getInstance();
		$primary = AdRepository::get($primaryId);
		if (!$pdo || !$primary || empty($primary['image_path'])) {
			return;
		}
		$src = self::dir() . '/' . $primary['image_path'];
		if (!is_file($src)) {
			return;
		}
		$ext = pathinfo((string) $primary['image_path'], PATHINFO_EXTENSION);
		$types = ['jpg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF];
		foreach (AdRepository::childrenOf($primaryId) as $child) {
			$old = (string) ($child['image_path'] ?? '');
			if ($old !== '' && (!$replace || empty($child['banner_inherited']))) {
				continue;
			}
			$name = bin2hex(random_bytes(16)) . '.' . $ext;
			$dest = self::dir() . '/' . $name;
			try {
				if (!@copy($src, $dest)) {
					continue;
				}
				self::cropToZone($dest, $types[$ext] ?? IMAGETYPE_JPEG, (string) $child['zone']);
				$pdo->prepare("UPDATE `" . Database::table('ads') . "`
					SET `image_path` = ?, `image_mime` = ?, `banner_inherited` = 1, `updated_at` = ? WHERE `id` = ?")
					->execute([$name, (string) $primary['image_mime'], time(), (int) $child['id']]);
				self::queueDeletion($pdo, $old);
			} catch (Throwable $e) {
				@unlink($dest);
				error_log('Banner copy for ad #' . $child['id'] . ' failed: ' . $e->getMessage());
			}
		}
	}

	public static function drop(int $adId): void
	{
		$pdo = Database::getInstance();
		$ad = AdRepository::get($adId);
		if (!$pdo || !$ad || empty($ad['image_path'])) {
			return;
		}
		$pdo->prepare("UPDATE `" . Database::table('ads') . "` SET `image_path` = NULL, `image_mime` = NULL WHERE `id` = ?")
			->execute([$adId]);
		self::deleteFile((string) $ad['image_path']);
	}

	public static function deleteFile(?string $name): void
	{
		if ($name === null || $name === '' || !preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', $name)) {
			return;
		}
		@unlink(self::dir() . '/' . $name);
	}

	public static function processDeletionQueue(int $limit = 100): array
	{
		$result = ['processed' => 0, 'deleted' => 0, 'failed' => 0];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $result;
		}
		$limit = max(1, min(500, $limit));
		$lockName = 'fh:ad-delete:' . sha1(
			(defined('DB_NAME') ? DB_NAME : '') . ':' . Database::table('ad_file_deletion_queue')
		);
		try {
			$lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
			$lock->execute([$lockName]);
			if ((int) $lock->fetchColumn() !== 1) {
				return $result;
			}
			$table = Database::table('ad_file_deletion_queue');
			$stmt = $pdo->prepare(
				"SELECT `filename`, `attempts` FROM `{$table}`
				 WHERE `next_attempt_at` <= ? ORDER BY `created_at` LIMIT {$limit}"
			);
			$stmt->execute([time()]);
			$remove = $pdo->prepare("DELETE FROM `{$table}` WHERE `filename` = ?");
			$retry = $pdo->prepare(
				"UPDATE `{$table}` SET `attempts` = `attempts` + 1,
				 `next_attempt_at` = ?, `last_error` = ? WHERE `filename` = ?"
			);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $job) {
				$name = (string) $job['filename'];
				$result['processed']++;
				$path = self::dir() . '/' . $name;
				$ok = preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp|gif)\z/D', $name) === 1
					&& (!file_exists($path) || (is_file($path) && @unlink($path)));
				if ($ok) {
					$remove->execute([$name]);
					$result['deleted']++;
				} else {
					$attempt = (int) $job['attempts'] + 1;
					$retry->execute([
						time() + min(86400, 30 * (2 ** min(11, $attempt - 1))),
						'Banner file could not be removed.',
						$name,
					]);
					$result['failed']++;
				}
			}
		} catch (Throwable $e) {
			error_log('Ad banner deletion worker failed: ' . $e->getMessage());
			$result['failed']++;
		} finally {
			try {
				$release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
				$release->execute([$lockName]);
			} catch (Throwable $e) {
			}
		}
		return $result;
	}
}
