<?php

final class ApiKeyRepository
{
	public const SCOPES = ['upload', 'read', 'edit', 'delete'];

	/** @param list<string>|null $scopes */
	public static function create(int $userId, string $keyHash, string $prefix, string $label, ?array $scopes = null, ?int $expiresAt = null): int|false
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('api_keys');
		try {
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}` (`user_id`, `key_hash`, `key_prefix`, `label`, `created_at`, `scopes`, `expires_at`) VALUES (?, ?, ?, ?, ?, ?, ?)"
			);
			$stmt->execute([$userId, $keyHash, $prefix, $label, time(), $scopes === null ? null : implode(',', $scopes), $expiresAt]);
			return (int) $pdo->lastInsertId();
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function forUser(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$table = Database::table('api_keys');
		try {
			$stmt = $pdo->prepare("SELECT `id`, `key_prefix`, `label`, `created_at`, `last_used_at`, `scopes`, `expires_at` FROM `{$table}` WHERE `user_id` = ? ORDER BY `created_at` DESC");
			$stmt->execute([$userId]);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function countForUser(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('api_keys');
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `user_id` = ?");
			$stmt->execute([$userId]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function revoke(int $id, int $userId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('api_keys');
		try {
			$stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE `id` = ? AND `user_id` = ?");
			$stmt->execute([$id, $userId]);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function resolve(string $raw): ?int
	{
		return self::resolveIdentity($raw)['user_id'] ?? null;
	}

	/** @return array{id: int, user_id: int, scopes: list<string>, expires_at: int}|null */
	public static function resolveIdentity(string $raw): ?array
	{
		$hash = self::hashOf($raw);
		if ($hash === '') {
			return null;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('api_keys');
		$users = Database::table('users');
		try {
			$now = time();
			$stmt = $pdo->prepare(
				"SELECT k.`id`, k.`user_id`, k.`scopes`, k.`expires_at`
				 FROM `{$table}` k
				 INNER JOIN `{$users}` u ON u.`id` = k.`user_id`
				 WHERE k.`key_hash` = ? AND u.`is_active` = 1 AND (k.`expires_at` IS NULL OR k.`expires_at` > ?)"
			);
			$stmt->execute([$hash, $now]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				return null;
			}
			$upd = $pdo->prepare(
				"UPDATE `{$table}` SET `last_used_at` = ?
				 WHERE `id` = ? AND (`last_used_at` IS NULL OR `last_used_at` < ?)"
			);
			$upd->execute([$now, (int) $row['id'], $now - 60]);
			return [
				'id' => (int) $row['id'],
				'user_id' => (int) $row['user_id'],
				'scopes' => self::scopes($row['scopes']) ?? self::SCOPES,
				'expires_at' => (int) $row['expires_at'],
			];
		} catch (PDOException $e) {
			throw Database::unavailable('An API key', $e);
		}
	}
	/** @return list<string>|null */
	public static function scopes(?string $stored): ?array
	{
		return $stored === null ? null : array_values(array_intersect(self::SCOPES, explode(',', $stored)));
	}

	private static function hashOf(string $raw): string
	{
		$key = trim($raw);
		if (stripos($key, 'bearer ') === 0) {
			$key = trim(substr($key, 7));
		}
		return $key === '' ? '' : hash('sha256', $key);
	}

	public static function hasExpired(string $raw): bool
	{
		$stmt = Database::getInstance()->prepare('SELECT 1 FROM `' . Database::table('api_keys') . '` WHERE `key_hash` = ? AND `expires_at` <= ?');
		$stmt->execute([self::hashOf($raw), time()]);
		return $stmt->fetchColumn() !== false;
	}
}
