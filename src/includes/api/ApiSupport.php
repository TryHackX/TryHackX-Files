<?php

function sendCachedJson(array $payload): void
{
	$body = json_encode($payload);
	$etag = '"' . md5($body) . '"';

	header('Content-Type: application/json');
	header('ETag: ' . $etag);
	header('Cache-Control: private, no-cache');

	$known = preg_replace('/^W\/|-gzip(?="$)/', '', trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')));
	if ($known === $etag) {
		http_response_code(304);
		exit;
	}

	echo $body;
}

/** @return array{token:string,expires_at:int}|null */
function completeLogin(array $user, string $uploadToken = '', int $rememberSeconds = 0): ?array
{
	SessionAuth::rotateId();

	SessionAuth::establish($user, true);
	unset($_SESSION['pending_2fa']);
	$_SESSION['recent_auth_at'] = time();
	$_SESSION['panel_auth_at'] = time();

	$previousDevice = RememberTokenRepository::presentedCookie();
	if ($previousDevice !== '') {
		RememberTokenRepository::forget($previousDevice);
		RememberTokenRepository::sendCookie('', 0);
	}

	$lifetime = RememberTokenRepository::resolveLifetime($rememberSeconds);
	if ($lifetime > 0) {
		$cookie = RememberTokenRepository::issue(
			(int) $user['id'],
			$lifetime,
			function_exists('getClientIP') ? getClientIP() : '',
			(string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
		);
		if ($cookie !== '') {
			RememberTokenRepository::link($cookie, SessionAuth::signIn());
			RememberTokenRepository::sendCookie($cookie, $lifetime);
		}
	}

	if (($user['role'] ?? 'user') === 'admin') {
		Database::logAudit('admin_login', 'user: ' . $user['username'], $user['id'], $user['username']);
	}

	return TokenRepository::handOverOnLogin(
		$uploadToken,
		(int) $user['id'],
		function_exists('getClientIP') ? getClientIP() : ''
	);
}

function signInNotice(int $userId): string
{
	$endedAt = RememberTokenRepository::takeEndedNotice($userId);
	return $endedAt > 0 ? __('auth.devices_ended', ['when' => Clock::moment($endedAt)]) : '';
}

const RECENT_AUTH_SECONDS = 600;

function hasRecentAuthentication(int $maxAgeSeconds = RECENT_AUTH_SECONDS): bool
{
	$at = (int) ($_SESSION['recent_auth_at'] ?? 0);
	return $at > 0 && time() - $at <= max(60, $maxAgeSeconds);
}

function recentAuthenticationLeft(): int
{
	return max(0, (int) ($_SESSION['recent_auth_at'] ?? 0) + RECENT_AUTH_SECONDS - time());
}

function panelAuthorizationLeft(?array $user): ?int
{
	return panelReauthApplies($user)
		? max(0, (int) ($_SESSION['panel_auth_at'] ?? 0) + panelReauthWindow() - time())
		: null;
}

function panelReauthWindow(): int
{
	$minutes = (int) Database::getSetting('panel_reauth_minutes', 30);
	if ($minutes <= 0) {
		return 0;
	}
	return min(max(5, min(SessionAuth::PANEL_MINUTES_MAX, $minutes)) * 60, SessionAuth::idleSeconds());
}

function panelReauthApplies(?array $user): bool
{
	if (!$user || panelReauthWindow() === 0) {
		return false;
	}
	$scope = (string) Database::getSetting('panel_reauth_scope', 'staff');
	if ($scope === 'all') {
		return true;
	}
	$role = (string) ($user['role'] ?? 'user');
	return $role === 'admin' || $role === 'moderator';
}

function panelAuthorizationValid(?array $user): bool
{
	$window = panelReauthWindow();
	if (!panelReauthApplies($user)) {
		return true;
	}
	$at = (int) ($_SESSION['panel_auth_at'] ?? 0);
	return $at > 0 && time() - $at <= $window;
}

function touchPanelAuthorization(): void
{
	if (isset($_SESSION['panel_auth_at'])) {
		$_SESSION['panel_auth_at'] = time();
	}
}

function accountPasswordBucket(int $userId): string
{
	return 'acct:' . $userId;
}

function accountPasswordGuessesExhausted(int $userId): bool
{
	return $userId > 0 && RateLimiter::exceeded(accountPasswordBucket($userId), 'reauth_account');
}

function accountPasswordCaptchaDue(int $userId): bool
{
	return $userId > 0
		&& Database::isRecaptchaEnabled()
		&& RateLimiter::used(accountPasswordBucket($userId), 'reauth_account') >= 3;
}

function recordWrongAccountPassword(int $userId): void
{
	if ($userId > 0) {
		RateLimiter::hit(accountPasswordBucket($userId), 'reauth_account');
	}
}

function requireAccountPasswordBudget(int $userId): bool
{
	if (!accountPasswordGuessesExhausted($userId)) {
		return true;
	}
	http_response_code(429);
	header('Content-Type: application/json');
	echo json_encode([
		'success' => false,
		'error' => __('api.too_many_attempts_minutes', [
			'minutes' => (int) ceil(RateLimiter::secondsLeft('reauth_account') / 60),
		]),
	]);
	return false;
}

function requireRecentAuthentication(int $maxAgeSeconds = 600): bool
{
	if (hasRecentAuthentication($maxAgeSeconds)) {
		return true;
	}
	http_response_code(403);
	header('Content-Type: application/json');
	echo json_encode([
		'success' => false,
		'error' => __('api.recent_auth_required'),
		'code' => 'recent_auth_required',
	]);
	return false;
}

const LINK_NONCE_TTL = 600;
const LINK_NONCE_LIMIT = 20;

function issueLinkNonce(string $subject): string
{
	$nonces = array_filter(
		is_array($_SESSION['link_nonces'] ?? null) ? $_SESSION['link_nonces'] : [],
		static fn($entry): bool => is_array($entry) && (int) ($entry['expires'] ?? 0) >= time()
	);
	$nonce = bin2hex(random_bytes(32));
	$nonces = array_slice($nonces, -(LINK_NONCE_LIMIT - 1), null, true);
	$nonces[$nonce] = ['subject' => hash('sha256', $subject), 'expires' => time() + LINK_NONCE_TTL];
	$_SESSION['link_nonces'] = $nonces;
	return $nonce;
}

function consumeLinkNonce(string $nonce, string $subject): bool
{
	$entry = is_array($_SESSION['link_nonces'] ?? null) ? ($_SESSION['link_nonces'][$nonce] ?? null) : null;
	if (!is_array($entry)
		|| (int) ($entry['expires'] ?? 0) < time()
		|| !hash_equals((string) ($entry['subject'] ?? ''), hash('sha256', $subject))) {
		return false;
	}
	unset($_SESSION['link_nonces'][$nonce]);
	return true;
}

/**
 * @param 'ok'|'ask'|'bad' $state
 * @param array{action: string, fields: array<string, string>, buttons: list<array{value: string, class: string, icon: string, label: string}>}|null $linkForm
 */
function renderLinkPage(string $title, string $heading, string $message, string $state, ?array $linkForm = null): void
{
	header('Content-Type: text/html; charset=utf-8');
	header('X-Robots-Tag: noindex, nofollow');
	header('X-Content-Type-Options: nosniff');
	header('Cache-Control: no-store, private, max-age=0');
	header('Pragma: no-cache');
	header('Referrer-Policy: no-referrer');
	header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
	$icon = $state === 'ok' ? 'fa-circle-check' : ($state === 'ask' ? 'fa-triangle-exclamation' : 'fa-circle-xmark');
	require __DIR__ . '/../delete_link_page.php';
}

function requestedPage(): int
{
	return max(1, min(100000, (int) ($_GET['page'] ?? 1)));
}

function readBoundedJsonBody(int $maxBytes = 1048576): array
{
	$maxBytes = max(1024, min(8 * 1024 * 1024, $maxBytes));
	$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
	if ($contentLength > $maxBytes) {
		throw new LengthException('Request body is too large.');
	}
	$raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
	if ($raw === false || strlen($raw) > $maxBytes) {
		throw new LengthException('Request body is too large.');
	}
	$decoded = json_decode($raw, true);
	if (!is_array($decoded)) {
		throw new UnexpectedValueException('Request body must be a JSON object.');
	}
	return $decoded;
}

function sanitizeFileIdList($raw, int $maxIds = 200): array
{
	if (!is_array($raw)) {
		return [];
	}
	if (count($raw) > $maxIds) {
		throw new LengthException('Too many file ids.');
	}
	$ids = array_map('strval', $raw);
	$ids = array_filter($ids, fn($x) => FileAccess::isValidFileId($x));
	return array_values(array_unique($ids));
}

function webhookAllowedEvents(): array
{
	return ['upload', 'download', 'delete'];
}

function webhookIpIsPublic(string $ip): bool
{
	if (filter_var(
		$ip,
		FILTER_VALIDATE_IP,
		FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
	) === false) {
		return false;
	}

	$packed = @inet_pton($ip);
	if ($packed === false) {
		return false;
	}
	if (strlen($packed) === 4) {
		$octets = unpack('C4', $packed);
		$first = (int) ($octets[1] ?? 0);
		$second = (int) ($octets[2] ?? 0);
		if (($first === 100 && $second >= 64 && $second <= 127) || $first >= 224) {
			return false;
		}
	} elseif (strlen($packed) === 16 && ord($packed[0]) === 0xff) {
		return false;
	}

	return true;
}

function webhookUrlProblem(string $url): string
{
	$p = mb_strlen($url) <= 500 ? parse_url($url) : false;
	$scheme = strtolower((string) ($p['scheme'] ?? ''));
	$host = trim((string) ($p['host'] ?? ''), '[]');
	if (!in_array($scheme, ['http', 'https'], true) || $host === '' || str_contains($host, '%')
		|| isset($p['user']) || isset($p['pass'])) {
		return 'format';
	}
	$port = $scheme === 'https' ? 443 : 80;
	if ((int) ($p['port'] ?? $port) !== $port) {
		return 'port';
	}
	if (filter_var($host, FILTER_VALIDATE_IP)) {
		return webhookIpIsPublic($host) ? '' : 'private';
	}

	$host = rtrim(strtolower($host), '.');
	if (strlen($host) > 253
		|| !preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/iD', $host)) {
		return 'format';
	}
	$records = @dns_get_record($host, DNS_A | DNS_AAAA);
	if (!is_array($records) || $records === []) {
		return 'dns';
	}
	foreach ($records as $record) {
		$ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
		if ($ip === '' || !webhookIpIsPublic($ip)) {
			return 'private';
		}
	}
	return '';
}
