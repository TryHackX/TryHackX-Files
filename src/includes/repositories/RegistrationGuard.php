<?php

require_once __DIR__ . '/../ClientIp.php';

final class RegistrationGuard
{
	public static function domainMode(): string
	{
		$mode = (string) Database::getSetting('email_domain_mode', 'off');
		return in_array($mode, ['whitelist', 'blacklist'], true) ? $mode : 'off';
	}

	public static function domainList(): array
	{
		$raw = (string) Database::getSetting('email_domain_list', '');
		$parts = preg_split('/[\s,;]+/', mb_strtolower($raw)) ?: [];
		return array_values(array_filter(array_map(
			fn($d) => ltrim(trim($d), '@'),
			$parts
		)));
	}

	public static function checkDomain(string $email): ?string
	{
		$mode = self::domainMode();
		if ($mode === 'off') {
			return null;
		}
		$list = self::domainList();
		if (!$list) {
			return null; // An empty list allows everyone.
		}

		$at = strrpos($email, '@');
		if ($at === false) {
			return __('api.bad_email');
		}
		$domain = mb_strtolower(substr($email, $at + 1));

		$matches = false;
		foreach ($list as $d) {
			if ($domain === $d || str_ends_with($domain, '.' . $d)) {
				$matches = true;
				break;
			}
		}

		if ($mode === 'whitelist' && !$matches) {
			return __('api.domain_not_allowed');
		}
		if ($mode === 'blacklist' && $matches) {
			return __('api.domain_blocked');
		}
		return null;
	}

	public static function ipLimit(): int
	{
		return max(0, (int) Database::getSetting('reg_ip_limit', 0));
	}

	public static function ipWindowDays(): int
	{
		return max(1, (int) Database::getSetting('reg_ip_window_days', 90));
	}

	public static function registrationKey(string $ip): ?string
	{
		$ip = trim($ip);
		return $ip === '' ? null : filehostThrottleKey($ip);
	}

	public static function checkIp(string $ip): ?string
	{
		$limit = self::ipLimit();
		$key = self::registrationKey($ip);
		if ($limit <= 0 || $key === null) {
			return null;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$since = time() - (self::ipWindowDays() * 86400);
		$values = array_values(array_unique([$key, trim($ip)]));
		try {
			$stmt = $pdo->prepare("SELECT COUNT(*) FROM `" . Database::table('users')
				. "` WHERE `registered_ip` IN (" . implode(',', array_fill(0, count($values), '?'))
				. ") AND `created_at` > ?");
			$stmt->execute(array_merge($values, [$since]));
			$count = (int) $stmt->fetchColumn();
		} catch (PDOException $e) {
			return null;
		}

		if ($count >= $limit) {
			return __('api.ip_account_limit', ['n' => $limit, 'time' => Lang::days(self::ipWindowDays())]);
		}
		return null;
	}

	public static function releaseDays(): int
	{
		return max(0, (int) Database::getSetting('email_release_days', 0));
	}

	public static function checkReserved(string $email, ?int $userId = null): ?string
	{
		$days = self::releaseDays();
		if ($days <= 0) {
			return null;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		try {
			$stmt = $pdo->prepare("SELECT `released_at` FROM `" . Database::table('email_reservations')
				. "` WHERE `email` = ? AND (`user_id` IS NULL OR `user_id` <> ?)");
			$stmt->execute([mb_strtolower($email), $userId ?? 0]);
			$releasedAt = $stmt->fetchColumn();
		} catch (PDOException $e) {
			return null;
		}

		if ($releasedAt && (time() - (int) $releasedAt) < ($days * 86400)) {
			$left = (int) ceil((($days * 86400) - (time() - (int) $releasedAt)) / 86400);
			return __('api.email_reserved', ['time' => Lang::days($left)]);
		}
		return null;
	}

	public static function reserve(string $email, ?int $userId = null): void
	{
		if (self::releaseDays() <= 0 || trim($email) === '') {
			return;
		}
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$stmt = $pdo->prepare("INSERT INTO `" . Database::table('email_reservations')
				. "` (`email`, `user_id`, `released_at`) VALUES (?, ?, ?)
				ON DUPLICATE KEY UPDATE `user_id` = VALUES(`user_id`), `released_at` = VALUES(`released_at`)");
			$stmt->execute([mb_strtolower(trim($email)), $userId, time()]);
		} catch (PDOException $e) {
		}
	}

	public static function forgetAccount(PDO $pdo, int $userId): void
	{
		$pdo->prepare("DELETE FROM `" . Database::table('email_reservations') . "` WHERE `user_id` = ?")->execute([$userId]);
	}

	public static function checkEmail(string $email, ?int $userId = null): ?string
	{
		return self::checkDomain($email) ?? self::checkReserved($email, $userId);
	}
}
