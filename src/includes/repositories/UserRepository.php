<?php

final class UserRepository
{
	public static function rootAdminId(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$table = Database::table('users');
			$id = $pdo->query("SELECT MIN(`id`) FROM `{$table}`")->fetchColumn();
			return (int) $id;
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function isRootAdmin(int $userId): bool
	{
		$root = self::rootAdminId();
		return $root > 0 && $userId === $root;
	}

	public static function idForUsername(string $username): int
	{
		if ($username === '' || strlen($username) > InputLimits::HARD_USERNAME_MAX) {
			return 0;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("SELECT `id` FROM `" . Database::table('users') . "` WHERE `username` = ?");
			$stmt->execute([$username]);
			return (int) ($stmt->fetchColumn() ?: 0);
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function getById(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `id` = ?");
			$stmt->execute([$id]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function all(
		int $page = 1,
		int $limit = 50,
		string $sortBy = 'created_at',
		string $order = 'desc',
		array $sorts = [],
		string $search = ''
	): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['users' => [], 'total' => 0];
		}

		$usersTable = Database::table('users');
		$filesTable = Database::table('files');
		$offset = ($page - 1) * $limit;

		$allowedSort = ['username', 'email', 'created_at', 'storage_used', 'files_count', 'role', 'is_active'];
		if (!in_array($sortBy, $allowedSort)) {
			$sortBy = 'created_at';
		}
		$order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';

		$where = '';
		$filter = [];
		$search = trim($search);
		if ($search !== '') {
			$like = Database::likeContains($search);
			$conditions = ["u.`username` LIKE :search_name ESCAPE '!'", "u.`email` LIKE :search_mail ESCAPE '!'"];
			$filter = [':search_name' => $like, ':search_mail' => $like];
			if (BanRepository::isAddress($search)) {
				$network = BanRepository::normaliseIpValue($search);
				$conditions[] = 'u.`registered_ip` IN (:search_ip, :search_network)';
				$filter[':search_ip'] = $search;
				$filter[':search_network'] = $network;
				$uploaded = 'sf.`uploaded_ip` = :search_upload_ip';
				$filter[':search_upload_ip'] = $search;
				if (str_ends_with($network, '/64')) {
					$first = (string) inet_pton(substr($network, 0, -3));
					$uploaded = 'INET6_ATON(sf.`uploaded_ip`) BETWEEN INET6_ATON(:search_upload_ip) AND INET6_ATON(:search_upload_last)';
					$filter[':search_upload_ip'] = (string) inet_ntop($first);
					$filter[':search_upload_last'] = (string) inet_ntop(substr($first, 0, 8) . str_repeat("\xff", 8));
				}
				$conditions[] = "EXISTS (SELECT 1 FROM `{$filesTable}` sf WHERE sf.`user_id` = u.`id` AND {$uploaded})";
			}
			$where = 'WHERE (' . implode(' OR ', $conditions) . ')';
		}

		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$usersTable}` u {$where}");
			$stmt->execute($filter);
			$total = (int) $stmt->fetchColumn();

			$sortExpr = in_array($sortBy, ['storage_used', 'files_count'], true) ? "`{$sortBy}`" : "u.`{$sortBy}`";
			$sortParts = [];
			foreach ($sorts as $column => $direction) {
				if (!in_array($column, $allowedSort, true) || count($sortParts) >= 5) {
					continue;
				}
				$expr = in_array($column, ['storage_used', 'files_count'], true)
					? "`{$column}`" : "u.`{$column}`";
				$sortParts[] = $expr . ' ' . (strtoupper((string) $direction) === 'ASC' ? 'ASC' : 'DESC');
			}
			if ($sortParts === []) {
				$sortParts[] = "{$sortExpr} {$order}";
			}
			$sortParts[] = 'u.`id` ASC';
			$sortSql = implode(', ', $sortParts);
			$groupsTable = Database::table('groups');

			// Columns one by one, never u.*: this answer goes to the browser.
			$sql = "SELECT
						u.`id`, u.`username`, u.`email`, u.`role`, u.`is_active`, u.`created_at`,
						IF(u.`email_change_expires_at` > UNIX_TIMESTAMP(), u.`pending_email`, NULL) AS `pending_email`,
						u.`group_id`, u.`staff_group_id`, u.`storage_limit`, u.`group_expires_at`,
						u.`banned_at`, u.`banned_until`, u.`activation_token` IS NOT NULL as awaiting_email, u.`terms_accepted_at`,
						(SELECT COUNT(*) FROM `{$filesTable}` f WHERE f.user_id = u.id) as files_count,
						(SELECT COALESCE(SUM(size), 0) FROM `{$filesTable}` f WHERE f.user_id = u.id) as storage_used,
						" . self::lastAddressSql() . " as last_ip,
						g.name as group_name,
						sg.name as staff_group_name
					FROM `{$usersTable}` u
					LEFT JOIN `{$groupsTable}` g ON u.group_id = g.id
					LEFT JOIN `{$groupsTable}` sg ON u.staff_group_id = sg.id
					{$where}
					ORDER BY {$sortSql}
					LIMIT :limit OFFSET :offset";

			$stmt = $pdo->prepare($sql);
			foreach ($filter as $name => $value) {
				$stmt->bindValue($name, $value, PDO::PARAM_STR);
			}
			$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
			$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
			$stmt->execute();

			return ['users' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
		} catch (PDOException $e) {
			error_log("getAllUsers error: " . $e->getMessage());
			return ['users' => [], 'total' => 0];
		}
	}

	private static function lastAddressSql(): string
	{
		$latest = static fn(string $table, string $column, string $time): string =>
			"(SELECT t.`{$column}` FROM `" . Database::table($table) . "` t
			  WHERE t.`user_id` = u.`id` AND t.`{$column}` <> '' ORDER BY t.`{$time}` DESC LIMIT 1)";
		return 'COALESCE(' . implode(', ', [
			$latest('files', 'uploaded_ip', 'uploaded_at'),
			$latest('upload_tokens', 'ip_address', 'created_at'),
			$latest('remember_tokens', 'last_ip', 'last_used_at'),
			"u.`registered_ip`",
		]) . ')';
	}

	public static function lastAddress(int $id): string
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return '';
		}
		$stmt = $pdo->prepare(
			'SELECT ' . self::lastAddressSql() . ' FROM `' . Database::table('users') . '` u WHERE u.`id` = ?'
		);
		$stmt->execute([$id]);
		return (string) $stmt->fetchColumn();
	}

	public static function getForAdmin(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT `id`, `username`, `email`, `role`, `staff_group_id`,
				        `storage_limit`, `is_active`
				 FROM `" . Database::table('users') . "` WHERE `id` = ?"
			);
			$stmt->execute([$id]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function getByEmailOrUsername(string $input): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `email` = ? OR `username` = ?");
			$stmt->execute([$input, $input]);
			return $stmt->fetch() ?: null;
		} catch (PDOException $e) {
			return null;
		}
	}
}
