<?php

require_once __DIR__ . '/../SessionAuth.php';

final class SignInRepository
{
	public const KEPT_DAYS = 90;
	public const REPORT_HOURS = 72;
	private const SEEN_EVERY = 300;
	private const LETTER_EVERY = 86400;

	private const BROWSERS = [
		'Edg' => 'Edge', 'OPR/' => 'Opera', 'Opera' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Vivaldi' => 'Vivaldi',
		'Firefox/' => 'Firefox', 'FxiOS' => 'Firefox', 'Chrome/' => 'Chrome', 'CriOS' => 'Chrome', 'Safari/' => 'Safari',
	];
	private const SYSTEMS = [
		'Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Macintosh' => 'macOS',
		'CrOS' => 'ChromeOS', 'Linux' => 'Linux',
	];

	private static function table(): string
	{
		return Database::table('sign_ins');
	}

	public static function browser(string $agent): string
	{
		$first = static function (array $names) use ($agent): string {
			foreach ($names as $mark => $name) {
				if (str_contains($agent, $mark)) {
					return $name;
				}
			}
			return '';
		};
		return implode(', ', array_filter([$first(self::BROWSERS), $first(self::SYSTEMS)]));
	}

	public static function network(string $ip): string
	{
		$packed = (string) @inet_pton($ip);
		if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
			$packed = substr($packed, 12);
		}
		return $packed === '' ? '' : Crypto::sign('sign-in-network', substr($packed, 0, strlen($packed) === 4 ? 2 : 4));
	}

	public static function open(int $userId, int $known, bool $announce): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return 0;
		}
		$ip = mb_substr(function_exists('getClientIP') ? getClientIP() : '', 0, 45);
		$agent = mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim(mb_scrub((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8'))) ?? '', 0, 255);
		$browser = self::browser($agent);
		$network = self::network($ip);
		$now = time();
		$table = self::table();
		try {
			$new = $announce && self::isNew($pdo, $userId, $browser, $network, $now);
			$own = $pdo->prepare("SELECT `id` FROM `{$table}` WHERE `id` = ? AND `user_id` = ?");
			$own->execute([$known, $userId]);
			$id = (int) $own->fetchColumn();
			if ($id > 0) {
				$pdo->prepare(
					"UPDATE `{$table}` SET `browser` = ?, `network` = ?, `user_agent` = ?, `last_ip` = ?, `last_seen_at` = ?, `ended_at` = NULL WHERE `id` = ?"
				)->execute([$browser, $network, $agent, $ip, $now, $id]);
			} else {
				$pdo->prepare(
					"INSERT INTO `{$table}` (`user_id`, `browser`, `network`, `user_agent`, `last_ip`, `created_at`, `last_seen_at`) VALUES (?, ?, ?, ?, ?, ?, ?)"
				)->execute([$userId, $browser, $network, $agent, $ip, $now, $now]);
				$id = (int) $pdo->lastInsertId();
			}
			if ($new) {
				self::announce($pdo, $userId, $id, $browser, $ip, $now);
			}
			return $id;
		} catch (PDOException $e) {
			error_log('A sign-in could not be written down: ' . $e->getMessage());
			return 0;
		}
	}

	private static function isNew(PDO $pdo, int $userId, string $browser, string $network, int $now): bool
	{
		$seen = $pdo->prepare(
			'SELECT COUNT(*) AS `all`, COALESCE(SUM(`browser` = ?), 0) AS `browser`, COALESCE(SUM(`network` = ?), 0) AS `network`
			 FROM `' . self::table() . '` WHERE `user_id` = ? AND `last_seen_at` > ?'
		);
		$seen->execute([$browser, $network, $userId, $now - self::KEPT_DAYS * 86400]);
		$known = $seen->fetch(PDO::FETCH_ASSOC);
		return (int) $known['all'] > 0 && ((int) $known['browser'] === 0 || (int) $known['network'] === 0);
	}

	private static function announce(PDO $pdo, int $userId, int $id, string $browser, string $ip, int $now): void
	{
		$table = self::table();
		$told = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE `user_id` = ? AND `noticed_at` > ? LIMIT 1");
		$told->execute([$userId, $now - self::LETTER_EVERY]);
		$letter = [];
		if ($told->fetchColumn() === false) {
			$token = bin2hex(random_bytes(32));
			$pdo->prepare("UPDATE `{$table}` SET `noticed_at` = ?, `report_token` = ? WHERE `id` = ?")->execute([$now, hash('sha256', $token), $id]);
			$letter = ['link' => filehostUrl('/api.php?action=user_not_me&token=' . $token), 'button' => 'notif.mail.not_me'];
		}
		Notifications::send($userId, 'security.login', [
			'data' => [
				'device' => $browser !== '' ? $browser : ['texts' => ['panel.acct.device_unknown']],
				'ip' => $ip !== '' ? $ip : '?',
				'when' => ['moment' => $now],
			],
			'link' => filehostUrl('/panel.php?tab=user'),
			'channels' => $letter === [] ? ['app'] : ['app', 'mail'],
			'letter' => $letter,
		]);
	}

	public static function seen(int $id, int $lastSeen): void
	{
		if ($lastSeen >= time() - self::SEEN_EVERY) {
			return;
		}
		try {
			Database::getInstance()->prepare('UPDATE `' . self::table() . '` SET `last_seen_at` = ?, `last_ip` = ? WHERE `id` = ?')
				->execute([time(), mb_substr(getClientIP(), 0, 45), $id]);
		} catch (PDOException $e) {
			error_log('A sign-in could not be refreshed: ' . $e->getMessage());
		}
	}

	/** @return list<array{id: int, name: string, agent: string, ip: string, seen: int, until: int, current: bool}> */
	public static function active(int $userId, int $current): array
	{
		$tokens = '`' . Database::table('remember_tokens') . '` r WHERE r.`user_id` = s.`user_id` AND r.`sign_in_id` = s.`id` AND r.`expires_at` > ?';
		$now = time();
		$rows = Database::getInstance()->prepare(
			"SELECT s.*, (SELECT MAX(r.`expires_at`) FROM {$tokens}) AS `until` FROM `" . self::table() . "` s
			 WHERE s.`user_id` = ? AND s.`ended_at` IS NULL AND (s.`id` = ? OR s.`last_seen_at` > ? OR EXISTS (SELECT 1 FROM {$tokens}))
			 ORDER BY s.`last_seen_at` DESC, s.`id` DESC"
		);
		$rows->execute([$now, $userId, $current, self::idleSince(), $now]);
		return array_map(static fn(array $row): array => [
			'id' => (int) $row['id'],
			'name' => $row['browser'] !== '' ? (string) $row['browser'] : __('panel.acct.device_unknown'),
			'agent' => (string) $row['user_agent'],
			'ip' => (string) $row['last_ip'],
			'seen' => (int) $row['last_seen_at'],
			'until' => max(0, (int) $row['until']),
			'current' => (int) $row['id'] === $current,
		], $rows->fetchAll(PDO::FETCH_ASSOC));
	}

	public static function end(int $userId, int $id): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $id < 1) {
			return false;
		}
		$pdo->beginTransaction();
		try {
			$ended = self::endWhere($pdo, '`user_id` = ? AND `id` = ?', [$userId, $id]);
			$pdo->prepare('DELETE FROM `' . Database::table('remember_tokens') . '` WHERE `user_id` = ? AND `sign_in_id` = ?')->execute([$userId, $id]);
			$pdo->commit();
			return $ended > 0;
		} catch (PDOException $e) {
			$pdo->rollBack();
			error_log('A sign-in could not be ended: ' . $e->getMessage());
			return false;
		}
	}

	private static function idleSince(): int
	{
		return time() - SessionAuth::idleSeconds() - self::SEEN_EVERY;
	}

	public static function closeIdle(): int
	{
		$close = Database::getInstance()->prepare(
			'UPDATE `' . self::table() . '` s LEFT JOIN `' . Database::table('remember_tokens') . "` r
				ON r.`user_id` = s.`user_id` AND r.`sign_in_id` = s.`id` AND r.`expires_at` > ?
			 SET s.`ended_at` = s.`last_seen_at`, s.`last_ip` = '', s.`user_agent` = ''
			 WHERE s.`ended_at` IS NULL AND r.`id` IS NULL AND s.`last_seen_at` < ?"
		);
		$close->execute([time(), self::idleSince()]);
		return $close->rowCount();
	}

	public static function endAll(PDO $pdo, int $userId): void
	{
		self::endWhere($pdo, '`user_id` = ?', [$userId]);
	}

	/** @param list<int> $values */
	private static function endWhere(PDO $pdo, string $condition, array $values): int
	{
		$end = $pdo->prepare(
			'UPDATE `' . self::table() . "` SET `ended_at` = ?, `last_ip` = '', `user_agent` = '' WHERE {$condition} AND `ended_at` IS NULL"
		);
		$end->execute([time(), ...$values]);
		return $end->rowCount();
	}

	/** @return array{id: int, user_id: int, name: string, at: int}|null */
	public static function reported(string $token): ?array
	{
		if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
			return null;
		}
		$found = Database::getInstance()->prepare(
			'SELECT `id`, `user_id`, `browser`, `noticed_at` FROM `' . self::table() . '` WHERE `report_token` = ? AND `noticed_at` > ?'
		);
		$found->execute([hash('sha256', $token), time() - self::REPORT_HOURS * 3600]);
		$row = $found->fetch(PDO::FETCH_ASSOC);
		return $row === false ? null : [
			'id' => (int) $row['id'],
			'user_id' => (int) $row['user_id'],
			'name' => $row['browser'] !== '' ? (string) $row['browser'] : __('panel.acct.device_unknown'),
			'at' => (int) $row['noticed_at'],
		];
	}

	public static function shutOut(string $token): int
	{
		$pdo = Database::getInstance();
		$pdo->beginTransaction();
		try {
			$found = $pdo->prepare('SELECT `user_id` FROM `' . self::table() . '` WHERE `report_token` = ? AND `noticed_at` > ? FOR UPDATE');
			$found->execute([hash('sha256', $token), time() - self::REPORT_HOURS * 3600]);
			$userId = (int) $found->fetchColumn();
			if ($userId < 1 || !AccountCredentials::replacePasswordHashInTransaction($pdo, $userId, PasswordPolicy::hash(bin2hex(random_bytes(32))))) {
				$pdo->rollBack();
				return 0;
			}
			$pdo->prepare('DELETE FROM `' . self::table() . '` WHERE `report_token` = ?')->execute([hash('sha256', $token)]);
			$pdo->commit();
			return $userId;
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			error_log('An account could not be closed to others: ' . $e->getMessage());
			return 0;
		}
	}
}
