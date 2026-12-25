<?php

require_once __DIR__ . '/Lang.php';
$i18nScope ??= 'full';
?>
<script type="application/json" id="i18n-data"><?= json_encode(Lang::forBrowser($i18nScope), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<script src="<?= htmlspecialchars(
	APP_URL . '/assets/js/bootstrap.js?v=' . APP_VERSION,
	ENT_QUOTES | ENT_SUBSTITUTE,
	'UTF-8'
) ?>"></script>
