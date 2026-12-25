<?php

$authBootstrapApi = (isset($appUrl) ? $appUrl : '') . '/api.php';
?>
<div id="authBootstrap" hidden
	data-api="<?= htmlspecialchars($authBootstrapApi, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
	data-user="<?= PublicPage::json($currentUser ?? null) ?>"></div>
<script src="<?= htmlspecialchars(
	(isset($appUrl) ? $appUrl : '') . '/assets/js/captcha.js?v=' . APP_VERSION,
	ENT_QUOTES | ENT_SUBSTITUTE,
	'UTF-8'
) ?>"></script>
<script src="<?= htmlspecialchars(
	(isset($appUrl) ? $appUrl : '') . '/assets/js/auth.js?v=' . APP_VERSION,
	ENT_QUOTES | ENT_SUBSTITUTE,
	'UTF-8'
) ?>"></script>
