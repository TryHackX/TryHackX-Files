<?php

require_once __DIR__ . '/../ClientIp.php';

final class BanRepository
{
	public const TYPES = ['ip', 'email', 'username'];
	public const LONGEST_SECONDS = 10 * 365 * 86400;

	public static function isAddress(string $value): bool
	{
		if (preg_match('#\A(.+)/64\z#', $value, $match) === 1) {
			return filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		}
		return filter_var($value, FILTER_VALIDATE_IP) !== false;
	}

	public static function coversVisitor(string $address): bool
	{
		return self::normaliseIpValue($address) === filehostThrottleKey(getClientIP());
	}

	public static function normaliseIpValue(string $value): string
	{
		$value = trim($value);
		if (preg_match('#\A(.+)/64\z#', $value, $match) === 1
			&& filter_var($match[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
			return filehostThrottleKey($match[1]);
		}
		if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
			return filehostThrottleKey($value);
		}
		return $value;
	}

	public static function add(
		string $type,
		string $value,
		?int $expiresAt = null,
		string $reason = '',
		?int $userId = null
	): bool {
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		if ($type === 'ip') {
			$value = self::normaliseIpValue($value);
		}
		$table = Database::table('blacklists');
		try {
			$stmt = $pdo->prepare("INSERT INTO `{$table}` (`type`, `value`, `created_at`, `expires_at`, `reason`, `user_id`) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `expires_at`=VALUES(`expires_at`), `reason`=VALUES(`reason`), `created_at`=VALUES(`created_at`), `user_id`=VALUES(`user_id`)");
			return $stmt->execute([$type, $value, time(), $expiresAt, $reason, $userId]);
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function remove(int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('blacklists');
		try {
			$stmt = $pdo->prepare("DELETE FROM `{$table}` WHERE `id` = ?");
			return $stmt->execute([$id]);
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function find(int $id): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$stmt = $pdo->prepare("SELECT * FROM `" . Database::table('blacklists') . "` WHERE `id` = ?");
		$stmt->execute([$id]);
		return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
	}

	/** @return list<array{type: string, value: string}> */
	public static function liftForAccount(int $userId, string $username, string $email): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$table = Database::table('blacklists');
		$stmt = $pdo->prepare(
			"SELECT `id`, `type`, `value`, `expires_at` FROM `{$table}`
			 WHERE (`type` = 'username' AND `value` = ?)
			    OR (`type` = 'email' AND `value` = ?)
			    OR `user_id` = ?
			 ORDER BY `type`, `value`"
		);
		$stmt->execute([$username, $email, $userId]);
		$lifted = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			if (self::remove((int) $row['id']) && (!$row['expires_at'] || (int) $row['expires_at'] >= time())) {
				$lifted[] = ['type' => (string) $row['type'], 'value' => (string) $row['value']];
			}
		}
		return $lifted;
	}

	public static function isBanned(string $type, string $value): bool
	{
		return self::details($type, $value) !== null;
	}

	public static function details(string $type, string $value): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$table = Database::table('blacklists');
		$values = [$value];
		if ($type === 'ip') {
			$values[] = filehostThrottleKey(trim($value));
			$values = array_values(array_unique($values));
		}
		try {
			$stmt = $pdo->prepare(
				"SELECT * FROM `{$table}` WHERE `type` = ? AND `value` IN ("
				. implode(',', array_fill(0, count($values), '?')) . ")"
			);
			$stmt->execute(array_merge([$type], $values));
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
				if ($row['expires_at'] && $row['expires_at'] < time()) {
					$pdo->prepare("DELETE FROM `{$table}` WHERE `id` = ?")->execute([$row['id']]);
					continue;
				}
				return $row;
			}
			return null;
		} catch (PDOException $e) {
			return null;
		}
	}

	public static function list(int $page = 1, int $limit = 20, string $search = ''): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['bans' => [], 'total' => 0];
		}

		$table = Database::table('blacklists');
		$offset = (max(1, $page) - 1) * $limit;
		$where = '';
		$filter = [];
		$search = trim($search);
		if ($search !== '') {
			$where = "WHERE `value` LIKE :part ESCAPE '!'";
			$filter[':part'] = Database::likeContains($search);
			if (self::isAddress($search)) {
				$where .= " OR (`type` = 'ip' AND `value` = :network)";
				$filter[':network'] = self::normaliseIpValue($search);
			}
		}

		try {
			$pdo->exec("DELETE FROM `{$table}` WHERE `expires_at` IS NOT NULL AND `expires_at` < " . time());

			$count = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` {$where}");
			$count->execute($filter);
			$total = (int) $count->fetchColumn();

			$stmt = $pdo->prepare(
				"SELECT * FROM `{$table}` {$where} ORDER BY `created_at` DESC, `id` DESC LIMIT :limit OFFSET :offset"
			);
			foreach ($filter as $name => $value) {
				$stmt->bindValue($name, $value, PDO::PARAM_STR);
			}
			$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
			$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
			$stmt->execute();

			return ['bans' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
		} catch (PDOException $e) {
			return ['bans' => [], 'total' => 0];
		}
	}
}
