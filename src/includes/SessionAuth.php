<?php

final class SessionAuth
{
	public const IDLE_HOURS = 8;
	public const IDLE_HOURS_MAX = 720;
	public const PANEL_MINUTES_MAX = 480;
	public const REPLACED_SECONDS = 30;
	private const VERSION_KEY = 'auth_version';
	public const SIGN_IN = 'sign_in';

	private const IDENTITY_KEYS = [
		'user_id',
		'user_name',
		'user_language',
		Lang::PICKED,
		'user_role',
		'is_admin',
		'is_moderator',
		self::VERSION_KEY,
		self::SIGN_IN,
		'pending_2fa',
		'pending_2fa_setup',
		'recent_auth_at',
		'panel_auth_at',
		'pending_activation_user_id',
		'preview_grants',
		'collection_grants',
		'checked_passwords',
	];

	private static bool $resolved = false;
	private static bool $restoredFromCookie = false;
	private static ?array $cachedUser = null;

	public static function idleSeconds(): int
	{
		try {
			$hours = (int) Database::getSetting('session_idle_hours', self::IDLE_HOURS);
		} catch (Throwable $e) {
			$hours = self::IDLE_HOURS;
		}
		return max(1, min(self::IDLE_HOURS_MAX, $hours)) * 3600;
	}

	// The old id stays for a moment as an empty session marked "replaced", or a request already on its way would get a new one and overwrite the cookie.
	public static function rotateId(): void
	{
		if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
			return;
		}
		$data = $_SESSION;
		$_SESSION = ['replaced_at' => time()];
		session_regenerate_id(false);
		$_SESSION = $data;
	}

	public static function standAside(): void
	{
		$_SESSION = [];
		self::$resolved = true;
		self::$cachedUser = null;
	}

	public static function invalidate(): void
	{
		self::$resolved = true;
		self::$cachedUser = null;
		if (class_exists('Permissions', false)) {
			Permissions::resetCurrentUserCache();
		}

		foreach (self::IDENTITY_KEYS as $key) {
			unset($_SESSION[$key]);
		}

		self::$restoredFromCookie = false;
		if (class_exists('RememberTokenRepository')) {
			$cookie = RememberTokenRepository::presentedCookie();
			if ($cookie !== '') {
				RememberTokenRepository::forget($cookie);
				RememberTokenRepository::sendCookie('', 0);
			}
		}

		if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
			session_regenerate_id(true);
		}
	}

	public static function current(): ?array
	{
		if (defined('FILEHOST_STATELESS_REQUEST') && FILEHOST_STATELESS_REQUEST === true) {
			return null;
		}
		if (self::$resolved) {
			$sessionUserId = (int) ($_SESSION['user_id'] ?? 0);
			$sessionVersion = (int) ($_SESSION[self::VERSION_KEY] ?? 0);
			if (
				(self::$cachedUser === null && $sessionUserId === 0)
				|| (
					self::$cachedUser !== null
					&& $sessionUserId === (int) self::$cachedUser['id']
					&& $sessionVersion === (int) self::$cachedUser['session_version']
				)
			) {
				return self::$cachedUser;
			}
			self::$resolved = false;
			self::$cachedUser = null;
		}

		$userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT, [
			'options' => ['min_range' => 1],
		]);
		if ($userId === false || $userId === null) {
			if (isset($_SESSION['user_id'])) {
				self::invalidate();
				return null;
			}
			$userId = self::restoreFromCookie();
			if ($userId === null) {
				self::$resolved = true;
				self::$cachedUser = null;
				return null;
			}
		}

		$pdo = Database::getInstance();
		if (!$pdo) {
			return self::unverifiable();
		}

		try {
			$stmt = $pdo->prepare(
				'SELECT u.*, s.`id` AS `sign_in`, s.`last_seen_at` AS `sign_in_seen` FROM `' . Database::table('users') . '` u
				 LEFT JOIN `' . Database::table('sign_ins') . '` s ON s.`id` = ? AND s.`user_id` = u.`id` AND s.`ended_at` IS NULL
				 WHERE u.`id` = ?'
			);
			$stmt->execute([(int) ($_SESSION[self::SIGN_IN] ?? 0), (int) $userId]);
			$user = $stmt->fetch(PDO::FETCH_ASSOC);
		} catch (Throwable $e) {
			return self::unverifiable();
		}

		if (!$user || (int) ($user['is_active'] ?? 0) !== 1) {
			self::invalidate();
			return null;
		}

		$currentVersion = (int) ($user['session_version'] ?? 0);
		if (self::$restoredFromCookie) {
			self::$restoredFromCookie = false;
			$_SESSION[self::VERSION_KEY] = $currentVersion;
		}
		$storedVersion = (int) ($_SESSION[self::VERSION_KEY] ?? 0);
		if (
			$storedVersion < 1
			|| $currentVersion < 1
			|| !hash_equals((string) $currentVersion, (string) $storedVersion)
		) {
			self::invalidate();
			return null;
		}
		if (isset($_SESSION[self::SIGN_IN])) {
			if ($user['sign_in'] === null) {
				self::invalidate();
				return null;
			}
			SignInRepository::seen((int) $user['sign_in'], (int) $user['sign_in_seen']);
		} elseif (session_status() === PHP_SESSION_ACTIVE) {
			self::writeDown((int) $user['id'], 0, false);
		}
		unset($user['sign_in'], $user['sign_in_seen']);

		self::synchronize($user);
		$user['id'] = (int) $user['id'];
		$user['session_version'] = $currentVersion;
		$user['is_active'] = 1;
		$user['is_admin'] = ($user['role'] ?? 'user') === 'admin';
		$user['is_moderator'] = ($user['role'] ?? 'user') === 'moderator';
		self::$resolved = true;
		self::$cachedUser = $user;
		return self::$cachedUser;
	}

	// The database did not answer: this request is refused, the session stays.
	private static function unverifiable(): ?array
	{
		self::$resolved = true;
		self::$cachedUser = null;
		self::$restoredFromCookie = false;
		if (class_exists('Permissions', false)) {
			Permissions::resetCurrentUserCache();
		}
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_abort();
		}
		foreach (self::IDENTITY_KEYS as $key) {
			unset($_SESSION[$key]);
		}
		return null;
	}

	private static function restoreFromCookie(): ?int
	{
		if (session_status() !== PHP_SESSION_ACTIVE || !class_exists('RememberTokenRepository')) {
			return null;
		}
		$cookie = RememberTokenRepository::presentedCookie();
		if ($cookie === '') {
			return null;
		}

		[$userId, $rotated, $expiresAt] = RememberTokenRepository::consume(
			$cookie,
			function_exists('getClientIP') ? getClientIP() : '',
			(string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
		);
		if ($userId === RememberTokenRepository::UNAVAILABLE) {
			return null;
		}
		if ($userId < 1) {
			RememberTokenRepository::sendCookie('', 0);
			return null;
		}

		if (!headers_sent()) {
			session_regenerate_id(true);
		}
		// The new token keeps the end date of the old one.
		RememberTokenRepository::sendCookie($rotated, max(60, $expiresAt - time()));
		$_SESSION['user_id'] = $userId;
		$known = RememberTokenRepository::signInOf($rotated);
		if (self::writeDown($userId, $known, false) !== $known) {
			RememberTokenRepository::link($rotated, self::signIn());
		}
		self::$restoredFromCookie = true;
		return $userId;
	}

	public static function signIn(): int
	{
		return (int) ($_SESSION[self::SIGN_IN] ?? 0);
	}

	private static function writeDown(int $userId, int $known, bool $announce): int
	{
		$id = SignInRepository::open($userId, $known, $announce);
		if ($id > 0) {
			$_SESSION[self::SIGN_IN] = $id;
		} else {
			unset($_SESSION[self::SIGN_IN]);
		}
		return $id;
	}

	public static function establish(array $user, bool $announce = false): void
	{
		$version = (int) ($user['session_version'] ?? 0);
		if ($version < 1) {
			throw new InvalidArgumentException('Cannot establish a session without session_version.');
		}
		self::writeDown((int) $user['id'], self::signIn(), $announce);
		self::synchronize($user);
		self::$resolved = false;
		self::$cachedUser = null;
		if (class_exists('Permissions', false)) {
			Permissions::resetCurrentUserCache();
		}
	}

	private static function synchronize(array $user): void
	{
		$role = in_array(($user['role'] ?? ''), ['user', 'moderator', 'admin'], true)
			? (string) $user['role']
			: 'user';

		$_SESSION['user_id'] = (int) $user['id'];
		$_SESSION['user_name'] = (string) ($user['username'] ?? '');
		$_SESSION['user_role'] = $role;
		$_SESSION['is_admin'] = $role === 'admin';
		$_SESSION['is_moderator'] = $role === 'moderator';
		$_SESSION[self::VERSION_KEY] = (int) $user['session_version'];
		$_SESSION['user_language'] = $user['language'] ?? null;
	}
}
