<?php

final class AuthController
{
	private const RECOVERY_RESEND_SECONDS = 300;

	private static function inputString(string $key): string
	{
		$input = json_decode((string) file_get_contents('php://input'), true);
		return is_array($input) && is_string($input[$key] ?? null) ? $input[$key] : '';
	}

	public static function loginAccountBucket(int $accountId, ?string $networkKey = null): string
	{
		return 'acct:' . $accountId . ($networkKey !== null ? '|net:' . $networkKey : '');
	}

	/** @return 'open'|'captcha'|'refuse' */
	public static function loginGate(
		bool $captchaAvailable,
		bool $accountLimitReached,
		bool $networkLimitReached,
		bool $addressCaptchaDue
	): string {
		if ($captchaAvailable) {
			return $accountLimitReached || $networkLimitReached || $addressCaptchaDue ? 'captcha' : 'open';
		}
		return $networkLimitReached ? 'refuse' : 'open';
	}

	public static function handleUserLogin()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$input = is_array($input) ? $input : [];
		$username = is_string($input['username'] ?? null) ? $input['username'] : '';
		$password = is_string($input['password'] ?? null) ? $input['password'] : '';
		$captchaResponse = is_string($input['captcha_response'] ?? null) ? $input['captcha_response'] : '';
		$ip = getClientIP();
		$ipKey = filehostThrottleKey($ip);

		if ($username === '' || $password === '') {
			echo json_encode(['success' => false, 'error' => __('api.give_login_pass')]);
			return;
		}
		if (strlen($username) > InputLimits::HARD_USERNAME_MAX
			|| strlen($password) > InputLimits::HARD_PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_credentials')]);
			return;
		}

		$failCount = Database::getSecurityEvent($ipKey, 'login_fail');
		$threshold = (int) Database::getSetting('recaptcha_login_attempt_threshold', 1);
		$loginProtectionEnabled = (Database::getSetting('recaptcha_on_admin', '0') === '1');
		$requireCaptcha = ($threshold >= 0 && $failCount >= $threshold);
		$accountId = UserRepository::idForUsername($username);
		$accountBucket = self::loginAccountBucket($accountId);
		$networkBucket = self::loginAccountBucket($accountId, $ipKey);
		$gate = self::loginGate(
			Database::isRecaptchaEnabled(),
			$accountId > 0 && RateLimiter::exceeded($accountBucket, 'login_account'),
			$accountId > 0 && RateLimiter::exceeded($networkBucket, 'login_account'),
			$loginProtectionEnabled && $requireCaptcha
		);

		if ($gate === 'refuse') {
			http_response_code(429);
			echo json_encode([
				'success' => false,
				'error' => __('api.too_many_attempts_minutes', [
					'minutes' => (int) ceil(RateLimiter::secondsLeft('login_account') / 60),
				]),
			]);
			return;
		}
		if ($gate === 'captcha') {
			if ($captchaResponse === '') {
				http_response_code(400);
				echo json_encode(['success' => false, 'error' => __('api.captcha_required'), 'require_captcha' => true]);
				return;
			}
			if (!Database::verifyRecaptcha($captchaResponse, $ip)) {
				http_response_code(400);
				echo json_encode(['success' => false, 'error' => __('api.captcha_failed'), 'require_captcha' => true]);
				return;
			}
		}

		$result = Database::loginUser($username, $password);

		if ($result['success']) {
			Database::clearSecurityEvent($ipKey, 'login_fail');
			RateLimiter::clear($networkBucket, 'login_account');

			$uploadToken = is_string($input['upload_token'] ?? null) ? $input['upload_token'] : '';
			$remember = (int) ($input['remember'] ?? 0);
			if (!in_array($remember, RememberTokenRepository::DURATIONS, true)) {
				$remember = 0;
			}

			$totp = Database::getTotpState((int) $result['user']['id']);
			if ($totp['enabled']) {
				$_SESSION['pending_2fa'] = [
					'user_id' => (int) $result['user']['id'],
					'at' => time(),
					'upload_token' => $uploadToken,
					'remember' => $remember,
					'fails' => 0,
				];
				echo json_encode(['success' => false, 'require_2fa' => true]);
				return;
			}

			$handedOver = completeLogin($result['user'], $uploadToken, $remember);
			if ($handedOver !== null) {
				$result['upload_token'] = $handedOver['token'];
				$result['upload_token_expires_at'] = $handedOver['expires_at'];
			}
			$notice = signInNotice((int) $result['user']['id']);
			if ($notice !== '') {
				$result['notice'] = $notice;
			}
		} else {
			Database::incrementSecurityEvent($ipKey, 'login_fail');
			if ($accountId > 0 && ($result['reason'] ?? '') === 'credentials') {
				RateLimiter::hit($accountBucket, 'login_account');
				RateLimiter::hit($networkBucket, 'login_account');
			}
			unset($result['reason']);
			$nextGate = self::loginGate(
				Database::isRecaptchaEnabled(),
				$accountId > 0 && RateLimiter::exceeded($accountBucket, 'login_account'),
				$accountId > 0 && RateLimiter::exceeded($networkBucket, 'login_account'),
				$loginProtectionEnabled && $threshold >= 0 && $failCount + 1 >= $threshold
			);
			if ($nextGate === 'captcha') {
				$result['require_captcha'] = true;
			}
		}

		echo json_encode($result);
	}

	public static function handleUser2faStatus()
	{
		$userId = (int) $_SESSION['user_id'];
		$state = Database::getTotpState($userId);
		echo json_encode([
			'success' => true,
			'enabled' => $state['enabled'],
			'recovery_remaining' => $state['enabled'] ? Database::countRecoveryCodes($userId) : 0,
		]);
	}

	public static function handleUser2faSetup()
	{
		$userId = (int) $_SESSION['user_id'];
		if (!requireAccountPasswordBudget($userId)) {
			return;
		}
		$password = self::inputString('password');
		if (strlen($password) > InputLimits::PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}
		if (!Database::verifyUserPassword($userId, $password)) {
			recordWrongAccountPassword($userId);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}
		if (Database::getTotpState($userId)['enabled']) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_already_on')]);
			return;
		}

		$secret = Totp::generateSecret();
		if (!Database::setTotpSecret($userId, $secret)) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_prepare_failed')]);
			return;
		}
		$_SESSION['recent_auth_at'] = time();
		$_SESSION['pending_2fa_setup'] = [
			'user_id' => $userId,
			'at' => time(),
		];

		$account = $_SESSION['user_name'] ?? ('user' . $userId);
		$issuer = filehostAppName();
		echo json_encode([
			'success' => true,
			'secret' => $secret,
			'uri' => Totp::uri($secret, $account, $issuer),
		]);
	}

	private static function announceTwoFactorChange(int $userId, string $change): void
	{
		Notifications::send($userId, 'security.2fa', [
			'data' => ['ip' => getClientIP(), 'variant' => $change],
			'link' => APP_URL . '/panel.php?tab=user',
		]);
	}

	public static function handleUser2faConfirm()
	{
		$userId = (int) $_SESSION['user_id'];
		$code = self::inputString('code');
		$pending = $_SESSION['pending_2fa_setup'] ?? null;
		if (
			!is_array($pending)
			|| (int) ($pending['user_id'] ?? 0) !== $userId
			|| time() - (int) ($pending['at'] ?? 0) > 600
			|| time() - (int) ($_SESSION['recent_auth_at'] ?? 0) > 600
		) {
			unset($_SESSION['pending_2fa_setup']);
			echo json_encode(['success' => false, 'error' => __('api.2fa_session_expired')]);
			return;
		}

		$state = Database::getTotpState($userId);
		if (!$state['secret']) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_no_setup')]);
			return;
		}
		if (!Totp::verify($state['secret'], $code)) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_bad_code_retry')]);
			return;
		}
		$keepDevice = RememberTokenRepository::remainingLifetime(RememberTokenRepository::presentedCookie(), $userId);
		$keys = Database::countUserApiKeys($userId);
		$codes = Database::enableTotpWithRecoveryCodes($userId);
		if (!$codes) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_enable_failed')]);
			return;
		}
		unset($_SESSION['pending_2fa_setup']);
		self::refreshSessionAfterReauthentication($userId, $keepDevice);
		self::announceTwoFactorChange($userId, 'on');
		Database::logAudit('2fa_enabled', 'user: ' . ($_SESSION['user_name'] ?? ''), $userId, $_SESSION['user_name'] ?? null);

		echo json_encode(['success' => true, 'recovery_codes' => $codes, 'revoked_keys' => $keys]);
	}

	public static function handleUser2faDisable()
	{
		$userId = (int) $_SESSION['user_id'];
		if (!requireAccountPasswordBudget($userId)) {
			return;
		}
		$password = self::inputString('password');
		if (strlen($password) > InputLimits::PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		$user = Database::getUserById($userId);
		if (!$user || !password_verify($password, $user['password_hash'])) {
			recordWrongAccountPassword($userId);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}
		$keepDevice = RememberTokenRepository::remainingLifetime(RememberTokenRepository::presentedCookie(), $userId);
		$keys = Database::countUserApiKeys($userId);
		if (!Database::setTotpEnabled($userId, false)) {
			echo json_encode(['success' => false, 'error' => __('api.system_error')]);
			return;
		}
		self::refreshSessionAfterReauthentication($userId, $keepDevice);
		self::announceTwoFactorChange($userId, 'off');
		Database::logAudit('2fa_disabled', 'user: ' . ($user['username'] ?? ''), $userId, $user['username'] ?? null);
		echo json_encode(['success' => true, 'revoked_keys' => $keys]);
	}

	public static function handleUserSetLanguage()
	{
		$lang = strtolower(trim(self::inputString('language')));

		if ($lang !== '' && !isset(Lang::forUsers()[$lang])) {
			echo json_encode(['success' => false, 'error' => __('api.lang_unknown')]);
			return;
		}

		$pdo = Database::getInstance();
		if (!$pdo) {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
			return;
		}
		try {
			$stmt = $pdo->prepare("UPDATE `" . Database::table('users') . "` SET `language` = ? WHERE `id` = ?");
			$stmt->execute([$lang !== '' ? $lang : null, (int) $_SESSION['user_id']]);
		} catch (PDOException $e) {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
			return;
		}

		unset($_SESSION[Lang::PICKED]);
		if ($lang !== '') {
			$_SESSION['user_language'] = $lang;
			$_COOKIE['lang'] = $lang;
		} else {
			unset($_SESSION['user_language'], $_COOKIE['lang']);
		}
		if (!headers_sent()) {
			setcookie('lang', $lang, [
				'expires' => $lang !== '' ? time() + 31536000 : time() - 3600,
				'path' => '/',
				'secure' => function_exists('isRequestSecure') ? isRequestSecure() : false,
				'httponly' => false,
				'samesite' => 'Lax',
			]);
		}

		echo json_encode(['success' => true, 'language' => $lang]);
	}

	public static function handleUser2faRecoveryCodes()
	{
		$userId = (int) $_SESSION['user_id'];

		if (!Database::getTotpState($userId)['enabled']) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_not_on')]);
			return;
		}

		if (!requireAccountPasswordBudget($userId)) {
			return;
		}
		$password = self::inputString('password');
		if (strlen($password) > InputLimits::PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}
		$user = Database::getUserById($userId);
		if (!$user || !password_verify($password, $user['password_hash'])) {
			recordWrongAccountPassword($userId);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		$keepDevice = RememberTokenRepository::remainingLifetime(RememberTokenRepository::presentedCookie(), $userId);
		$keys = Database::countUserApiKeys($userId);
		$codes = Database::regenerateRecoveryCodesAndInvalidateAccess($userId);
		if (!$codes) {
			echo json_encode(['success' => false, 'error' => __('api.2fa_codes_failed')]);
			return;
		}
		self::refreshSessionAfterReauthentication($userId, $keepDevice);
		self::announceTwoFactorChange($userId, 'codes');
		Database::logAudit('2fa_recovery_regenerated', 'user: ' . ($user['username'] ?? ''), $userId, $user['username'] ?? null);
		echo json_encode(['success' => true, 'recovery_codes' => $codes, 'revoked_keys' => $keys]);
	}

	public static function handleUser2faLogin()
	{
		$pending = $_SESSION['pending_2fa'] ?? null;
		if (!is_array($pending) || (time() - (int) ($pending['at'] ?? 0)) > 300) {
			unset($_SESSION['pending_2fa']);
			echo json_encode(['success' => false, 'error' => __('api.2fa_session_expired')]);
			return;
		}

		$ipKey = filehostThrottleKey(getClientIP());
		$userId = (int) $pending['user_id'];
		$accountBucket = 'acct:' . $userId;
		if (Database::getSecurityEvent($ipKey, 'totp_fail') >= 10
			|| RateLimiter::exceeded($accountBucket, 'totp_account')) {
			echo json_encode(['success' => false, 'error' => __('api.too_many_attempts')]);
			return;
		}

		$input = json_decode(file_get_contents('php://input'), true);
		$code = is_array($input) && is_string($input['code'] ?? null) ? $input['code'] : '';
		$state = Database::getTotpState($userId);

		$usedRecoveryCode = false;
		$totpOk = false;
		if ($state['enabled'] && $state['secret']) {
			$counter = Totp::match($state['secret'], $code);
			$totpOk = $counter !== null && TotpRepository::claimTotpCounter($userId, $counter);
		}
		if (!$totpOk && $state['enabled'] && RecoveryCodeRepository::looksLikeCode($code)) {
			$usedRecoveryCode = Database::consumeRecoveryCode($userId, $code);
		}

		if (!$totpOk && !$usedRecoveryCode) {
			Database::incrementSecurityEvent($ipKey, 'totp_fail');
			RateLimiter::hit($accountBucket, 'totp_account');
			$fails = (int) ($pending['fails'] ?? 0) + 1;
			if ($fails >= 5) {
				unset($_SESSION['pending_2fa']);
				echo json_encode(['success' => false, 'error' => __('api.2fa_session_expired')]);
				return;
			}
			$_SESSION['pending_2fa']['fails'] = $fails;
			echo json_encode([
				'success' => false,
				'error' => !empty($state['unavailable']) ? __('api.2fa_unavailable') : __('api.2fa_bad_code'),
				'require_2fa' => true,
			]);
			return;
		}

		$user = Database::getUserById($userId);
		if (!$user || (int) ($user['is_active'] ?? 0) !== 1) {
			unset($_SESSION['pending_2fa']);
			echo json_encode(['success' => false, 'error' => __('api.account_not_found')]);
			return;
		}

		if ($usedRecoveryCode) {
			$left = Database::countRecoveryCodes($userId);
			Database::logAudit('2fa_recovery_used', "codes left: $left", $userId, $user['username'] ?? null);
		}

		Database::clearSecurityEvent($ipKey, 'totp_fail');
		$user['is_admin'] = ($user['role'] === 'admin');
		$handedOver = completeLogin($user, (string) ($pending['upload_token'] ?? ''), (int) ($pending['remember'] ?? 0));

		$response = ['success' => true, 'user' => [
			'id' => (int) $user['id'],
			'username' => $user['username'],
			'is_admin' => $user['is_admin'],
		]];
		if ($handedOver !== null) {
			$response['upload_token'] = $handedOver['token'];
			$response['upload_token_expires_at'] = $handedOver['expires_at'];
		}
		$notice = signInNotice($userId);
		if ($notice !== '') {
			$response['notice'] = $notice;
		}
		echo json_encode($response);
	}

	public static function handleUserRegister()
	{
		if (Database::getSetting('registration_enabled', '1') !== '1') {
			echo json_encode(['success' => false, 'error' => __('api.reg_disabled')]);
			return;
		}

		$input = json_decode(file_get_contents('php://input'), true);
		$input = is_array($input) ? $input : [];
		$username = is_string($input['username'] ?? null) ? $input['username'] : '';
		$email = is_string($input['email'] ?? null) ? $input['email'] : '';
		$password = is_string($input['password'] ?? null) ? $input['password'] : '';
		$captchaResponse = is_string($input['captcha_response'] ?? null) ? $input['captcha_response'] : '';

		if ($username === '' || $email === '' || $password === '') {
			echo json_encode(['success' => false, 'error' => __('api.fill_all_fields')]);
			return;
		}

		$alwaysRequire = (Database::getSetting('recaptcha_register_always', '1') === '1');

		if ($alwaysRequire && Database::isRecaptchaEnabled()) {
			if ($captchaResponse === '' || !Database::verifyRecaptcha($captchaResponse, getClientIP())) {
				http_response_code(400);
				echo json_encode(['success' => false, 'error' => __('api.captcha_required')]);
				return;
			}
		}

		$result = Database::registerUser($username, $email, $password, SitePages::consent('legal.register') !== '');
		echo json_encode($result);
	}

	public static function handleUserReauth()
	{
		$userId = (int) $_SESSION['user_id'];
		$quota = RateLimiter::hit(
			'reauth:' . $userId . ':' . filehostThrottleKey(getClientIP()),
			'auth'
		);
		if (!$quota['allowed']) {
			http_response_code(429);
			echo json_encode([
				'success' => false,
				'error' => __('panel.reauth.throttled', [
					'minutes' => (string) max(1, (int) ceil(($quota['reset'] - time()) / 60)),
				]),
			]);
			return;
		}
		if (!requireAccountPasswordBudget($userId)) {
			return;
		}

		$input = json_decode(file_get_contents('php://input'), true);
		$password = is_array($input) && is_string($input['password'] ?? null) ? $input['password'] : '';
		if ($password === '' || !Database::verifyUserPassword($userId, $password)) {
			recordWrongAccountPassword($userId);
			Database::logAudit(
				'panel_reauth_failed',
				'wrong password when re-confirming an action',
				$userId,
				(string) ($_SESSION['user_name'] ?? '')
			);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		$_SESSION['recent_auth_at'] = time();
		$_SESSION['panel_auth_at'] = time();
		echo json_encode(['success' => true]);
	}

	public static function handleUserRememberDevices()
	{
		echo json_encode([
			'success' => true,
			'devices' => SignInRepository::active((int) $_SESSION['user_id'], SessionAuth::signIn()),
		]);
	}

	private static function passwordTypedHere(int $userId): bool
	{
		if (!requireAccountPasswordBudget($userId)) {
			return false;
		}
		$password = self::inputString('password');
		if (strlen($password) > InputLimits::HARD_PASSWORD_MAX || !Database::verifyUserPassword($userId, $password)) {
			recordWrongAccountPassword($userId);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return false;
		}
		$_SESSION['recent_auth_at'] = time();
		return true;
	}

	public static function handleUserDeviceSignOut()
	{
		$userId = (int) $_SESSION['user_id'];
		if (!self::passwordTypedHere($userId)) {
			return;
		}
		$device = (int) self::inputString('id');
		if ($device === SessionAuth::signIn() || !SignInRepository::end($userId, $device)) {
			echo json_encode(['success' => false, 'error' => __('panel.acct.device_gone')]);
			return;
		}
		Database::logAudit('device_signed_out', 'sign-in #' . $device, $userId, (string) ($_SESSION['user_name'] ?? ''));
		echo json_encode(['success' => true]);
	}

	public static function handleUserNotMe(): void
	{
		$post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
		$token = is_string(($post ? $_POST : $_GET)['token'] ?? null) ? ($post ? $_POST : $_GET)['token'] : '';
		$subject = 'not-me:' . $token;
		$refuse = static function (int $status, string $message): void {
			http_response_code($status);
			renderLinkPage(__('notme.title'), __('notme.bad_title'), $message, 'bad');
		};
		$reported = SignInRepository::reported($token);
		if ($reported === null) {
			$refuse(410, __('notme.expired'));
			return;
		}
		if (!$post) {
			renderLinkPage(__('notme.title'), __('notme.ask_title'), __('notme.ask_body', [
				'device' => $reported['name'], 'when' => Clock::moment($reported['at']),
			]), 'ask', [
				'action' => APP_URL . '/api.php?action=user_not_me',
				'fields' => ['token' => $token, 'nonce' => issueLinkNonce($subject)],
				'buttons' => [['value' => 'yes', 'class' => 'btn-danger', 'icon' => 'fa-user-shield', 'label' => __('notme.yes')]],
			]);
			return;
		}
		if (!consumeLinkNonce((string) ($_POST['nonce'] ?? ''), $subject)) {
			$refuse(403, __('emailchg.open_again'));
			return;
		}
		$userId = SignInRepository::shutOut($token);
		$reset = $userId > 0 ? Database::createRecoveryToken($userId) : null;
		if ($reset === null) {
			$refuse(503, __('api.db_error'));
			return;
		}
		$user = Database::getUserById($userId);
		Database::logAudit('sign_in_reported', $reported['name'] . '; every session, key and the password were withdrawn', $userId, (string) ($user['username'] ?? ''));
		if ((int) ($_SESSION['user_id'] ?? 0) === $userId) {
			SessionAuth::invalidate();
		}
		header('Location: ' . APP_URL . '/?action=reset&token=' . $reset, true, 303);
	}

	public static function handleUserRememberRevoke()
	{
		$userId = (int) $_SESSION['user_id'];
		if (!self::passwordTypedHere($userId)) {
			return;
		}

		$revoked = count(array_filter(
			SignInRepository::active($userId, SessionAuth::signIn()),
			static fn(array $device): bool => !$device['current']
		));
		$current = RememberTokenRepository::presentedCookie();
		RememberTokenRepository::forgetOthers($userId, $current);
		if ($current === '') {
			RememberTokenRepository::sendCookie('', 0);
		}
		$pdo = Database::getInstance();
		if ($pdo) {
			AccountCredentials::advanceSessionVersion($pdo, $userId);
		}
		self::refreshSessionAfterReauthentication($userId);
		Database::logAudit(
			'remember_tokens_revoked',
			"user signed {$revoked} other device(s) out",
			$userId,
			(string) ($_SESSION['user_name'] ?? '')
		);
		echo json_encode([
			'success' => true,
			'revoked' => $revoked,
			'kept_current' => $current !== '',
		]);
	}

	public static function handleUserLogout()
	{

		$cookie = RememberTokenRepository::presentedCookie();
		if ($cookie !== '') {
			RememberTokenRepository::forget($cookie);
			RememberTokenRepository::sendCookie('', 0);
		}
		$userId = (int) ($_SESSION['user_id'] ?? 0);
		if ($userId > 0) {
			TokenRepository::forgetForUser(self::inputString('upload_token'), $userId);
			SignInRepository::end($userId, SessionAuth::signIn());
		}

		$_SESSION = [];
		if (ini_get("session.use_cookies")) {
			$params = session_get_cookie_params();
			setcookie(
				session_name(),
				'',
				time() - 42000,
				$params["path"],
				$params["domain"],
				$params["secure"],
				$params["httponly"]
			);
		}
		session_destroy();
		echo json_encode(['success' => true]);
	}

	public static function handleSession(): void
	{
		header('Cache-Control: no-store, private');
		if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') {
			http_response_code(403);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		echo json_encode([
			'success' => true,
			'csrf' => csrfToken(),
			'user_id' => (int) ($_SESSION['user_id'] ?? 0),
		]);
	}

	public static function handleConfig()
	{
		$failCount = Database::getSecurityEvent(filehostThrottleKey(getClientIP()), 'login_fail');
		$threshold = (int) Database::getSetting('recaptcha_login_attempt_threshold', 1);
		$loginCaptchaRequired = $threshold >= 0 && $failCount >= $threshold;

		$config = [
			'registration_enabled' => Database::getSetting('registration_enabled', '1') === '1',
			'recaptcha_enabled' => Database::isRecaptchaEnabled(),
			'captcha_provider' => CaptchaService::provider(),
			'recaptcha_site_key' => CaptchaService::siteKey(),
			'recaptcha_on_login' => Database::getSetting('recaptcha_on_admin', '0') === '1',
			'login_captcha_required' => $loginCaptchaRequired,
			'recaptcha_register_always' => Database::getSetting('recaptcha_register_always', '1') === '1',
			'recaptcha_token_lifetime' => (int) Database::getSetting('recaptcha_token_lifetime', '120'),
			'input_limits' => [
				'username_min' => InputLimits::usernameMin(),
				'username_max' => InputLimits::usernameMax(),
				'email_max' => InputLimits::emailMax(),
				'password_min' => InputLimits::accountPasswordMin(),
				'password_max' => InputLimits::accountPasswordMax(),
			],
		];

		echo json_encode($config);
	}

	public static function handleCheckUsername()
	{
		if (Database::getSetting('registration_enabled', '1') !== '1') {
			echo json_encode(['error' => __('api.reg_disabled')]);
			return;
		}
		$username = trim(is_string($_GET['username'] ?? null) ? $_GET['username'] : '');

		if (strlen($username) < InputLimits::usernameMin()) {
			echo json_encode(['available' => false, 'error' => __('api.name_too_short')]);
			return;
		}
		if (!InputLimits::validUsername($username)) {
			echo json_encode(['available' => false, 'error' => InputLimits::usernameRule()]);
			return;
		}

		$available = Database::isUsernameAvailable($username);
		echo json_encode(['available' => $available]);
	}

	public static function handleCheckEmail()
	{
		if (Database::getSetting('registration_enabled', '1') !== '1') {
			echo json_encode(['error' => __('api.reg_disabled')]);
			return;
		}
		$email = trim(is_string($_GET['email'] ?? null) ? $_GET['email'] : '');

		if (!InputLimits::validEmail($email)) {
			echo json_encode(['available' => false, 'error' => __('api.bad_email')]);
			return;
		}

		$available = Database::isEmailAvailable($email);
		echo json_encode(['available' => $available]);
	}

	public static function handleVerifyEmail()
	{
		$token = $_GET['token'] ?? '';
		if (!is_string($token) || $token === '') {
			header('Location: ' . APP_URL . '/index.php?msg=verify_missing');
			exit;
		}

		$result = Database::verifyUserByToken($token);
		header('Location: ' . APP_URL . '/index.php?msg=' . ($result['success'] ? 'verified' : 'verify_failed'));
		exit;
	}

	public static function handleResendVerification()
	{
		if (session_status() === PHP_SESSION_NONE)
			session_start();
		$userId = $_SESSION['pending_activation_user_id'] ?? 0;

		if (!$userId) {
			echo json_encode(['success' => false, 'error' => __('api.no_perm_relogin')]);
			exit;
		}

		$result = Database::resendActivationEmailById((int) $userId);
		echo json_encode($result);
		exit;
	}

	public static function handleUserStats()
	{
		$stats = Database::getUserStats($_SESSION['user_id']);
		echo json_encode(['success' => true, 'stats' => $stats]);
	}

	public static function handleUserChangePassword()
	{
		if (!requireAccountPasswordBudget((int) $_SESSION['user_id'])) {
			return;
		}

		$currentPass = self::inputString('current_password');
		$newPass = self::inputString('new_password');

		if (strlen($currentPass) > InputLimits::PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_current_password')]);
			return;
		}
		if (!Database::verifyUserPassword($_SESSION['user_id'], $currentPass)) {
			recordWrongAccountPassword((int) $_SESSION['user_id']);
			echo json_encode(['success' => false, 'error' => __('api.bad_current_password')]);
			return;
		}

		if (!PasswordPolicy::isValid($newPass)) {
			echo json_encode(['success' => false, 'error' => __('api.pass_weak')]);
			return;
		}

		if ($currentPass === $newPass) {
			echo json_encode(['success' => false, 'error' => __('api.newpass_same')]);
			return;
		}

		$userId = (int) $_SESSION['user_id'];
		$keepDevice = RememberTokenRepository::remainingLifetime(RememberTokenRepository::presentedCookie(), $userId);
		if (Database::updateUserPassword($userId, $newPass)) {
			self::refreshSessionAfterReauthentication($userId, $keepDevice);
			self::announcePasswordChange($userId, 'password_changed');
			echo json_encode(['success' => true, 'message' => __('panel.acct.pw_updated')]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.pass_update_failed')]);
		}
	}

	private static function announcePasswordChange(int $userId, string $auditAction): void
	{
		Notifications::send($userId, 'security.password', [
			'data' => ['ip' => getClientIP()],
			'link' => APP_URL . '/panel.php?tab=user',
		]);
		$user = Database::getUserById($userId);
		Database::logAudit($auditAction, '', $userId, (string) ($user['username'] ?? ''));
	}

	public static function handleUserRequestEmailChange()
	{
		if (!requireAccountPasswordBudget((int) $_SESSION['user_id'])) {
			return;
		}

		$currentPass = self::inputString('password');
		$newEmail = self::inputString('new_email');

		if (strlen($currentPass) > InputLimits::PASSWORD_MAX) {
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}
		if (!Database::verifyUserPassword($_SESSION['user_id'], $currentPass)) {
			recordWrongAccountPassword((int) $_SESSION['user_id']);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		if (!InputLimits::validEmail($newEmail)) {
			echo json_encode(['success' => false, 'error' => __('api.bad_email')]);
			return;
		}

		$result = Database::requestEmailChange($_SESSION['user_id'], $newEmail);

		echo json_encode($result);
	}

	public static function handleUserVerifyEmailChange(): void
	{
		$post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
		$input = $post ? $_POST : $_GET;
		$token = is_string($input['token'] ?? null) ? $input['token'] : '';
		$page = static function (string $state, string $heading, string $message, ?array $form = null): void {
			renderLinkPage(__('emailchg.title'), $heading, $message, $state, $form);
		};
		$failed = static function (string $reason) use ($page): void {
			http_response_code($reason === 'db_error' ? 503 : 410);
			$page('bad', __('emailchg.bad_title'), match ($reason) {
				'blocked' => __('api.email_blocked'),
				'send_failed' => __('mail.change_send_failed'),
				'db_error' => __('api.db_error'),
				default => __('emailchg.expired'),
			});
		};

		$pending = EmailChange::pendingEmailChange($token);
		if ($pending === null) {
			$failed('expired');
			return;
		}
		$subject = 'email-change:' . $token;
		if (!$post) {
			$page('ask', __('emailchg.ask_' . $pending['stage'] . '_title'), __('emailchg.ask_' . $pending['stage'] . '_body', [
				'email' => $pending['email'],
			]), [
				'action' => APP_URL . '/api.php?action=user_verify_email_change',
				'fields' => ['token' => $token, 'nonce' => issueLinkNonce($subject)],
				'buttons' => [
					['value' => 'yes', 'class' => 'btn-primary', 'icon' => 'fa-check', 'label' => __('emailchg.yes')],
					['value' => 'no', 'class' => '', 'icon' => 'fa-ban', 'label' => __('emailchg.no')],
				],
			]);
			return;
		}
		if (!consumeLinkNonce((string) ($_POST['nonce'] ?? ''), $subject)) {
			http_response_code(403);
			$page('bad', __('emailchg.bad_title'), __('emailchg.open_again'));
			return;
		}
		if (($_POST['answer'] ?? '') !== 'yes') {
			EmailChange::cancelEmailChange($pending['user_id']);
			Database::logAudit('email_change_refused', 'stage: ' . $pending['stage'], $pending['user_id']);
			$page('ok', __('emailchg.cancelled_title'), __('emailchg.cancelled_' . $pending['stage'] . '_body'));
			return;
		}

		$result = Database::confirmEmailChange($token);
		if (!$result['success']) {
			$failed((string) ($result['reason'] ?? 'expired'));
			return;
		}
		if ($result['stage'] === 'new') {
			$page('ok', __('emailchg.next_title'), __('emailchg.next_body', [
				'email' => (string) $result['email'],
				'minutes' => EmailChange::emailChangeMinutes(),
			]));
			return;
		}

		$ownerId = (int) $result['user_id'];
		Notifications::send($ownerId, 'security.email', [
			'subject' => (string) $result['email'],
			'link' => APP_URL . '/panel.php?tab=user',
			'channels' => ['app'],
		]);
		$user = Database::getUserById($ownerId);
		Database::logAudit('email_changed', '', $ownerId, (string) ($user['username'] ?? ''));
		if ((int) ($_SESSION['user_id'] ?? 0) === $ownerId && $user && (int) ($user['is_active'] ?? 0) === 1) {
			SessionAuth::rotateId();
			SessionAuth::establish($user);
		}
		$page('ok', __('emailchg.done_title'), __('emailchg.done_body', ['email' => (string) $result['email']]));
	}

	public static function handleUserDeleteAccount()
	{
		if (Database::isRootAdmin((int) $_SESSION['user_id'])) {
			echo json_encode(['success' => false, 'error' => __('api.root_admin_protected')]);
			return;
		}

		if (!requireAccountPasswordBudget((int) $_SESSION['user_id'])) {
			return;
		}
		$input = json_decode(file_get_contents('php://input'), true);
		$password = is_array($input) && is_string($input['password'] ?? null) ? $input['password'] : '';

		if ($password === '' || !Database::verifyUserPassword((int) $_SESSION['user_id'], $password)) {
			recordWrongAccountPassword((int) $_SESSION['user_id']);
			echo json_encode(['success' => false, 'error' => __('api.bad_password')]);
			return;
		}

		$deletedId = (int) $_SESSION['user_id'];
		$deletedName = (string) ($_SESSION['user_name'] ?? '');
		if (Database::deleteUser($deletedId)) {
			unset($_SESSION['user_id']);
			Database::logAudit('account_deleted', 'user #' . $deletedId . ' deleted their own account', null, $deletedName);
			FileDeletion::processDeletionQueue(100);
			session_destroy();
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.delete_account_failed')]);
		}
	}

	public static function handleRecoverPassword()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$userParam = is_array($input) && is_string($input['input'] ?? null) ? trim($input['input']) : '';

		if ($userParam === '') {
			echo json_encode(['success' => false, 'error' => __('api.give_email_or_login')]);
			return;
		}
		if (mb_strlen($userParam, 'UTF-8') > InputLimits::recoveryInputMax()) {
			echo json_encode(['success' => false, 'error' => __('api.input_too_long')]);
			return;
		}

		$ip = filehostThrottleKey(getClientIP());
		$limit = (int) Database::getSetting('recovery_attempts_limit', 5);
		$window = (int) Database::getSetting('recovery_window_hours', 48);

		$attempts = Database::getRecoveryAttemptsCount($ip, $window);
		$answer = static fn(int $used): string => (string) json_encode([
			'success' => true,
			'message' => __('api.recovery_sent', ['minutes' => intdiv(self::RECOVERY_RESEND_SECONDS, 60)]),
			'remaining_attempts' => max(0, $limit - $used),
		]);
		$same = 'recovery:' . $ip . ':' . sha1(mb_strtolower($userParam));
		if (RateLimiter::exceeded($same, 'recovery_same')) {
			echo $answer($attempts);
			return;
		}
		if ($attempts >= $limit) {
			echo json_encode([
				'success' => false,
				'error' => __('api.recovery_limit', ['hours' => RecoveryRepository::hoursUntilFree($ip, $window)]),
				'remaining_attempts' => 0,
			]);
			return;
		}

		RateLimiter::hit($same, 'recovery_same');
		Database::logRecoveryAttempt($ip);
		$sent = $answer($attempts + 1);

		$user = Database::getUserByEmailOrUsername($userParam);
		if (!$user) {
			echo $sent;
			return;
		}

		if (RecoveryRepository::issuedWithin((int) $user['id'], self::RECOVERY_RESEND_SECONDS)) {
			echo $sent;
			return;
		}

		$token = Database::createRecoveryToken($user['id']);
		if (!$token) {
			error_log('No recovery link could be made for account #' . (int) $user['id']);
			echo $sent;
			return;
		}

		$appUrl = APP_URL;
		$resetLink = "$appUrl/?action=reset&token=$token";
		$appName = filehostAppName();
		$language = trim((string) ($user['language'] ?? '')) ?: Lang::current();
		$translate = static fn(string $key, array $params = []): string =>
			Lang::translateFor($language, $key, $params);
		$safeUsername = htmlspecialchars((string) $user['username'], ENT_QUOTES, 'UTF-8');
		$safeResetLink = htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8');

		$subject = $translate('mail.recovery_subject', ['app' => $appName]);
		$body = '<p>' . $translate('mail.hello', ['name' => $safeUsername]) . '</p>';
		$body .= '<p>' . $translate('mail.recovery_intro') . '</p>';
		$body .= '<p>' . $translate('mail.recovery_click') . '</p>';
		$body .= MailService::button($resetLink, $translate('mail.reset_button'));
		$body .= "<p style='margin-top:20px;font-size:12px;color:#888;'>"
			. $translate('mail.button_fallback')
			. "<br><a href='$safeResetLink' style='word-break:break-all;overflow-wrap:break-word;color:#3182ce;'>"
			. $safeResetLink . '</a></p>';
		$body .= '<p>' . $translate('mail.link_valid_minutes', ['minutes' => 15]) . '</p>';
		$body .= '<p><small>' . $translate('mail.change_ignore') . '</small></p>';

		if (!MailService::sendTemplate($user['email'], $subject, $body, 'recovery:' . hash('sha256', $token), $language, time() + 15 * 60)) {
			error_log('The recovery link of account #' . (int) $user['id'] . ' could not be queued.');
		}
		echo $sent;
	}

	public static function handleResetPasswordSubmit()
	{
		$input = json_decode(file_get_contents('php://input'), true);
		$input = is_array($input) ? $input : [];
		$token = is_string($input['token'] ?? null) ? $input['token'] : '';
		$password = is_string($input['password'] ?? null) ? $input['password'] : '';

		if ($token === '' || $password === '') {
			echo json_encode(['success' => false, 'error' => __('api.missing_data')]);
			return;
		}

		if (!PasswordPolicy::isValid($password)) {
			echo json_encode(['success' => false, 'error' => __('api.pass_weak')]);
			return;
		}

		$userId = Database::consumeRecoveryTokenAndResetPassword($token, $password);
		if ($userId > 0) {
			self::announcePasswordChange($userId, 'password_reset');
			RateLimiter::clear(self::loginAccountBucket($userId), 'login_account');
			RateLimiter::clear(self::loginAccountBucket($userId, filehostThrottleKey(getClientIP())), 'login_account');
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.link_expired')]);
		}
	}

	private static function refreshSessionAfterReauthentication(int $userId, int $keepDeviceSeconds = 0): void
	{
		$user = Database::getUserById($userId);
		if (!$user || (int) ($user['is_active'] ?? 0) !== 1) {
			SessionAuth::invalidate();
			return;
		}
		SessionAuth::rotateId();
		SessionAuth::establish($user);
		$_SESSION['recent_auth_at'] = time();

		if ($keepDeviceSeconds > 0) {
			$cookie = RememberTokenRepository::issue(
				$userId,
				$keepDeviceSeconds,
				function_exists('getClientIP') ? getClientIP() : '',
				(string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
			);
			if ($cookie !== '') {
				RememberTokenRepository::link($cookie, SessionAuth::signIn());
				RememberTokenRepository::sendCookie($cookie, $keepDeviceSeconds);
			}
		}
	}
}
