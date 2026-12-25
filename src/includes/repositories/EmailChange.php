<?php

final class EmailChange
{
	public static function clearEmailChange(PDO $pdo, int $userId, ?string $tokenHash = null): void
	{
		$pdo->prepare(
			"UPDATE `" . Database::table('users') . "`
			 SET `pending_email` = NULL,
			     `email_change_token` = NULL,
			     `email_change_expires_at` = NULL,
			     `email_change_stage` = NULL
			 WHERE `id` = ?" . ($tokenHash !== null ? ' AND `email_change_token` = ?' : '')
		)->execute($tokenHash !== null ? [$userId, $tokenHash] : [$userId]);
	}

	private const ADMIN_EMAIL_LINK_HOURS = 24;

	public static function emailChangeMinutes(): int
	{
		return max(5, min(1440, (int) Database::getSetting('email_change_token_lifetime', '60')));
	}

	public static function requestEmailChange(int $userId, string $newEmail): array
	{
		return self::startEmailChange($userId, $newEmail, null);
	}

	public static function changeEmailFor(int $userId, string $newEmail, int $actorId): array
	{
		return $actorId === $userId
			? ['success' => false, 'error' => __('api.email_change_own')]
			: self::startEmailChange($userId, $newEmail, $actorId);
	}

	private static function startEmailChange(int $userId, string $newEmail, ?int $actorId): array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return ['success' => false, 'error' => __('api.db_error')];
		}
		$newEmail = trim($newEmail);
		if (!InputLimits::validEmail($newEmail)) {
			return ['success' => false, 'error' => __('api.bad_email')];
		}
		if (Database::isBlacklisted('email', $newEmail)) {
			return ['success' => false, 'error' => __('api.email_blocked')];
		}
		$blocked = RegistrationGuard::checkEmail($newEmail, $userId);
		if ($blocked !== null) {
			return ['success' => false, 'error' => $blocked];
		}

		$table = Database::table('users');
		$token = bin2hex(random_bytes(32));
		$tokenHash = hash('sha256', $token);
		$issuedAt = time();
		$expiresAt = $issuedAt + ($actorId === null ? self::emailChangeMinutes() * 60 : self::ADMIN_EMAIL_LINK_HOURS * 3600);
		try {
			$pdo->beginTransaction();
			$userQuery = $pdo->prepare(
				"SELECT `username`, `email`, `role`, `language`, `last_email_change_at` FROM `{$table}` WHERE `id` = ? FOR UPDATE"
			);
			$userQuery->execute([$userId]);
			$user = $userQuery->fetch(PDO::FETCH_ASSOC);
			if (!$user) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.user_not_found')];
			}
			if ($actorId !== null && $user['role'] === 'admin' && (UserRepository::isRootAdmin($userId) || !UserRepository::isRootAdmin($actorId))) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.admin_email_owner_only')];
			}
			if ($actorId === null && $issuedAt - (int) $user['last_email_change_at'] < 1209600) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.email_change_cooldown')];
			}

			$duplicate = $pdo->prepare(
				"SELECT `id` FROM `{$table}` WHERE `email` = ? AND `id` <> ? FOR UPDATE"
			);
			$duplicate->execute([$newEmail, $userId]);
			if ($duplicate->fetchColumn()) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.email_taken')];
			}

			$currentEmail = (string) $user['email'];
			if (!filter_var($currentEmail, FILTER_VALIDATE_EMAIL)) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.user_not_found')];
			}
			if (strcasecmp($currentEmail, $newEmail) === 0) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.email_change_same')];
			}

			$save = $pdo->prepare(
				"UPDATE `{$table}`
				 SET `pending_email` = ?,
				     `email_change_token` = ?,
				     `email_change_expires_at` = ?,
				     `email_change_stage` = ?
				 WHERE `id` = ?"
			);
			$save->execute([$newEmail, $tokenHash, $expiresAt, $actorId === null ? 'old' : 'new', $userId]);
			if ($save->rowCount() !== 1) {
				$pdo->rollBack();
				return ['success' => false, 'error' => __('api.email_change_store_failed')];
			}
			$pdo->commit();
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'error' => __('api.db_error')];
		}

		if ($actorId !== null) {
			return self::announceEmailChangeByAdmin($user, $newEmail, $token, $expiresAt)
				? ['success' => true, 'message' => __('panel.mu.email_sent', ['email' => $newEmail])]
				: self::failedEmailChange($pdo, $userId, $tokenHash);
		}

		$link = APP_URL . '/api.php?action=user_verify_email_change&token=' . $token;
		$appName = filehostAppName();
		$subject = __('mail.change_verify_old_subject', ['app' => $appName]);
		$body = '<p>' . __('mail.change_verify_old_intro', [
			'email' => htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8'),
		]) . '</p>';
		$body .= '<p>' . __('mail.change_verify_old_click') . '</p>';
		$body .= "<p><a href='" . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "'>"
			. htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</a></p>';
		$body .= '<p>' . __('mail.link_valid_minutes', ['minutes' => self::emailChangeMinutes()]) . '</p>';
		$body .= '<p>' . __('mail.change_verify_old_warning') . '</p>';

		if (!MailService::sendTemplate(
			$currentEmail,
			$subject,
			$body,
			'email-change-old:' . $tokenHash,
			null,
			time() + self::emailChangeMinutes() * 60
		)) {
			return self::failedEmailChange($pdo, $userId, $tokenHash);
		}
		return ['success' => true, 'message' => __('mail.change_sent')];
	}

	private static function failedEmailChange(PDO $pdo, int $userId, string $tokenHash): array
	{
		self::clearEmailChange($pdo, $userId, $tokenHash);
		return ['success' => false, 'error' => __('mail.change_send_failed')];
	}

	/** @param array<string, mixed> $user */
	private static function announceEmailChangeByAdmin(array $user, string $newEmail, string $token, int $expiresAt): bool
	{
		$language = trim((string) $user['language']) ?: (string) Database::getSetting('default_language', 'pl');
		$reference = hash('sha256', $token);
		$say = static fn(string $key, array $params = []): string => Lang::translateFor($language, $key, array_map(
			static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			$params + ['name' => (string) $user['username'], 'app' => filehostAppName(), 'email' => $newEmail]
		));
		$subject = Lang::translateFor($language, 'mail.change_admin_subject', ['app' => filehostAppName()]);
		$sent = MailService::sendTemplate(
			$newEmail,
			$subject,
			'<p>' . $say('mail.change_admin_new') . '</p>'
				. MailService::button(APP_URL . '/api.php?action=user_verify_email_change&token=' . $token, $say('mail.change_admin_button'))
				. '<p>' . $say('mail.link_valid_hours', ['hours' => (string) self::ADMIN_EMAIL_LINK_HOURS]) . '</p>'
				. '<p>' . $say('mail.change_ignore') . '</p>',
			'email-change-new:' . $reference,
			$language,
			$expiresAt
		);
		if ($sent) {
			MailService::sendTemplate((string) $user['email'], $subject, '<p>' . $say('mail.change_admin_old') . '</p>', 'email-change-old:' . $reference, $language);
		}
		return $sent;
	}

	/** @return array{user_id: int, stage: string, email: string}|null */
	public static function pendingEmailChange(string $token): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || !preg_match('/\A[0-9a-f]{64}\z/D', $token)) {
			return null;
		}
		$stmt = $pdo->prepare(
			"SELECT `id`, `email_change_stage`, `pending_email` FROM `" . Database::table('users') . "`
			 WHERE `email_change_token` = ? AND `email_change_expires_at` > ?"
		);
		$stmt->execute([hash('sha256', $token), time()]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? [
			'user_id' => (int) $row['id'],
			'stage' => (string) $row['email_change_stage'] === 'old' ? 'old' : 'new',
			'email' => (string) $row['pending_email'],
		] : null;
	}

	public static function confirmEmailChange(string $token): array
	{
		$pdo = Database::getInstance();
		if (!$pdo || !preg_match('/\A[0-9a-f]{64}\z/D', $token)) {
			return ['success' => false, 'reason' => 'expired', 'error' => __('api.link_expired')];
		}
		$table = Database::table('users');
		$tokenHash = hash('sha256', $token);
		try {
			$pdo->beginTransaction();
			$stmt = $pdo->prepare(
				"SELECT `id`, `email`, `pending_email`, `email_change_stage`
				 FROM `{$table}`
				 WHERE `email_change_token` = ?
				   AND `email_change_expires_at` > ?
				 FOR UPDATE"
			);
			$stmt->execute([$tokenHash, time()]);
			$user = $stmt->fetch(PDO::FETCH_ASSOC);
			if (!$user || !InputLimits::validEmail((string) $user['pending_email'])) {
				$pdo->rollBack();
				return ['success' => false, 'reason' => 'expired', 'error' => __('api.link_expired')];
			}
			if (Database::isBlacklisted('email', (string) $user['pending_email'])) {
				$pdo->rollBack();
				self::cancelEmailChange((int) $user['id']);
				return ['success' => false, 'reason' => 'blocked', 'error' => __('api.email_blocked')];
			}

			if ((string) $user['email_change_stage'] === 'old') {
				$nextToken = bin2hex(random_bytes(32));
				$advance = $pdo->prepare(
					"UPDATE `{$table}`
					 SET `email_change_token` = ?,
					     `email_change_expires_at` = ?,
					     `email_change_stage` = 'new'
					 WHERE `id` = ? AND `email_change_token` = ?"
				);
				$advance->execute([
					hash('sha256', $nextToken),
					time() + self::emailChangeMinutes() * 60,
					$user['id'],
					$tokenHash,
				]);
				if ($advance->rowCount() !== 1) {
					$pdo->rollBack();
					return ['success' => false, 'reason' => 'expired', 'error' => __('api.link_expired')];
				}
				$pdo->commit();

				if (!self::sendEmailChangeStageTwo(
					(string) $user['pending_email'],
					$nextToken
				)) {
					self::cancelEmailChange((int) $user['id']);
					return ['success' => false, 'reason' => 'send_failed', 'error' => __('mail.change_send_failed')];
				}
				return [
					'success' => true,
					'stage' => 'new',
					'message' => __('api.email_change_stage_two'),
					'user_id' => (int) $user['id'],
					'email' => (string) $user['pending_email'],
				];
			}

			$claim = $pdo->prepare(
				"UPDATE `{$table}`
				 SET `email` = ?,
				     `pending_email` = NULL,
				     `email_change_token` = NULL,
				     `email_change_expires_at` = NULL,
				     `email_change_stage` = NULL,
				     `last_email_change_at` = ?
				 WHERE `id` = ? AND `email_change_token` = ?"
			);
			$claim->execute([$user['pending_email'], time(), $user['id'], $tokenHash]);
			if ($claim->rowCount() !== 1
				|| !AccountCredentials::invalidateAccessInTransaction($pdo, (int) $user['id'])) {
				$pdo->rollBack();
				return ['success' => false, 'reason' => 'expired', 'error' => __('api.link_expired')];
			}
			$pdo->commit();
			RegistrationGuard::reserve((string) $user['email'], (int) $user['id']);
			self::announceEmailChange(
				(string) $user['email'],
				(string) $user['pending_email'],
				$tokenHash
			);
			return [
				'success' => true,
				'stage' => 'done',
				'message' => __('api.email_change_success'),
				'user_id' => (int) $user['id'],
				'email' => (string) $user['pending_email'],
				'previous_email' => (string) $user['email'],
			];
		} catch (Throwable $e) {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
			return ['success' => false, 'reason' => 'db_error', 'error' => __('api.db_error')];
		}
	}

	private static function sendEmailChangeStageTwo(string $newEmail, string $token): bool
	{
		$link = APP_URL . '/api.php?action=user_verify_email_change&token=' . $token;
		$appName = filehostAppName();
		$body = '<p>' . __('mail.change_intro', [
			'email' => htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8'),
		]) . '</p>';
		$body .= '<p>' . __('mail.change_click') . '</p>';
		$body .= "<p><a href='" . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "'>"
			. htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</a></p>';
		$body .= '<p>' . __('mail.link_valid_minutes', ['minutes' => self::emailChangeMinutes()]) . '</p>';
		$body .= '<p>' . __('mail.change_ignore') . '</p>';

		return MailService::sendTemplate(
			$newEmail,
			__('mail.change_subject', ['app' => $appName]),
			$body,
			'email-change-new:' . hash('sha256', $token),
			null,
			time() + self::emailChangeMinutes() * 60
		);
	}

	private static function announceEmailChange(
		string $oldEmail,
		string $newEmail,
		string $reference
	): void {
		$appName = filehostAppName();
		$subject = __('mail.change_done_subject', ['app' => $appName]);
		$body = '<p>' . __('mail.change_done_intro', [
			'old' => htmlspecialchars($oldEmail, ENT_QUOTES, 'UTF-8'),
			'new' => htmlspecialchars($newEmail, ENT_QUOTES, 'UTF-8'),
		]) . '</p>';
		$body .= '<p>' . __('mail.change_done_warning') . '</p>';

		foreach (['old' => $oldEmail, 'new' => $newEmail] as $which => $recipient) {
			MailService::sendTemplate($recipient, $subject, $body, 'email-change-done:' . $which . ':' . $reference);
		}
	}

	public static function cancelEmailChange(int $userId): void
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return;
		}
		try {
			self::clearEmailChange($pdo, $userId);
		} catch (Throwable $e) {
			error_log('Could not cancel a pending e-mail change: ' . $e->getMessage());
		}
	}
}
