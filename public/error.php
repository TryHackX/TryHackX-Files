<?php

define('FILEHOST_STATELESS_REQUEST', true);
require_once __DIR__ . '/../src/config.php';

$status = (int) ($_SERVER['REDIRECT_STATUS'] ?? 404);
$status = in_array($status, [403, 404, 502, 503, 504], true) ? $status : 404;
http_response_code($status);
header('Cache-Control: no-store');
[$heading, $pageMessage, $pageIcon] = match ($status) {
	403 => [__('error.denied_title'), __('error.denied_text'), 'fa-lock'],
	404 => [__('error.not_found_heading'), __('error.not_found_text'), 'fa-circle-question'],
	default => [__('error.away_title'), __('error.away_text'), 'fa-plug-circle-xmark'],
};
if ($status > 500) {
	header('Retry-After: 60');
}
if (!str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
	header('Content-Type: application/json');
	echo json_encode(['success' => false, 'error' => $heading . '. ' . $pageMessage]);
	exit;
}
$pageTitle = $pageHeading = $heading;
$pageLink = ['href' => APP_URL . '/', 'label' => __('common.back_home'), 'icon' => 'fa-house'];
require __DIR__ . '/../src/includes/error_page.php';
