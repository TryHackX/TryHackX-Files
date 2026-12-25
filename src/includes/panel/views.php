<?php

if (!defined('APP_ROOT')) {
	exit;
}
$csrf = htmlspecialchars(csrfToken(), ENT_QUOTES);
$selectionButton = static fn(string $id, string $kind, string $icon, string $label, string $click = ''): string
	=> '<button type="button" class="btn ' . $kind . ' collect-slide" id="' . $id . '"'
		. ($click !== '' ? ' data-fh-click="' . $click . '"' : '') . ' tabindex="-1" aria-hidden="true">'
		. '<i class="fa-solid ' . $icon . '"></i> <span class="collect-slide-label">' . _h($label) . '</span> '
		. '<span class="collect-count">0</span></button>';
?>
<nav class="tabs" aria-label="<?= _h('panel.nav.label') ?>">
	<?php foreach ($tabs as $key => [$offered, $icon, $label]): ?>
		<?php if ($offered): ?>
			<a href="?tab=<?= $key ?>" class="tab<?= $tabOnBar === $key ? ' active" aria-current="page' : '' ?>"><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i> <?= _h($label) ?></a>
		<?php endif; ?>
	<?php endforeach; ?>
</nav>

<main id="main" tabindex="-1">
<h1 class="visually-hidden"><?= _h($tabName) ?></h1>
<?php if ($success): ?>
	<div class="alert alert-success" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
	<div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if (count($myParts) > 1 && isset($myParts[$tab])): ?>
	<nav class="sub-tabs" aria-label="<?= _h('panel.nav.myfiles') ?>">
		<?php foreach ($myParts as $key => [$icon, $label]): ?>
			<a href="?tab=<?= $key ?>" class="sub-tab<?= $tab === $key ? ' active" aria-current="page' : '' ?>"><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i> <?= _h($label) ?></a>
		<?php endforeach; ?>
	</nav>
<?php endif; ?>
<?php
if ($tab === 'dashboard' && $isAdmin) {
	require __DIR__ . '/views_dashboard.php';
} elseif ($tab === 'files' && $canBrowseAll) {
	require __DIR__ . '/views_files.php';
} elseif ($tab === 'users' && $isAdmin) {
	require __DIR__ . '/views_users.php';
} elseif ($tab === 'moderate' && $canModerationPanel) {
	require __DIR__ . '/views_moderate.php';
} elseif ($tab === 'myfiles') {
	require __DIR__ . '/views_myfiles.php';
} elseif ($tab === 'trash') {
	require __DIR__ . '/views_trash.php';
} elseif ($tab === 'boxes') {
	require __DIR__ . '/views_boxes.php';
} elseif ($tab === 'settings' && $isAdmin) {
	require __DIR__ . '/views_settings.php';
} elseif ($tab === 'premium') {
	require __DIR__ . '/views_premium.php';
} elseif ($tab === 'myads') {
	require __DIR__ . '/views_myads.php';
} elseif ($tab === 'notifications') {
	require __DIR__ . '/views_notifications.php';
} elseif ($tab === 'user') {
	require __DIR__ . '/views_account.php';
}
?>
</main>
