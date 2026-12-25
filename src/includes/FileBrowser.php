<?php

require_once __DIR__ . '/FileAccess.php';
require_once __DIR__ . '/FileSharing.php';

final class FileBrowser
{
	public const LIST_CAP = 5000;

	private const SORT_COLUMNS = [
		'uploaded_at'   => 'f.`uploaded_at`',
		'size'          => 'f.`size`',
		'downloads'     => 'f.`downloads`',
		'original_name' => 'f.`original_name`',
		'owner'         => 'owner_name',
		'uploaded_ip'   => 'f.`uploaded_ip`',
	];

	public static function browse(array $opts): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['files' => [], 'total' => 0];
		}

		$files = Database::table('files');
		$users = Database::table('users');

		$page = max(1, (int) ($opts['page'] ?? 1));
		$perPage = min(100, max(1, (int) ($opts['per_page'] ?? 20)));
		$sort = self::SORT_COLUMNS[$opts['sort'] ?? 'uploaded_at'] ?? self::SORT_COLUMNS['uploaded_at'];
		$order = strtoupper((string) ($opts['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
		$sortParts = [];
		foreach ((array) ($opts['sorts'] ?? []) as $column => $direction) {
			if (isset(self::SORT_COLUMNS[$column]) && count($sortParts) < 5) {
				$sortParts[] = self::SORT_COLUMNS[$column] . ' '
					. (strtoupper((string) $direction) === 'ASC' ? 'ASC' : 'DESC');
			}
		}
		if ($sortParts === []) {
			$sortParts[] = "{$sort} {$order}";
		}
		$sortParts[] = 'f.`id` ASC';
		$sortSql = implode(', ', $sortParts);

		$where = [];
		$params = [];
		$f = $opts['filters'] ?? [];

		if (isset($opts['owner_id'])) {
			$where[] = 'f.`user_id` = ?';
			$params[] = (int) $opts['owner_id'];
		}

		$search = trim((string) ($opts['search'] ?? ''));
		if ($search !== '') {
			$like = Database::likeContains($search);
			$terms = ["f.`original_name` LIKE ? ESCAPE '!'", "f.`id` LIKE ? ESCAPE '!'"];
			array_push($params, $like, $like);
			if (!empty($opts['search_ip'])) {
				$terms[] = "f.`uploaded_ip` LIKE ? ESCAPE '!'";
				$params[] = $like;
			}
			if (!empty($opts['search_owner'])) {
				$terms[] = "u.`username` LIKE ? ESCAPE '!'";
				$params[] = $like;
			}
			$where[] = '(' . implode(' OR ', $terms) . ')';
		}

		foreach ([
			['date_from', 'f.`uploaded_at` >= ?'],
			['date_to', 'f.`uploaded_at` <= ?'],
			['size_min', 'f.`size` >= ?'],
			['size_max', 'f.`size` <= ?'],
			['dl_min', 'f.`downloads` >= ?'],
			['dl_max', 'f.`downloads` <= ?'],
		] as [$key, $clause]) {
			if (isset($f[$key]) && $f[$key] !== '' && $f[$key] !== null) {
				$where[] = $clause;
				$params[] = (int) $f[$key];
			}
		}

		if (!empty($f['users']) && is_array($f['users'])) {
			$ids = array_values(array_unique(array_map('intval', $f['users'])));
			$guest = in_array(0, $ids, true);
			$real = array_values(array_filter($ids, fn($i) => $i > 0));
			$parts = [];
			if ($real) {
				$parts[] = 'f.`user_id` IN (' . implode(',', array_fill(0, count($real), '?')) . ')';
				$params = array_merge($params, $real);
			}
			if ($guest) {
				$parts[] = 'f.`user_id` IS NULL';
			}
			if ($parts) {
				$where[] = '(' . implode(' OR ', $parts) . ')';
			}
		}

		if (!empty($f['ips']) && is_array($f['ips'])) {
			$ips = array_values(array_filter(array_map('trim', $f['ips']), fn($v) => $v !== ''));
			if ($ips) {
				$where[] = 'f.`uploaded_ip` IN (' . implode(',', array_fill(0, count($ips), '?')) . ')';
				$params = array_merge($params, $ips);
			}
		}

		if (!empty($f['extensions']) && is_array($f['extensions'])) {
			$exts = array_values(array_filter(array_map(
				fn($e) => strtolower(ltrim(trim((string) $e), '.')),
				$f['extensions']
			), fn($e) => $e !== '' && preg_match('/^[a-z0-9]{1,10}$/', $e)));
			if ($exts) {
				$clauses = [];
				foreach ($exts as $e) {
					$clauses[] = 'f.`original_name` LIKE ?';
					$params[] = '%.' . $e;
				}
				$where[] = '(' . implode(' OR ', $clauses) . ')';
			}
		}
		if (!empty($f['mime'])) {
			$where[] = "f.`mime_type` LIKE ? ESCAPE '!'";
			$params[] = substr(Database::likeContains(trim((string) $f['mime'])), 1);
		}

		if (!empty($f['inactive_days'])) {
			$where[] = 'COALESCE(f.`last_download_at`, f.`uploaded_at`) < ?';
			$params[] = time() - ((int) $f['inactive_days'] * 86400);
		}

		if (isset($f['in_collection']) && $f['in_collection'] !== '' && $f['in_collection'] !== null) {
			$links = Database::table('collection_files');
			$exists = "EXISTS (SELECT 1 FROM `{$links}` cfx WHERE cfx.`file_id` = f.`id`)";
			$where[] = ((int) $f['in_collection'] === 0 ? 'NOT ' : '') . $exists;
		}

		[$sharing, $sharingValues] = FileSharing::stateFilter('f', (array) ($f['sharing'] ?? []));
		if ($sharing !== '') {
			$where[] = $sharing;
			$params = array_merge($params, $sharingValues);
		}

		$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
		$join = "LEFT JOIN `{$users}` u ON u.`id` = f.`user_id`";
		$deadOnly = !empty($f['dead']);
		$unpaged = (!empty($opts['unpaged']) && isset($opts['owner_id'])) || !empty($opts['ids_only']);
		if (!empty($opts['ids_only'])) {
			$select = 'SELECT f.`id`, f.`original_name`, f.`size`, u.`username` AS owner_name';
			$shape = static fn(array $row): array => ['id' => $row['id'], 'name' => $row['original_name']];
		} else {
			$select = 'SELECT f.*, u.`username` AS owner_name';
			$shape = !empty($opts['owner_fields']) && isset($opts['owner_id'])
				? [self::class, 'rowToOwnedItem']
				: [self::class, 'rowToListItem'];
		}

		try {
			$count = static function () use ($pdo, $files, $join, $whereSql, $params): int {
				$stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$files}` f {$join} {$whereSql}");
				$stmt->execute($params);
				return (int) $stmt->fetchColumn();
			};
			$truncated = false;
			if ($unpaged || $deadOnly) {
				$stmt = $pdo->prepare("{$select} FROM `{$files}` f {$join} {$whereSql} ORDER BY {$sortSql} LIMIT " . (self::LIST_CAP + 1));
				$stmt->execute($params);
				$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
				$truncated = count($rows) > self::LIST_CAP;
				$rows = array_slice($rows, 0, self::LIST_CAP);
				if ($deadOnly) {
					$rows = array_values(array_filter($rows, fn($r) => self::isDead($r)));
				}
				$total = $truncated && !$deadOnly ? $count() : count($rows);
				if (!$unpaged) {
					$rows = array_slice($rows, ($page - 1) * $perPage, $perPage);
				}
			} else {
				$total = $count();
				$stmt = $pdo->prepare("{$select} FROM `{$files}` f {$join} {$whereSql} ORDER BY {$sortSql} LIMIT ? OFFSET ?");
				$bound = $params;
				$bound[] = $perPage;
				$bound[] = ($page - 1) * $perPage;
				foreach ($bound as $i => $v) {
					$stmt->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
				}
				$stmt->execute();
				$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
			}

			return ['files' => array_map($shape, $rows), 'total' => $total] + ($truncated ? ['truncated' => self::LIST_CAP] : []);
		} catch (PDOException $e) {
			throw Database::unavailable('The list of files', $e);
		}
	}

	private static function isDead(array $file): bool
	{
		return StorageManifest::resolve(
			UPLOADS_DIR,
			(string) ($file['id'] ?? ''),
			(string) ($file['original_name'] ?? ''),
			(int) ($file['size'] ?? -1)
		) === null;
	}

	private static function rowToListItem(array $row): array
	{
		return [
			'id' => $row['id'],
			'name' => $row['original_name'],
			'mimeType' => $row['mime_type'],
			'size' => (int) $row['size'],
			'uploadedAt' => (int) $row['uploaded_at'],
			'uploadedIP' => $row['uploaded_ip'],
			'downloads' => (int) $row['downloads'],
			'userId' => isset($row['user_id']) && $row['user_id'] !== null ? (int) $row['user_id'] : null,
			'owner' => $row['owner_name'] ?? null,
			'hasPassword' => !empty($row['password_hash']),
			'oneTime' => !empty($row['one_time']),
			'consumed' => !empty($row['one_time']) && !empty($row['consumed_at']),
			'expiresAt' => isset($row['expires_at']) ? (int) $row['expires_at'] : 0,
			'maxDownloads' => isset($row['max_downloads']) ? (int) $row['max_downloads'] : 0,
			'onLimitAction' => $row['on_limit_action'] ?? 'keep',
		];
	}

	private static function rowToOwnedItem(array $row): array
	{
		return [
			'id' => $row['id'],
			'name' => $row['original_name'],
			'mime' => $row['mime_type'] ?? '',
			'size' => (int) $row['size'],
			'uploadedAt' => (int) $row['uploaded_at'],
			'downloads' => (int) $row['downloads'],
			'expiresAt' => isset($row['expires_at']) ? (int) $row['expires_at'] : 0,
			'maxDownloads' => isset($row['max_downloads']) ? (int) $row['max_downloads'] : 0,
			'hasPassword' => !empty($row['password_hash']),
			'oneTime' => !empty($row['one_time']),
			'consumed' => !empty($row['one_time']) && !empty($row['consumed_at']),
			'onLimitAction' => $row['on_limit_action'] ?? 'keep',
		];
	}

	public static function ownerFacets(int $userId, int $limit = 200): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['extensions' => []];
		}
		$files = Database::table('files');
		try {
			$stmt = $pdo->prepare(
				"SELECT LOWER(SUBSTRING_INDEX(`original_name`, '.', -1)) AS ext, COUNT(*) AS cnt
				 FROM `{$files}`
				 WHERE `user_id` = ? AND `original_name` LIKE '%.%'
				 GROUP BY ext HAVING ext REGEXP '^[a-z0-9]{1,10}$'
				 ORDER BY cnt DESC LIMIT " . max(1, $limit)
			);
			$stmt->execute([$userId]);
			$out = [];
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$out[] = ['ext' => $r['ext'], 'count' => (int) $r['cnt']];
			}
			return ['extensions' => $out];
		} catch (PDOException $e) {
			return ['extensions' => []];
		}
	}

	public static function browseFacets(int $limit = 200): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['users' => [], 'ips' => [], 'extensions' => []];
		}
		$files = Database::table('files');
		$users = Database::table('users');
		$out = ['users' => [], 'ips' => [], 'extensions' => []];

		try {
			$stmt = $pdo->query("SELECT f.`user_id`, u.`username`, COUNT(*) AS cnt
				FROM `{$files}` f LEFT JOIN `{$users}` u ON u.`id` = f.`user_id`
				GROUP BY f.`user_id`, u.`username` ORDER BY cnt DESC LIMIT {$limit}");
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$out['users'][] = [
					'id' => $r['user_id'] !== null ? (int) $r['user_id'] : 0,
					'name' => $r['username'],
					'count' => (int) $r['cnt'],
				];
			}

			$stmt = $pdo->query("SELECT `uploaded_ip`, COUNT(*) AS cnt FROM `{$files}`
				WHERE `uploaded_ip` <> '' GROUP BY `uploaded_ip` ORDER BY cnt DESC LIMIT {$limit}");
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
				$out['ips'][] = ['ip' => $r['uploaded_ip'], 'count' => (int) $r['cnt']];
			}

			$stmt = $pdo->query("SELECT `original_name` FROM `{$files}` LIMIT 20000");
			$tally = [];
			foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
				$ext = strtolower((string) pathinfo((string) $name, PATHINFO_EXTENSION));
				if ($ext !== '' && preg_match('/^[a-z0-9]{1,10}$/', $ext)) {
					$tally[$ext] = ($tally[$ext] ?? 0) + 1;
				}
			}
			arsort($tally);
			foreach (array_slice($tally, 0, 60, true) as $ext => $cnt) {
				$out['extensions'][] = ['ext' => $ext, 'count' => $cnt];
			}
		} catch (PDOException $e) {
		}

		return $out;
	}

	public static function getStats(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo)
			return ['total_files' => 0, 'total_size' => 0, 'total_downloads' => 0];

		$table = Database::table('files');

		try {
			$stmt = $pdo->query("SELECT COUNT(*) as cnt, COALESCE(SUM(`size`), 0) as size, COALESCE(SUM(`downloads`), 0) as downloads FROM `{$table}`");
			$row = $stmt->fetch();

			return [
				'total_files' => (int) $row['cnt'],
				'total_size' => (int) $row['size'],
				'total_downloads' => (int) $row['downloads']
			];
		} catch (PDOException $e) {
			return ['total_files' => 0, 'total_size' => 0, 'total_downloads' => 0];
		}
	}
}
