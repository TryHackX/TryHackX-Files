<?php

final class RememberTokenRepository
{
	public const COOKIE = 'fh_remember';

	public const UNAVAILABLE = -1;

	private const ROTATION_GRACE_SECONDS = 600;

	private const HARD_MAX_DAYS = 365;
	private const MAX_PER_USER = 10;

	public const DURATIONS = [0, 1800, 3600, 10800, 86400, 604800, 2592000, -1];

	public static function enabled(): bool
	{
		return (string) Database::getSetting('login_remember_enabled', '1') === '1';
	}

	public static function maxLifetime(): int
	{
		$days = (int) Database::getSetting('login_remember_max_days', 30);
		return max(1, min(self::HARD_MAX_DAYS, $days)) * 86400;
	}

	public static function resolveLifetime(int $requested): int
	{
		if (!self::enabled() || $requested === 0) {
			return 0;
		}
		$maximum = self::maxLifetime();
		if ($requested < 0) {
			return $maximum;
		}
		return min($requested, $maximum);
	}

	public static function issue(int $userId, int $lifetimeSeconds, string $ip, string $userAgent): string
	{
		$lifetime = self::resolveLifetime($lifetimeSeconds);
		if ($userId < 1 || $lifetime <= 0) {
			return '';
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return '';
		}

		$series = bin2hex(random_bytes(32));
		$secret = bin2hex(random_bytes(32));
		$now = time();
		try {
			$pdo->prepare(
				"INSERT INTO `" . Database::table('remember_tokens') . "`
				 (`user_id`,`series`,`token_hash`,`expires_at`,`created_at`,`last_used_at`,
				  `last_ip`,`user_agent`)
				 VALUES (?,?,?,?,?,?,?,?)"
			)->execute([
				$userId,
				hash('sha256', $series),
				hash('sha256', $secret),
				$now + $lifetime,
				$now,
				$now,
				mb_substr($ip, 0, 45),
				self::describeAgent($userAgent),
			]);
		} catch (Throwable $e) {
			error_log('Persistent sign-in could not be stored: ' . $e->getMessage());
			return '';
		}

		self::prune($userId);
		return $series . ':' . $secret;
	}

	// Computed, not drawn: a device that comes with the previous secret is one step behind and no thief.
	private static function successor(string $seriesHash, string $secret): string
	{
		return Crypto::sign('remember-rotation', $seriesHash . ':' . $secret);
	}

	/** @return array{0:int,1:string,2:int} */
	public static function consume(string $cookie, string $ip, string $userAgent): array
	{
		$parts = explode(':', $cookie, 2);
		if (count($parts) !== 2
			|| preg_match('/\A[a-f0-9]{64}\z/D', $parts[0]) !== 1
			|| preg_match('/\A[a-f0-9]{64}\z/D', $parts[1]) !== 1) {
			return [0, '', 0];
		}
		[$series, $secret] = $parts;
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [self::UNAVAILABLE, '', 0];
		}
		$table = Database::table('remember_tokens');
		$seriesHash = hash('sha256', $series);
		$now = time();

		try {
			$pdo->beginTransaction();
			$read = $pdo->prepare(
				"SELECT `id`,`user_id`,`token_hash`,`expires_at`,`last_used_at` FROM `{$table}`
				 WHERE `series` = ? FOR UPDATE"
			);
			$read->execute([$seriesHash]);
			$row = $read->fetch(PDO::FETCH_ASSOC);
			if (!$row) {
				$pdo->commit();
				return [0, '', 0];
			}
			if ((int) $row['expires_at'] <= $now) {
				$pdo->prepare("DELETE FROM `{$table}` WHERE `id` = ?")->execute([$row['id']]);
				$pdo->commit();
				return [0, '', 0];
			}
			if (!hash_equals((string) $row['token_hash'], hash('sha256', $secret))) {
				$successor = self::successor($seriesHash, $secret);
				if ((int) ($row['last_used_at'] ?? 0) >= $now - self::ROTATION_GRACE_SECONDS
					&& hash_equals((string) $row['token_hash'], hash('sha256', $successor))) {
					$pdo->commit();
					return [(int) $row['user_id'], $series . ':' . $successor, (int) $row['expires_at']];
				}
				$userId = (int) $row['user_id'];
				$pdo->prepare("DELETE FROM `{$table}` WHERE `user_id` = ?")->execute([$userId]);
				AccountCredentials::advanceSessionVersion($pdo, $userId);
				$pdo->prepare(
					"UPDATE `" . Database::table('users') . "` SET `devices_ended_at` = ? WHERE `id` = ?"
				)->execute([$now, $userId]);
				$pdo->commit();
				self::reportReuse($userId, $ip);
				return [0, '', 0];
			}

			$replacement = self::successor($seriesHash, $secret);
			$pdo->prepare(
				"UPDATE `{$table}` SET `token_hash` = ?, `last_used_at` = ?, `last_ip` = ?,
				 `user_agent` = ? WHERE `id` = ?"
			)->execute([
				hash('sha256', $replacement),
				$now,
				mb_substr($ip, 0, 45),
				self::describeAgent($userAgent),
				$row['id'],
			]);
			$pdo->commit();
			return [(int) $row['user_id'], $series . ':' . $replacement, (int) $row['expires_at']];
		} catch (Throwable $e) {
			try {
				if ($pdo->inTransaction()) {
					$pdo->rollBack();
				}
			} catch (Throwable) {
			}
			error_log('Persistent sign-in lookup failed: ' . $e->getMessage());
			return [self::UNAVAILABLE, '', 0];
		}
	}

	public static function remainingLifetime(string $cookie, int $userId): int
	{
		$parts = explode(':', $cookie, 2);
		if ($userId < 1 || count($parts) !== 2
			|| preg_match('/\A[a-f0-9]{64}\z/D', $parts[0]) !== 1
			|| preg_match('/\A[a-f0-9]{64}\z/D', $parts[1]) !== 1) {
			return 0;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		[$series, $secret] = $parts;
		$seriesHash = hash('sha256', $series);
		try {
			$stmt = $pdo->prepare(
				"SELECT `user_id`, `token_hash`, `expires_at`, `last_used_at` FROM `"
				. Database::table('remember_tokens') . "` WHERE `series` = ?"
			);
			$stmt->execute([$seriesHash]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
		} catch (Throwable $e) {
			return 0;
		}
		$now = time();
		if (!$row || (int) $row['user_id'] !== $userId || (int) $row['expires_at'] <= $now) {
			return 0;
		}
		$current = hash_equals((string) $row['token_hash'], hash('sha256', $secret));
		$justRotated = !$current
			&& (int) ($row['last_used_at'] ?? 0) >= $now - self::ROTATION_GRACE_SECONDS
			&& hash_equals((string) $row['token_hash'], hash('sha256', self::successor($seriesHash, $secret)));
		return $current || $justRotated ? (int) $row['expires_at'] - $now : 0;
	}

	public static function forget(string $cookie): void
	{
		$series = explode(':', $cookie, 2)[0] ?? '';
		if (preg_match('/\A[a-f0-9]{64}\z/D', $series) !== 1) {
			return;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$pdo->prepare(
				"DELETE FROM `" . Database::table('remember_tokens') . "` WHERE `series` = ?"
			)->execute([hash('sha256', $series)]);
		} catch (Throwable $e) {
			error_log('Persistent sign-in could not be cleared: ' . $e->getMessage());
		}
	}

	public static function forgetUser(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return 0;
		}
		try {
			$statement = $pdo->prepare(
				"DELETE FROM `" . Database::table('remember_tokens') . "` WHERE `user_id` = ?"
			);
			$statement->execute([$userId]);
			return $statement->rowCount();
		} catch (Throwable $e) {
			error_log('Persistent sign-in could not be revoked: ' . $e->getMessage());
			return 0;
		}
	}

	public static function forgetAll(): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$statement = $pdo->query(
				"DELETE FROM `" . Database::table('remember_tokens') . "`"
			);
			return $statement === false ? 0 : $statement->rowCount();
		} catch (Throwable $e) {
			error_log('Persistent sign-in could not be revoked globally: ' . $e->getMessage());
			return 0;
		}
	}

	private static function seriesHash(string $cookie): string
	{
		$series = explode(':', $cookie, 2)[0];
		return preg_match('/\A[a-f0-9]{64}\z/D', $series) === 1 ? hash('sha256', $series) : '';
	}

	public static function signInOf(string $cookie): int
	{
		$stmt = Database::getInstance()->prepare('SELECT `sign_in_id` FROM `' . Database::table('remember_tokens') . '` WHERE `series` = ?');
		$stmt->execute([self::seriesHash($cookie)]);
		return (int) $stmt->fetchColumn();
	}

	public static function link(string $cookie, int $signIn): void
	{
		if ($signIn > 0) {
			Database::getInstance()->prepare('UPDATE `' . Database::table('remember_tokens') . '` SET `sign_in_id` = ? WHERE `series` = ?')
				->execute([$signIn, self::seriesHash($cookie)]);
		}
	}

	public static function forgetOthers(int $userId, string $currentCookie): int
	{
		$series = explode(':', $currentCookie, 2)[0] ?? '';
		if (preg_match('/\A[a-f0-9]{64}\z/D', $series) !== 1) {
			return self::forgetUser($userId);
		}
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return 0;
		}
		try {
			$statement = $pdo->prepare(
				"DELETE FROM `" . Database::table('remember_tokens') . "`
				 WHERE `user_id` = ? AND `series` <> ?"
			);
			$statement->execute([$userId, hash('sha256', $series)]);
			return $statement->rowCount();
		} catch (Throwable $e) {
			error_log('Persistent sign-in could not be revoked: ' . $e->getMessage());
			return 0;
		}
	}

	public static function prune(int $userId = 0): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$table = Database::table('remember_tokens');
		$removed = 0;
		try {
			$expired = $pdo->prepare("DELETE FROM `{$table}` WHERE `expires_at` <= ?");
			$expired->execute([time()]);
			$removed = $expired->rowCount();

			if ($userId > 0) {
				$keep = $pdo->prepare(
					"SELECT `id` FROM `{$table}` WHERE `user_id` = ?
					 ORDER BY COALESCE(`last_used_at`, `created_at`) DESC, `id` DESC LIMIT " . self::MAX_PER_USER
				);
				$keep->execute([$userId]);
				$keepIds = array_map('intval', $keep->fetchAll(PDO::FETCH_COLUMN));
				if ($keepIds !== []) {
					$placeholders = implode(',', array_fill(0, count($keepIds), '?'));
					$trim = $pdo->prepare(
						"DELETE FROM `{$table}` WHERE `user_id` = ?
						 AND `id` NOT IN ({$placeholders})"
					);
					$trim->execute(array_merge([$userId], $keepIds));
					$removed += $trim->rowCount();
				}
			}
		} catch (Throwable $e) {
			error_log('Persistent sign-in prune failed: ' . $e->getMessage());
		}
		return $removed;
	}

	public static function sendCookie(string $value, int $lifetimeSeconds): void
	{
		if (headers_sent() || PHP_SAPI === 'cli') {
			return;
		}
		$secure = function_exists('isRequestSecure') ? isRequestSecure() : true;
		if ($value === '') {
			setcookie(self::COOKIE, '', [
				'expires' => 1,
				'path' => '/',
				'secure' => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			]);
			unset($_COOKIE[self::COOKIE]);
			return;
		}
		setcookie(self::COOKIE, $value, [
			'expires' => time() + max(60, $lifetimeSeconds),
			'path' => '/',
			'secure' => $secure,
			'httponly' => true,
			'samesite' => 'Lax',
		]);
		$_COOKIE[self::COOKIE] = $value;
	}

	public static function presentedCookie(): string
	{
		$raw = $_COOKIE[self::COOKIE] ?? '';
		return is_string($raw) && strlen($raw) === 129 ? $raw : '';
	}

	private static function describeAgent(string $userAgent): string
	{
		$clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($userAgent)) ?? '';
		return mb_substr($clean, 0, 255);
	}

	private static function reportReuse(int $userId, string $ip): void
	{
		try {
			Database::logAudit(
				'remember_token_reuse',
				'every persistent sign-in for this account was revoked; cookie replayed from '
				. ($ip !== '' ? $ip : 'an unknown address'),
				$userId
			);
		} catch (Throwable $e) {
			error_log('Could not record a persistent sign-in replay: ' . $e->getMessage());
		}
		Notifications::send($userId, 'security.devices', [
			'data' => ['ip' => $ip !== '' ? $ip : '?', 'when' => ['moment' => time()]],
			'link' => defined('APP_URL') ? APP_URL . '/panel.php?tab=user' : '',
		]);
	}

	public static function takeEndedNotice(int $userId): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $userId < 1) {
			return 0;
		}
		$users = Database::table('users');
		try {
			$read = $pdo->prepare("SELECT `devices_ended_at` FROM `{$users}` WHERE `id` = ?");
			$read->execute([$userId]);
			$endedAt = (int) $read->fetchColumn();
			if ($endedAt > 0) {
				$pdo->prepare("UPDATE `{$users}` SET `devices_ended_at` = NULL WHERE `id` = ?")->execute([$userId]);
			}
			return $endedAt;
		} catch (PDOException $e) {
			return 0;
		}
	}
}
