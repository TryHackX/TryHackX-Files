<?php

$i18nScope = 'public';
require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/PremiumSettings.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';

IpBan::guardPage();

$appUrl = APP_URL;
$page = (string) ($_GET['name'] ?? '');
$text = isset(SitePages::PAGES[$page]) ? SitePages::find($page) : null;
if ($text === null) {
	http_response_code(404);
	$pageTitle = $pageHeading = __('error.not_found_heading');
	$pageIcon = 'fa-circle-question';
	$pageMessage = __('error.not_found_text');
	$pageLink = ['href' => $appUrl . '/', 'label' => __('common.back_home'), 'icon' => 'fa-house'];
	require __DIR__ . '/../src/includes/error_page.php';
	exit;
}

$currentUser = PublicPage::viewer();
$title = __('legal.' . $page);
?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<?php require __DIR__ . '/../src/includes/head_meta.php'; ?>
	<title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/page.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/notifications.css?v=<?= APP_VERSION ?>">
	<?php require __DIR__ . '/../src/includes/site_footer_assets.php'; ?>
	<?php require __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php require __DIR__ . '/../src/includes/i18n_head.php'; ?>
</head>

<body>
	<?php require __DIR__ . '/../src/includes/bg_decoration.php'; ?>
	<div class="container">
		<?php require __DIR__ . '/../src/includes/header_ui.php'; ?>
		<main id="main" tabindex="-1">
			<article class="page-card">
				<h1><i class="fa-solid <?= SitePages::PAGES[$page] ?>" aria-hidden="true"></i> <?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
				<div class="page-text" lang="<?= htmlspecialchars($text['lang'], ENT_QUOTES, 'UTF-8') ?>"><?= SitePages::html($text['body']) ?></div>
				<p class="page-date"><?= _h('legal.updated', ['date' => Clock::date($text['updated_at'])]) ?></p>
			</article>
		</main>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>

	<?php require __DIR__ . '/../src/includes/auth_modal.php'; ?>
	<script src="<?= $appUrl ?>/assets/js/util.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/api.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/ui.js?v=<?= APP_VERSION ?>"></script>
	<?php require __DIR__ . '/../src/includes/auth_scripts.php'; ?>
	<script src="<?= $appUrl ?>/assets/js/notifications.js?v=<?= APP_VERSION ?>" defer></script>
</body>

</html>
