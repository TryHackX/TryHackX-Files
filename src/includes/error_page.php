<?php

if (!defined('APP_ROOT')) {
	exit;
}
require_once __DIR__ . '/LocalConfig.php';
require_once __DIR__ . '/Theme.php';
require_once __DIR__ . '/IconPacks.php';
$metaRows = $pageMeta ?? [];
$pageIconName = preg_replace('/[^a-z0-9-]/i', '', (string) ($pageIcon ?? '')) ?: 'fa-circle-info';
$pageLinkRow = isset($pageLink) && is_array($pageLink) && is_string($pageLink['href'] ?? null)
	? [
		'href' => (string) $pageLink['href'],
		'label' => (string) ($pageLink['label'] ?? ''),
		'icon' => preg_replace('/[^a-z0-9-]/i', '', (string) ($pageLink['icon'] ?? '')) ?: 'fa-arrow-left',
	]
	: null;
$pageSignIn = !empty($pageSignIn);
$pageAssetVersion = defined('APP_VERSION') ? htmlspecialchars(APP_VERSION) : '';
$pageBaseUrl = htmlspecialchars(filehostUrl());
?>
<!DOCTYPE html>
<html lang="<?= class_exists('Lang') ? Lang::current() : 'pl' ?>"<?= Theme::attributes() ?>>

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<?= Theme::script(filehostUrl()) ?>
	<meta name="robots" content="noindex, nofollow">
	<title><?= htmlspecialchars($pageTitle) ?> - <?= htmlspecialchars(filehostAppName()) ?></title>
	<link rel="stylesheet" href="<?= $pageBaseUrl . htmlspecialchars(IconPacks::stylesheet(), ENT_QUOTES) ?>">
	<?php if ($pageSignIn): ?>
		<?php ?>
		<link rel="stylesheet" href="<?= $pageBaseUrl ?>/assets/css/base.css?v=<?= $pageAssetVersion ?>">
		<?php require __DIR__ . '/csrf_head.php'; ?>
		<?php require __DIR__ . '/i18n_head.php'; ?>
	<?php endif; ?>
	<style>
		:root {
			color-scheme: dark;
			--page-bg: #0b0c10;
			--card-bg: #15171f;
			--card-line: rgba(255, 255, 255, .08);
			--card-shadow: 0 24px 60px rgba(0, 0, 0, .45);
			--text: #e6e8ef;
			--muted: #9aa1b5;
			--panel-bg: rgba(255, 255, 255, .03);
			--panel-line: rgba(255, 255, 255, .06);
			--row-line: rgba(255, 255, 255, .05);
		}
		.light {
			color-scheme: light;
			--page-bg: #fafafa;
			--card-bg: #ffffff;
			--card-line: #e4e4e7;
			--card-shadow: 0 24px 60px rgba(0, 0, 0, .10);
			--text: #09090b;
			--muted: #52525b;
			--panel-bg: #f4f4f5;
			--panel-line: #e4e4e7;
			--row-line: #e4e4e7;
		}
		* { margin: 0; padding: 0; box-sizing: border-box; }
		body {
			font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
			background: var(--page-bg);
			color: var(--text);
			min-height: 100vh;
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 24px;
		}
		.box {
			background: var(--card-bg);
			border: 1px solid var(--card-line);
			border-radius: 18px;
			padding: 40px;
			max-width: 480px;
			width: 100%;
			text-align: center;
			box-shadow: var(--card-shadow);
		}
		.icon { font-size: 44px; margin-bottom: 14px; }
		h1 { font-size: 22px; margin-bottom: 10px; }
		p { color: var(--muted); line-height: 1.6; }
		.meta {
			margin-top: 22px;
			text-align: left;
			background: var(--panel-bg);
			border: 1px solid var(--panel-line);
			border-radius: 12px;
			padding: 14px 16px;
		}
		.meta div { display: flex; justify-content: space-between; gap: 12px; padding: 5px 0; font-size: 14px; }
		.meta div + div { border-top: 1px solid var(--row-line); }
		.meta span { color: var(--muted); }
		.meta b { color: var(--text); font-weight: 600; }
		.onward {
			display: inline-flex;
			align-items: center;
			gap: 8px;
			margin-top: 22px;
			color: var(--text);
			font-size: 15px;
			text-decoration: none;
			border-bottom: 1px solid var(--card-line);
		}
		.onward:hover, .onward:focus-visible { border-bottom-color: currentColor; }
	</style>
</head>

<body>
	<main class="box">
		<div class="icon"><i class="fa-solid <?= htmlspecialchars($pageIconName) ?>" aria-hidden="true"></i></div>
		<h1><?= htmlspecialchars($pageHeading) ?></h1>
		<p><?= htmlspecialchars($pageMessage) ?></p>
		<?php if ($metaRows): ?>
			<div class="meta">
				<?php foreach ($metaRows as $label => $value): ?>
					<div><span><?= htmlspecialchars($label) ?></span><b><?= htmlspecialchars($value) ?></b></div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php if ($pageLinkRow !== null): ?>
			<a class="onward" href="<?= htmlspecialchars($pageLinkRow['href']) ?>"><i class="fa-solid <?= htmlspecialchars($pageLinkRow['icon']) ?>" aria-hidden="true"></i><?= htmlspecialchars($pageLinkRow['label']) ?></a>
		<?php endif; ?>
	</main>
	<?php if ($pageSignIn): ?>
		<?php require __DIR__ . '/auth_modal.php'; ?>
		<script src="<?= $pageBaseUrl ?>/assets/js/util.js?v=<?= $pageAssetVersion ?>"></script>
		<script src="<?= $pageBaseUrl ?>/assets/js/api.js?v=<?= $pageAssetVersion ?>"></script>
		<script src="<?= $pageBaseUrl ?>/assets/js/ui.js?v=<?= $pageAssetVersion ?>"></script>
		<?php require __DIR__ . '/auth_scripts.php'; ?>
	<?php endif; ?>
</body>

</html>
