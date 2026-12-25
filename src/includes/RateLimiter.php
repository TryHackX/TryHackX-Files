<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ClientIp.php';

class RateLimiter
{
	private const LIMITS = [
		'auth' => [10, 300],
		'lookup' => [60, 300],
		'write' => [60, 60],
		'read' => [300, 60],
		'password_check' => [60, 60],
		'api' => [120, 60],
		'mail_test' => [6, 3600],
		'login_account' => [10, 900],
		'totp_account' => [10, 900],
		'recovery_same' => [1, 300],
		'reauth_account' => [10, 900],
	];

	private const GC_CHANCE = 50;

	public static function limitsFor(string $category): array
	{
		if ($category === 'password_check') {
			return [max(10, min(1000, (int) Database::getSetting('password_checks_per_minute', '60'))), 60];
		}
		return self::LIMITS[$category] ?? self::LIMITS['read'];
	}

	public static function bucketFor(string $ip, string $category, string $action = ''): string
	{
		$subject = 'ip:' . filehostThrottleKey($ip);
		return $category === 'auth' && $action !== '' ? $subject . '|' . $action : $subject;
	}

	public static function exceeded(string $bucket, string $category): bool
	{
		return self::used($bucket, $category) >= self::limitsFor($category)[0];
	}

	public static function used(string $bucket, string $category): int
	{
		[, $window] = self::limitsFor($category);
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = (defined('DB_PREFIX') ? DB_PREFIX : '') . 'rate_limits';
		$windowStart = intdiv(time(), $window) * $window;
		try {
			$stmt = $pdo->prepare(
				"SELECT `hits` FROM `{$table}` WHERE `bucket` = ? AND `window_start` = ?"
			);
			$stmt->execute([substr($bucket . '|' . $category, 0, 190), $windowStart]);
			return (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return 0;
		}
	}

	public static function clear(string $bucket, string $category): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$table = (defined('DB_PREFIX') ? DB_PREFIX : '') . 'rate_limits';
		try {
			$pdo->prepare("DELETE FROM `{$table}` WHERE `bucket` = ?")->execute([substr($bucket . '|' . $category, 0, 190)]);
		} catch (PDOException $e) {
			error_log('A rate limit could not be cleared: ' . $e->getMessage());
		}
	}

	public static function secondsLeft(string $category): int
	{
		[, $window] = self::limitsFor($category);
		$now = time();
		return max(1, intdiv($now, $window) * $window + $window - $now);
	}

	/** @return array{allowed:bool,limit:int,remaining:int,reset:int} */
	public static function hit(string $bucket, string $category): array
	{
		[$limit, $window] = self::limitsFor($category);
		$now = time();
		$open = ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $now + $window];

		$pdo = Database::getInstance();
		if (!$pdo) {
			return $open;
		}

		$key = substr($bucket . '|' . $category, 0, 190);
		$table = (defined('DB_PREFIX') ? DB_PREFIX : '') . 'rate_limits';
		$windowStart = intdiv($now, $window) * $window;

		try {
			if (random_int(1, self::GC_CHANCE) === 1) {
				$pdo->prepare("DELETE FROM `{$table}` WHERE `window_start` < ?")->execute([$now - 86400]);
			}

			// LAST_INSERT_ID(expr) makes counting and reading one atomic statement.
			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}` (`bucket`, `window_start`, `hits`)
				 VALUES (?, ?, LAST_INSERT_ID(1))
				 ON DUPLICATE KEY UPDATE
					`hits` = LAST_INSERT_ID(IF(`window_start` <> VALUES(`window_start`), 1, `hits` + 1)),
					`window_start` = VALUES(`window_start`)"
			);
			$stmt->execute([$key, $windowStart]);
			$hits = (int) $pdo->lastInsertId();
			if ($hits <= 0) {
				return $open;
			}

			return [
				'allowed' => $hits <= $limit,
				'limit' => $limit,
				'remaining' => max(0, $limit - $hits),
				'reset' => $windowStart + $window,
			];
		} catch (PDOException $e) {
			return $open;
		}
	}

	/** @param (callable(int, string, array<string, string|int>, array<string, mixed>): never)|null $refuse */
	public static function enforce(string $bucket, string $category, ?callable $refuse = null): void
	{
		$r = self::hit($bucket, $category);

		header('X-RateLimit-Limit: ' . $r['limit']);
		header('X-RateLimit-Remaining: ' . $r['remaining']);
		header('X-RateLimit-Reset: ' . $r['reset']);

		if (!$r['allowed']) {
			$retry = max(1, $r['reset'] - time());
			$message = function_exists('__')
				? __('api.rate_limited', ['seconds' => $retry])
				: 'Too many requests. Try again in ' . $retry . ' s.';
			if ($refuse !== null) {
				$refuse(429, $message, ['Retry-After' => $retry], ['code' => 'rate_limited', 'retry_after' => $retry]);
			}
			header('Retry-After: ' . $retry);
			http_response_code(429);
			header('Content-Type: application/json');
			echo json_encode(['success' => false, 'error' => $message, 'retry_after' => $retry]);
			exit;
		}
	}
}
