<?php

final class TokenRepository
{

	public static function createUpload(string $ip, ?int $userId = null, ?string $dropBox = null): ?string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}

		$table = Database::table('upload_tokens');
		$token = bin2hex(random_bytes(32));

		try {
			$stmt = $pdo->prepare("INSERT INTO `{$table}` (`token`, `ip_address`, `user_id`, `created_at`, `files_count`, `drop_box_id`) VALUES (?, ?, ?, ?, 0, ?)");
			$stmt->execute([$token, $ip, $userId, time(), $dropBox]);
			return $token;
		} catch (PDOException $e) {
			error_log("Failed to create upload token: " . $e->getMessage());
			return null;
		}
	}

	public static function verifyUpload(string $token, string $ip): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}

		try {
			return self::liveUpload($pdo, $token, $ip) !== null;
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @return array<string, mixed>|null */
	private static function liveUpload(PDO $pdo, string $token, string $ip): ?array
	{
		$stmt = $pdo->prepare(
			'SELECT * FROM `' . Database::table('upload_tokens') . '` WHERE `token` = ? AND `created_at` > ?'
		);
		$stmt->execute([$token, time() - self::uploadLifetime()]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row && filehostThrottleKey((string) $row['ip_address']) === filehostThrottleKey($ip) ? $row : null;
	}

	private static function uploadLifetime(): int
	{
		return max(1, (int) Database::getSetting('recaptcha_token_lifetime', 120)) * 60;
	}

	public static function deleteUpload(string $token): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}

		$table = Database::table('upload_tokens');
		try {
			$stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE `token` = ?");
			return $stmt->execute([$token]);
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @return array{token:string,expires_at:int}|null */
	public static function handOverOnLogin(string $token, int $userId, string $ip): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $token === '' || $userId < 1) {
			return null;
		}
		$table = Database::table('upload_tokens');
		$lifetime = self::uploadLifetime();
		try {
			$row = self::liveUpload($pdo, $token, $ip);
			if (!$row) {
				return null;
			}
			$owner = $row['user_id'] === null ? null : (int) $row['user_id'];
			if ($owner === $userId) {
				return null;
			}
			if ($owner === null) {
				$claim = $pdo->prepare(
					"UPDATE `{$table}` SET `user_id` = ? WHERE `token` = ? AND `user_id` IS NULL"
				);
				$claim->execute([$userId, $token]);
				if ($claim->rowCount() > 0) {
					return null;
				}
			}
			$fresh = bin2hex(random_bytes(32));
			$pdo->prepare(
				"INSERT INTO `{$table}` (`token`, `ip_address`, `user_id`, `created_at`, `files_count`)
				 VALUES (?, ?, ?, ?, ?)"
			)->execute([$fresh, $ip, $userId, (int) $row['created_at'], (int) $row['files_count']]);
			return ['token' => $fresh, 'expires_at' => (int) $row['created_at'] + $lifetime];
		} catch (Throwable $e) {
			error_log('Upload token could not be handed over: ' . $e->getMessage());
			return null;
		}
	}

	public static function forgetForUser(string $token, int $userId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $token === '' || $userId < 1) {
			return false;
		}
		try {
			$stmt = $pdo->prepare(
				"DELETE FROM `" . Database::table('upload_tokens') . "` WHERE `token` = ? AND `user_id` = ?"
			);
			$stmt->execute([$token, $userId]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function uploadInfo(string $token, string $ip, int $size = 0): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}

		try {
			$row = self::liveUpload($pdo, $token, $ip);
			if (!$row) {
				return null;
			}
			$owner = !empty($row['user_id']) ? (int) $row['user_id'] : null;
			$maxFiles = GroupRepository::filesPerSession($owner);
			$box = $row['drop_box_id'] === null ? null : DropBoxes::find((string) $row['drop_box_id']);
			if ($row['drop_box_id'] !== null && $box === null) {
				return null;
			}
			$refused = $size > 0 ? UploadRefusal::find($owner, $size, $ip, $maxFiles, (int) $row['files_count']) : null;
			return [
				'max_size' => min(UploadRefusal::maxSize($owner), $box === null ? PHP_INT_MAX : (int) $box['max_bytes']),
				'refused' => $size > 0 && $box !== null ? DropBoxes::refusal($box, $size) ?? $refused : $refused,
				'valid' => true,
				'files_uploaded' => (int) ($row['files_count'] ?? 0),
				'files_limit' => $maxFiles,
				'files_remaining' => $maxFiles > 0 ? max(0, $maxFiles - (int) ($row['files_count'] ?? 0)) : -1,
				'expires_at' => (int) $row['created_at'] + self::uploadLifetime(),
			];
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function createDownload(string $fileId, string $ip, ?int $userId = null): ?string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}

		$table = Database::table('download_tokens');
		$token = bin2hex(random_bytes(32));

		try {
			$stmt = $pdo->prepare("INSERT INTO `{$table}` (`token`, `file_id`, `ip_address`, `user_id`, `created_at`, `used`) VALUES (?, ?, ?, ?, ?, 0)");
			$stmt->execute([$token, $fileId, $ip, $userId, time()]);
			return $token;
		} catch (PDOException $e) {
			return null;
		}
	}
}
