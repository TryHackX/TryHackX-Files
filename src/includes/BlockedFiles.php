<?php

require_once __DIR__ . '/StorageManifest.php';

final class BlockedFiles
{
	private const LEARNED_AT_ONCE = 1000;
	private const LEARNING_SECONDS = 20;

	private static function table(): string
	{
		return Database::table('blocked_hashes');
	}

	public static function isChecksum(string $sum): bool
	{
		return preg_match('/\A[a-f0-9]{64}\z/D', $sum) === 1;
	}

	public static function checksumOf(string $fileId): string
	{
		$pdo = Database::getInstance();
		if (!$pdo || !FileAccess::isValidFileId($fileId)) {
			return '';
		}
		$stmt = $pdo->prepare('SELECT `id`, `original_name`, `size`, `sha256` FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$stmt->execute([$fileId]);
		$file = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$file) {
			return '';
		}
		return self::isChecksum((string) $file['sha256']) ? (string) $file['sha256'] : self::learn($pdo, $file);
	}

	/** @param array<string, mixed> $file */
	private static function learn(PDO $pdo, array $file): string
	{
		$stored = StorageManifest::resolve(UPLOADS_DIR, (string) $file['id'], (string) $file['original_name'], (int) $file['size']);
		$sum = $stored['sha256'] ?? '';
		$pdo->prepare('UPDATE `' . Database::table('files') . '` SET `sha256` = ? WHERE `id` = ?')->execute([$sum, $file['id']]);
		return $sum;
	}

	public static function learnChecksums(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$files = $pdo->query(
			'SELECT `id`, `original_name`, `size` FROM `' . Database::table('files') . '`
			 WHERE `sha256` IS NULL ORDER BY `uploaded_at` DESC LIMIT ' . self::LEARNED_AT_ONCE
		)->fetchAll(PDO::FETCH_ASSOC);
		$until = microtime(true) + self::LEARNING_SECONDS;
		$learned = 0;
		foreach ($files as $file) {
			if (microtime(true) > $until) {
				break;
			}
			self::learn($pdo, $file);
			$learned++;
		}
		return $learned;
	}

	/** @return list<string> */
	public static function copiesOf(string $sum, string $except = ''): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || !self::isChecksum($sum)) {
			return [];
		}
		$stmt = $pdo->prepare('SELECT `id` FROM `' . Database::table('files') . '` WHERE `sha256` = ? AND `id` <> ? ORDER BY `uploaded_at`');
		$stmt->execute([$sum, $except]);
		return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
	}

	public static function has(string $sum): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || !self::isChecksum($sum)) {
			return false;
		}
		$stmt = $pdo->prepare('SELECT 1 FROM `' . self::table() . '` WHERE `sha256` = ?');
		$stmt->execute([$sum]);
		return (bool) $stmt->fetchColumn();
	}

	public static function block(string $sum, string $name, int $size, int $staffId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || !self::isChecksum($sum)) {
			return false;
		}
		$pdo->prepare(
			'INSERT IGNORE INTO `' . self::table() . '` (`sha256`, `file_name`, `size`, `blocked_by`, `created_at`) VALUES (?, ?, ?, ?, ?)'
		)->execute([$sum, mb_substr($name, 0, 255), max(0, $size), $staffId > 0 ? $staffId : null, time()]);
		return true;
	}

	/** @return array<string, mixed>|null */
	public static function unblock(string $sum): ?array
	{
		$entry = self::find($sum);
		if ($entry !== null) {
			Database::getInstance()->prepare('DELETE FROM `' . self::table() . '` WHERE `sha256` = ?')->execute([$sum]);
		}
		return $entry;
	}

	/** @return array<string, mixed>|null */
	public static function find(string $sum): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || !self::isChecksum($sum)) {
			return null;
		}
		$stmt = $pdo->prepare('SELECT * FROM `' . self::table() . '` WHERE `sha256` = ?');
		$stmt->execute([$sum]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
	}

	/** @return array{rows: list<array<string, mixed>>, total: int} */
	public static function page(string $search, int $page, int $perPage): array
	{
		$users = Database::table('users');
		$like = Database::likeContains($search);
		$where = $search === '' ? '1 = 1' : "(b.`file_name` LIKE ? ESCAPE '!' OR b.`sha256` LIKE ? ESCAPE '!')";
		$params = $search === '' ? [] : [$like, $like];
		$offset = (max(1, $page) - 1) * $perPage;
		try {
			$pdo = Database::getInstance() ?? throw new RuntimeException('no connection');
			$count = $pdo->prepare('SELECT COUNT(*) FROM `' . self::table() . "` b WHERE {$where}");
			$count->execute($params);
			$rows = $pdo->prepare(
				'SELECT b.*, s.`username` AS `blocked_name`, l.`username` AS `last_name`,
				        (SELECT COUNT(*) FROM `' . Database::table('files') . '` f WHERE f.`sha256` = b.`sha256`) AS `copies`
				 FROM `' . self::table() . "` b LEFT JOIN `{$users}` s ON s.`id` = b.`blocked_by` LEFT JOIN `{$users}` l ON l.`id` = b.`last_user_id`
				 WHERE {$where} ORDER BY b.`created_at` DESC, b.`sha256` LIMIT {$perPage} OFFSET {$offset}"
			);
			$rows->execute($params);
			return ['rows' => $rows->fetchAll(PDO::FETCH_ASSOC), 'total' => (int) $count->fetchColumn()];
		} catch (Throwable $e) {
			throw Database::unavailable('The list of blocked files', $e);
		}
	}

	public static function announceAttempts(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$rows = $pdo->query(
			'SELECT `sha256`, `file_name`, `attempts`, `announced` FROM `' . self::table() . '` WHERE `attempts` > `announced`'
		)->fetchAll(PDO::FETCH_ASSOC);
		$told = $pdo->prepare('UPDATE `' . self::table() . '` SET `announced` = ? WHERE `sha256` = ?');
		foreach ($rows as $row) {
			$told->execute([$row['attempts'], $row['sha256']]);
			Notifications::tellStaff('file.blocked', [
				'subject' => (string) $row['file_name'],
				'group' => 'file.blocked:' . substr((string) $row['sha256'], 0, 32),
				'by' => (int) $row['attempts'] - (int) $row['announced'],
				'link' => filehostUrl('/panel.php?tab=moderate&mstab=blocked'),
			]);
		}
		return count($rows);
	}

	public static function forgetAddresses(int $days): int
	{
		$stmt = Database::getInstance()?->prepare(
			'UPDATE `' . self::table() . '` SET `last_ip` = NULL WHERE `last_ip` IS NOT NULL AND `last_attempt_at` < ?'
		);
		$stmt?->execute([time() - $days * 86400]);
		return $stmt?->rowCount() ?? 0;
	}

	public static function forgetUser(PDO $pdo, int $userId): void
	{
		$pdo->prepare('UPDATE `' . self::table() . '` SET `last_user_id` = NULL, `last_ip` = NULL WHERE `last_user_id` = ?')->execute([$userId]);
	}
}
