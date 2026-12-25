<?php

if (!defined('APP_ROOT')) {
	exit;
}
$__csrf = function_exists('csrfToken') ? csrfToken() : '';
?>
<meta name="csrf-token" content="<?= htmlspecialchars($__csrf, ENT_QUOTES) ?>">
<meta name="session-user" content="<?= (int) ($_SESSION['user_id'] ?? 0) ?>">
<meta name="api-base" content="<?= htmlspecialchars(
	APP_URL . '/api.php',
	ENT_QUOTES | ENT_SUBSTITUTE,
	'UTF-8'
) ?>">
<meta name="share-links" content="<?= htmlspecialchars((string) json_encode(ShareLinks::prefixes()), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
<meta name="captcha" content="<?= htmlspecialchars((string) json_encode(CaptchaService::browserConfig()), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
