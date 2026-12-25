<?php

require_once __DIR__ . '/Housekeeping.php';
require_once __DIR__ . '/StorageLocation.php';

final class AdminWarnings
{
	private const LISTED = 20;

	/** @return list<array{text: string, section: string}> */
	public static function all(PDO $pdo): array
	{
		$warnings = [];
		$add = static function (string $section, string $key, array $values = []) use (&$warnings): void {
			$warnings[] = ['text' => __('panel.warn.' . $key, $values), 'section' => $section];
		};
		if (!is_writable(DATA_DIR)) {
			$add('system', 'data_read_only', ['path' => DATA_DIR]);
		}
		if (!StorageLocation::present()) {
			$add('storage', 'storage_gone', ['path' => UPLOADS_DIR]);
		}
		$unreadable = self::unreadableSecrets();
		if ($unreadable !== []) {
			$add('general', 'secrets_unreadable', ['names' => implode(', ', $unreadable)]);
		}
		if (CaptchaService::missesKeys()) {
			$add('security', 'captcha_no_keys', ['provider' => self::captchaName(CaptchaService::provider())]);
		}
		$free = self::freeSpace();
		$kept = self::keptFree();
		if ($free !== null && $kept > 0 && $free <= $kept) {
			$add('storage', 'disk_full', ['free' => formatSize($free), 'kept' => formatSize($kept)]);
		}
		$state = Housekeeping::status($pdo);
		if ($state['error'] !== '') {
			$add('system', 'cleanup_failed', ['when' => self::date($state['last_attempt']), 'error' => $state['error']]);
		}
		if ($state['overdue']) {
			$add('system', 'cleanup_overdue', [
				'when' => $state['last_run'] > 0 ? self::date($state['last_run']) : __('panel.warn.never'),
			]);
			if ($state['waiting'] > 0) {
				$add('system', 'deletions_waiting', [
					'n' => $state['waiting'],
					'since' => self::date($state['waiting_since']),
				]);
			}
		}
		$report = self::storageReport();
		if ($report['missing_count'] > 0) {
			$add('storage', 'files_missing', ['n' => $report['missing_count']]);
		}
		if ($report['orphan_count'] > 0) {
			$add('storage', 'folders_orphaned', [
				'n' => $report['orphan_count'],
				'size' => formatSize($report['orphan_bytes']),
			]);
		}
		return $warnings;
	}

	/** @return list<string> */
	public static function unreadableSecrets(): array
	{
		return array_map(static fn(string $key): string => self::keyName($key) ?? $key, Database::unreadableSecrets());
	}

	public static function keyName(string $setting): ?string
	{
		$names = [
			'smtp_pass' => __('panel.set.smtp_pass'),
			'premium_api_token' => __('panel.prem.api_title'),
			'safe_browsing_key' => __('panel.set.safe_browsing_key'),
		];
		foreach (CaptchaService::providers() as $provider) {
			$names[CaptchaService::siteKeySetting($provider)] = self::captchaName($provider) . ' (' . __('panel.set.site_key') . ')';
			$names[CaptchaService::secretKeySetting($provider)] = self::captchaName($provider) . ' (' . __('panel.set.secret_key') . ')';
		}
		return $names[$setting] ?? null;
	}

	public static function captchaName(string $provider): string
	{
		return __('panel.set.captcha_' . $provider);
	}

	public static function date(int $at): string
	{
		return Clock::moment($at);
	}

	public static function freeSpace(): ?int
	{
		$free = @disk_free_space(UPLOADS_DIR);
		return $free === false ? null : (int) $free;
	}

	public static function keptFree(): int
	{
		return max(0, (int) Database::getSetting('min_free_disk_mb', FILEHOST_FREE_DISK_MB)) * 1048576;
	}

	/** @return array{checked_at: int, missing_count: int, missing: list<string>, orphan_count: int, orphan_bytes: int, orphans: list<string>} */
	public static function storageReport(): array
	{
		$report = json_decode((string) @file_get_contents(DATA_DIR . '/storage-report.json'), true);
		$report = is_array($report) ? $report : [];
		$ids = static fn(string $key): array => array_slice(array_values(array_filter(
			is_array($report[$key] ?? null) ? $report[$key] : [],
			static fn(mixed $id): bool => is_string($id) && FileAccess::isValidFileId($id)
		)), 0, self::LISTED);
		return [
			'checked_at' => (int) ($report['checked_at'] ?? 0),
			'missing_count' => (int) ($report['missing_count'] ?? 0),
			'missing' => $ids('missing'),
			'orphan_count' => (int) ($report['orphan_count'] ?? 0),
			'orphan_bytes' => (int) ($report['orphan_bytes'] ?? 0),
			'orphans' => $ids('orphans'),
		];
	}
}
