<?php

if (basename($_SERVER['PHP_SELF']) === 'config.php') {
	http_response_code(403);
	exit('Direct access forbidden');
}

define('APP_VERSION', '2.83.0');
define('APP_ROOT', dirname(__FILE__));
define('PROJECT_ROOT', dirname(APP_ROOT));

require_once APP_ROOT . '/brand.php';
require_once APP_ROOT . '/includes/InputLimits.php';

InputLimits::discardStructuredRequestInput();

require_once APP_ROOT . '/includes/LocalConfig.php';
require_once APP_ROOT . '/includes/CanonicalUrl.php';
require_once APP_ROOT . '/includes/ClientIp.php';
require_once APP_ROOT . '/includes/ContentSecurityPolicy.php';

$isConfigured = filehostLoadConfiguration(PROJECT_ROOT);

if (!$isConfigured) {
	if (PHP_SAPI === 'cli') {
		throw new RuntimeException(PRODUCT_NAME . ' is not installed: config/config.local.php is missing.');
	}
	header('Location: install.php', true, 302);
	exit;
}

$canonicalSource = defined('APP_CANONICAL_URL')
	? (string) APP_CANONICAL_URL
	: (string) (getenv('FILEHOST_CANONICAL_URL') ?: '');
try {
	$baseUrl = filehostNormalizeCanonicalUrl($canonicalSource);
} catch (InvalidArgumentException $e) {
	if (PHP_SAPI === 'cli') {
		throw new RuntimeException(
			'APP_CANONICAL_URL (or FILEHOST_CANONICAL_URL) is required and must be a valid HTTP(S) base URL.',
			0,
			$e
		);
	}
	http_response_code(503);
	header('Content-Type: text/plain; charset=utf-8');
	header('Cache-Control: no-store');
	exit(PRODUCT_NAME . ' configuration error: a valid canonical URL is required.');
}
unset($canonicalSource);

define('APP_URL', $baseUrl);
unset($baseUrl);

if (PHP_SAPI !== 'cli') {
	$requestHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
	if (!filehostRequestMatchesCanonicalOrigin(isRequestSecure(), $requestHost, APP_URL)) {
		http_response_code(421);
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');
		header('Connection: close');
		exit('Misdirected Request');
	}
	unset($requestHost);
}

define('UPLOADS_DIR', filehostResolveStoragePath(
	defined('UPLOADS_PATH') ? (string) constant('UPLOADS_PATH') : null,
	PROJECT_ROOT . '/uploads',
	PROJECT_ROOT
));
define('DATA_DIR', filehostResolveStoragePath(
	defined('DATA_PATH') ? (string) constant('DATA_PATH') : null,
	PROJECT_ROOT . '/data',
	PROJECT_ROOT
));

if (getenv('FH_TEST_MODE') === '1') {
	$testSessionDir = DATA_DIR . '/sessions';
	if (!is_dir($testSessionDir) && !mkdir($testSessionDir, 0700, true) && !is_dir($testSessionDir)) {
		throw new RuntimeException('Could not create the isolated HTTP-test session directory.');
	}
	session_save_path($testSessionDir);
	unset($testSessionDir);
}

// Defined before this file is loaded: no session, no cookie, no lock to wait for.
require_once APP_ROOT . '/includes/Database.php';
require_once APP_ROOT . '/includes/SessionAuth.php';
require_once APP_ROOT . '/includes/MaintenanceMode.php';
require_once APP_ROOT . '/includes/IpBan.php';
require_once APP_ROOT . '/includes/SiteOptions.php';
require_once APP_ROOT . '/includes/SitePages.php';
require_once APP_ROOT . '/includes/Theme.php';
require_once APP_ROOT . '/includes/PublicPage.php';
require_once APP_ROOT . '/includes/ShareLinks.php';
require_once APP_ROOT . '/includes/Clock.php';
if (defined('FILEHOST_STATELESS_REQUEST') && FILEHOST_STATELESS_REQUEST === true) {
	$_SESSION = [];
} else {
	startSecureSession();
}

emitStrictTransportSecurity();

$db = Database::getInstance();
if (!$db && PHP_SAPI !== 'cli' && !defined('FILEHOST_ALLOW_NO_DATABASE')) {
	require APP_ROOT . '/includes/database_down.php';
	exit;
}
if ($db) {
	try {
		Database::migrate();
	} catch (Throwable $e) {
		if (PHP_SAPI === 'cli') {
			throw $e;
		}
		$waiting = $e instanceof MigrationUnavailableException;
		if (!$waiting) {
			error_log('Database migration failed: ' . $e->getMessage());
		}
		http_response_code(503);
		header('Content-Type: text/plain; charset=utf-8');
		header('Cache-Control: no-store');
		header('Retry-After: 300');
		exit(PRODUCT_NAME . ($waiting ? ' is being upgraded.' : ' is temporarily unavailable.')
			. ' Please try again in a few minutes.');
	}
	$settings = Database::getAllSettings();
	Clock::useSiteZone();

	// The only policy of a page: one more in the web server would apply as well.
	emitContentSecurityPolicy($settings);

	define('APP_NAME', InputLimits::appName((string) ($settings['app_name'] ?? '')) ?: PRODUCT_NAME);
} else {
	define('APP_NAME', PRODUCT_NAME);
}

require_once APP_ROOT . '/includes/Lang.php';

if (!defined('FILEHOST_STATELESS_REQUEST')
	&& (isset($_SESSION['user_id']) || RememberTokenRepository::presentedCookie() !== '')) {
	getCurrentUser();
}
Lang::init();

foreach (['uploads' => UPLOADS_DIR, 'data' => DATA_DIR] as $label => $dir) {
	if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
		$storageProblem = PRODUCT_NAME . ': cannot create the ' . $label . ' directory: ' . $dir
			. ' — check that the drive is mounted and writable (see docs/STORAGE.md).';
		if (PHP_SAPI === 'cli') {
			fwrite(STDERR, $storageProblem . "\n");
			exit(1);
		}
		error_log($storageProblem);
		http_response_code(500);
		header('Content-Type: text/plain; charset=utf-8');
		exit(PRODUCT_NAME . ': the ' . $label . ' storage is not available right now.'
			. ' The administrator will find the details in the server log.');
	}
}

function emitContentSecurityPolicy(array $settings): void
{
	if (PHP_SAPI === 'cli' || headers_sent()) {
		return;
	}

	header('Content-Security-Policy: ' . buildContentSecurityPolicy($settings));
}

function emitStrictTransportSecurity(): void
{
	if (PHP_SAPI === 'cli' || headers_sent() || !isRequestSecure()) {
		return;
	}
	header('Strict-Transport-Security: max-age=31536000');
}

function getClientIP(): string
{
	$trusted = defined('TRUSTED_PROXIES') && TRUSTED_PROXIES !== ''
		? explode(',', (string) TRUSTED_PROXIES)
		: [];
	$header = defined('TRUSTED_PROXY_HEADER') ? (string) TRUSTED_PROXY_HEADER : '';
	return filehostResolveClientIp($_SERVER, $trusted, $header);
}

function startSecureSession(): void
{
	if (session_status() !== PHP_SESSION_NONE) {
		return;
	}

	ini_set('session.use_strict_mode', '1');
	ini_set('session.use_only_cookies', '1');
	ini_set('session.use_trans_sid', '0');
	$idle = SessionAuth::idleSeconds();
	ini_set('session.gc_maxlifetime', (string) $idle);
	session_set_cookie_params([
		'lifetime' => 0,
		'path' => '/',
		'domain' => '',
		'secure' => isRequestSecure(),
		'httponly' => true,
		'samesite' => 'Lax',
	]);

	session_start();
	$replacedAt = (int) ($_SESSION['replaced_at'] ?? 0);
	if ($replacedAt > 0 && time() - $replacedAt <= SessionAuth::REPLACED_SECONDS) {
		session_abort();
		SessionAuth::standAside();
		return;
	}
	$seen = (int) ($_SESSION['seen_at'] ?? 0);
	if ($replacedAt > 0 || ($seen > 0 && time() - $seen > $idle)) {
		$_SESSION = [];
		session_regenerate_id(true);
	}
	if (time() - $seen >= 60) {
		$_SESSION['seen_at'] = time();
	}
}

function isRequestSecure(): bool
{
	if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
		return true;
	}
	if (defined('TRUSTED_PROXIES') && TRUSTED_PROXIES !== '') {
		$trusted = array_map('trim', explode(',', TRUSTED_PROXIES));
		if (in_array($_SERVER['REMOTE_ADDR'] ?? '', $trusted, true)
			&& ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
			return true;
		}
	}
	return false;
}

function csrfToken(): string
{
	if (empty($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['csrf_token'];
}

function csrfValidate(): bool
{
	$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? '';
	if (!is_string($token) || $token === ''
		|| !is_string($_SESSION['csrf_token'] ?? null) || $_SESSION['csrf_token'] === ''
		|| !hash_equals($_SESSION['csrf_token'], $token)) {
		return false;
	}

	$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
	if ($origin === '' && !empty($_SERVER['HTTP_REFERER'])) {
		$origin = $_SERVER['HTTP_REFERER'];
	}
	if ($origin !== '') {
		$originValue = filehostOriginOrNull($origin);
		if ($originValue === null || !hash_equals(filehostCanonicalOrigin(APP_URL), $originValue)) {
			return false;
		}
	}

	return true;
}

function generateToken(int $length = 32): string
{
	return bin2hex(random_bytes($length / 2));
}

function generateFileId(): string
{
	return dechex(time()) . bin2hex(random_bytes(4));
}

function getCurrentUser(): ?array
{
	return SessionAuth::current();
}
