<?php

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$requestedAction = is_string($_GET['action'] ?? null) ? (string) $_GET['action'] : '';

$route = null;
$gateError = static function (int $status, string $message, array $headers = [], array $extra = []) use (&$route): never {
	ApiRefusal::send($status, $message, $extra, $headers, $route);
};

$allowedOrigin = null;
if (!empty($_SERVER['HTTP_ORIGIN'])) {
	$originValue = filehostOriginOrNull((string) $_SERVER['HTTP_ORIGIN']);
	if ($originValue !== null && hash_equals(filehostCanonicalOrigin(APP_URL), $originValue)) {
		$allowedOrigin = $_SERVER['HTTP_ORIGIN'];
	}
}
if ($allowedOrigin !== null) {
	header('Access-Control-Allow-Origin: ' . $allowedOrigin);
	header('Vary: Origin');
	header('Access-Control-Allow-Credentials: true');
}

if ($method === 'OPTIONS') {
	$preflightMethod = strtoupper(trim((string) ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '')));
	if ($preflightMethod === '') {
		$preflightMethod = 'GET';
	}
	$preflight = ApiRoutePolicy::resolve($routes, $requestedAction, $preflightMethod);
	if ($preflight['status'] === 404) {
		$gateError(404, __('api.not_found'));
	}
	if ($preflight['status'] === 405) {
		$gateError(405, __('api.method_not_allowed'), ['Allow' => implode(', ', $preflight['allow'])]);
	}
	$route = $preflight['route'];
	header('Access-Control-Allow-Methods: ' . implode(', ', $route['methods']));
	header('Access-Control-Allow-Headers: Content-Type, Content-Disposition, X-CSRF-Token, Idempotency-Key');
	http_response_code(204);
	exit;
}

$resolved = ApiRoutePolicy::resolve($routes, $requestedAction, $method);
if ($resolved['status'] === 404) {
	$gateError(404, __('api.not_found'));
}
$route = $resolved['route'];
if ($resolved['status'] === 405) {
	$gateError(405, __('api.method_not_allowed'), ['Allow' => implode(', ', $resolved['allow'])]);
}
$action = $resolved['action'];

header('Access-Control-Allow-Methods: ' . implode(', ', $route['methods']));
header('Access-Control-Allow-Headers: Content-Type, Content-Disposition, X-CSRF-Token, Idempotency-Key');

$contentLength = max(0, (int) ($_SERVER['CONTENT_LENGTH'] ?? 0));
if ($contentLength > InputLimits::API_BODY_MAX) {
	$gateError(413, __('api.request_too_large'));
}

if ($route['csrf'] && !csrfValidate()) {
	$gateError(403, __('api.csrf'), [], ['code' => 'csrf']);
}

if ($route['auth'] && empty($_SESSION['user_id'])) {
	$gateError(401, __('api.not_logged_in'), [], ['code' => 'signed_out']);
}
if ($route['permission'] !== null) {
	$allowed = $route['permission'] === 'admin'
		? !empty($_SESSION['is_admin'])
		: array_filter(explode('|', $route['permission']), Permissions::has(...)) !== [];
	if (!$allowed) {
		$gateError(403, __('api.unauthorized'));
	}
}

if (!empty($route['panel'])) {
	if (!panelAuthorizationValid(getCurrentUser())) {
		$gateError(403, __('api.panel_locked'), [], ['code' => 'recent_auth_required']);
	}
	if (($_SERVER['HTTP_X_FH_POLL'] ?? '') !== '1') {
		touchPanelAuthorization();
	}
}

if (!empty($route['recent_auth']) && !hasRecentAuthentication()) {
	$gateError(403, __('api.recent_auth_required'), [], ['code' => 'recent_auth_required']);
}

if (MaintenanceMode::active() && empty($_SESSION['is_admin'])
	&& !in_array($action, MaintenanceMode::OPEN_API_ACTIONS, true)) {
	$gateError(503, MaintenanceMode::message(), [], ['code' => 'maintenance']);
}

try {
	$ipBan = IpBan::current();
	if ($ipBan !== null) {
		$gateError(403, IpBan::message($ipBan), [], ['code' => 'banned']);
	}
} catch (Exception $e) {
}

if ($route['rate_limit'] !== null) {
	RateLimiter::enforce(
		RateLimiter::bucketFor(getClientIP(), $route['rate_limit'], $action),
		$route['rate_limit'],
		$gateError
	);
}

if (!ApiRoutePolicy::reserveIdempotencyKey($route)) {
	$gateError(409, __('api.repeated_request'), [], ['code' => 'repeat']);
}
