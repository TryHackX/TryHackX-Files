<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?= Theme::script(APP_URL) ?>
<?php if (!empty($robotsNoindex)): ?>
<?php ?>
<meta name="robots" content="noindex">
<?php endif; ?>
<?php
?>
<link rel="stylesheet" href="<?= htmlspecialchars(APP_URL . IconPacks::stylesheet(), ENT_QUOTES) ?>">
