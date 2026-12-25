<?php

define('APP_ROOT', dirname(__DIR__, 3) . '/src');
define('APP_URL', 'http://localhost');
define('APP_NAME', 'FileHostTest');
define('APP_VERSION', '0.0.0-test');

$_COOKIE['theme'] = $argv[1] ?? 'dark';
$pageTitle = 'Access denied';
$pageIcon = $argv[2] ?? 'fa-ban';
$pageHeading = 'You are banned';
$pageMessage = 'Contact the operator.';
$pageMeta = ['Reason' => '<script>alert(1)</script>', 'Expires' => 'never'];

require APP_ROOT . '/includes/error_page.php';
