<?php

$i18nScope = 'public';
require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/Database.php';
require_once __DIR__ . '/../src/includes/DownloadRefusal.php';
require_once __DIR__ . '/../src/includes/CollectionUnlock.php';
require_once __DIR__ . '/../src/includes/file_icons.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';
require_once __DIR__ . '/../src/includes/StorageLocation.php';

MaintenanceMode::guardPage();
IpBan::guardPage();

$appUrl = APP_URL;
$collectionId = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
$collection = null;
$error = null;
$collectionAway = false;
$closedFiles = [];
$collectionPage = max(1, (int) ($_GET['page'] ?? 1));
$collectionPerPage = 25;
$collectionPages = 1;

$currentUser = PublicPage::viewer();

if (empty($collectionId)) {
	$error = __('collection.err_missing_id');
} elseif (!preg_match('/^[a-zA-Z0-9]+$/', $collectionId)) {
	$error = __('collection.err_bad_id');
} else {
	$collection = Database::getCollection($collectionId);
	if (!$collection) {
		$error = __('collection.err_gone');
	} elseif (!StorageLocation::present()) {
		$error = __('collection.err_unavailable');
		$collection = null;
		$collectionAway = true;
		error_log('The stored files are not in ' . UPLOADS_DIR);
	} else {
		$closedFiles = FileAccess::closedMembers($collection['files'], $currentUser !== null ? (int) $currentUser['id'] : null);
		$collectionPages = max(1, (int) ceil(((int) $collection['file_count']) / $collectionPerPage));
		$collectionPage = min($collectionPage, $collectionPages);
		$collection['files'] = array_slice(
			$collection['files'],
			($collectionPage - 1) * $collectionPerPage,
			$collectionPerPage
		);
	}
}

$needsPassword = false;
$collectionGone = false;
if ($collection) {
	$closedReason = FileAccess::linkClosedReason($collection);
	if ($closedReason !== null) {
		$error = __([
			'expired' => 'collection.err_expired',
			'used' => 'collection.err_used',
			'limit' => 'collection.err_limit',
		][$closedReason]);
		$collection = null;
		$collectionGone = true;
	} elseif (!empty($collection['password_hash']) && !CollectionUnlock::granted($collection)) {
		$needsPassword = true;
	}
}
$robotsNoindex = $error !== null || !SiteOptions::on('search_engines');
if ($error !== null) {
	http_response_code($collectionAway ? 503 : ($collectionGone ? 410 : 404));
	if ($collectionAway) {
		header('Retry-After: 600');
	}
}

?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<?php require_once __DIR__ . '/../src/includes/head_meta.php'; ?>
	<?php if ($collection): ?>
		<link rel="canonical" href="<?= htmlspecialchars(ShareLinks::collection($collectionId), ENT_QUOTES, 'UTF-8') ?>">
		<?= ShareLinks::collectionCard($collection) ?>
	<?php endif; ?>
	<?php require_once __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/i18n_head.php'; ?>
	<script src="<?= APP_URL ?>/assets/js/api.js?v=<?= APP_VERSION ?>"></script>
	<?php ?>
	<script src="<?= APP_URL ?>/assets/js/ui.js?v=<?= APP_VERSION ?>" defer></script>
	<script src="<?= APP_URL ?>/assets/js/notifications.js?v=<?= APP_VERSION ?>" defer></script>
	<title><?= $collection ? htmlspecialchars($collection['name']) : _h('common.error') ?> - <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<?php ?>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/download.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/notifications.css?v=<?= APP_VERSION ?>">
	<?php require __DIR__ . '/../src/includes/site_footer_assets.php'; ?>
	<?= AdRenderer::styles() ?>
</head>

<body>
	<div class="container">
		<?php require_once __DIR__ . '/../src/includes/header_ui.php'; ?>
		<main id="main" tabindex="-1">

		<?php if ($error): ?>
			<div class="error-box">
				<div class="icon"><i class="fa-regular fa-face-frown"></i></div>
				<h1><?= _h($collectionGone ? 'collection.gone_title' : 'collection.not_found_title') ?></h1>
				<p><?= htmlspecialchars($error) ?></p>
				<a href="<?= $appUrl ?>/" class="btn btn-primary">
					<i class="fa-solid fa-house"></i>
					<?= _h('common.back_home') ?>
				</a>
			</div>
		<?php else: ?>
			<?= AdRenderer::zone('collection_top') ?>
			<?php $refused = DownloadRefusal::fromAddress(); ?>
			<?php if ($refused !== null): ?>
				<div class="auth-message show error" role="alert"><?= htmlspecialchars($refused, ENT_QUOTES, 'UTF-8') ?></div>
			<?php endif; ?>
			<div class="file-card">
				<div class="file-header">
					<h1 class="file-name"><i class="fa-solid fa-box-archive coll-title-icon" aria-hidden="true"></i><?= htmlspecialchars($collection['name']) ?></h1>
					<div class="file-meta-grid">
						<div class="meta-card">
							<div class="meta-icon"><i class="fa-solid fa-folder-open"></i></div>
							<div class="meta-content">
								<span class="meta-label"><?= _h('collection.files_count') ?></span>
								<span class="meta-value"><?= (int) $collection['file_count'] ?></span>
							</div>
						</div>
						<div class="meta-card">
							<div class="meta-icon"><i class="fa-solid fa-database"></i></div>
							<div class="meta-content">
								<span class="meta-label"><?= _h('collection.total_size') ?></span>
								<span class="meta-value"><?= formatSize($collection['total_size']) ?></span>
							</div>
						</div>
						<div class="meta-card">
							<div class="meta-icon"><i class="fa-solid fa-download"></i></div>
							<div class="meta-content">
								<span class="meta-label"><?= _h('common.downloads') ?></span>
								<span class="meta-value"><?= (int) $collection['downloads'] ?></span>
							</div>
						</div>
					</div>
				</div>

				<?php if ($needsPassword): ?>
					<div class="coll-lock">
						<div class="coll-lock-icon"><i class="fa-solid fa-lock"></i></div>
						<p><?= _h('collection.protected') ?></p>
						<form id="collPwForm">
							<input type="password" class="auth-input" id="collPwInput" maxlength="1024" placeholder="<?= _h('collection.password_ph') ?>" aria-label="<?= _h('collection.password_ph') ?>"
								autocomplete="current-password" required>
							<div class="coll-pw-error" id="collPwError" role="alert" hidden></div>
							<button type="submit" class="btn btn-primary" id="collPwBtn">
								<i class="fa-solid fa-unlock"></i> <?= _h('collection.unlock') ?>
							</button>
						</form>
					</div>
				<?php elseif ((int) $collection['file_count'] > 0): ?>
					<div class="coll-download-wrap">
						<?php ?>
						<a href="#" data-collection-download class="btn btn-primary btn-download">
							<i class="fa-solid fa-file-zipper"></i>
							<?= _h('collection.download_all') ?>
						</a>
						<?php if ($closedFiles !== []): ?>
							<p class="coll-closed-note"><?= _h('collection.closed_note', ['n' => count($closedFiles)]) ?></p>
						<?php endif; ?>
					</div>

					<div class="coll-files">
						<?php foreach ($collection['files'] as $f): ?>
							<?php $closed = $closedFiles[(string) $f['id']] ?? null; ?>
							<?php $isMedia = $closed === null && (strpos($f['mime_type'], 'image/') === 0 || strpos($f['mime_type'], 'video/') === 0); ?>
							<a class="coll-file<?= $closed !== null ? ' is-closed' : '' ?>" href="<?= htmlspecialchars(
								ShareLinks::file((string) $f['id']),
								ENT_QUOTES | ENT_SUBSTITUTE,
								'UTF-8'
							) ?>" target="_blank" rel="noopener noreferrer">
								<span class="ci"><?php if ($isMedia): ?><img class="cthumb"
										src="<?= $appUrl ?>/api/thumb?id=<?= htmlspecialchars($f['id']) ?>" alt="" loading="lazy"
										><?php endif; ?><?= fileIconHtml($f['original_name'], $f['mime_type']) ?></span>
								<span class="cn" title="<?= htmlspecialchars($f['original_name']) ?>"><?= htmlspecialchars($f['original_name']) ?></span>
								<span class="cs"><?= $closed !== null ? _h('collection.closed_' . $closed) : formatSize((int) $f['size']) ?></span>
							</a>
						<?php endforeach; ?>
					</div>
					<?php if ($collectionPages > 1): ?>
						<?php
						$pageAddress = static function (int $page) use ($collectionId): string {
							$address = ShareLinks::collection($collectionId);
							return htmlspecialchars($address . (str_contains($address, '?') ? '&' : '?') . 'page=' . $page, ENT_QUOTES, 'UTF-8');
						};
						?>
						<nav class="coll-pagination" aria-label="<?= _h('collection.pagination') ?>">
							<?php if ($collectionPage > 1): ?>
								<a href="<?= $pageAddress($collectionPage - 1) ?>" rel="prev" aria-label="<?= _h('collection.previous_page') ?>">‹</a>
							<?php endif; ?>
							<?php for ($page = 1; $page <= $collectionPages; $page++): ?>
								<?php if ($page === $collectionPage): ?>
									<span class="active" aria-current="page"><?= $page ?></span>
								<?php else: ?>
									<a href="<?= $pageAddress($page) ?>"><?= $page ?></a>
								<?php endif; ?>
							<?php endfor; ?>
							<?php if ($collectionPage < $collectionPages): ?>
								<a href="<?= $pageAddress($collectionPage + 1) ?>" rel="next" aria-label="<?= _h('collection.next_page') ?>">›</a>
							<?php endif; ?>
						</nav>
					<?php endif; ?>
				<?php else: ?>
					<div class="coll-empty"><?= _h('collection.empty') ?></div>
				<?php endif; ?>
			</div>

			<?= AdRenderer::zone('collection_bottom') ?>
		<?php endif; ?>
		</main>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>
	<?php if ($collection): ?>
		<div class="modal-bg" id="collMembersModal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="collMembersTitle">
			<div class="modal">
				<div class="modal-header">
					<h3 id="collMembersTitle"><i class="fa-solid fa-lock"></i> <?= _h('collection.member_passwords_title') ?></h3>
					<button type="button" class="btn-icon modal-close" data-member-password-close aria-label="<?= _h('common.close') ?>"><i class="fa-solid fa-xmark"></i></button>
				</div>
				<div class="modal-body">
					<p><?= _h('collection.member_passwords_intro') ?></p>
					<form id="collMembersForm">
						<div id="collMemberPasswordList"></div>
						<div class="coll-pw-error" id="collMembersMessage" role="status" hidden></div>
						<div class="modal-btns">
							<button type="button" class="btn" data-member-password-close><?= _h('common.cancel') ?></button>
							<button type="button" class="btn" id="collMembersSkip" hidden><?= _h('fpw.skip_zip') ?></button>
							<button type="submit" class="btn btn-primary"><i class="fa-solid fa-file-zipper"></i> <?= _h('collection.download_available') ?></button>
						</div>
					</form>
				</div>
			</div>
		</div>
	<?php endif; ?>

	<?php if ($collection): ?>
		<?= PublicPage::data('collectionBootstrap', [
			'collectionId' => $collectionId,
			'zipUrl' => $appUrl . '/api/collection?id=' . urlencode($collectionId),
		]) ?>
		<script src="<?= $appUrl ?>/assets/js/util.js?v=<?= APP_VERSION ?>"></script>
		<script src="<?= $appUrl ?>/assets/js/file-passwords.js?v=<?= APP_VERSION ?>"></script>
		<script src="<?= $appUrl ?>/assets/js/collection.js?v=<?= APP_VERSION ?>"></script>
	<?php endif; ?>

	<?php require_once __DIR__ . '/../src/includes/auth_modal.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/auth_scripts.php'; ?>
	<?= AdRenderer::scripts() ?>
</body>

</html>
