<?php

require_once __DIR__ . '/Lang.php';

final class Notifications
{
	public const TYPES = [
		'file.downloaded'      => ['icon' => 'fa-download',             'stacks' => true,  'mailable' => false, 'app' => true,  'mail' => false],
		'file.embedded'        => ['icon' => 'fa-code',                 'stacks' => true,  'mailable' => false, 'app' => false, 'mail' => false],
		'file.guessed'         => ['icon' => 'fa-user-secret',          'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => false],
		'file.expiring'        => ['icon' => 'fa-hourglass-half',       'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'file.deleted'         => ['icon' => 'fa-trash',                'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => false],
		'file.removed'         => ['icon' => 'fa-shield-halved',        'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'collection.downloaded' => ['icon' => 'fa-box-archive',         'stacks' => true,  'mailable' => false, 'app' => true,  'mail' => false],
		'drop.received'        => ['icon' => 'fa-inbox',                'stacks' => true,  'mailable' => false, 'app' => true,  'mail' => false],
		'storage.quota'        => ['icon' => 'fa-database',             'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'storage.large_files'  => ['icon' => 'fa-database',             'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'storage.reclaimed'    => ['icon' => 'fa-trash',                'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'plan.granted'         => ['icon' => 'fa-gem',                  'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'plan.expiring'        => ['icon' => 'fa-triangle-exclamation', 'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'plan.expired'         => ['icon' => 'fa-circle-xmark',         'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'plan.revoked'         => ['icon' => 'fa-circle-minus',         'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'payment.completed'    => ['icon' => 'fa-circle-check',         'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'payment.held'         => ['icon' => 'fa-circle-exclamation',   'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'payment.refunded'     => ['icon' => 'fa-rotate-left',          'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'payment.stuck'        => ['icon' => 'fa-triangle-exclamation', 'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true,  'staff' => 'admin'],
		'payment.refund_failed' => ['icon' => 'fa-rotate-left',         'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true,  'staff' => 'admin'],
		'security.password'    => ['icon' => 'fa-key',                  'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.password_admin' => ['icon' => 'fa-user-shield',       'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.2fa'         => ['icon' => 'fa-shield-halved',        'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.email'       => ['icon' => 'fa-envelope',             'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.login'       => ['icon' => 'fa-right-to-bracket',     'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.devices'     => ['icon' => 'fa-laptop',               'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.api_key'     => ['icon' => 'fa-key',                  'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'security.webhook'     => ['icon' => 'fa-satellite-dish',       'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'locked' => true],
		'user.pending'         => ['icon' => 'fa-user-clock',           'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => false, 'staff' => 'admin'],
		'report.new'           => ['icon' => 'fa-flag',                 'stacks' => true,  'mailable' => false, 'app' => true,  'mail' => false, 'staff' => 'moderation.reports.view'],
		'system.health'        => ['icon' => 'fa-heart-pulse',          'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'staff' => 'admin'],
		'system.flagged'       => ['icon' => 'fa-shield-virus',         'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true, 'staff' => 'admin'],
		'file.blocked'         => ['icon' => 'fa-ban',                  'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => false, 'staff' => 'moderation.files.delete'],
		'system.announcement'  => ['icon' => 'fa-bullhorn',             'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => false],
		'ad.submitted'         => ['icon' => 'fa-rectangle-ad',         'stacks' => true,  'mailable' => false, 'app' => true,  'mail' => false, 'staff' => 'ads.approve'],
		'ad.resubmitted'       => ['icon' => 'fa-pen-to-square',       'stacks' => true,  'mailable' => false, 'app' => true,  'mail' => false, 'staff' => 'ads.approve'],
		'ad.paid'              => ['icon' => 'fa-circle-check',        'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.boosted'           => ['icon' => 'fa-bolt',               'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.renewed'           => ['icon' => 'fa-rotate-right',      'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.approved'          => ['icon' => 'fa-circle-check',        'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.rejected'          => ['icon' => 'fa-circle-xmark',        'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.paused'            => ['icon' => 'fa-circle-pause',        'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.resumed'           => ['icon' => 'fa-circle-play',         'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
		'ad.expiring'          => ['icon' => 'fa-hourglass-half',      'stacks' => true,  'mailable' => true,  'app' => true,  'mail' => true],
		'ad.expired'           => ['icon' => 'fa-rectangle-ad',        'stacks' => false, 'mailable' => true,  'app' => true,  'mail' => true],
	];

	private const DEFAULTS_KEY = 'notification_defaults';

	private static ?array $defaultsCache = null;
	private static ?string $defaultsRaw = null;

	/** @return array<string, array{enabled: bool, app: bool, mail: bool}> */
	public static function defaults(): array
	{
		$raw = (string) Database::getSetting(self::DEFAULTS_KEY, '');
		if (self::$defaultsCache !== null && self::$defaultsRaw === $raw) {
			return self::$defaultsCache;
		}
		self::$defaultsRaw = $raw;
		$stored = json_decode($raw, true);
		$stored = is_array($stored) ? $stored : [];

		$out = [];
		foreach (self::TYPES as $type => $meta) {
			$row = is_array($stored[$type] ?? null) ? $stored[$type] : [];
			$out[$type] = [
				'enabled' => array_key_exists('enabled', $row) ? (bool) $row['enabled'] : true,
				'app' => array_key_exists('app', $row) ? (bool) $row['app'] : (bool) $meta['app'],
				'mail' => $meta['mailable'] && (array_key_exists('mail', $row) ? (bool) $row['mail'] : (bool) $meta['mail']),
			];
		}
		return self::$defaultsCache = $out;
	}

	/** @param array<string, mixed> $input */
	public static function saveDefaults(array $input): bool
	{
		$sent = self::sentTypes($input);
		if ($sent === []) {
			return false;
		}
		$clean = self::defaults();
		foreach ($sent as $type => $row) {
			$clean[$type] = [
				'enabled' => !empty($row['enabled']),
				'app' => !empty($row['app']),
				'mail' => self::TYPES[$type]['mailable'] && !empty($row['mail']),
			];
		}
		return Database::setSetting(self::DEFAULTS_KEY, json_encode($clean, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, array<string, mixed>>
	 */
	private static function sentTypes(array $input): array
	{
		return array_filter(array_intersect_key($input, self::TYPES), 'is_array');
	}

	/** @return list<array{type: string, icon: string, mailable: bool, staff: bool, locked: bool, app: bool, mail: bool}> */
	public static function userMatrix(int $userId): array
	{
		$defaults = self::defaults();
		$prefs = NotificationRepository::prefs($userId);
		$out = [];
		foreach (self::TYPES as $type => $meta) {
			if (!$defaults[$type]['enabled']) {
				continue;
			}
			$locked = !empty($meta['locked']);
			$mine = !$locked && is_array($prefs[$type] ?? null) ? $prefs[$type] : [];
			$out[] = [
				'type' => $type,
				'icon' => $meta['icon'],
				'mailable' => (bool) $meta['mailable'],
				'staff' => !empty($meta['staff']),
				'locked' => $locked,
				'app' => array_key_exists('app', $mine) ? (bool) $mine['app'] : $defaults[$type]['app'],
				'mail' => $meta['mailable'] && (array_key_exists('mail', $mine) ? (bool) $mine['mail'] : $defaults[$type]['mail']),
			];
		}
		return $out;
	}

	public static function allows(int $userId, string $type, string $channel = 'app'): bool
	{
		if (!isset(self::TYPES[$type])) {
			return false;
		}
		if ($channel === 'mail' && empty(self::TYPES[$type]['mailable'])) {
			return false;
		}
		$defaults = self::defaults();
		if (empty($defaults[$type]['enabled'])) {
			return false;
		}
		if (!empty(self::TYPES[$type]['locked'])) {
			return (bool) $defaults[$type][$channel];
		}
		$prefs = NotificationRepository::prefs($userId);
		$mine = is_array($prefs[$type] ?? null) ? $prefs[$type] : [];
		return array_key_exists($channel, $mine) ? (bool) $mine[$channel] : (bool) $defaults[$type][$channel];
	}

	/** @param array<string, mixed> $input */
	public static function saveUserPrefs(int $userId, array $input): bool
	{
		$sent = self::sentTypes($input);
		if ($sent === []) {
			return false;
		}
		$clean = self::sentTypes(NotificationRepository::prefs($userId));
		foreach ($sent as $type => $choice) {
			$clean[$type] = ['app' => !empty($choice['app'])];
			if (self::TYPES[$type]['mailable']) {
				$clean[$type]['mail'] = !empty($choice['mail']);
			}
		}
		$clean = array_filter($clean, static fn(string $type): bool => empty(self::TYPES[$type]['locked']), ARRAY_FILTER_USE_KEY);
		return NotificationRepository::savePrefs($userId, $clean);
	}

	public static function send(int $userId, string $type, array $opts = []): bool
	{
		if ($userId <= 0 || !isset(self::TYPES[$type])) {
			return false;
		}
		$meta = self::TYPES[$type];
		$subject = (string) ($opts['subject'] ?? '');
		$link = (string) ($opts['link'] ?? '');
		$data = is_array($opts['data'] ?? null) ? $opts['data'] : [];
		$by = max(1, (int) ($opts['by'] ?? 1));

		try {
			$group = '';
			if (!empty($meta['stacks'])) {
				$group = (string) ($opts['group'] ?? ($type . ':' . substr(sha1($subject), 0, 24)));
			}
			$onceKey = !empty($opts['once']) ? (string) ($opts['group'] ?? $group) : '';
			$once = $onceKey !== '';
			$requestedChannels = is_array($opts['channels'] ?? null)
				? array_values(array_intersect(['app', 'mail'], $opts['channels']))
				: ['app', 'mail'];
			$app = in_array('app', $requestedChannels, true)
				&& self::allows($userId, $type, 'app');
			$mail = in_array('mail', $requestedChannels, true)
				&& self::allows($userId, $type, 'mail');
			$sent = false;
			if ($app || ($once && $mail)) {
				$written = NotificationRepository::push(
					$userId,
					$type,
					$subject,
					$link,
					$data,
					$group,
					$by,
					!$app,
					$once ? $onceKey : ''
				);
				if ($once && !$written) {
					return false;
				}
				$sent = $written;
			}
			if ($mail) {
				$sent = self::mail(
					$userId,
					$type,
					$subject,
					(string) ($opts['letter']['link'] ?? $link),
					$data,
					$once ? "once:{$userId}:{$onceKey}" : null,
					(string) ($opts['letter']['button'] ?? 'notif.mail.open')
				) || $sent;
			}
			return $sent;
		} catch (\Throwable $e) {
			NotificationRepository::reportFailure($type, $e);
			return false;
		}
	}

	public static function sendMany(array $userIds, string $type, array $opts = []): int
	{
		$sent = 0;
		foreach (array_unique(array_map('intval', $userIds)) as $id) {
			if ($id > 0) {
				if (self::send($id, $type, $opts)) {
					$sent++;
				}
			}
		}
		return $sent;
	}

	/** @param array<string, mixed> $opts */
	public static function tellStaff(string $type, array $opts = [], int $except = 0): int
	{
		$right = (string) (self::TYPES[$type]['staff'] ?? 'admin');
		return self::sendMany(array_diff(self::staffIds($right), [$except]), $type, $opts);
	}

	/** @return array{app: list<int>, mail: list<array{id: int, email: string, language: string}>} */
	public static function audience(): array
	{
		$type = 'system.announcement';
		$ids = NotificationRepository::allUserIds();
		NotificationRepository::warmPrefs($ids);
		return [
			'app' => array_values(array_filter($ids, static fn(int $id): bool => self::allows($id, $type, 'app'))),
			'mail' => array_values(array_filter(
				NotificationRepository::activeRecipients(),
				static fn(array $recipient): bool => self::allows($recipient['id'], $type, 'mail')
			)),
		];
	}

	/** @return array{until: string|array{day: int}, variant?: string} */
	public static function until(int $timestamp): array
	{
		return $timestamp > 0 ? ['until' => ['day' => $timestamp]] : ['until' => '', 'variant' => 'forever'];
	}

	/** @return list<int> */
	private static function staffIds(string $right): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return [];
		}
		$rows = $pdo->query(
			'SELECT u.`id`, u.`role`, g.`permissions` FROM `' . Database::table('users') . '` u
			 LEFT JOIN `' . Database::table('groups') . "` g ON g.`id` = u.`staff_group_id` AND g.`slug` = 'moderator' AND g.`is_system` = 1
			 WHERE u.`is_active` = 1 AND u.`role` IN ('admin', 'moderator')"
		)->fetchAll(PDO::FETCH_ASSOC);
		return array_values(array_map(
			static fn(array $row): int => (int) $row['id'],
			array_filter($rows, static fn(array $row): bool => $row['role'] === 'admin'
				|| in_array($right, Permissions::parse($row['permissions']), true))
		));
	}

	private static function mail(int $userId, string $type, string $subject, string $link, array $data, ?string $key, string $button = 'notif.mail.open'): bool
	{
		$user = Database::getUserById($userId);
		$email = trim((string) ($user['email'] ?? ''));
		if ($email === '') {
			return false;
		}
		$language = trim((string) ($user['language'] ?? '')) ?: (string) Database::getSetting('default_language', 'pl');
		$safe = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$body = '<p>' . $safe(self::renderMessage($type, $subject, 1, $data, $language)) . '</p>';
		if ($link !== '') {
			$body .= MailService::button(
				str_starts_with($link, '/') ? filehostUrl($link) : $link,
				Lang::translateFor($language, $button)
			);
		}
		$body .= "<p style='font-size: 12px; text-align: center;'><a href='" . $safe(filehostUrl('/panel.php?tab=notifications'))
			. "' style='color: #3182ce;'>" . $safe(Lang::translateFor($language, 'notif.mail.settings')) . '</a></p>';
		return MailService::sendTemplate(
			$email,
			filehostAppName() . ' — ' . Lang::translateFor($language, 'notif.type.' . $type),
			$body,
			$key,
			$language
		);
	}

	/** @return array{id:int,type:string,icon:string,title:string,message:string,link:string,count:int,unread:bool,at:int} */
	public static function render(array $row): array
	{
		$type = (string) $row['type'];
		$meta = self::TYPES[$type] ?? ['icon' => 'fa-bell'];
		$data = json_decode((string) ($row['data'] ?? ''), true);
		$count = max(1, (int) ($row['count'] ?? 1));

		return [
			'id' => (int) $row['id'],
			'type' => $type,
			'icon' => $meta['icon'],
			'title' => __('notif.type.' . $type),
			'message' => self::renderMessage($type, (string) $row['subject'], $count, is_array($data) ? $data : []),
			'link' => (string) $row['link'],
			'count' => $count,
			'unread' => $row['read_at'] === null,
			'at' => (int) $row['updated_at'],
		];
	}

	private static function written(mixed $value, ?string $language): string
	{
		if (!is_array($value)) {
			return is_scalar($value) ? strip_tags((string) $value) : '';
		}
		return match (array_key_first($value)) {
			'day' => Clock::date((int) $value['day'], $language),
			'moment' => Clock::moment((int) $value['moment'], $language),
			'size' => formatSize($value['size'], $language),
			'texts' => implode(', ', array_map(
				static fn(string $key): string => $language === null ? __($key) : Lang::translateFor($language, $key),
				$value['texts']
			)),
			'days' => implode(', ', array_map(
				static fn(array $day): string => Clock::date((int) $day[0], $language) . " ({$day[1]})",
				$value['days']
			)) . (!empty($value['more']) ? ', …' : ''),
			default => '',
		};
	}

	private static function renderMessage(
		string $type,
		string $subject,
		int $count,
		array $data,
		?string $language = null
	): string
	{
		$translate = static fn(string $key, array $params = []): string => $language === null
			? __($key, $params)
			: Lang::translateFor($language, $key, $params);
		$params = [
			'subject' => $subject !== '' ? $subject : $translate('notif.subject_unknown'),
			'n' => $count,
		];
		foreach ($data as $k => $v) {
			$params[(string) $k] = self::written($v, $language);
		}
		$key = 'notif.msg.' . $type;
		$variant = (string) ($data['variant'] ?? '');
		return $translate($variant !== '' && Lang::has($key . '_' . $variant) ? $key . '_' . $variant : $key, $params);
	}
}
