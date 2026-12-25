<?php

final class NotificationRepository
{
	private const STACK_WINDOW = 86400;

	public const RETENTION = 90 * 86400;

	private const MAX_PER_USER = 500;

	/** @var array<string, true> */
	private static array $reported = [];

	/** @var array<int, array> */
	private static array $prefsCache = [];

	private static function table(): string
	{
		return Database::table('notifications');
	}

	public static function reportFailure(string $type, Throwable $e): void
	{
		if (!isset(self::$reported[$type])) {
			self::$reported[$type] = true;
			error_log("A notification of the type {$type} was not stored: " . $e->getMessage());
		}
	}

	public static function push(
		int $userId,
		string $type,
		string $subject = '',
		string $link = '',
		array $data = [],
		string $groupKey = '',
		int $by = 1,
		bool $silent = false,
		string $dedupeKey = ''
	): bool {
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return false;
		}
		$now = time();
		$table = self::table();
		$by = max(1, $by);
		$groupKey = mb_substr($groupKey, 0, 80);
		$dedupeKey = mb_substr($dedupeKey, 0, 80);
		$encodedData = $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null;
		$openStackKey = $groupKey !== '' && !$silent ? $groupKey : null;
		$dedupeValue = $dedupeKey !== '' ? $dedupeKey : null;

		try {
			if ($groupKey !== '') {
				$stmt = $pdo->prepare(
					"UPDATE `{$table}` SET `open_stack_key` = NULL
					 WHERE `user_id` = ? AND `open_stack_key` = ? AND `updated_at` < ?"
				);
				$stmt->execute([$userId, $groupKey, $now - self::STACK_WINDOW]);
			}

			$columns = "(`user_id`, `type`, `group_key`, `open_stack_key`, `dedupe_key`,
				`subject`, `link`, `data`, `count`, `created_at`, `updated_at`, `read_at`)";
			$values = [
				$userId,
				mb_substr($type, 0, 40),
				$groupKey,
				$openStackKey,
				$dedupeValue,
				mb_substr($subject, 0, 255),
				mb_substr($link, 0, 255),
				$encodedData,
				$by,
				$now,
				$now,
				$silent ? $now : null,
			];

			if ($dedupeValue !== null) {
				// INSERT IGNORE on the unique key is the once-only claim: a duplicate sends no letter either.
				$stmt = $pdo->prepare(
					"INSERT IGNORE INTO `{$table}` {$columns}
					 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
				);
				$stmt->execute($values);
				if ($stmt->rowCount() !== 1) {
					return false;
				}
			} elseif ($openStackKey !== null) {
				$stmt = $pdo->prepare(
					"INSERT INTO `{$table}` {$columns}
					 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
					 ON DUPLICATE KEY UPDATE
					  `count` = `count` + VALUES(`count`),
					  `updated_at` = VALUES(`updated_at`),
					  `subject` = VALUES(`subject`),
					  `link` = VALUES(`link`),
					  `data` = VALUES(`data`)"
				);
				$stmt->execute($values);
			} else {
				$stmt = $pdo->prepare(
					"INSERT INTO `{$table}` {$columns}
					 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
				);
				$stmt->execute($values);
			}

			self::trim($userId);
			return true;
		} catch (PDOException $e) {
			self::reportFailure($type, $e);
			return false;
		}
	}

	public static function dedupeKeySince(string $dedupeKey, int $since): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $dedupeKey === '') {
			return false;
		}
		try {
			$stmt = $pdo->prepare("SELECT 1 FROM `" . self::table() . "`
				WHERE `dedupe_key` = ? AND `created_at` >= ? LIMIT 1");
			$stmt->execute([mb_substr($dedupeKey, 0, 80), $since]);
			return (bool) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @param list<int> $userIds */
	public static function pushMany(array $userIds, string $type, string $subject, string $link, string $dedupeKey): int
	{
		$pdo = Database::getInstance();
		$userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));
		if (!$pdo || $userIds === [] || $dedupeKey === '') {
			return 0;
		}
		$table = self::table();
		$now = time();
		$written = 0;
		try {
			foreach (array_chunk($userIds, 500) as $chunk) {
				$rows = [];
				$params = [];
				foreach ($chunk as $userId) {
					$rows[] = '(?, ?, \'\', NULL, ?, ?, ?, NULL, 1, ?, ?, NULL)';
					array_push(
						$params,
						$userId,
						mb_substr($type, 0, 40),
						mb_substr($dedupeKey, 0, 80),
						mb_substr($subject, 0, 255),
						mb_substr($link, 0, 255),
						$now,
						$now
					);
				}
				$stmt = $pdo->prepare(
					"INSERT IGNORE INTO `{$table}`
					 (`user_id`, `type`, `group_key`, `open_stack_key`, `dedupe_key`,
					  `subject`, `link`, `data`, `count`, `created_at`, `updated_at`, `read_at`)
					 VALUES " . implode(', ', $rows)
				);
				$stmt->execute($params);
				$written += $stmt->rowCount();

				$in = implode(',', array_fill(0, count($chunk), '?'));
				$over = $pdo->prepare(
					"SELECT `user_id` FROM `{$table}` WHERE `user_id` IN ({$in}) AND `hidden_at` IS NULL
					 GROUP BY `user_id` HAVING COUNT(*) > " . self::MAX_PER_USER
				);
				$over->execute($chunk);
				foreach ($over->fetchAll(PDO::FETCH_COLUMN) as $userId) {
					self::trim((int) $userId);
				}
			}
		} catch (PDOException $e) {
			error_log('Bulk notification failed: ' . $e->getMessage());
		}
		return $written;
	}

	private static function trim(int $userId): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$table = self::table();
			$count = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `user_id` = ? AND `hidden_at` IS NULL");
			$count->execute([$userId]);
			$total = (int) $count->fetchColumn();
			if ($total <= self::MAX_PER_USER) {
				return;
			}
			$excess = $total - self::MAX_PER_USER;
			$del = $pdo->prepare("DELETE FROM `{$table}` WHERE `user_id` = ? AND `hidden_at` IS NULL
				ORDER BY (`read_at` IS NULL) ASC, `updated_at` ASC LIMIT {$excess}");
			$del->execute([$userId]);
		} catch (PDOException $e) {
		}
	}

	/** @return array{items: array, total: int, unread: int} */
	public static function browse(int $userId, int $limit = 10, int $offset = 0, bool $unreadOnly = false): array
	{
		$pdo = Database::getInstance();
		$out = ['items' => [], 'total' => 0, 'unread' => 0];
		if (!$pdo || $userId <= 0) {
			return $out;
		}
		$table = self::table();
		$limit = max(1, min(100, $limit));
		$offset = max(0, $offset);
		$where = ' AND `hidden_at` IS NULL' . ($unreadOnly ? ' AND `read_at` IS NULL' : '');

		try {
			$stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `user_id` = ?{$where}
				ORDER BY `updated_at` DESC LIMIT {$limit} OFFSET {$offset}");
			$stmt->execute([$userId]);
			$out['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

			$c = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `user_id` = ?{$where}");
			$c->execute([$userId]);
			$out['total'] = (int) $c->fetchColumn();

			$out['unread'] = self::unreadCount($userId);
		} catch (PDOException $e) {
		}
		return $out;
	}

	public static function unreadCount(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `" . self::table() . "` WHERE `user_id` = ? AND `read_at` IS NULL AND `hidden_at` IS NULL");
			$stmt->execute([$userId]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function freshCount(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `" . self::table() . "` n
				JOIN `" . Database::table('users') . "` u ON u.`id` = n.`user_id`
				WHERE n.`user_id` = ? AND n.`read_at` IS NULL AND n.`hidden_at` IS NULL AND n.`updated_at` > u.`notification_seen_at`");
			$stmt->execute([$userId]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function markSeen(int $userId): void
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return;
		}
		try {
			$pdo->prepare("UPDATE `" . Database::table('users') . "` SET `notification_seen_at` = ? WHERE `id` = ?")
				->execute([time(), $userId]);
		} catch (PDOException $e) {
		}
	}

	public static function markRead(int $userId, array $ids): int
	{
		$pdo = Database::getInstance();
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
		if (!$pdo || $userId <= 0 || !$ids) {
			return 0;
		}
		try {
			$in = implode(',', array_fill(0, count($ids), '?'));
			$stmt = $pdo->prepare("UPDATE `" . self::table() . "`
				SET `read_at` = ?, `open_stack_key` = NULL
				WHERE `user_id` = ? AND `read_at` IS NULL AND `id` IN ({$in})");
			$stmt->execute(array_merge([time(), $userId], $ids));
			return $stmt->rowCount();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function markAllRead(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("UPDATE `" . self::table() . "`
				SET `read_at` = ?, `open_stack_key` = NULL
				WHERE `user_id` = ? AND `read_at` IS NULL");
			$stmt->execute([time(), $userId]);
			return $stmt->rowCount();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function delete(int $userId, array $ids): int
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
		return $ids === [] ? 0 : self::remove($userId, '`id` IN (' . implode(',', $ids) . ')');
	}

	public static function clear(int $userId, bool $readOnly = false): int
	{
		return self::remove($userId, $readOnly ? '`read_at` IS NOT NULL' : '1 = 1');
	}

	public static function withdraw(int $userId, string $groupKey): void
	{
		try {
			Database::getInstance()?->prepare(
				'DELETE FROM `' . self::table() . '` WHERE `user_id` = ? AND `group_key` = ? AND `read_at` IS NULL'
			)->execute([$userId, $groupKey]);
		} catch (PDOException $e) {
			self::reportFailure('withdrawn', $e);
		}
	}

	private static function remove(int $userId, string $where): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return 0;
		}
		$table = self::table();
		$now = time();
		try {
			$hide = $pdo->prepare(
				"UPDATE `{$table}` SET `hidden_at` = ?, `read_at` = COALESCE(`read_at`, ?), `open_stack_key` = NULL
				 WHERE `user_id` = ? AND `dedupe_key` IS NOT NULL AND `hidden_at` IS NULL AND {$where}"
			);
			$hide->execute([$now, $now, $userId]);
			$delete = $pdo->prepare("DELETE FROM `{$table}` WHERE `user_id` = ? AND `dedupe_key` IS NULL AND {$where}");
			$delete->execute([$userId]);
			return $hide->rowCount() + $delete->rowCount();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function prune(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$stmt = $pdo->prepare("DELETE FROM `" . self::table() . "` WHERE `updated_at` < ?");
			$stmt->execute([time() - self::RETENTION]);
			return $stmt->rowCount();
		} catch (PDOException $e) {
			return 0;
		}
	}

	/** @return array<string, array{app?: bool, mail?: bool}> */
	public static function prefs(int $userId): array
	{
		if (array_key_exists($userId, self::$prefsCache)) {
			return self::$prefsCache[$userId];
		}
		self::$prefsCache[$userId] = [];

		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return [];
		}
		try {
			$stmt = $pdo->prepare("SELECT `prefs` FROM `" . Database::table('notification_prefs') . "` WHERE `user_id` = ?");
			$stmt->execute([$userId]);
			$raw = (string) $stmt->fetchColumn();
			$decoded = $raw !== '' ? json_decode($raw, true) : null;
			self::$prefsCache[$userId] = is_array($decoded) ? $decoded : [];
		} catch (PDOException $e) {
		}
		return self::$prefsCache[$userId];
	}

	/** @param list<int> $userIds */
	public static function warmPrefs(array $userIds): void
	{
		$pdo = Database::getInstance();
		$missing = array_values(array_filter(
			array_unique(array_map('intval', $userIds)),
			fn($id) => $id > 0 && !array_key_exists($id, self::$prefsCache)
		));
		if (!$pdo || $missing === []) {
			return;
		}
		try {
			foreach (array_chunk($missing, 1000) as $chunk) {
				$in = implode(',', array_fill(0, count($chunk), '?'));
				$stmt = $pdo->prepare(
					"SELECT `user_id`, `prefs` FROM `" . Database::table('notification_prefs') . "` WHERE `user_id` IN ({$in})"
				);
				$stmt->execute($chunk);
				$loaded = array_fill_keys($chunk, []);
				foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
					$decoded = json_decode((string) $row['prefs'], true);
					$loaded[(int) $row['user_id']] = is_array($decoded) ? $decoded : [];
				}
				self::$prefsCache = $loaded + self::$prefsCache;
			}
		} catch (PDOException $e) {
		}
	}

	public static function savePrefs(int $userId, array $prefs): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId <= 0) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('notification_prefs') . "` (`user_id`, `prefs`, `updated_at`)
				VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `prefs` = VALUES(`prefs`), `updated_at` = VALUES(`updated_at`)");
			$stmt->execute([$userId, json_encode($prefs, JSON_UNESCAPED_UNICODE), time()]);
			self::$prefsCache[$userId] = $prefs;
			return true;
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function allUserIds(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		try {
			$stmt = $pdo->query("SELECT `id` FROM `" . Database::table('users') . "` WHERE `is_active` = 1");
			return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		} catch (PDOException $e) {
			return [];
		}
	}

	/** @return list<array{id: int, email: string, language: string}> */
	public static function activeRecipients(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$default = (string) Database::getSetting('default_language', 'pl');
		try {
			$stmt = $pdo->query(
				"SELECT `id`, `email`, `language` FROM `" . Database::table('users') . "`
				 WHERE `is_active` = 1 AND `email` <> '' ORDER BY `id`"
			);
			return array_values(array_map(
				static fn(array $row): array => [
					'id' => (int) $row['id'],
					'email' => (string) $row['email'],
					'language' => (string) ($row['language'] ?? '') ?: $default,
				],
				$stmt->fetchAll(PDO::FETCH_ASSOC)
			));
		} catch (PDOException $e) {
			return [];
		}
	}
}
