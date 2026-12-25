<?php

ini_set('display_errors', 0);
error_reporting(E_ALL);

if (in_array($_GET['action'] ?? null, [
	'health',
	'embed',
	'premium_activate',
	'payu_notify',
	'p24_notify',
	'p24_refund_notify',
], true)) {
	define('FILEHOST_STATELESS_REQUEST', true);
}
define('FILEHOST_ANSWERS_JSON', true);
if (($_GET['action'] ?? null) === 'health') {
	define('FILEHOST_ALLOW_NO_DATABASE', true);
}

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/Totp.php';
require_once __DIR__ . '/../src/includes/RateLimiter.php';

require_once __DIR__ . '/../src/includes/api/ApiSupport.php';
require_once __DIR__ . '/../src/includes/api/Refusal.php';
require_once __DIR__ . '/../src/includes/Markdown.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';

$routes = require __DIR__ . '/../src/includes/api/routes.php';

$route = null;
require_once __DIR__ . '/../src/includes/api/bootstrap.php';
if (!is_array($route) || !isset($route['handler'])) {
	throw new LogicException('API bootstrap did not resolve a route');
}

try {
	if (!empty($route['redirect_status'])) {
		http_response_code((int) $route['redirect_status']);
	}
	header('Content-Type: application/json');
	call_user_func($route['handler']);
	exit;
} catch (Throwable $e) {
	try {
		$correlationId = bin2hex(random_bytes(12));
	} catch (Throwable $idError) {
		$correlationId = substr(hash('sha256', uniqid('', true)), 0, 24);
	}
	$code = match (true) {
		$e instanceof LengthException => 413,
		$e instanceof UnexpectedValueException => 400,
		default => is_int($e->getCode()) ? $e->getCode() : 500,
	};
	if ($code < 400 || $code > 599) {
		$code = 500;
	}
	if ($code >= 500) {
		error_log(sprintf(
			'API failure [%s] %s %s: %s in %s:%d',
			$correlationId,
			(string) ($_SERVER['REQUEST_METHOD'] ?? ''),
			(string) ($_GET['action'] ?? ''),
			get_class($e),
			$e->getFile(),
			$e->getLine()
		));
	}
	ApiRefusal::send($code, ApiRefusal::textFor($code), ['correlationId' => $correlationId], ['X-Correlation-ID' => $correlationId]);
}
