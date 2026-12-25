<?php

final class UploadPasswords
{
	public const LIFETIME = 86400;

	public static function allowed(string $uploadToken, string $partKey, string $ip): bool
	{
		if ($uploadToken !== '' && Database::verifyUploadToken($uploadToken, $ip)) {
			return true;
		}
		$pdo = Database::getInstance();
		if (!$pdo || preg_match('/\A[0-9a-f]{64}\z/D', $partKey) !== 1) {
			return false;
		}
		$known = $pdo->prepare('SELECT 1 FROM `' . Database::table('upload_parts') . '` WHERE `id` = ?');
		$known->execute([hash('sha256', $partKey)]);
		return $known->fetchColumn() !== false;
	}

	public static function keep(string $hash): ?string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$key = bin2hex(random_bytes(32));
		$pdo->prepare('INSERT INTO `' . Database::table('upload_passwords') . '` (`id`, `password_hash`, `created_at`) VALUES (?, ?, ?)')
			->execute([hash('sha256', $key), $hash, time()]);
		return $key;
	}
}
