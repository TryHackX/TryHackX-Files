<?php

$i18nScope = 'public';
require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/FileStreamer.php';
require_once __DIR__ . '/../src/includes/DownloadRefusal.php';
require_once __DIR__ . '/../src/includes/FilePasswords.php';
require_once __DIR__ . '/../src/includes/Database.php';
require_once __DIR__ . '/../src/includes/file_icons.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';

MaintenanceMode::guardPage();
IpBan::guardPage();

$currentUser = PublicPage::viewer();

$appUrl = APP_URL;
$fileId = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
$file = null;
$error = null;
$fileGone = false;
$fileAway = false;
$isProtected = false;
$shownName = '';
$previewPolicy = ['allowed' => false, 'reason' => ''];

if (empty($fileId)) {
	$error = __('download.err_missing_id');
} elseif (!preg_match('/^[a-zA-Z0-9]+$/', $fileId)) {
	$error = __('download.err_bad_id');
} else {
	$file = FileAccess::getFile($fileId);
	$closedReason = $file ? FileAccess::linkClosedReason(Database::getFileSharingState($fileId)) : null;
	if (!$file) {
		$fileAway = !empty(Database::getFileSharingState($fileId)['found']);
		$error = __($fileAway ? 'download.err_unavailable' : 'download.err_gone');
		if ($fileAway) {
			error_log("File {$fileId} is in the database, but its data is not in " . UPLOADS_DIR);
		}
	} elseif ($closedReason !== null) {
		$error = __(FileAccess::CLOSED_LINK_TEXTS[$closedReason]);
		$fileGone = true;
		$file = null;
	} else {
		$passwordHash = FileRepository::passwordHash($fileId);
		$isProtected = $passwordHash !== '';
		$nameHidden = $isProtected && FilePasswords::namesHidden() && !FilePasswords::previewGranted($fileId, $passwordHash);
		$shownName = $nameHidden ? __('download.protected_name') : (string) $file['name'];
		$previewPolicy = FileAccess::previewPolicy(
			$file,
			isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null,
			getClientIP()
		);
	}
}
$robotsNoindex = $error !== null || $isProtected || !SiteOptions::on('search_engines');
if ($error !== null) {
	http_response_code($fileAway ? 503 : ($fileGone ? 410 : 404));
	if ($fileAway) {
		header('Retry-After: 600');
	}
}
?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<?php require_once __DIR__ . '/../src/includes/head_meta.php'; ?>
	<?php if ($file): ?>
		<link rel="canonical" href="<?= htmlspecialchars(ShareLinks::file($fileId), ENT_QUOTES, 'UTF-8') ?>">
		<?= ShareLinks::fileCard($fileId, $file, Database::getFileSharingState($fileId)) ?>
	<?php endif; ?>
	<?php require_once __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/i18n_head.php'; ?>
	<script src="<?= $appUrl ?>/assets/js/api.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/ui.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/notifications.js?v=<?= APP_VERSION ?>" defer></script>
	<title><?= $file ? htmlspecialchars($shownName) : _h('common.error') ?> - <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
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
				<h1><?= _h($fileGone ? 'download.gone_title' : 'download.not_found_title') ?></h1>
				<p><?= htmlspecialchars($error) ?></p>
				<a href="<?= $appUrl ?>/" class="btn btn-primary">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
						<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
						<polyline points="9 22 9 12 15 12 15 22" />
					</svg>
					<?= _h('common.back_home') ?>
				</a>
			</div>
		<?php else: ?>
			<?= AdRenderer::zone('download_top') ?>
			<?php $refused = DownloadRefusal::fromAddress(); ?>
			<?php if ($refused !== null): ?>
				<div class="auth-message show error" role="alert"><?= htmlspecialchars($refused, ENT_QUOTES, 'UTF-8') ?></div>
			<?php endif; ?>
			<div class="file-card">
				<div class="file-header">
					<h1 class="file-name" id="fileName"><?= htmlspecialchars($shownName) ?></h1>
					<div class="file-meta-grid">
						<div class="meta-card">
							<div class="meta-icon">
								<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
									stroke-width="2">
									<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
									<polyline points="14 2 14 8 20 8" />
								</svg>
							</div>
							<?php ?>
							<?php $fileType = fileTypeShort($file['name'], $file['mimeType']); ?>
							<div class="meta-content">
								<span class="meta-label"><?= _h('download.file_type') ?></span>
								<span class="meta-value" title="<?= htmlspecialchars($fileType['full']) ?>"><?= htmlspecialchars($fileType['short']) ?></span>
							</div>
						</div>
						<div class="meta-card">
							<div class="meta-icon">
								<?php ?>
								<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
									stroke-width="2">
									<ellipse cx="12" cy="5" rx="9" ry="3" />
									<path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3" />
									<path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5" />
								</svg>
							</div>
							<div class="meta-content">
								<span class="meta-label"><?= _h('common.size') ?></span>
								<span class="meta-value"><?= formatSize($file['size']) ?></span>
							</div>
						</div>
						<div class="meta-card">
							<div class="meta-icon">
								<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
									stroke-width="2">
									<rect x="3" y="4" width="18" height="18" rx="2" ry="2" />
									<line x1="16" y1="2" x2="16" y2="6" />
									<line x1="8" y1="2" x2="8" y2="6" />
									<line x1="3" y1="10" x2="21" y2="10" />
								</svg>
							</div>
							<div class="meta-content">
								<span class="meta-label"><?= _h('download.uploaded') ?></span>
								<span class="meta-value"><?= htmlspecialchars(Clock::date($file['uploadedAt'])) ?></span>
							</div>
						</div>
						<div class="meta-card">
							<div class="meta-icon">
								<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor"
									stroke-width="2">
									<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
									<polyline points="7 10 12 15 17 10" />
									<line x1="12" y1="15" x2="12" y2="3" />
								</svg>
							</div>
							<div class="meta-content">
								<span class="meta-label"><?= _h('download.downloads') ?></span>
								<span class="meta-value" id="downloadCount"><?= $file['downloads'] ?></span>
							</div>
						</div>
					</div>
					<?php if (!$isProtected && !empty($file['storageSha256'])): ?>
						<p class="file-checksum" title="<?= _h('download.checksum_hint') ?>">SHA-256 <code><?= htmlspecialchars($file['storageSha256']) ?></code></p>
					<?php endif; ?>
				</div>

				<div class="preview">
					<?php
					$type = $file['previewType'] ?? 'file';
					if ($type === 'text' && SiteOptions::number('text_preview_kb') === 0) {
						$type = 'file';
					}
					$previewUrl = $appUrl . '/api.php?action=preview&id=' . $fileId;
					$embedUrl = $appUrl . '/api.php?action=embed&id=' . $fileId;
					$embedOffered = $type === 'image' && !$isProtected
						&& !in_array($previewPolicy['reason'] ?? '', ['one_time', 'download_cap'], true)
						&& !FileAccess::embedNeedsCaptcha();

					$isPreviewable = in_array($type, ['image', 'video', 'audio', 'pdf', 'text'], true);
					if ($isProtected && $isPreviewable) {
						echo '<div class="preview-icon" id="previewLocked">'
							. '<div class="icon"><i class="fa-solid fa-lock"></i></div>'
							. '<p>' . _h('download.preview_locked') . '</p>'
							. '<button type="button" class="btn preview-unlock-btn" data-download-action="unlock-preview">' . _h('download.preview_show') . '</button>'
							. '</div>';
						echo '<div id="previewSlot" data-type="' . htmlspecialchars($type) . '" data-mime="' . htmlspecialchars($file['previewMime']) . '"></div>';
					} elseif ($isPreviewable && !$previewPolicy['allowed']) {
						$thumb = in_array($type, ['image', 'video'], true) && $previewPolicy['reason'] !== 'one_time'
							? '<img class="preview-thumb" data-thumb-fallback src="' . htmlspecialchars($appUrl . '/api/thumb?id=' . rawurlencode($fileId)) . '" alt="' . htmlspecialchars($file['name']) . '">'
							: '';
						echo '<div class="preview-icon preview-withheld">'
							. ($thumb !== '' ? $thumb : '<div class="icon">' . fileIconHtml($file['name'], $file['mimeType']) . '</div>')
							. '<p>' . _h('download.preview_withheld') . '</p></div>';
					} else switch ($type) {
						case 'image':
							echo '<img src="' . $previewUrl . '" alt="' . htmlspecialchars($file['name']) . '">';
							break;
						case 'video':
							echo '<video controls poster="' . $appUrl . '/api/thumb?id=' . urlencode($fileId) . '"><source src="' . $previewUrl . '" type="' . htmlspecialchars($file['previewMime']) . '"></video>';
							break;
						case 'audio':
							echo '<audio controls><source src="' . $previewUrl . '" type="' . htmlspecialchars($file['previewMime']) . '"></audio>';
							break;
						case 'pdf':
							echo '<iframe src="' . $previewUrl . '" title="' . htmlspecialchars($file['name'], ENT_QUOTES, 'UTF-8') . '"></iframe>';
							break;
						case 'text':
							echo '<div id="previewSlot" data-type="text" data-open><p class="preview-withheld">' . _h('common.loading') . '</p></div>';
							break;
						default:
							$icon = fileIconHtml($file['name'], $file['mimeType']);
							echo '<div class="preview-icon"><div class="icon">' . $icon . '</div><p>' . _h('download.preview_unavailable') . '</p></div>';
					}
					?>
				</div>

				<div class="actions">
					<button class="btn" type="button" data-download-action="open-report" title="<?= _h('download.report_tooltip') ?>" aria-label="<?= _h('download.report_tooltip') ?>">
						<svg class="report-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
							<path
								d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z" />
							<line x1="12" y1="9" x2="12" y2="13" />
							<line x1="12" y1="17" x2="12.01" y2="17" />
						</svg>
						<?php ?>
						<span class="report-label"><?= _h('download.report_tooltip') ?></span>
					</button>

					<button class="btn btn-primary" type="button" data-download-action="download">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
							<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
							<polyline points="7 10 12 15 17 10" />
							<line x1="12" y1="15" x2="12" y2="3" />
						</svg>
						<?= _h('download.download_btn') ?>
					</button>
					<button class="btn" type="button" data-download-action="copy-link">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
							<rect x="9" y="9" width="13" height="13" rx="2" />
							<path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
						</svg>
						<?= _h('download.copy_link') ?>
					</button>
					<?php if ($embedOffered): ?>
						<button class="btn" type="button" data-download-action="toggle-embed" id="embedToggleBtn" aria-expanded="false"
							aria-controls="embedSection" title="<?= _h('download.embed_tooltip') ?>">
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
								<polyline points="16 18 22 12 16 6" />
								<polyline points="8 6 2 12 8 18" />
							</svg>
							<?= _h('download.embed_btn') ?>
						</button>
					<?php endif; ?>
				</div>

				<?php if ($embedOffered): ?>
					<div class="embed-section" id="embedSection" hidden>
						<h2>
							<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
								<polyline points="16 18 22 12 16 6" />
								<polyline points="8 6 2 12 8 18" />
							</svg>
							<?= _h('download.embed_title') ?>
						</h2>
						<div class="embed-list">
							<div class="embed-row">
								<span class="embed-tag"><?= _h('download.embed_link') ?></span>
								<code class="embed-code" id="embDirect"></code>
								<button class="btn btn-copy" type="button" data-embed-key="direct"><?= _h('common.copy') ?></button>
							</div>
							<div class="embed-row">
								<span class="embed-tag">BBCode</span>
								<code class="embed-code" id="embBb"></code>
								<button class="btn btn-copy" type="button" data-embed-key="bbcode"><?= _h('common.copy') ?></button>
							</div>
							<div class="embed-row">
								<span class="embed-tag">HTML</span>
								<code class="embed-code" id="embHtml"></code>
								<button class="btn btn-copy" type="button" data-embed-key="html"><?= _h('common.copy') ?></button>
							</div>
							<div class="embed-row">
								<span class="embed-tag">Markdown</span>
								<code class="embed-code" id="embMd"></code>
								<button class="btn btn-copy" type="button" data-embed-key="markdown"><?= _h('common.copy') ?></button>
							</div>
						</div>
						<p class="embed-note"><?= FileStreamer::embedCacheMinutes() > 0
							? _h('download.embed_note_cached', ['n' => FileStreamer::embedCacheMinutes()])
							: _h('download.embed_note') ?></p>
					</div>
				<?php endif; ?>
			</div>

			<div class="delete-section">
				<h2>
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
						<polyline points="3 6 5 6 21 6" />
						<path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2" />
					</svg>
					<?= _h('download.delete_title') ?>
				</h2>
				<form class="delete-form" id="deleteForm">
					<input type="text" id="deleteToken" maxlength="255" placeholder="<?= _h('download.delete_token_ph') ?>" aria-label="<?= _h('download.delete_token_ph') ?>" autocomplete="off">
					<button class="btn btn-danger" type="submit"><?= _h('common.delete') ?></button>
				</form>
				<div class="delete-result" id="deleteResult" role="status"></div>
			</div>

			<?= AdRenderer::zone('download_bottom') ?>
		<?php endif; ?>

		</main>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>

	<div class="auth-modal" id="reportModal">
		<div class="auth-box">
			<button class="auth-close" type="button" data-download-action="close-report" aria-label="<?= _h('common.close') ?>">
				<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2">
					<line x1="18" y1="6" x2="6" y2="18" />
					<line x1="6" y1="6" x2="18" y2="18" />
				</svg>
			</button>
			<h3><?= _h('report.title') ?></h3>
			<p><?= _h('report.subtitle') ?></p>

			<?php ?>
			<form id="reportForm">
				<div class="form-group">
					<label for="reportName"><?= _h('report.name') ?> <span class="req-mark" aria-hidden="true">*</span></label>
					<input type="text" name="reporter_name" id="reportName" class="auth-input" required maxlength="100" placeholder="<?= _h('report.name_ph') ?>">
				</div>
				<div class="form-group">
					<label for="reporterEmail"><?= _h('report.email') ?> <span class="req-mark" aria-hidden="true">*</span></label>
					<input type="email" name="reporter_email" id="reporterEmail" class="auth-input" required maxlength="254"
						placeholder="<?= _h('report.email_ph') ?>">
				</div>
				<div class="form-group">
					<label for="reportEntity"><?= _h('report.entity') ?> <span class="req-mark" aria-hidden="true">*</span></label>
					<input type="text" name="reporter_entity" id="reportEntity" class="auth-input" required maxlength="255" placeholder="<?= _h('report.entity_ph') ?>">
				</div>
				<div class="form-group">
					<label for="reportOrg"><?= _h('report.org') ?> <span class="req-mark" aria-hidden="true">*</span></label>
					<input type="text" name="reporter_org" id="reportOrg" class="auth-input" required maxlength="255" placeholder="<?= _h('report.org_ph') ?>">
				</div>
				<div class="form-group">
					<label for="reportTitle"><?= _h('report.obj_title') ?> <span class="req-mark" aria-hidden="true">*</span></label>
					<input type="text" name="report_title" id="reportTitle" class="auth-input" required readonly maxlength="255"
						value="<?= htmlspecialchars($shownName) ?>">
				</div>
				<div class="form-group">
					<label for="reportLink"><?= _h('report.link') ?></label>
					<input type="url" name="report_link" id="reportLink" class="auth-input" maxlength="255" placeholder="https://...">
				</div>
				<div class="form-group">
					<label for="reportInfo"><?= _h('report.info') ?> <span class="req-mark" aria-hidden="true">*</span></label>
					<textarea name="additional_info" id="reportInfo" class="auth-input" rows="4" required maxlength="5000"
						placeholder="<?= _h('report.info_ph') ?>"></textarea>
				</div>

				<div id="reportMessage" class="report-message" role="status"></div>

				<div class="report-actions-wrap">
					<div class="report-actions-inner">
						<div class="report-buttons">
							<button type="button" class="btn" data-download-action="close-report"><?= _h('common.cancel') ?></button>
							<button type="submit" class="btn btn-danger"><?= _h('report.submit') ?></button>
						</div>
					</div>
				</div>
			</form>
		</div>
	</div>

	<div class="captcha-overlay" id="pwPromptOverlay">
			<div class="captcha-box">
				<h3><?= _h('pwprompt.title') ?></h3>
				<p><?= _h('pwprompt.subtitle') ?></p>
				<div id="pwPromptError" class="pw-prompt-error" role="alert"><?= _h('pwprompt.wrong') ?></div>
				<form id="pwPromptForm">
					<input type="password" id="pwPromptInput" class="pw-prompt-input" maxlength="1024" placeholder="<?= _h('pwprompt.placeholder') ?>" aria-label="<?= _h('pwprompt.placeholder') ?>">
					<div class="pw-prompt-actions">
						<button type="button" class="btn" data-download-action="close-password"><?= _h('common.cancel') ?></button>
						<button type="submit" class="btn btn-primary"><?= _h('pwprompt.submit') ?></button>
					</div>
				</form>
			</div>
		</div>

	<?php
	$embedCodes = [];
	if ($file && isset($embedUrl) && !empty($embedOffered)) {
		$embedName = htmlspecialchars(
			(string) $file['name'],
			ENT_QUOTES | ENT_SUBSTITUTE,
			'UTF-8'
		);
		$embedCodes = [
			'direct' => $embedUrl,
			'bbcode' => '[img]' . $embedUrl . '[/img]',
			'html' => '<img src="' . $embedUrl . '" alt="' . $embedName . '">',
			'markdown' => '![' . $file['name'] . '](' . $embedUrl . ')',
		];
	}
	?>
	<?= PublicPage::data('downloadBootstrap', [
		'fileId' => $fileId,
		'homeUrl' => $appUrl . '/',
		'downloadUrl' => $appUrl . '/api/download?token=',
		'previewUrl' => $appUrl . '/api.php?action=preview&id=' . urlencode($fileId),
		'thumbnailUrl' => $appUrl . '/api/thumb?id=' . urlencode($fileId),
		'size' => (int) ($file['size'] ?? 0),
		'textBytes' => SiteOptions::number('text_preview_kb') * 1024,
		'embedCodes' => $embedCodes,
	]) ?>
	<?php require_once __DIR__ . '/../src/includes/auth_modal.php'; ?>
	<?php ?>
	<?php require_once __DIR__ . '/../src/includes/auth_scripts.php'; ?>
	<script src="<?= $appUrl ?>/assets/js/util.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/download.js?v=<?= APP_VERSION ?>"></script>
	<?= AdRenderer::scripts() ?>
</body>

</html>
