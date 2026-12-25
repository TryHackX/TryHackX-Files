<?php

final class FileRepository
{
	/** @param array<string, mixed> $changes */
	public static function setOptions(string $fileId, ?int $ownerId, array $changes): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('files');
		$changes = array_intersect_key($changes, array_flip(CollectionRepository::SHARING_COLUMNS));
		$where = '`id` = ?' . ($ownerId !== null ? ' AND `user_id` = ?' : '');
		$target = $ownerId !== null ? [$fileId, $ownerId] : [$fileId];
		try {
			if ($changes !== []) {
				$sets = implode(', ', array_map(static fn(string $column): string => "`{$column}` = ?", array_keys($changes)));
				$stmt = $pdo->prepare("UPDATE `{$table}` SET {$sets} WHERE {$where}");
				$stmt->execute([...array_values($changes), ...$target]);
				if ($stmt->rowCount() > 0) {
					return true;
				}
			}
			$check = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE {$where}");
			$check->execute($target);
			return (bool) $check->fetchColumn();
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @param list<string> $ids */
	public static function setPasswordHash(array $ids, ?string $hash): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $ids === []) {
			return false;
		}
		$stmt = $pdo->prepare(
			'UPDATE `' . Database::table('files') . '` SET `password_hash` = ?
			 WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
		);
		return $stmt->execute(array_merge([$hash], array_values($ids)));
	}

	public static function passwordHash(string $id): string
	{
		$pdo = Database::getInstance() ?? throw new RuntimeException('No database connection.');
		$stmt = $pdo->prepare('SELECT `password_hash` FROM `' . Database::table('files') . '` WHERE `id` = ?');
		$stmt->execute([$id]);
		return (string) $stmt->fetchColumn();
	}

	/**
	 * @param list<string> $ids
	 * @return array<string, string>
	 */
	public static function deleteTokens(array $ids): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $ids === []) {
			return [];
		}
		$stmt = $pdo->prepare(
			'SELECT `id`, `delete_token` FROM `' . Database::table('files') . '`
			 WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
		);
		$stmt->execute(array_values($ids));
		return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
	}

	/**
	 * @param list<string> $ids
	 * @return array<string, array{until: int, closed: string}>
	 */
	public static function states(array $ids): array
	{
		$pdo = Database::getInstance() ?? throw new RuntimeException('No database connection.');
		if ($ids === []) {
			return [];
		}
		$found = $pdo->prepare(
			'SELECT f.`id`, f.`uploaded_at`, f.`retention_from`, f.`user_id`, f.`expires_at`, f.`max_downloads`, f.`downloads`,
			        f.`one_time`, f.`consumed_at`, u.`group_id`, u.`group_changed_at`, u.`role`
			 FROM `' . Database::table('files') . '` f LEFT JOIN `' . Database::table('users') . '` u ON u.`id` = f.`user_id`
			 WHERE f.`id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
		);
		$found->execute($ids);
		$rules = Retention::rules();
		$states = [];
		foreach ($found as $row) {
			$ends = array_filter([(int) $row['expires_at'], (int) Retention::dueAt($row, $rules)]);
			$states[(string) $row['id']] = ['until' => $ends === [] ? 0 : min($ends), 'closed' => (string) FileAccess::linkClosedReason($row)];
		}
		return $states;
	}

	public static function sharingState(string $fileId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		try {
			$stmt = $pdo->prepare("SELECT `downloads`, `max_downloads`, `expires_at`,
				`on_limit_action`, `one_time`, `consumed_at`, `password_hash`, `user_id`
				FROM `" . Database::table('files') . "` WHERE `id` = ?");
			$stmt->execute([$fileId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				return ['found' => false];
			}
			$row['found'] = true;
			return $row;
		} catch (PDOException $e) {
			error_log('File sharing-state lookup failed: ' . $e->getMessage());
			return [];
		}
	}

	public static function isProtected(string $fileId): bool
	{
		return self::passwordHash($fileId) !== '';
	}

	/** @return array{files:array,next:?array{uploaded_at:int,id:string}} */
	public static function pageForUser(
		int $userId,
		int $limit,
		?int $beforeUploadedAt = null,
		?string $beforeId = null
	): array {
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['files' => [], 'next' => null];
		}
		$limit = max(1, min(100, $limit));
		$table = Database::table('files');
		$where = '`user_id` = ?';
		$params = [$userId];
		if ($beforeUploadedAt !== null && $beforeId !== null && $beforeId !== '') {
			$where .= ' AND (`uploaded_at` < ? OR (`uploaded_at` = ? AND `id` < ?))';
			array_push($params, $beforeUploadedAt, $beforeUploadedAt, $beforeId);
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT `id`, `original_name`, `mime_type`, `size`, `downloads`, `uploaded_at`,
				        `one_time`, `password_hash`, `expires_at`, `max_downloads`, `on_limit_action`, `sha256`
				 FROM `{$table}` WHERE {$where}
				 ORDER BY `uploaded_at` DESC, `id` DESC LIMIT ?"
			);
			foreach ([...$params, $limit + 1] as $index => $value) {
				$stmt->bindValue(
					$index + 1,
					$value,
					is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
				);
			}
			$stmt->execute();
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			$hasMore = count($rows) > $limit;
			if ($hasMore) {
				array_pop($rows);
			}
			$last = $hasMore ? end($rows) : false;
			return [
				'files' => $rows,
				'next' => $last ? [
					'uploaded_at' => (int) $last['uploaded_at'],
					'id' => (string) $last['id'],
				] : null,
			];
		} catch (PDOException $e) {
			throw Database::unavailable('A page of files', $e);
		}
	}

	public static function oneForUser(int $userId, string $fileId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('files');
		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `id` = ? AND `user_id` = ?");
			$stmt->execute([$fileId, $userId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function statsForUser(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['files_count' => 0, 'total_size' => 0, 'total_downloads' => 0];
		}
		$filesTable = Database::table('files');
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) as count, COALESCE(SUM(size), 0) as size, COALESCE(SUM(downloads), 0) as downloads FROM `{$filesTable}` WHERE `user_id` = ?");
			$stmt->execute([$userId]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return [
				'files_count' => (int) ($row['count'] ?? 0),
				'total_size' => (float) ($row['size'] ?? 0),
				'total_downloads' => (int) ($row['downloads'] ?? 0)
			];
		} catch (PDOException $e) {
			return ['files_count' => 0, 'total_size' => 0, 'total_downloads' => 0];
		}
	}
}
