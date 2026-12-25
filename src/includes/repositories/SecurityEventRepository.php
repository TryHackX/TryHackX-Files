<?php

final class SecurityEventRepository
{
	private static function window(): int
	{
		return (int) Database::getSetting('recaptcha_security_window', 60) * 60;
	}

	public static function count(string $subject, string $type): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		try {
			$find = $pdo->prepare(
				'SELECT `counter`, `last_updated_at` FROM `' . Database::table('security_events') . '` WHERE `ip_address` = ? AND `event_type` = ?'
			);
			$find->execute([$subject, $type]);
			$event = $find->fetch(PDO::FETCH_ASSOC);
		} catch (PDOException) {
			return 0;
		}
		if (!$event) {
			return 0;
		}
		if (time() > (int) $event['last_updated_at'] + self::window()) {
			self::clear($subject, $type);
			return 0;
		}
		return (int) $event['counter'];
	}

	public static function secondsLeft(string $subject, string $type): int
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return 0;
		}
		$find = $pdo->prepare(
			'SELECT `last_updated_at` FROM `' . Database::table('security_events') . '` WHERE `ip_address` = ? AND `event_type` = ?'
		);
		$find->execute([$subject, $type]);
		return max(0, (int) $find->fetchColumn() + self::window() - time());
	}

	public static function add(string $subject, string $type): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		$now = time();
		try {
			$pdo->prepare(
				'INSERT INTO `' . Database::table('security_events') . '` (`ip_address`, `event_type`, `counter`, `last_updated_at`)
				 VALUES (?, ?, 1, ?)
				 ON DUPLICATE KEY UPDATE `counter` = IF(`last_updated_at` + ? < ?, 1, `counter` + 1), `last_updated_at` = ?'
			)->execute([$subject, $type, $now, self::window(), $now, $now]);
		} catch (PDOException $e) {
			error_log('A failed attempt could not be counted: ' . $e->getMessage());
		}
	}

	public static function clear(string $subject, string $type): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			$pdo->prepare('DELETE FROM `' . Database::table('security_events') . '` WHERE `ip_address` = ? AND `event_type` = ?')
				->execute([$subject, $type]);
		} catch (PDOException $e) {
			error_log('The count of failed attempts could not be cleared: ' . $e->getMessage());
		}
	}
}
