<?php

final class AccountRegistration
{
	public static function createAdmin(string $username, string $password, string $email, string $prefix = ''): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => 'Cannot connect to the database'];
		}
		$username = trim($username);
		$email = trim($email);
		if (!InputLimits::validUsername($username)
			|| !InputLimits::validEmail($email)
			|| PasswordPolicy::violation($password) !== null) {
			return ['success' => false, 'error' => 'Invalid administrator account data'];
		}

		if (empty($prefix) && defined('DB_PREFIX')) {
			$prefix = DB_PREFIX;
		}
		$table = $prefix . 'users';

		try {
			$stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE `username` = ?");
			$stmt->execute([$username]);
			if ($stmt->fetch()) {
				throw new AccountAlreadyExistsException('Administrator username already exists.');
			}

			$stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE `email` = ?");
			$stmt->execute([$email]);
			if ($stmt->fetch()) {
				throw new AccountAlreadyExistsException('Administrator e-mail already exists.');
			}

			$hash = PasswordPolicy::hash($password);

			$stmt = $pdo->prepare("INSERT INTO `{$table}` (`username`, `email`, `password_hash`, `role`, `is_active`, `storage_limit`, `created_at`) VALUES (?, ?, ?, 'admin', 1, 0, ?)");
			$result = $stmt->execute([$username, $email, $hash, time()]);
			return ['success' => $result, 'error' => $result ? null : 'The account could not be inserted'];
		} catch (PDOException $e) {
			error_log("Failed to create admin: " . $e->getMessage());
			return ['success' => false, 'error' => 'Database error'];
		}
	}

	public static function register(string $username, string $email, string $password, bool $acceptedTerms = false): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}

		$username = trim($username);
		$email = trim($email);

		if (strlen($username) < InputLimits::usernameMin()) {
			return ['success' => false, 'error' => __('api.username_short_configured', ['min' => InputLimits::usernameMin()])];
		}
		if (!InputLimits::validUsername($username)) {
			return ['success' => false, 'error' => InputLimits::usernameRule()];
		}
		if (!InputLimits::validEmail($email)) {
			return ['success' => false, 'error' => __('api.bad_email')];
		}
		$passwordViolation = PasswordPolicy::violation($password);
		if ($passwordViolation !== null) {
			return ['success' => false, 'error' => PasswordPolicy::errorMessage($passwordViolation)];
		}

		if (Database::isBlacklisted('email', $email)) {
			return ['success' => false, 'error' => __('api.email_blocked')];
		}
		if (Database::isBlacklisted('username', $username)) {
			return ['success' => false, 'error' => __('api.username_blocked')];
		}

		$registrationIp = function_exists('getClientIP') ? getClientIP() : '';
		$blocked = RegistrationGuard::checkEmail($email) ?? RegistrationGuard::checkIp($registrationIp);
		if ($blocked !== null) {
			return ['success' => false, 'error' => $blocked];
		}

		$table = Database::table('users');

		try {
			$stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE `username` = ?");
			$stmt->execute([$username]);
			if ($stmt->fetch()) {
				return ['success' => false, 'error' => __('api.username_taken')];
			}

			$stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE `email` = ?");
			$stmt->execute([$email]);
			if ($stmt->fetch()) {
				return ['success' => false, 'error' => __('api.email_taken')];
			}

			$activationMode = Database::getSetting('user_activation_mode', 'auto');
			$isActive = 1;
			$activationToken = null;
			$activationTokenHash = null;
			$activationExpiresAt = null;
			$infoMsg = __('api.account_created');

			if ($activationMode === 'admin') {
				$isActive = 0;
				$infoMsg = __('api.account_pending');
			} elseif ($activationMode === 'email') {
				$isActive = 0;
				$activationToken = bin2hex(random_bytes(32));
				$activationTokenHash = hash('sha256', $activationToken);
				$activationExpiresAt = time()
					+ max(1, (int) Database::getSetting('email_verification_lifetime', '24')) * 3600;
			}

			$stmt = $pdo->prepare(
				"INSERT INTO `{$table}`
				 (`username`, `email`, `password_hash`, `created_at`, `is_active`,
				  `activation_token`, `activation_expires_at`, `last_activation_email_at`,
				  `registered_ip`, `language`, `terms_accepted_at`)
				 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
			);
			$language = Lang::current();

			$lastEmailAt = ($activationMode === 'email') ? time() : 0;

			if (!$stmt->execute([
				$username,
				$email,
				PasswordPolicy::hash($password),
				time(),
				$isActive,
				$activationTokenHash,
				$activationExpiresAt,
				$lastEmailAt,
				RegistrationGuard::registrationKey($registrationIp),
				isset(Lang::forUsers()[$language]) ? $language : null,
				$acceptedTerms ? time() : null,
			])) {
				return ['success' => false, 'error' => __('api.registration_failed')];
			}
			$accountId = (int) $pdo->lastInsertId();

			if ($activationMode === 'email') {
				if (self::sendActivationMail($email, $username, $activationToken, 'mail.activation_intro', 'activation-register:' . $activationTokenHash)) {
					$infoMsg = __('mail.account_created_check');
				} else {
					$infoMsg = __('mail.account_created_mailfail');
					error_log("The activation e-mail of account #{$accountId} could not be queued.");
				}
			} elseif ($activationMode === 'admin') {
				Notifications::tellStaff('user.pending', [
					'subject' => $username,
					'group' => 'user.pending',
					'link' => APP_URL . '/panel.php?tab=users',
				]);
			}

			return ['success' => true, 'message' => $infoMsg, 'activation_required' => !$isActive];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	public static function deleteUnconfirmed(int $days, int $limit = 500): int
	{
		$pdo = Database::getInstance();
		if (!$pdo || $days < 1) {
			return 0;
		}
		$users = Database::table('users');
		$files = Database::table('files');
		$payments = Database::table('payments');
		$stmt = $pdo->prepare(
			"SELECT u.`id` FROM `{$users}` u
			 WHERE u.`is_active` = 0 AND u.`role` = 'user' AND u.`banned_at` IS NULL
			   AND u.`activation_token` IS NOT NULL AND u.`activation_token` <> ''
			   AND u.`activation_expires_at` < ?
			   AND NOT EXISTS (SELECT 1 FROM `{$files}` f WHERE f.`user_id` = u.`id`)
			   AND NOT EXISTS (SELECT 1 FROM `{$payments}` p WHERE p.`user_id` = u.`id`)
			 ORDER BY u.`id` LIMIT " . max(1, min(5000, $limit))
		);
		$stmt->execute([time() - $days * 86400]);
		return count(array_filter(
			array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
			static fn(int $id): bool => AccountAdministration::delete($id)
		));
	}

	public static function activateByToken(string $token): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$table = Database::table('users');
		try {
			$claim = $pdo->prepare(
				"UPDATE `{$table}`
				 SET `is_active` = 1,
				     `activation_token` = NULL,
				     `activation_expires_at` = NULL,
				     `session_version` = `session_version` + 1
				 WHERE `activation_token` = ?
				   AND `activation_expires_at` > ?
				   AND `is_active` = 0
				   AND `banned_at` IS NULL"
			);
			$claim->execute([hash('sha256', $token), time()]);
			return $claim->rowCount() === 1
				? ['success' => true]
				: ['success' => false, 'error' => __('api.link_expired')];
		} catch (PDOException $e) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	public static function resendActivationById(int $userId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT `email` FROM `{$table}` WHERE `id` = ?");
			$stmt->execute([$userId]);
			$user = $stmt->fetch(PDO::FETCH_ASSOC);

			if (!$user) {
				return ['success' => false, 'error' => __('api.user_not_found')];
			}

			return self::resendActivation($user['email']);
		} catch (PDOException $e) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	private static function sendActivationMail(string $email, string $username, string $token, string $introKey, string $idempotencyKey): bool
	{
		$app = filehostAppName();
		$link = APP_URL . '/api.php?action=verify_email&token=' . $token;
		$hours = max(1, (int) Database::getSetting('email_verification_lifetime', '24'));
		$body = "<p style='margin-bottom: 24px;'>" . __('mail.hello', ['name' => htmlspecialchars($username, ENT_QUOTES, 'UTF-8')]) . "</p>"
			. "<p style='margin-bottom: 24px;'>" . __($introKey, ['app' => htmlspecialchars($app, ENT_QUOTES, 'UTF-8')]) . "</p>"
			. MailService::button($link, __('mail.activate_button'))
			. "<p style='color: #718096; font-size: 14px;'>" . __('mail.link_valid_hours', ['hours' => $hours]) . "</p>"
			. "<p style='margin-top: 32px; font-size: 12px; color: #a0aec0;'>" . __('mail.button_fallback')
			. "<br><a href='$link' style='word-break: break-all; overflow-wrap: break-word; color: #3182ce;'>$link</a></p>";
		return MailService::sendTemplate($email, __('mail.activation_subject', ['app' => $app]), $body, $idempotencyKey, null, time() + $hours * 3600);
	}

	/** @param array<string, mixed> $user */
	public static function announceEnabled(array $user): void
	{
		if ((int) $user['is_active'] === 1 || $user['banned_at'] !== null) {
			return;
		}
		$app = filehostAppName();
		$language = trim((string) ($user['language'] ?? '')) ?: (string) Database::getSetting('default_language', 'pl');
		$say = static fn(string $key, array $values = []): string => Lang::translateFor($language, $key, $values);
		$body = "<p style='margin-bottom: 24px;'>" . $say('mail.hello', ['name' => htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8')]) . "</p>"
			. '<p>' . $say('mail.account_enabled_intro', ['app' => htmlspecialchars($app, ENT_QUOTES, 'UTF-8')]) . '</p>'
			. MailService::button(APP_URL . '/?action=login', $say('auth.login_btn'));
		if (!MailService::sendTemplate(
			(string) $user['email'],
			$say('mail.account_enabled_subject', ['app' => $app]),
			$body,
			'account-enabled:' . (int) $user['id'],
			$language
		)) {
			error_log('Account #' . (int) $user['id'] . ' could not be told that it is enabled.');
		}
	}

	public static function resendActivation(string $email): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare(
				"SELECT `id`, `username`, `is_active`, `banned_at`, `last_activation_email_at`,
				        `activation_token`, `activation_expires_at`
				 FROM `{$table}` WHERE `email` = ?"
			);
			$stmt->execute([$email]);
			$user = $stmt->fetch(PDO::FETCH_ASSOC);

			if (!$user) {
				return ['success' => true, 'message' => __('api.activation_sent_if_exists')];
			}

			if ($user['is_active']) {
				return ['success' => false, 'error' => __('api.account_already_active')];
			}
			if ((string) $user['activation_token'] === '' || $user['banned_at'] !== null) {
				return ['success' => false, 'error' => __('api.inactive_pending')];
			}

			$cooldownMinutes = (int) Database::getSetting('email_resend_cooldown', '30');
			$lastSent = $user['last_activation_email_at'] ?? 0;
			$diff = time() - $lastSent;
			if ($diff < $cooldownMinutes * 60) {
				$wait = ceil(($cooldownMinutes * 60 - $diff) / 60);
				return ['success' => false, 'error' => __('api.activation_wait', ['minutes' => $wait])];
			}

			$token = bin2hex(random_bytes(32));
			$issuedAt = time();
			$expiresAt = $issuedAt
				+ max(1, (int) Database::getSetting('email_verification_lifetime', '24')) * 3600;
			$tokenHash = hash('sha256', $token);
			$stmt = $pdo->prepare(
				"UPDATE `{$table}`
				 SET `activation_token` = ?,
				     `activation_expires_at` = ?,
				     `last_activation_email_at` = ?
				 WHERE `id` = ?
				   AND `is_active` = 0
				   AND COALESCE(`last_activation_email_at`, 0) = ?"
			);
			$stmt->execute([
				$tokenHash,
				$expiresAt,
				$issuedAt,
				$user['id'],
				(int) $lastSent,
			]);
			if ($stmt->rowCount() !== 1) {
				return ['success' => false, 'error' => __('api.activation_retry')];
			}

			if (self::sendActivationMail($email, (string) $user['username'], $token, 'mail.activation_resend_intro', 'activation-resend:' . $tokenHash)) {
				return ['success' => true, 'message' => __('mail.activation_sent')];
			}
			$restore = $pdo->prepare(
				"UPDATE `{$table}`
				 SET `activation_token` = ?,
				     `activation_expires_at` = ?,
				     `last_activation_email_at` = ?
				 WHERE `id` = ? AND `activation_token` = ?"
			);
			$restore->execute([
				$user['activation_token'],
				$user['activation_expires_at'],
				(int) $lastSent,
				(int) $user['id'],
				$tokenHash,
			]);
			return ['success' => false, 'error' => __('api.email_send_error')];
		} catch (PDOException $e) {
			error_log("Resend Activation DB Error: " . $e->getMessage());
			return ['success' => false, 'error' => __('api.db_error')];
		}
	}

	public static function usernameAvailable(string $username): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$usersTable = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT id FROM `{$usersTable}` WHERE `username` = ?");
			$stmt->execute([$username]);
			return !$stmt->fetch();
		} catch (PDOException $e) {
			return false;
		}
	}

	public static function emailAvailable(string $email): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$table = Database::table('users');
		try {
			$stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE `email` = ?");
			$stmt->execute([$email]);
			return !$stmt->fetch();
		} catch (PDOException $e) {
			return false;
		}
	}
}
