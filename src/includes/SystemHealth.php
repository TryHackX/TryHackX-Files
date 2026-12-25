<?php

require_once __DIR__ . '/UploadServer.php';
require_once __DIR__ . '/AdminWarnings.php';
require_once __DIR__ . '/SafeBrowsing.php';
require_once __DIR__ . '/Housekeeping.php';

final class SystemHealth
{
	public const OK = 'ok';
	public const WARN = 'warn';
	public const DOWN = 'down';

	public const ALERT_MINUTES = 15;
	private const MAIL_STOPPED = 600;
	private const MAIL_REFUSED = 1800;
	private const DAY = 86400;

	/** @return array<string, array{state: string, text: string, link: string}> */
	public static function checks(): array
	{
		$checks = [];
		foreach ([
			'uploads' => self::uploads(...),
			'mail' => self::mail(...),
			'cleanup' => self::cleanup(...),
			'space' => self::space(...),
			'webhooks' => self::webhooks(...),
			'reports' => self::reports(...),
			'maintenance' => self::maintenance(...),
		] as $name => $check) {
			$checks[$name] = $check();
		}
		return SafeBrowsing::active() ? $checks + ['browsers' => self::browsers()] : $checks;
	}

	/**
	 * @param array<string, string|int> $values
	 * @return array{state: string, text: string, link: string}
	 */
	private static function state(string $state, string $key, array $values, string $link): array
	{
		return ['state' => $state, 'text' => __('panel.health.' . $key, $values), 'link' => $link];
	}

	private static function uploads(): array
	{
		$ready = UploadServer::get('/ready', 1000);
		$link = '?tab=settings&stab=storage';
		if ($ready['status'] === 0) {
			return self::state(self::DOWN, 'uploads_silent', [], $link);
		}
		$problem = UploadServer::storageProblem($ready);
		return $problem === ''
			? self::state(self::OK, 'works', [], $link)
			: self::state(self::DOWN, 'uploads_refuses', ['reason' => $problem], $link);
	}

	private static function mail(): array
	{
		$link = '?tab=settings&stab=email';
		$queue = MailService::overview();
		$worker = MailService::runtime();
		$late = $queue['waiting'] > 0 ? time() - $queue['oldest'] : 0;
		if (($worker === null || $worker['stale']) && $late > self::MAIL_STOPPED) {
			return self::state(self::DOWN, 'mail_stopped', ['n' => $queue['waiting'], 'since' => Clock::moment($queue['oldest'])], $link);
		}
		$reason = array_values(array_filter(array_column($queue['failures'], 'last_error')))[0] ?? '';
		if ($late > self::MAIL_REFUSED && $reason !== '') {
			return self::state(self::DOWN, 'mail_refused', ['n' => $queue['waiting'], 'reason' => $reason], $link);
		}
		if ($queue['dead'] > 0) {
			return self::state(self::WARN, 'mail_failed', ['n' => $queue['dead']], $link);
		}
		if ($worker === null || $worker['stale']) {
			return self::state(self::WARN, 'mail_quiet', [], $link);
		}
		return self::state(self::OK, 'mail_works', ['waiting' => $queue['waiting'], 'sent' => $queue['sent_today']], $link);
	}

	private static function cleanup(): array
	{
		$link = '?tab=settings&stab=system';
		$status = Housekeeping::status(Database::getInstance());
		if ($status['overdue']) {
			return self::state(self::DOWN, 'cleanup_overdue', [
				'when' => $status['last_run'] > 0 ? Clock::moment($status['last_run']) : __('panel.warn.never'),
			], $link);
		}
		if ($status['error'] !== '') {
			return self::state(self::WARN, 'cleanup_failed', ['error' => $status['error']], $link);
		}
		if ($status['waiting'] > 0 && $status['waiting_since'] < time() - self::DAY) {
			return self::state(self::WARN, 'deletions_late', ['n' => $status['waiting'], 'since' => Clock::moment($status['waiting_since'])], $link);
		}
		return self::state(self::OK, 'cleanup_works', ['when' => $status['last_run'] > 0 ? Clock::moment($status['last_run']) : __('panel.warn.never')], $link);
	}

	private static function space(): array
	{
		$link = '?tab=settings&stab=storage';
		$free = AdminWarnings::freeSpace();
		if ($free === null) {
			return self::state(self::WARN, 'space_unknown', [], $link);
		}
		$kept = AdminWarnings::keptFree();
		$values = ['free' => formatSize($free), 'kept' => formatSize($kept)];
		return match (true) {
			$free <= $kept => self::state(self::DOWN, 'space_out', $values, $link),
			$free <= 2 * $kept => self::state(self::WARN, 'space_low', $values, $link),
			default => self::state(self::OK, 'space_enough', $values, $link),
		};
	}

	private static function webhooks(): array
	{
		$stmt = Database::getInstance()->prepare(
			'SELECT COUNT(*) FROM `' . Database::table('webhook_deliveries') . "` WHERE `status` = 'failed' AND `created_at` >= ?"
		);
		$stmt->execute([time() - self::DAY]);
		$failed = (int) $stmt->fetchColumn();
		return $failed === 0
			? self::state(self::OK, 'webhooks_none', [], '')
			: self::state(self::WARN, 'webhooks_failed', ['n' => $failed], '');
	}

	private static function reports(): array
	{
		$open = ReportRepository::page(true, 1, 1)['total'];
		return $open === 0
			? self::state(self::OK, 'reports_none', [], '?tab=moderate&mstab=reports')
			: self::state(self::WARN, 'reports_open', ['n' => $open], '?tab=moderate&mstab=reports');
	}

	private static function maintenance(): array
	{
		return MaintenanceMode::active()
			? self::state(self::WARN, 'maintenance_on', [], '?tab=settings&stab=general')
			: self::state(self::OK, 'maintenance_off', [], '?tab=settings&stab=general');
	}

	private static function browsers(): array
	{
		$link = '?tab=settings&stab=security';
		$state = SafeBrowsing::state();
		if ($state['threats'] !== []) {
			return self::state(self::DOWN, 'browsers_warn', ['threats' => implode(', ', array_map('__', SafeBrowsing::names($state['threats'])))], $link);
		}
		if ($state['error'] !== '') {
			return self::state(self::WARN, 'browsers_unknown', ['error' => $state['error']], $link);
		}
		return $state['checked_at'] === 0
			? self::state(self::OK, 'browsers_soon', [], $link)
			: self::state(self::OK, 'browsers_calm', ['when' => Clock::moment($state['checked_at'])], $link);
	}

	/** @return array{success: bool, php: array{database_connected: bool}, python: array{status: string, database_connected: bool}|null, python_running: bool} */
	public static function outside(bool $everything): array
	{
		$pdo = Database::getInstance();
		$answer = UploadServer::get('/health', 500);
		$payload = self::working(in_array($answer['status'], [200, 503], true) ? $answer['body'] : null, $pdo !== null);
		if ($everything && $pdo && !MaintenanceMode::active()) {
			$known = json_decode((string) Database::getSetting('health_state', ''), true) ?: [];
			unset($known['uploads']);
			$minutes = (int) Database::getSetting('health_alert_minutes', self::ALERT_MINUTES) ?: self::ALERT_MINUTES;
			$late = array_filter($known, static fn(array $part): bool => $part['since'] <= time() - $minutes * 60);
			$payload['success'] = $payload['success'] && $late === [] && !Housekeeping::status($pdo)['overdue']
				&& !(SafeBrowsing::active() && SafeBrowsing::state()['threats'] !== []);
		}
		return $payload;
	}

	/**
	 * @param array<string, mixed>|null $server
	 * @return array{success: bool, php: array{database_connected: bool}, python: array{status: string, database_connected: bool}|null, python_running: bool}
	 */
	public static function working(?array $server, bool $database): array
	{
		$status = is_string($server['status'] ?? null) ? $server['status'] : 'unknown';
		return [
			'success' => $database && $status === 'ok',
			'php' => ['database_connected' => $database],
			'python' => $server === null ? null : [
				'status' => $status,
				'database_connected' => !empty($server['database_connected']),
			],
			'python_running' => $server !== null,
		];
	}

	/**
	 * @param array<string, array{state: string}>|null $checks
	 * @return array{down: int, told: int}
	 */
	public static function report(?array $checks = null, ?int $now = null): array
	{
		$checks ??= self::checks();
		unset($checks['cleanup'], $checks['browsers']);
		$now ??= time();
		$minutes = MaintenanceMode::active() ? 0 : (int) Database::getSetting('health_alert_minutes', self::ALERT_MINUTES);
		$stored = (string) Database::getSetting('health_state', '');
		$known = json_decode($stored, true) ?: [];
		$down = [];
		$late = [];
		foreach ($checks as $name => $check) {
			if ($check['state'] !== self::DOWN) {
				continue;
			}
			$down[$name] = $known[$name] ?? ['since' => $now, 'told' => false];
			if ($minutes > 0 && !$down[$name]['told'] && $down[$name]['since'] <= $now - $minutes * 60) {
				$down[$name]['told'] = true;
				$late[] = $name;
			}
		}
		$back = array_keys(array_filter($known, static fn(array $was, string $name): bool => $was['told'] && !isset($down[$name]), ARRAY_FILTER_USE_BOTH));
		$told = self::tell($late, '') + self::tell($back, 'back');
		$state = $down === [] ? '' : (string) json_encode($down);
		if ($state !== $stored) {
			Database::setSetting('health_state', $state);
		}
		return ['down' => count($down), 'told' => $told];
	}

	/** @param list<string> $names */
	private static function tell(array $names, string $variant): int
	{
		return $names === [] ? 0 : Notifications::tellStaff('system.health', [
			'data' => ['parts' => ['texts' => array_map(static fn(string $name): string => 'panel.health.' . $name, $names)], 'variant' => $variant],
			'link' => filehostUrl('/panel.php?tab=dashboard'),
		]);
	}
}
