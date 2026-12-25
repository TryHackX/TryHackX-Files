<?php

$i18nScope = 'public';
require_once __DIR__ . '/../src/config.php';

MaintenanceMode::guardPage();
IpBan::guardPage();

$appUrl = APP_URL;
$currentUser = PublicPage::viewer();

$box = DropBoxes::find(is_string($_GET['id'] ?? null) ? $_GET['id'] : '');
$open = $box !== null && DropBoxes::isOpen($box);
$locked = $open && !DropBoxes::unlocked($box);
$ready = $open && !$locked;
if (!$open) {
	http_response_code($box === null ? 404 : 410);
}
$robotsNoindex = true;
$room = $ready ? DropBoxes::room($box) : ['bytes' => 0, 'files' => 0];
$largest = $ready ? min(UploadRefusal::maxSize((int) $box['user_id']), (int) $box['max_bytes']) : 0;
$pageTitle = $ready ? (string) $box['title'] : __($open ? 'drop.kind' : 'drop.closed_title');
$style = $ready ? 'index' : 'download';
?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<?php require_once __DIR__ . '/../src/includes/head_meta.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/i18n_head.php'; ?>
	<title><?= htmlspecialchars($pageTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> - <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/<?= $style ?>.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/notifications.css?v=<?= APP_VERSION ?>">
	<?php require __DIR__ . '/../src/includes/site_footer_assets.php'; ?>
</head>

<body>
	<div class="container">
		<?php require_once __DIR__ . '/../src/includes/header_ui.php'; ?>
		<main id="main" tabindex="-1">

		<?php if (!$open): ?>
			<div class="error-box">
				<div class="icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></div>
				<h1><?= _h('drop.closed_title') ?></h1>
				<p><?= _h('drop.closed') ?></p>
				<a href="<?= $appUrl ?>/" class="btn btn-primary"><i class="fa-solid fa-house" aria-hidden="true"></i> <?= _h('common.back_home') ?></a>
			</div>
		<?php elseif ($locked): ?>
			<div class="file-card">
				<div class="coll-lock">
					<div class="coll-lock-icon"><i class="fa-solid fa-lock" aria-hidden="true"></i></div>
					<h1 class="coll-lock-title"><?= _h('drop.kind') ?></h1>
					<p><?= _h('drop.protected') ?></p>
					<form id="dropPwForm">
						<input type="password" class="auth-input" id="dropPwInput" maxlength="<?= InputLimits::PASSWORD_MAX ?>" placeholder="<?= _h('pwprompt.placeholder') ?>" aria-label="<?= _h('pwprompt.placeholder') ?>" autocomplete="current-password" required>
						<div class="coll-pw-error" id="dropPwError" role="alert" hidden></div>
						<button type="submit" class="btn btn-primary" id="dropPwBtn"><i class="fa-solid fa-unlock" aria-hidden="true"></i> <?= _h('collection.unlock') ?></button>
					</form>
				</div>
			</div>
		<?php else: ?>
			<div class="hero drop-hero">
				<p class="drop-kind"><i class="fa-solid fa-inbox" aria-hidden="true"></i> <?= _h('drop.kind') ?></p>
				<h1><?= htmlspecialchars((string) $box['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h1>
				<?php if ($box['note'] !== ''): ?>
					<p class="drop-note"><?= nl2br(htmlspecialchars((string) $box['note'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></p>
				<?php endif; ?>
			</div>

			<div class="upload-card">
				<div class="upload-header">
					<h2><i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> <?= _h('home.upload_title') ?></h2>
					<span><?= _h('home.limit_prefix') ?> <span id="limitSize"><?= formatSize($largest) ?></span></span>
				</div>
				<div class="upload-body">
					<p class="drop-intro"><?= _h('drop.intro') ?></p>
					<dl class="drop-facts">
						<div><dt><?= _h('drop.until') ?></dt><dd><?= htmlspecialchars(Clock::moment((int) $box['expires_at']), ENT_QUOTES, 'UTF-8') ?></dd></div>
						<div><dt><?= _h('drop.room') ?></dt><dd id="dropBytes"><?= formatSize($room['bytes']) ?></dd></div>
						<div><dt><?= _h('drop.files_left') ?></dt><dd id="dropFiles"><?= $room['files'] ?></dd></div>
					</dl>
					<?php require __DIR__ . '/../src/includes/upload_zone.php'; ?>
					<?php require __DIR__ . '/../src/includes/upload_queue.php'; ?>
					<div class="auth-message success" id="dropThanks" role="status"></div>
				</div>
			</div>
		<?php endif; ?>

		</main>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>

	<?php require_once __DIR__ . '/../src/includes/auth_modal.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/auth_scripts.php'; ?>
	<?php if ($open): ?>
		<?php
		$dropConfig = $locked ? ['id' => (string) $box['id']] : [
			'id' => (string) $box['id'],
			'bytes' => $room['bytes'],
			'files' => $room['files'],
			'uploadUrl' => $appUrl . '/api/upload',
			'partSize' => (int) Database::getSetting('upload_resume_hours', 24) > 0 ? max(1, (int) Database::getSetting('upload_part_mb', 16)) * 1048576 : 0,
			'maxSize' => $largest,
			'parallel' => SiteOptions::number('upload_parallel'),
			'batchFiles' => SiteOptions::number('upload_batch'),
			'folders' => SiteOptions::on('upload_folders'),
			'blockedExtensions' => UploadRefusal::blockedExtensions(),
		];
		?>
		<?= PublicPage::data('dropBootstrap', $dropConfig) ?>
		<?php foreach (array_merge(['util', 'api', 'ui', 'notifications'], $locked ? [] : ['file-icons', 'upload-options', 'upload-sources', 'upload-session', 'upload-parts', 'uploader'], ['drop']) as $script): ?>
			<script src="<?= $appUrl ?>/assets/js/<?= $script ?>.js?v=<?= APP_VERSION ?>"></script>
		<?php endforeach; ?>
	<?php else: ?>
		<script src="<?= $appUrl ?>/assets/js/ui.js?v=<?= APP_VERSION ?>"></script>
	<?php endif; ?>
</body>

</html>
