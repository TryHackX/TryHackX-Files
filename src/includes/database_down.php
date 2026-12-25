<?php

if (!defined('APP_ROOT')) {
	exit;
}
require_once __DIR__ . '/Lang.php';
Lang::init();
define('APP_NAME', PRODUCT_NAME);
emitContentSecurityPolicy([]);
http_response_code(503);
header('Cache-Control: no-store');
header('Retry-After: 30');
$pageMessage = __('error.away_message');
if (defined('FILEHOST_ANSWERS_JSON')) {
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode(['success' => false, 'error' => $pageMessage, 'code' => 'unavailable'], JSON_UNESCAPED_UNICODE);
} elseif (defined('FILEHOST_STATELESS_REQUEST')) {
	header('Content-Type: text/plain; charset=utf-8');
	echo $pageMessage;
} else {
	$pageTitle = __('error.away_title');
	$pageHeading = __('error.away_heading');
	$pageIcon = 'fa-plug-circle-xmark';
	require __DIR__ . '/error_page.php';
}
