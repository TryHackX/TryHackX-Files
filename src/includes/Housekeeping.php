<?php

require_once __DIR__ . '/StorageLocation.php';
require_once __DIR__ . '/MaintenanceMode.php';
require_once __DIR__ . '/SafeBrowsing.php';
require_once __DIR__ . '/SystemHealth.php';

final class Housekeeping
{
	private const DAY = 86400;
	private const SCHEMA_CHECK_AHEAD = 4 * 3600;
	private const NEED_FILES = ['file_deletion', 'file_restore', 'file_quarantine', 'storage', 'retention', 'thumbnails', 'checksums'];
	private const NEW_INSTALLATION = 3600;

	/** @return array{last_run: int, last_attempt: int, error: string, overdue: bool, waiting: int, waiting_since: int} */
	public static function status(PDO $pdo): array
	{
		$stored = $pdo->query(
			'SELECT `setting_key`, `setting_value` FROM `' . Database::table('settings') . "`
			 WHERE `setting_key` IN ('cron_last_run', 'cron_last_attempt', 'cron_last_error')"
		)->fetchAll(PDO::FETCH_KEY_PAIR);
		$queue = $pdo->query(
			'SELECT COUNT(*), COALESCE(MIN(`created_at`), 0) FROM `' . Database::table('file_deletion_queue') . '`'
		)->fetch(PDO::FETCH_NUM);
		$lastRun = (int) ($stored['cron_last_run'] ?? 0);
		$lastAttempt = (int) ($stored['cron_last_attempt'] ?? 0);
		$overdue = time() - $lastRun > self::DAY;
		if ($overdue && $lastRun === 0 && $lastAttempt === 0) {
			$installed = (int) $pdo->query(
				'SELECT MIN(`created_at`) FROM `' . Database::table('users') . '`'
			)->fetchColumn();
			$overdue = time() - $installed > self::NEW_INSTALLATION;
		}
		return [
			'last_run' => $lastRun,
			'last_attempt' => $lastAttempt,
			'error' => (string) ($stored['cron_last_error'] ?? ''),
			'overdue' => $overdue,
			'waiting' => (int) $queue[0],
			'waiting_since' => (int) $queue[1],
		];
	}

	/** @return array{ok: bool, failed: array<string, string>, lines: array<string, string>} */
	public static function run(PDO $pdo): array
	{
		$lines = [];
		$failed = [];
		$present = StorageLocation::present();
		$paused = MaintenanceMode::active();
		foreach (self::steps($pdo) as $name => $step) {
			if ($paused && in_array($name, self::NEED_FILES, true)) {
				$lines[$name] = 'skipped, maintenance mode is on';
				continue;
			}
			if (!$present && in_array($name, self::NEED_FILES, true)) {
				$lines[$name] = 'skipped, the stored files are not in ' . UPLOADS_DIR;
				$failed['uploads_folder'] = 'the stored files are not in ' . UPLOADS_DIR;
				continue;
			}
			try {
				[$line, $problem] = $step();
			} catch (Throwable $e) {
				$line = 'FAILED, ' . $e->getMessage();
				$problem = $e->getMessage();
				error_log("Housekeeping step {$name} failed: " . $e->getMessage());
				if ($pdo->inTransaction()) {
					$pdo->rollBack();
				}
			}
			$lines[$name] = $line;
			if ($problem !== '') {
				$failed[$name] = $problem;
			}
		}
		return ['ok' => $failed === [], 'failed' => $failed, 'lines' => $lines];
	}

	/** @return array<string, callable(): array{0: string, 1: string}> */
	private static function steps(PDO $pdo): array
	{
		return [
			'schema' => static function (): array {
				Database::migrate(true, Database::SCHEMA_RECHECK_SECONDS - self::SCHEMA_CHECK_AHEAD);
				return ['in order', ''];
			},
			'expired' => static function (): array {
				$deleted = Database::cleanupExpired();
				$broken = array_keys(array_filter($deleted, static fn(int $count): bool => $count < 0));
				return [
					self::numbers(array_map(static fn(int $count) => $count < 0 ? 'ERR' : $count, $deleted)),
					$broken === [] ? '' : 'could not clean: ' . implode(', ', $broken),
				];
			},
			'accounts' => static fn(): array => [self::numbers([
				'bans_ended' => AccountCredentials::endExpiredBans(),
				'unconfirmed_removed' => AccountRegistration::deleteUnconfirmed(self::days('unconfirmed_account_days', 7)),
				'buyers_forgotten' => PaymentRepository::forgetOldBuyers(self::days('invoice_buyer_years', 6)),
				'reporters_forgotten' => ReportRepository::forgetReporters(self::days('report_retention_months', 12)),
			]), ''],
			'file_deletion' => static fn(): array => self::queue(FileDeletion::processDeletionQueue(500)),
			'file_restore' => static fn(): array => self::queue(FileQuarantine::restoreRequested()),
			'file_quarantine' => static fn(): array => self::queue(FileQuarantine::purgeExpired(500)),
			'ad_file_deletion' => static fn(): array => self::queue(AdBanner::processDeletionQueue(500)),
			'storage' => static function (): array {
				$swept = StorageEnforcer::sweep();
				return [self::numbers([
					'checked' => $swept['checked'],
					'in_grace' => $swept['grace'],
					'enforced' => $swept['enforced'],
					'files_removed' => $swept['deleted'],
					'freed_mib' => number_format($swept['freed'] / 1048576, 1, '.', ''),
				]), ''];
			},
			'retention' => static fn(): array => ['expired_files=' . Retention::deleteExpired(), ''],
			'warnings' => static function (): array {
				$fileDays = self::days('notify_expiry_days', 3);
				$planDays = self::days('notify_plan_days', 7);
				return [self::numbers([
					'files_warned' => $fileDays > 0 ? Retention::warn($fileDays) : 0,
					'plans_warned' => $planDays > 0 ? PlanRepository::warnExpiring($planDays) : 0,
				]), ''];
			},
			'ads' => static function (): array {
				$warnDays = self::days('ads_warn_days', 3);
				$warned = $warnDays > 0 ? AdLifecycle::warnExpiring($warnDays) : 0;
				$expired = AdLifecycle::expireEnded();
				$graceDays = self::days('ads_grace_days', 14);
				return [self::numbers([
					'warned' => $warned,
					'expired' => $expired,
					'purged' => $graceDays > 0 ? AdLifecycle::purgeExpired($graceDays) : 0,
					'drafts_purged' => AdLifecycle::purgeStaleDrafts(self::days('ads_draft_days', 14)),
				]), ''];
			},
			'notifications' => static fn(): array => ['pruned=' . NotificationRepository::prune(), ''],
			'traffic' => static function (): array {
				$traffic = TrafficRepository::aggregateAndPrune(
					TrafficRepository::detailDays(),
					max(30, (int) Database::getSetting('traffic_daily_days', 730))
				);
				return [self::numbers([
					'aggregate_rows' => $traffic['aggregated'],
					'detail_deleted' => $traffic['deleted'],
					'daily_pruned' => $traffic['daily_pruned'],
				]), ''];
			},
			'uploads' => static function (): array {
				ActiveDownloadRepository::pruneUploads();
				return ['done', ''];
			},
			'sign_ins' => static fn(): array => ['closed=' . SignInRepository::closeIdle(), ''],
			'health' => static fn(): array => [self::numbers(SystemHealth::report()), ''],
			'safe_browsing' => static fn(): array => [SafeBrowsing::sweep(), ''],
			'thumbnails' => static function () use ($pdo): array {
				if (time() - (int) Database::getSetting('thumbs_swept_at', 0) < self::DAY) {
					return ['not due', ''];
				}
				$removed = ThumbnailCache::removeOrphans($pdo);
				Database::setSetting('thumbs_swept_at', (string) time());
				return ["orphans_removed={$removed}", ''];
			},
			'checksums' => static fn(): array => ['learned=' . BlockedFiles::learnChecksums(), ''],
			'blocked_files' => static fn(): array => [self::numbers([
				'announced' => BlockedFiles::announceAttempts(),
				'addresses_forgotten' => BlockedFiles::forgetAddresses(TrafficRepository::detailDays()),
			]), ''],
			'payments' => static function (): array {
				$payments = PaymentReconciler::sweepPending();
				return [self::numbers([
					'checked' => $payments['checked'],
					'completed' => $payments['completed'],
					'canceled' => $payments['canceled'],
				]), ''];
			},
		];
	}

	private static function days(string $setting, int $default): int
	{
		return max(0, (int) Database::getSetting($setting, $default));
	}

	/**
	 * @param array<string, int> $result
	 * @return array{0: string, 1: string}
	 */
	private static function queue(array $result): array
	{
		return [
			self::numbers($result),
			$result['failed'] > 0 ? "{$result['failed']} of {$result['processed']} could not be processed" : '',
		];
	}

	/** @param array<string, int|string> $values */
	private static function numbers(array $values): string
	{
		return implode(' ', array_map(
			static fn(string $name, int|string $value): string => "{$name}={$value}",
			array_keys($values),
			$values
		)) ?: 'nothing';
	}
}
