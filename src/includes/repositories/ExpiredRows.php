<?php

final class ExpiredRows
{
	private const DAY = 86400;
	private const PER_STATEMENT = 5000;

	/** @return array<string, int> */
	public static function delete(): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$now = time();
		$setting = static fn(string $key, int $default): int => (int) Database::getSetting($key, $default);
		$downloadTtl = $setting('download_token_ttl', 900);
		$reservations = $now - 30 * self::DAY;

		$jobs = [
			'upload_tokens' => ['created_at', $now - $setting('recaptcha_token_lifetime', 120) * 60],
			'upload_passwords' => ['created_at', $now - 2 * UploadPasswords::LIFETIME],
			'download_tokens' => ['created_at', $now - $downloadTtl, '`used` = 0'],
			'used_download_tokens' => [
				'created_at', $now - max(self::DAY, $downloadTtl, $setting('download_resume_hours', 24) * 3600), '', 'download_tokens',
			],
			'active_downloads' => ['heartbeat_at', $now - 4 * 3600],
			'active_uploads' => ['updated_at', $now - 4 * 3600],
			'recovery_attempts' => ['attempted_at', $now - 3 * self::DAY],
			'upload_storage_reservations' => ['expires_at', $now],
			'download_reservations' => ['finished_at', $reservations],
			'security_events' => ['last_updated_at', $now - max(self::DAY, $setting('recaptcha_security_window', 60) * 60)],
			'email_reservations' => ['released_at', $now - RegistrationGuard::releaseDays() * self::DAY + 1],
			'api_keys' => ['expires_at', $now - 30 * self::DAY],
			'sign_ins' => ['last_seen_at', $now - SignInRepository::KEPT_DAYS * self::DAY],
			'webhook_deliveries' => ['created_at', $now - 30 * self::DAY, "`status` IN ('delivered', 'failed')"],
			'webhook_waiting' => [
				'created_at',
				$now - 7 * self::DAY,
				"`status` = 'pending' AND `webhook_id` IN (SELECT `id` FROM `" . Database::table('webhooks') . '` WHERE `is_active` = 0)',
				'webhook_deliveries',
			],
		];
		foreach (['day' => 3, 'week' => 15, 'month' => 63, 'year' => 732] as $period => $days) {
			$jobs["transfer_quota_{$period}"] = ['updated_at', $now - $days * self::DAY, "`period` = '{$period}'", 'transfer_quota_usage'];
		}

		$deleted = [];
		try {
			$effects = $pdo->prepare(
				'DELETE e FROM `' . Database::table('download_reservation_effects') . '` e
				 JOIN `' . Database::table('download_reservations') . '` r ON r.`id` = e.`reservation_id`
				 WHERE r.`finished_at` < ?'
			);
			$effects->execute([$reservations]);
			$deleted['download_reservation_effects'] = $effects->rowCount();
		} catch (PDOException $e) {
			$deleted['download_reservation_effects'] = self::failed('download_reservation_effects', $e);
		}
		foreach ($jobs as $kind => $job) {
			$condition = ($job[2] ?? '') === '' ? '' : " AND {$job[2]}";
			try {
				$delete = $pdo->prepare(
					'DELETE FROM `' . Database::table($job[3] ?? $kind) . "` WHERE `{$job[0]}` < ?{$condition} LIMIT " . self::PER_STATEMENT
				);
				$deleted[$kind] = 0;
				do {
					$delete->execute([$job[1]]);
					$deleted[$kind] += $delete->rowCount();
				} while ($delete->rowCount() === self::PER_STATEMENT);
			} catch (PDOException $e) {
				$deleted[$kind] = self::failed($kind, $e);
			}
		}
		return $deleted;
	}

	private static function failed(string $kind, PDOException $e): int
	{
		error_log("Expired rows ({$kind}) could not be deleted: " . $e->getMessage());
		return -1;
	}
}
