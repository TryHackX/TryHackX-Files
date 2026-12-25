<?php

final class NotificationController
{
	private const BELL_LIMIT = 8;

	private static function input(): array
	{
		$raw = json_decode(file_get_contents('php://input'), true);
		return is_array($raw) ? $raw : [];
	}

	public static function broadcastWindow(string $channel, string $format, string $text, string $subject, string $emailBody, int $now): int
	{
		$window = intdiv($now, 600);
		$previous = $window - 1;
		$since = $now - 600;
		if (in_array($channel, ['app', 'both'], true)
			&& NotificationRepository::dedupeKeySince('broadcast:' . sha1($text) . ':' . $previous, $since)) {
			return $previous;
		}
		if (in_array($channel, ['email', 'both'], true)) {
			$batchId = sha1($format . "\0" . $subject . "\0" . $emailBody) . ':' . $previous;
			$keys = array_map(
				static fn(array $recipient): string => 'broadcast:' . $batchId . ':' . $recipient['id'],
				NotificationRepository::activeRecipients()
			);
			if (MailService::queuedSince($keys, $since)) {
				return $previous;
			}
		}
		return $window;
	}

	public static function handleNotifications()
	{
		$userId = (int) $_SESSION['user_id'];

		$bell = ($_GET['scope'] ?? '') === 'bell';
		$limit = $bell ? self::BELL_LIMIT : max(1, min(50, (int) ($_GET['per_page'] ?? 20)));
		$page = requestedPage();
		$unreadOnly = !$bell && ($_GET['filter'] ?? '') === 'unread';

		$res = NotificationRepository::browse($userId, $limit, ($page - 1) * $limit, $unreadOnly);

		echo json_encode([
			'success' => true,
			'items' => array_map([Notifications::class, 'render'], $res['items']),
			'total' => $res['total'],
			'unread' => $res['unread'],
			'fresh' => NotificationRepository::freshCount($userId),
			'page' => $page,
			'per_page' => $limit,
		]);
	}

	public static function handleNotificationCount()
	{
		$userId = (int) $_SESSION['user_id'];
		echo json_encode([
			'success' => true,
			'unread' => NotificationRepository::unreadCount($userId),
			'fresh' => NotificationRepository::freshCount($userId),
		]);
	}

	public static function handleNotificationSeen()
	{
		$userId = (int) $_SESSION['user_id'];
		NotificationRepository::markSeen($userId);
		echo json_encode(['success' => true]);
	}

	public static function handleNotificationRead()
	{
		$userId = (int) $_SESSION['user_id'];
		$input = self::input();
		$n = !empty($input['all'])
			? NotificationRepository::markAllRead($userId)
			: NotificationRepository::markRead($userId, (array) ($input['ids'] ?? []));

		echo json_encode(['success' => true, 'changed' => $n, 'unread' => NotificationRepository::unreadCount($userId)]);
	}

	public static function handleNotificationDelete()
	{
		$userId = (int) $_SESSION['user_id'];
		$input = self::input();
		$n = !empty($input['all'])
			? NotificationRepository::clear($userId, !empty($input['read_only']))
			: NotificationRepository::delete($userId, (array) ($input['ids'] ?? []));

		echo json_encode(['success' => true, 'deleted' => $n, 'unread' => NotificationRepository::unreadCount($userId)]);
	}

	public static function handleNotificationPrefs()
	{
		$userId = (int) $_SESSION['user_id'];
		$rows = array_values(array_filter(
			Notifications::userMatrix($userId),
			static function (array $row): bool {
				$right = (string) (Notifications::TYPES[$row['type']]['staff'] ?? '');
				return $right === '' || ($right === 'admin' ? !empty($_SESSION['is_admin']) : Permissions::has($right));
			}
		));
		echo json_encode(['success' => true, 'types' => $rows]);
	}

	public static function handleNotificationPrefsSave()
	{
		$userId = (int) $_SESSION['user_id'];
		$input = self::input();
		$ok = Notifications::saveUserPrefs($userId, is_array($input['prefs'] ?? null) ? $input['prefs'] : []);
		echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => __('api.invalid_request')]);
	}

	public static function handleAdminNotificationDefaults()
	{
		$defaults = Notifications::defaults();
		$rows = [];
		foreach (Notifications::TYPES as $type => $meta) {
			$rows[] = [
				'type' => $type,
				'icon' => $meta['icon'],
				'mailable' => (bool) $meta['mailable'],
				'stacks' => !empty($meta['stacks']),
				'staff' => !empty($meta['staff']),
			] + $defaults[$type];
		}
		echo json_encode(['success' => true, 'types' => $rows]);
	}

	public static function handleAdminNotificationDefaultsSave()
	{
		$input = self::input();
		if (!Notifications::saveDefaults(is_array($input['defaults'] ?? null) ? $input['defaults'] : [])) {
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		Database::logAudit('notification_defaults_saved', '');
		echo json_encode(['success' => true]);
	}

	public static function handleAdminNotificationAudience()
	{
		echo json_encode(['success' => true] + array_map('count', Notifications::audience()));
	}

	public static function handleAdminNotificationBroadcast()
	{
		$input = self::input();
		$channel = (string) ($input['channel'] ?? 'app');
		$format = (string) ($input['format'] ?? 'standard');
		$text = trim((string) ($input['message'] ?? ''));
		$subject = trim((string) ($input['subject'] ?? ''));
		$emailBody = trim((string) ($input['email_body'] ?? ''));
		$toApp = in_array($channel, ['app', 'both'], true);
		$toMail = in_array($channel, ['email', 'both'], true);
		if (!($toApp || $toMail)
			|| !in_array($format, ['standard', 'html'], true)
			|| ($toApp && ($text === '' || mb_strlen($text) > 255))
			|| ($toMail && ($subject === '' || mb_strlen($subject) > 180 || $emailBody === '' || mb_strlen($emailBody) > 20000))) {
			self::refuse('api.notif_bad_message');
			return;
		}
		if ($toMail && $format === 'html') {
			$emailBody = MailService::sanitizeHtmlFragment($emailBody);
			if (preg_replace('/[\s\x{00a0}]+/u', '', html_entity_decode(strip_tags($emailBody), ENT_QUOTES, 'UTF-8')) === '') {
				self::refuse('notif.broadcast_html_empty');
				return;
			}
		}
		$audience = Notifications::audience();
		if (!$toApp && $audience['mail'] === []) {
			self::refuse('notif.broadcast_nobody');
			return;
		}

		$window = self::broadcastWindow($channel, $format, $text, $subject, $emailBody, time());
		$appSent = $toApp
			? NotificationRepository::pushMany($audience['app'], 'system.announcement', $text, APP_URL . '/panel.php?tab=notifications', 'broadcast:' . sha1($text) . ':' . $window)
			: 0;
		$emailQueued = $toMail
			? self::queueBroadcast($audience['mail'], $format, $subject, $emailBody, sha1($format . "\0" . $subject . "\0" . $emailBody) . ':' . $window)
			: 0;
		if (!$toApp && $emailQueued === 0) {
			self::refuse('notif.broadcast_failed');
			return;
		}

		Database::logAudit(
			'notification_broadcast',
			mb_substr($text !== '' ? $text : $subject, 0, 120)
				. ' [' . $channel . '/' . $format . '] app=' . $appSent
				. ', mail=' . $emailQueued
		);
		echo json_encode(['success' => true, 'appSent' => $appSent, 'emailQueued' => $emailQueued]);
	}

	private static function refuse(string $key): void
	{
		echo json_encode(['success' => false, 'error' => __($key)]);
	}

	/** @param list<array{id: int, email: string, language: string}> $recipients */
	private static function queueBroadcast(array $recipients, string $format, string $subject, string $body, string $batchId): int
	{
		$send = $format === 'html' ? MailService::sendTemplate(...) : MailService::send(...);
		$pdo = Database::getInstance();
		$queued = 0;
		foreach (array_chunk($recipients, 200) as $chunk) {
			$pdo?->beginTransaction();
			foreach ($chunk as $recipient) {
				$queued += (int) $send($recipient['email'], $subject, $body, 'broadcast:' . $batchId . ':' . $recipient['id'], $recipient['language']);
			}
			if ($pdo?->inTransaction()) {
				$pdo->commit();
			}
		}
		return $queued;
	}
}
