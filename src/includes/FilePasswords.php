<?php

final class FilePasswords
{
	public const FILE = 'file_password_fail';
	public const COLLECTION = 'collection_password_fail';
	public const DROP_BOX = 'drop_password_fail';
	public const FAIL_LIMIT = 20;
	public const CHECKS_PER_MINUTE = 60;
	public const CHECKS_PER_REQUEST = 30;
	public const GUESSED_AFTER = 100;
	public const TRIES_WHEN_GUESSED = 3;
	private const KINDS = [
		self::FILE => ['file:', 'fpw:', 'files', 'original_name', 'myfiles'],
		self::COLLECTION => ['coll:', 'cpw:', 'collections', 'name', 'myfiles'],
		self::DROP_BOX => ['drop:', 'dpw:', 'drop_boxes', 'title', 'boxes'],
	];
	private const EVERYONE = 'password_fail_all';
	private const PREVIEW_SECONDS = 3600;
	private const REMEMBERED_SECONDS = 600;
	private const REMEMBERED_FILES = 400;
	private const TOKEN_PREFIX = 'sha256:';

	public static function failLimit(): int
	{
		return max(3, min(1000, (int) Database::getSetting('file_password_attempts', self::FAIL_LIMIT)));
	}

	public static function namesHidden(): bool
	{
		return (string) Database::getSetting('hide_protected_names', '1') === '1';
	}

	private static function network(): string
	{
		return filehostThrottleKey(getClientIP());
	}

	private static function targetSubject(string $event, string $target): string
	{
		return substr(self::KINDS[$event][0] . $target, 0, 45);
	}

	private static function pairEvent(string $event, string $target): string
	{
		return self::KINDS[$event][1] . substr(sha1($target), 0, 24);
	}

	private static function wideNetwork(string $network): ?string
	{
		$address = str_ends_with($network, '/64') ? inet_pton(substr($network, 0, -3)) : false;
		return $address === false ? null : inet_ntop(substr($address, 0, 6) . str_repeat("\0", 10)) . '/48';
	}

	private static function isGuessed(string $event, string $target): bool
	{
		return $target !== ''
			&& Database::getSecurityEvent(self::targetSubject($event, $target), self::EVERYONE) >= self::GUESSED_AFTER;
	}

	private static function guessedRefusal(string $event, string $target): ?array
	{
		if (!self::isGuessed($event, $target)) {
			return null;
		}
		$network = self::network();
		foreach (array_filter([$network, self::wideNetwork($network)]) as $subject) {
			if (Database::getSecurityEvent($subject, self::pairEvent($event, $target)) >= self::TRIES_WHEN_GUESSED) {
				return self::tooMany($subject, self::pairEvent($event, $target));
			}
		}
		return null;
	}

	/** @return array{status: int, body: array} */
	private static function tooMany(string $subject, string $event): array
	{
		$seconds = max(1, Database::securityEventSecondsLeft($subject, $event));
		return [
			'status' => 429,
			'body' => [
				'success' => false,
				'error' => __('api.too_many_attempts_minutes', ['minutes' => (int) ceil($seconds / 60)]),
				'retry_after' => $seconds,
			],
		];
	}

	private static function checkWait(): int
	{
		$quota = RateLimiter::hit('ip:' . self::network(), 'password_check');
		return $quota['allowed'] ? 0 : max(1, $quota['reset'] - time());
	}

	/** @return array{refusal: ?array{status: int, body: array}, captcha_accepted: bool} */
	public static function gate(string $event, string $target, string $captchaProof, bool $captchaCapable): array
	{
		$network = self::network();
		if (Database::getSecurityEvent($network, $event) >= self::failLimit()) {
			return ['refusal' => self::tooMany($network, $event), 'captcha_accepted' => false];
		}
		$pair = self::pairEvent($event, $target);
		$threshold = (int) Database::getSetting('recaptcha_file_password_threshold', 3);
		$accepted = false;
		if ($captchaCapable && Database::isRecaptchaEnabled()) {
			if (self::isGuessed($event, $target)
				|| ($threshold >= 0 && Database::getSecurityEvent($network, $pair) >= $threshold)) {
				if ($captchaProof === '' || !Database::verifyUploadToken($captchaProof, getClientIP())) {
					return ['refusal' => [
						'status' => 200,
						'body' => ['success' => false, 'require_captcha' => true, 'error' => __('api.captcha_required')],
					], 'captcha_accepted' => false];
				}
				Database::deleteUploadToken($captchaProof);
				Database::clearSecurityEvent($network, $pair);
				$accepted = true;
			}
		} else {
			$refusal = self::guessedRefusal($event, $target);
			if ($refusal !== null) {
				return ['refusal' => $refusal, 'captcha_accepted' => false];
			}
		}
		$wait = self::checkWait();
		return [
			'refusal' => $wait > 0 ? [
				'status' => 429,
				'body' => ['success' => false, 'error' => __('api.checks_wait', ['seconds' => $wait]), 'retry_after' => $wait],
			] : null,
			'captcha_accepted' => $accepted,
		];
	}

	public static function wrong(string $event, string $target): array
	{
		$network = self::network();
		Database::incrementSecurityEvent($network, $event);
		foreach (array_filter([$network, self::wideNetwork($network)]) as $subject) {
			Database::incrementSecurityEvent($subject, self::pairEvent($event, $target));
		}
		$everyone = self::targetSubject($event, $target);
		Database::incrementSecurityEvent($everyone, self::EVERYONE);
		if (Database::getSecurityEvent($everyone, self::EVERYONE) === self::GUESSED_AFTER) {
			self::warnOwner($event, $target);
		}
		return [
			'success' => false,
			'require_password' => true,
			'wrong_password' => true,
			'error' => __('api.bad_password'),
		];
	}

	public static function right(string $event, string $target): void
	{
		Database::clearSecurityEvent(self::network(), self::pairEvent($event, $target));
	}

	private static function warnOwner(string $event, string $target): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		[, , $table, $column, $tab] = self::KINDS[$event];
		$stmt = $pdo->prepare(
			"SELECT `user_id`, `{$column}` FROM `" . Database::table($table) . '` WHERE `id` = ?'
		);
		$stmt->execute([$target]);
		[$owner, $name] = $stmt->fetch(PDO::FETCH_NUM) ?: [0, ''];
		Notifications::send((int) $owner, 'file.guessed', [
			'subject' => (string) $name,
			'link' => filehostUrl('panel.php?tab=' . $tab),
			'group' => 'guessed:' . $target . ':' . date('Y-m-d'),
			'once' => true,
		]);
	}

	/** @param array{status: int, body: array} $answer */
	public static function send(array $answer): void
	{
		http_response_code($answer['status']);
		header('Content-Type: application/json');
		if (isset($answer['body']['retry_after'])) {
			header('Retry-After: ' . $answer['body']['retry_after']);
		}
		echo json_encode($answer['body']);
	}

	private static function proved(string $list, string $id, string $hash, int $seconds): bool
	{
		$entry = $_SESSION[$list][$id] ?? null;
		return is_array($entry)
			&& hash_equals((string) ($entry['key'] ?? ''), hash('sha256', $hash))
			&& time() - (int) ($entry['at'] ?? 0) < $seconds;
	}

	private static function remember(string $list, string $id, string $hash): void
	{
		$entries = is_array($_SESSION[$list] ?? null) ? $_SESSION[$list] : [];
		unset($entries[$id]);
		$entries = array_slice($entries, -(self::REMEMBERED_FILES - 1), null, true);
		$entries[$id] = ['key' => hash('sha256', $hash), 'at' => time()];
		$_SESSION[$list] = $entries;
	}

	public static function grantPreview(string $id, string $hash): void
	{
		self::remember('preview_grants', $id, $hash);
	}

	public static function previewGranted(string $id, string $hash): bool
	{
		return self::proved('preview_grants', $id, $hash, self::PREVIEW_SECONDS);
	}

	public static function tokenHash(string $token): string
	{
		return self::TOKEN_PREFIX . hash('sha256', $token);
	}

	public static function tokenMatches(string $token, string $stored): bool
	{
		if ($token === '' || $stored === '' || strlen($token) > InputLimits::SHORT_TEXT_MAX) {
			return false;
		}
		if (str_starts_with($stored, self::TOKEN_PREFIX)) {
			return hash_equals($stored, self::tokenHash($token));
		}
		return str_starts_with($stored, '$2') ? password_verify($token, $stored) : hash_equals($stored, $token);
	}

	public static function tokenMatchesCounted(string $token, string $stored): ?bool
	{
		if (str_starts_with($stored, '$2') && $token !== '' && self::checkWait() > 0) {
			return null;
		}
		return self::tokenMatches($token, $stored);
	}

	/**
	 * @param array<string, mixed> $passwords
	 * @param array<string, mixed> $tokens
	 * @return array{allowed: list<string>, skipped: list<string>, answer: ?array{status: int, body: array}}
	 */
	public static function sort(array $fileIds, array $passwords, array $tokens = [], ?int $ownerId = null): array
	{
		$rows = self::rows($fileIds, $ownerId);
		$tokensCount = Database::getSetting('collection_upload_exempt', '1') === '1';
		$tries = self::failLimit() - Database::getSecurityEvent(self::network(), self::FILE);
		$allowed = $skipped = $wrong = [];
		$checked = $left = $wait = 0;
		foreach ($fileIds as $id) {
			$row = $rows[$id] ?? null;
			$hash = (string) ($row['password_hash'] ?? '');
			$password = is_string($passwords[$id] ?? null) ? $passwords[$id] : '';
			$token = $tokensCount && is_string($tokens[$id] ?? null) ? $tokens[$id] : '';
			if ($row !== null && ($hash === '' || self::proved('checked_passwords', $id, $hash, self::REMEMBERED_SECONDS))) {
				$allowed[] = $id;
				continue;
			}
			if ($row === null || ($password === '' && $token === '')) {
				$skipped[] = (string) ($row['original_name'] ?? $id);
				continue;
			}
			if ($token !== '' && !str_starts_with((string) $row['delete_token'], '$2')
				&& self::tokenMatches($token, (string) $row['delete_token'])) {
				$allowed[] = $id;
				continue;
			}
			if ($wait > 0 || $checked >= self::CHECKS_PER_REQUEST) {
				$left++;
				continue;
			}
			if ($tries <= 0) {
				return self::sorted($allowed, $skipped, self::tooMany(self::network(), self::FILE));
			}
			$refusal = $password !== '' ? self::guessedRefusal(self::FILE, $id) : null;
			if ($refusal !== null) {
				return self::sorted($allowed, $skipped, $refusal);
			}
			$wait = self::checkWait();
			if ($wait > 0) {
				$left++;
				continue;
			}
			$checked++;
			if ($token !== '' && self::tokenMatches($token, (string) $row['delete_token'])) {
				self::remember('checked_passwords', $id, $hash);
				$allowed[] = $id;
				continue;
			}
			if ($password === '') {
				$skipped[] = (string) $row['original_name'];
				continue;
			}
			if (strlen($password) <= InputLimits::PASSWORD_MAX && password_verify($password, $hash)) {
				self::right(self::FILE, $id);
				self::remember('checked_passwords', $id, $hash);
				$allowed[] = $id;
				continue;
			}
			self::wrong(self::FILE, $id);
			$tries--;
			$wrong[] = ['id' => $id, 'name' => (string) $row['original_name']];
		}
		if ($wrong !== []) {
			return self::sorted($allowed, $skipped, ['status' => 200, 'body' => [
				'success' => false,
				'wrong' => $wrong,
				'error' => __('api.passwords_wrong', ['names' => implode(', ', array_column($wrong, 'name'))]),
			]]);
		}
		if ($left > 0) {
			return self::sorted($allowed, $skipped, ['status' => $wait > 0 ? 429 : 200, 'body' => [
				'success' => false,
				'continue' => true,
				'checked' => $checked,
				'left' => $left,
				'error' => __('api.checks_wait', ['seconds' => max(1, $wait)]),
			] + ($wait > 0 ? ['retry_after' => $wait] : [])]);
		}
		return self::sorted($allowed, $skipped, null);
	}

	/**
	 * @param list<string> $allowed
	 * @param list<string> $skipped
	 * @param array{status: int, body: array}|null $answer
	 * @return array{allowed: list<string>, skipped: list<string>, answer: ?array{status: int, body: array}}
	 */
	private static function sorted(array $allowed, array $skipped, ?array $answer): array
	{
		return ['allowed' => $allowed, 'skipped' => $skipped, 'answer' => $answer];
	}

	/** @return array<string, array<string, mixed>> */
	private static function rows(array $fileIds, ?int $ownerId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $fileIds === []) {
			return [];
		}
		$stmt = $pdo->prepare(
			'SELECT `id`, `original_name`, `password_hash`, `delete_token` FROM `' . Database::table('files') . '`
			 WHERE `id` IN (' . implode(',', array_fill(0, count($fileIds), '?')) . ')' . ($ownerId !== null ? ' AND `user_id` = ?' : '')
		);
		$stmt->execute(array_merge(array_values($fileIds), $ownerId !== null ? [$ownerId] : []));
		return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
	}
}
