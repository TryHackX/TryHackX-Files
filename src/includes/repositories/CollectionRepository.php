<?php

final class CollectionRepository
{
	public const SHARING_COLUMNS = ['password_hash', 'expires_at', 'max_downloads', 'one_time', 'consumed_at', 'on_limit_action'];

	/** @return array{success: bool, added: int} */
	public static function createWithFiles(
		string $id,
		string $name,
		int $userId,
		string $deleteTokenHash,
		array $fileIds,
		?int $fileOwnerId,
		array $options,
		int $minimumFiles = 2
	): array {
		$pdo = Database::getInstance();
		$fileIds = array_values(array_unique(array_map('strval', $fileIds)));
		if (!$pdo || $userId < 1 || count($fileIds) < $minimumFiles || count($fileIds) > self::MAX_MEMBERS) {
			return ['success' => false, 'added' => 0];
		}

		$collections = Database::table('collections');
		$files = Database::table('files');
		$links = Database::table('collection_files');
		$allowedOptions = [
			'password_hash', 'expires_at', 'max_downloads', 'one_time', 'on_limit_action',
		];

		try {
			$pdo->beginTransaction();
			$columns = ['id', 'name', 'user_id', 'delete_token', 'downloads', 'created_at'];
			$values = [$id, $name, $userId, $deleteTokenHash, 0, time()];
			foreach ($allowedOptions as $column) {
				if (array_key_exists($column, $options)) {
					$columns[] = $column;
					$values[] = $options[$column];
				}
			}
			$insertCollection = $pdo->prepare(
				"INSERT INTO `{$collections}` (`" . implode('`,`', $columns) . "`)
				 VALUES (" . implode(',', array_fill(0, count($values), '?')) . ')'
			);
			$insertCollection->execute($values);

			$in = implode(',', array_fill(0, count($fileIds), '?'));
			$params = $fileIds;
			$ownerSql = '';
			if ($fileOwnerId !== null) {
				$ownerSql = ' AND `user_id` = ?';
				$params[] = $fileOwnerId;
			}
			$owned = $pdo->prepare(
				"SELECT `id`, `password_hash` FROM `{$files}` WHERE `id` IN ({$in}){$ownerSql} FOR UPDATE"
			);
			$owned->execute($params);
			$eligible = $owned->fetchAll(PDO::FETCH_KEY_PAIR);
			$ordered = array_values(array_filter(
				$fileIds,
				static fn(string $fileId): bool => array_key_exists($fileId, $eligible)
			));
			if (count($ordered) < $minimumFiles) {
				throw new RuntimeException('Too few eligible collection members.');
			}

			$insertLink = $pdo->prepare(
				"INSERT INTO `{$links}` (`collection_id`, `file_id`, `position`, `password_checked`) VALUES (?, ?, ?, ?)"
			);
			foreach ($ordered as $position => $fileId) {
				$insertLink->execute([$id, $fileId, $position, self::passwordMark($eligible[$fileId])]);
			}
			$pdo->commit();
			return ['success' => true, 'added' => count($ordered)];
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'added' => 0];
		}
	}

	private static function passwordMark(?string $hash): ?string
	{
		return (string) $hash !== '' ? hash('sha256', (string) $hash) : null;
	}

	public const MAX_MEMBERS = 200;

	public const FULL = -1;
	public const FAILED = -2;

	public static function addFiles(string $collectionId, array $fileIds, ?int $ownerId): int
	{
		$pdo = Database::getInstance();
		$fileIds = array_values(array_unique(array_filter(
			array_map('strval', $fileIds),
			static fn(string $id): bool => FileAccess::isValidFileId($id)
		)));
		if (!$pdo || !$fileIds || count($fileIds) > self::MAX_MEMBERS) {
			return 0;
		}
		$filesTable = Database::table('files');
		$linkTable = Database::table('collection_files');
		$added = 0;
		try {
			$pdo->beginTransaction();
			$collection = $pdo->prepare(
				"SELECT `id` FROM `" . Database::table('collections') . "`
				 WHERE `id` = ? FOR UPDATE"
			);
			$collection->execute([$collectionId]);
			if (!$collection->fetchColumn()) {
				$pdo->rollBack();
				return 0;
			}
			$stmt = $pdo->prepare("SELECT COALESCE(MAX(`position`), -1), COUNT(*) FROM `{$linkTable}` WHERE `collection_id` = ?");
			$stmt->execute([$collectionId]);
			[$pos, $members] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM) ?: [-1, 0]);
			$full = false;

			$in = implode(',', array_fill(0, count($fileIds), '?'));
			$params = $fileIds;
			$ownerSql = '';
			if ($ownerId !== null) {
				$ownerSql = ' AND `user_id` = ?';
				$params[] = $ownerId;
			}
			$own = $pdo->prepare(
				"SELECT `id`, `password_hash` FROM `{$filesTable}` WHERE `id` IN ({$in}){$ownerSql} FOR UPDATE"
			);
			$own->execute($params);
			$eligible = $own->fetchAll(PDO::FETCH_KEY_PAIR);
			$ins = $pdo->prepare("INSERT IGNORE INTO `{$linkTable}` (`collection_id`, `file_id`, `position`, `password_checked`) VALUES (?, ?, ?, ?)");

			foreach ($fileIds as $fid) {
				if (!array_key_exists($fid, $eligible)) {
					continue;
				}
				if ($members >= self::MAX_MEMBERS) {
					$isMember = $pdo->prepare(
						"SELECT 1 FROM `{$linkTable}` WHERE `collection_id` = ? AND `file_id` = ?"
					);
					$isMember->execute([$collectionId, $fid]);
					$full = $full || !$isMember->fetchColumn();
					continue;
				}
				$ins->execute([$collectionId, $fid, ++$pos, self::passwordMark($eligible[$fid])]);
				if ($ins->rowCount() > 0) {
					$added++;
					$members++;
				}
			}
			$pdo->commit();
			return ($added === 0 && $full) ? self::FULL : $added;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log("Files could not be added to collection {$collectionId}: " . $e->getMessage());
			return self::FAILED;
		}
	}

	public static function setOptions(string $id, ?int $ownerId, array $opts): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$cTable = Database::table('collections');
		$sets = [];
		$params = [];
		foreach (self::SHARING_COLUMNS as $col) {
			if (array_key_exists($col, $opts)) {
				$sets[] = "`{$col}` = ?";
				$params[] = $opts[$col];
			}
		}
		if (!$sets) {
			return true;
		}
		$where = '`id` = ?';
		$params2 = $params;
		$params2[] = $id;
		if ($ownerId !== null) {
			$where .= ' AND `user_id` = ?';
			$params2[] = $ownerId;
		}
		try {
			$stmt = $pdo->prepare("UPDATE `{$cTable}` SET " . implode(', ', $sets) . " WHERE {$where}");
			$stmt->execute($params2);
			return true;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function get(string $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$cTable = Database::table('collections');
		$linkTable = Database::table('collection_files');
		$filesTable = Database::table('files');
		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$cTable}` WHERE `id` = ?");
			$stmt->execute([$id]);
			$col = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$col) {
				return null;
			}

			$stmt = $pdo->prepare("SELECT f.`id`, f.`original_name`, f.`mime_type`, f.`size`, f.`user_id`,
					f.`expires_at`, f.`max_downloads`, f.`downloads`, f.`one_time`, f.`consumed_at`,
					(f.`password_hash` IS NOT NULL AND f.`password_hash` <> '') AS `is_protected`,
					(cf.`password_checked` = SHA2(f.`password_hash`, 256)) AS `password_known`
				FROM `{$linkTable}` cf
				JOIN `{$filesTable}` f ON f.`id` = cf.`file_id`
				WHERE cf.`collection_id` = ?
				ORDER BY cf.`position` ASC");
			$stmt->execute([$id]);
			$files = $stmt->fetchAll(PDO::FETCH_ASSOC);

			$col['files'] = $files;
			$col['total_size'] = array_sum(array_map(fn($f) => (int) $f['size'], $files));
			$col['file_count'] = count($files);
			return $col;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function forUser(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$cTable = Database::table('collections');
		$linkTable = Database::table('collection_files');
		$filesTable = Database::table('files');
		try {
			$stmt = $pdo->prepare("SELECT c.`id`, c.`name`, c.`delete_token`, c.`downloads`, c.`created_at`,
					c.`password_hash`, c.`expires_at`, c.`max_downloads`, c.`one_time`, c.`consumed_at`, c.`on_limit_action`,
					COUNT(f.`id`) AS `file_count`,
					COALESCE(SUM(f.`size`), 0) AS `total_size`
				FROM `{$cTable}` c
				LEFT JOIN `{$linkTable}` cf ON cf.`collection_id` = c.`id`
				LEFT JOIN `{$filesTable}` f ON f.`id` = cf.`file_id`
				WHERE c.`user_id` = ?
				GROUP BY c.`id`
				ORDER BY c.`created_at` DESC");
			$stmt->execute([$userId]);
			$collections = $stmt->fetchAll(PDO::FETCH_ASSOC);
			if (!$collections) {
				return [];
			}
			$names = $pdo->prepare(
				"SELECT cf.`collection_id`, f.`original_name`
				 FROM `{$linkTable}` cf
				 JOIN `{$cTable}` c ON c.`id` = cf.`collection_id`
				 JOIN `{$filesTable}` f ON f.`id` = cf.`file_id`
				 WHERE c.`user_id` = ?
				 ORDER BY cf.`collection_id`, cf.`position`, cf.`file_id`"
			);
			$names->execute([$userId]);
			$byCollection = [];
			foreach ($names->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$byCollection[(string) $row['collection_id']][] = (string) $row['original_name'];
			}
			foreach ($collections as &$collection) {
				$collection['file_names'] = $byCollection[(string) $collection['id']] ?? [];
			}
			unset($collection);
			return $collections;
		} catch (PDOException $e) {
			throw Database::unavailable("The collections of account {$userId}", $e);
		}
	}

	private const SORT_COLUMNS = [
		'created_at' => 'c.`created_at`',
		'name'       => 'c.`name`',
		'files'      => 'file_count',
		'size'       => 'total_size',
		'downloads'  => 'c.`downloads`',
		'owner'      => 'owner_name',
	];

	/** @return array{collections: array, total: int} */
	public static function browse(array $opts): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['collections' => [], 'total' => 0];
		}

		$cTable = Database::table('collections');
		$linkTable = Database::table('collection_files');
		$filesTable = Database::table('files');
		$usersTable = Database::table('users');

		$page = max(1, (int) ($opts['page'] ?? 1));
		$perPage = min(100, max(1, (int) ($opts['per_page'] ?? 20)));
		$sort = self::SORT_COLUMNS[$opts['sort'] ?? 'created_at'] ?? self::SORT_COLUMNS['created_at'];
		$order = strtoupper((string) ($opts['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

		$f = $opts['filters'] ?? [];
		$where = [];
		$params = [];

		$search = trim((string) ($opts['search'] ?? ''));
		if ($search !== '') {
			$like = Database::likeContains($search);
			$terms = ["c.`name` LIKE ? ESCAPE '!'", "c.`id` LIKE ? ESCAPE '!'"];
			array_push($params, $like, $like);

			if (!empty($opts['search_owner'])) {
				$terms[] = "u.`username` LIKE ? ESCAPE '!'";
				$params[] = $like;
			}
			$terms[] = "EXISTS (SELECT 1 FROM `{$linkTable}` sl JOIN `{$filesTable}` sf ON sf.`id` = sl.`file_id`
				WHERE sl.`collection_id` = c.`id` AND (sf.`original_name` LIKE ? ESCAPE '!' OR sf.`id` LIKE ? ESCAPE '!'))";
			array_push($params, $like, $like);

			if (!empty($opts['search_ip'])) {
				$terms[] = "EXISTS (SELECT 1 FROM `{$linkTable}` il JOIN `{$filesTable}` if_ ON if_.`id` = il.`file_id`
					WHERE il.`collection_id` = c.`id` AND if_.`uploaded_ip` LIKE ? ESCAPE '!')";
				$params[] = $like;
			}

			$where[] = '(' . implode(' OR ', $terms) . ')';
		}

		foreach ([
			['date_from', 'c.`created_at` >= ?'],
			['date_to', 'c.`created_at` <= ?'],
			['dl_min', 'c.`downloads` >= ?'],
			['dl_max', 'c.`downloads` <= ?'],
		] as [$key, $clause]) {
			if (isset($f[$key]) && $f[$key] !== '' && $f[$key] !== null) {
				$where[] = $clause;
				$params[] = (int) $f[$key];
			}
		}

		if (!empty($f['users']) && is_array($f['users'])) {
			$ids = array_values(array_unique(array_map('intval', $f['users'])));
			$parts = [];
			$real = array_values(array_filter($ids, fn($i) => $i > 0));
			if ($real) {
				$parts[] = 'c.`user_id` IN (' . implode(',', array_fill(0, count($real), '?')) . ')';
				$params = array_merge($params, $real);
			}
			if (in_array(0, $ids, true)) {
				$parts[] = 'c.`user_id` IS NULL';
			}
			if ($parts) {
				$where[] = '(' . implode(' OR ', $parts) . ')';
			}
		}

		[$sharing, $sharingValues] = FileSharing::stateFilter('c', (array) ($f['sharing'] ?? []));
		if ($sharing !== '') {
			$where[] = $sharing;
			$params = array_merge($params, $sharingValues);
		}

		$having = [];
		$havingParams = [];
		if (!empty($f['empty'])) {
			$having[] = 'file_count = 0';
		} else {
			foreach ([
				['files_min', 'file_count >= ?'],
				['files_max', 'file_count <= ?'],
				['size_min', 'total_size >= ?'],
				['size_max', 'total_size <= ?'],
			] as [$key, $clause]) {
				if (isset($f[$key]) && $f[$key] !== '' && $f[$key] !== null) {
					$having[] = $clause;
					$havingParams[] = (int) $f[$key];
				}
			}
		}

		$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
		$havingSql = $having ? ('HAVING ' . implode(' AND ', $having)) : '';
		$from = "FROM `{$cTable}` c
			LEFT JOIN `{$usersTable}` u ON u.`id` = c.`user_id`
			LEFT JOIN `{$linkTable}` cf ON cf.`collection_id` = c.`id`
			LEFT JOIN `{$filesTable}` fl ON fl.`id` = cf.`file_id`
			{$whereSql}
			GROUP BY c.`id`
			{$havingSql}";

		try {
			$countStmt = $pdo->prepare("SELECT COUNT(*) FROM (SELECT c.`id`,
					COUNT(fl.`id`) AS file_count, COALESCE(SUM(fl.`size`), 0) AS total_size
				{$from}) t");
			$countStmt->execute(array_merge($params, $havingParams));
			$total = (int) $countStmt->fetchColumn();

			if (!empty($opts['ids_only'])) {
				$stmt = $pdo->prepare("SELECT c.`id`, c.`name`,
						COUNT(fl.`id`) AS file_count, COALESCE(SUM(fl.`size`), 0) AS total_size
					{$from} ORDER BY c.`created_at` DESC, c.`id` ASC LIMIT " . FileBrowser::LIST_CAP);
				$stmt->execute(array_merge($params, $havingParams));
				return ['collections' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
			}

			$sql = "SELECT c.`id`, c.`name`, c.`delete_token`, c.`downloads`, c.`created_at`, c.`user_id`,
					u.`username` AS owner_name,
					c.`password_hash`, c.`expires_at`, c.`max_downloads`, c.`one_time`, c.`consumed_at`, c.`on_limit_action`,
					COUNT(fl.`id`) AS file_count,
					COALESCE(SUM(fl.`size`), 0) AS total_size
				{$from}
				ORDER BY {$sort} {$order}, c.`id` ASC
				LIMIT ? OFFSET ?";
			$stmt = $pdo->prepare($sql);
			$bound = array_merge($params, $havingParams, [$perPage, ($page - 1) * $perPage]);
			foreach ($bound as $i => $v) {
				$stmt->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
			}
			$stmt->execute();
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

			return ['collections' => self::attachMatches($rows, $search, $opts), 'total' => $total];
		} catch (PDOException $e) {
			throw Database::unavailable('The list of collections', $e);
		}
	}

	/** @param list<array> $rows */
	private static function attachMatches(array $rows, string $search, array $opts): array
	{
		if ($search === '' || !$rows) {
			return $rows;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return $rows;
		}

		$ids = array_column($rows, 'id');
		$in = implode(',', array_fill(0, count($ids), '?'));
		$like = Database::likeContains($search);

		$terms = ["f.`original_name` LIKE ? ESCAPE '!'", "f.`id` LIKE ? ESCAPE '!'"];
		$params = array_merge($ids, [$like, $like]);
		if (!empty($opts['search_ip'])) {
			$terms[] = "f.`uploaded_ip` LIKE ? ESCAPE '!'";
			$params[] = $like;
		}

		$linkTable = Database::table('collection_files');
		$filesTable = Database::table('files');
		try {
			$stmt = $pdo->prepare("SELECT l.`collection_id`, f.`original_name`
				FROM `{$linkTable}` l JOIN `{$filesTable}` f ON f.`id` = l.`file_id`
				WHERE l.`collection_id` IN ({$in}) AND (" . implode(' OR ', $terms) . ')');
			$stmt->execute($params);
		} catch (PDOException $e) {
			return $rows;
		}

		$hits = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $hit) {
			$hits[$hit['collection_id']][] = (string) $hit['original_name'];
		}
		foreach ($rows as &$row) {
			$row['file_hits'] = $hits[$row['id']] ?? [];
		}
		return $rows;
	}

	public static function ownerFacets(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$cTable = Database::table('collections');
		$usersTable = Database::table('users');
		try {
			$stmt = $pdo->query("SELECT COALESCE(c.`user_id`, 0) AS id, u.`username` AS name, COUNT(*) AS count
				FROM `{$cTable}` c
				LEFT JOIN `{$usersTable}` u ON u.`id` = c.`user_id`
				GROUP BY COALESCE(c.`user_id`, 0), u.`username`
				ORDER BY count DESC");
			return array_map(fn($r) => [
				'id' => (int) $r['id'],
				'name' => $r['name'],
				'count' => (int) $r['count'],
			], $stmt->fetchAll(PDO::FETCH_ASSOC));
		} catch (PDOException $e) {
			return [];
		}
	}

	public static function delete(string $id, ?int $ownerId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$cTable = Database::table('collections');
		$linkTable = Database::table('collection_files');
		try {
			$where = '`id` = ?';
			$params = [$id];
			if ($ownerId !== null) {
				$where .= ' AND `user_id` = ?';
				$params[] = $ownerId;
			}
			$pdo->beginTransaction();
			$lock = $pdo->prepare("SELECT `id` FROM `{$cTable}` WHERE {$where} FOR UPDATE");
			$lock->execute($params);
			if (!$lock->fetchColumn()) {
				$pdo->rollBack();
				return false;
			}
			$pdo->prepare("DELETE FROM `{$linkTable}` WHERE `collection_id` = ?")->execute([$id]);
			$stmt = $pdo->prepare("DELETE FROM `{$cTable}` WHERE {$where}");
			$stmt->execute($params);
			if ($stmt->rowCount() !== 1) {
				throw new RuntimeException('Collection changed during deletion.');
			}
			$pdo->commit();
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	public static function removeFile(string $collectionId, string $fileId, ?int $ownerId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		try {
			$pdo->beginTransaction();
			if (!self::lockOwnedCollection($pdo, $collectionId, $ownerId)) {
				$pdo->rollBack();
				return false;
			}
			$stmt = $pdo->prepare("DELETE FROM `" . Database::table('collection_files') . "`
				WHERE `collection_id` = ? AND `file_id` = ?");
			$stmt->execute([$collectionId, $fileId]);
			$removed = $stmt->rowCount() > 0;
			$pdo->commit();
			return $removed;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	public static function reorder(string $collectionId, array $fileIds, ?int $ownerId): bool
	{
		$pdo = Database::getInstance();
		$fileIds = array_values(array_unique(array_map('strval', $fileIds)));
		if (!$pdo || !$fileIds || count($fileIds) > self::MAX_MEMBERS) {
			return false;
		}
		try {
			$pdo->beginTransaction();
			if (!self::lockOwnedCollection($pdo, $collectionId, $ownerId)) {
				$pdo->rollBack();
				return false;
			}
			$current = $pdo->prepare(
				"SELECT `file_id` FROM `" . Database::table('collection_files') . "`
				 WHERE `collection_id` = ? ORDER BY `position`, `file_id` FOR UPDATE"
			);
			$current->execute([$collectionId]);
			$currentIds = $current->fetchAll(PDO::FETCH_COLUMN);
			$expected = $currentIds;
			$requested = $fileIds;
			sort($expected, SORT_STRING);
			sort($requested, SORT_STRING);
			if ($expected !== $requested) {
				$pdo->rollBack();
				return false;
			}
			$pdo->prepare(
				"UPDATE `" . Database::table('collection_files') . "`
				 SET `position` = `position` + 1000000 WHERE `collection_id` = ?"
			)->execute([$collectionId]);
			$stmt = $pdo->prepare("UPDATE `" . Database::table('collection_files') . "`
				SET `position` = ? WHERE `collection_id` = ? AND `file_id` = ?");
			foreach ($fileIds as $pos => $fileId) {
				$stmt->execute([$pos, $collectionId, (string) $fileId]);
				if ($stmt->rowCount() !== 1) {
					throw new RuntimeException('Collection membership changed during reorder.');
				}
			}
			$pdo->commit();
			return true;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return false;
		}
	}

	private static function lockOwnedCollection(PDO $pdo, string $collectionId, ?int $ownerId): bool
	{
		$sql = "SELECT `id` FROM `" . Database::table('collections') . "` WHERE `id` = ?";
		$params = [$collectionId];
		if ($ownerId !== null) {
			$sql .= ' AND `user_id` = ?';
			$params[] = $ownerId;
		}
		$stmt = $pdo->prepare($sql . ' FOR UPDATE');
		$stmt->execute($params);
		return (bool) $stmt->fetchColumn();
	}

	public static function rename(string $id, string $name, ?int $ownerId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$cTable = Database::table('collections');
		try {
			$where = '`id` = ?';
			$params = [$name, $id];
			if ($ownerId !== null) {
				$where .= ' AND `user_id` = ?';
				$params[] = $ownerId;
			}
			$stmt = $pdo->prepare("UPDATE `{$cTable}` SET `name` = ? WHERE {$where}");
			$stmt->execute($params);
			return $stmt->rowCount() > 0;
		} catch (PDOException $e) {
			return false;
		}
	}
}
