<?php

$i18nScope = 'public';
require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';
require_once __DIR__ . '/../src/includes/FilePasswords.php';
$appUrl = APP_URL;

MaintenanceMode::guardPage();
IpBan::guardPage();

$currentUser = PublicPage::viewer();

$guestLimitMB = GroupRepository::maxFileSizeMb(GroupRepository::getBySlug('guest'));
$userLimitMB = GroupRepository::maxFileSizeMb(
	$currentUser ? Database::getUserEffectiveGroup((int) $currentUser['id']) : GroupRepository::getDefault()
);
$maxSizeMB = $currentUser ? $userLimitMB : $guestLimitMB;
$keptDays = Retention::daysFor($currentUser ? (int) $currentUser['id'] : null);

$recentDays = SiteOptions::number('recent_uploads_days');
$collectionScripts = array_map(static fn(string $name): string => $appUrl . "/assets/js/{$name}.js?v=" . APP_VERSION, ['file-passwords', 'upload-collection']);

$homeNotice = [
	'verified' => ['success', __('api.verification_success')],
	'verify_failed' => ['error', __('api.verification_failed')],
	'verify_missing' => ['error', __('api.verification_token_missing')],
	'dl_stale' => ['error', __('download.refused_stale_home')],
	'dl_busy' => ['error', __('download.refused_busy')],
][is_string($_GET['msg'] ?? null) ? $_GET['msg'] : ''] ?? null;
require_once __DIR__ . '/../src/includes/password_checklist.php';
?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<?php require_once __DIR__ . '/../src/includes/head_meta.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/i18n_head.php'; ?>
	<title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> - <?= _h('home.tagline') ?></title>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/index.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/notifications.css?v=<?= APP_VERSION ?>">
	<?php require __DIR__ . '/../src/includes/site_footer_assets.php'; ?>
	<?= AdRenderer::styles() ?>
</head>

<body>

	<div class="container">
		<?php require_once __DIR__ . '/../src/includes/header_ui.php'; ?>
		<main id="main" tabindex="-1">

		<?= AdRenderer::zone('home_top') ?>

		<?php if ($homeNotice !== null): ?>
			<div class="auth-message show <?= $homeNotice[0] ?>" role="status"><?= htmlspecialchars($homeNotice[1], ENT_QUOTES, 'UTF-8') ?></div>
		<?php endif; ?>

		<div class="hero">
			<h1><?= _h('home.hero_1') ?><br><span><?= _h('home.hero_2') ?></span></h1>
			<p><?= _h('home.hero_sub') ?></p>
		</div>

		<?= AdRenderer::zone('home_below_hero') ?>

		<div class="upload-card">
			<div class="upload-header">
				<h2>
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
						<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
						<polyline points="17 8 12 3 7 8" />
						<line x1="12" y1="3" x2="12" y2="15" />
					</svg>
					<?= _h('home.upload_title') ?>
				</h2>
				<span><?= _h('home.limit_prefix') ?>
					<span id="limitSize"><?= formatSize($maxSizeMB * 1048576) ?></span></span>
			</div>
			<div class="upload-body">
				<?php require __DIR__ . '/../src/includes/upload_zone.php'; ?>
				<?php if (SiteOptions::on('upload_options')): ?>
					<details class="upload-options" id="uploadOptions">
						<summary>
							<span class="upload-options-title"><i class="fa-solid fa-sliders" aria-hidden="true"></i> <?= _h('up.opt_title') ?></span>
							<span class="upload-options-set" id="uploadOptionsSet"></span>
						</summary>
						<div class="upload-options-body">
							<div class="upload-option is-wide">
								<label for="uoPassword"><?= _h('up.opt_password') ?></label>
								<div class="upload-option-password">
									<input type="password" class="auth-input" id="uoPassword" maxlength="<?= InputLimits::PASSWORD_MAX ?>" autocomplete="new-password" aria-describedby="uoPasswordNote">
									<button type="button" class="btn-icon" id="uoReveal" aria-pressed="false" title="<?= _h('up.opt_reveal') ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i></button>
								</div>
								<small id="uoPasswordNote"><?= _h('up.opt_password_hint') ?></small>
							</div>
							<div class="upload-option">
								<label for="uoDays"><?= _h('up.opt_expiry') ?></label>
								<select class="auth-input" id="uoDays">
									<option value="0"><?= $keptDays > 0 ? _h('up.opt_no_expiry_kept', ['time' => Lang::days($keptDays)]) : _h('up.opt_no_expiry') ?></option>
									<?php foreach (array_filter([1, 3, 7, 14, 30, 90, 365], static fn(int $days): bool => $keptDays === 0 || $days < $keptDays) as $days): ?>
										<option value="<?= $days ?>"><?= htmlspecialchars(Lang::days($days)) ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="upload-option">
								<label for="uoLimit"><?= _h('up.opt_limit') ?></label>
								<input type="number" class="auth-input" id="uoLimit" min="1" max="1000000" step="1" inputmode="numeric" placeholder="<?= _h('up.opt_no_limit') ?>">
							</div>
							<label class="coll-check upload-option is-wide">
								<input type="checkbox" id="uoOnce">
								<span><?= _h('up.opt_once') ?></span>
							</label>
							<small class="upload-option is-wide"><?= _h('up.opt_note') ?></small>
						</div>
					</details>
				<?php endif; ?>
				<?php require __DIR__ . '/../src/includes/upload_queue.php'; ?>

				<div class="login-prompt" id="loginPrompt" style="display: none;">
					<p><?= _h('home.login_prompt') ?></p>
					<button class="login-prompt-btn" id="homeAuthOpen" type="button">
						<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor"
							stroke-width="2">
							<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4" />
							<polyline points="10 17 15 12 10 7" />
							<line x1="15" y1="12" x2="3" y2="12" />
						</svg>
						<?= _h('nav.login') ?>
					</button>
				</div>
			</div>
		</div>

		<div class="results" id="results">
			<div class="results-header">
				<h2>
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
						<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14" />
						<polyline points="22 4 12 14.01 9 11.01" />
					</svg>
					<?= _h('home.results_title') ?>
				</h2>
				<div class="results-actions">
					<button class="copy-all is-secondary" id="createCollectionHome" type="button" hidden><i class="fa-solid fa-box-archive" aria-hidden="true"></i> <?= _h('home.create_collection') ?></button>
					<button class="copy-all is-secondary" id="copyTokens" type="button" title="<?= _h('home.copy_tokens_hint') ?>" hidden><?= _h('home.copy_tokens') ?></button>
					<button class="copy-all" id="copyAll" type="button" hidden><?= _h('home.copy_all') ?></button>
					<button class="copy-all is-secondary" id="clearResults" type="button" title="<?= _h('home.clear_hint') ?>"><i class="fa-solid fa-broom" aria-hidden="true"></i> <?= _h('home.clear_results') ?></button>
				</div>
			</div>
			<div id="resultList"></div>
			<?php if ($recentDays > 0): ?>
				<div class="login-prompt prompt-row" id="recentAsk" hidden>
					<p id="recentAskText"></p>
					<button type="button" class="login-prompt-btn" id="recentYes"><?= _h('up.recent_yes') ?></button>
					<button type="button" class="copy-all is-secondary" id="recentNo"></button>
				</div>
			<?php endif; ?>
		</div>

		<?php if ($recentDays > 0): ?>
			<details class="recent-uploads" id="recentUploads" hidden>
				<summary><span class="recent-title"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> <?= _h('up.recent_title') ?></span> <span class="option-chip" id="recentCount"></span></summary>
				<div class="recent-body">
					<div id="recentList"></div>
					<div class="recent-foot">
						<small><?= _h('up.recent_hint', ['time' => Lang::days($recentDays)]) ?></small>
						<button type="button" class="queue-btn" id="recentClear"><i class="fa-solid fa-broom" aria-hidden="true"></i> <?= _h('home.clear_results') ?></button>
					</div>
				</div>
			</details>
		<?php endif; ?>

		<?php
		$premiumTeaser = Database::getSetting('premium_enabled', '0') === '1'
			&& Database::getSetting('premium_show_home', '1') === '1';
		?>
		<?php if ($premiumTeaser): ?>
			<a class="premium-teaser" href="<?= $appUrl ?>/premium">
				<i class="fa-solid fa-gem"></i>
				<span>
					<strong><?= _h('premium.teaser_title') ?></strong>
					<small><?= _h('premium.teaser_sub') ?></small>
				</span>
				<i class="fa-solid fa-arrow-right"></i>
			</a>
		<?php endif; ?>

		<?= AdRenderer::zone('home_bottom') ?>

		</main>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>

	<?php require_once __DIR__ . '/../src/includes/auth_modal.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/auth_scripts.php'; ?>

	<div class="captcha-overlay" id="qrOverlay">
		<div class="captcha-box qr-box">
			<h3><?= _h('qr.title') ?></h3>
			<p><?= _h('qr.subtitle') ?></p>
			<div id="qrHolder" class="qr-holder"></div>
			<div id="qrLink" class="qr-link"></div>
			<div class="qr-actions">
				<a class="btn" id="qrOpenBtn" href="#" target="_blank" style="display:none;">
					<i class="fa-solid fa-up-right-from-square"></i> <?= _h('qr.open') ?>
				</a>
				<button class="btn" id="qrCopyBtn" type="button" style="display:none;">
					<i class="fa-solid fa-copy"></i> <?= _h('common.copy') ?>
				</button>
				<a class="btn" id="qrEditBtn" href="#" style="display:none;">
					<i class="fa-solid fa-gear"></i> <?= _h('qr.edit') ?>
				</a>
				<button class="btn" id="qrCloseBtn" type="button"><?= _h('common.close') ?></button>
			</div>
		</div>
	</div>

		<div class="captcha-overlay" id="pwSetOverlay">
			<div class="captcha-box pw-box">
				<h3 id="pwSetTitle"><?= _h('pwset.title') ?></h3>
				<p><?= _h('pwset.file_label') ?> <strong id="pwSetFileName"></strong><br>
					<small><?= _h(FilePasswords::namesHidden() ? 'pwset.name_hidden' : 'pwset.name_visible') ?></small></p>
				<form id="pwSetForm">
					<input type="password" id="pwSetInput" class="pw-set-input" maxlength="1024" placeholder="<?= _h('pwset.placeholder') ?>"
						aria-label="<?= _h('pwset.placeholder') ?>" autocomplete="new-password">
					<?= passwordChecklist('pwSet', 8, 'pw-set-reqs') ?>
					<input type="password" id="pwSetInput2" class="pw-set-input" maxlength="1024" placeholder="<?= _h('pwd.repeat') ?>"
						aria-label="<?= _h('pwd.repeat') ?>" autocomplete="new-password">
					<div id="pwSetPassMatch" class="field-status"></div>
					<label class="coll-check pw-apply-all" id="pwSetApplyAllRow" style="display:none;">
						<input type="checkbox" id="pwSetApplyAll">
						<span><?= _h('pwset.apply_all') ?></span>
					</label>
					<div id="pwSetError" class="pw-set-error" role="alert" style="display:none;"></div>
					<div class="pw-set-actions">
						<button type="button" class="btn" id="pwSetCancelBtn"><?= _h('common.cancel') ?></button>
						<button type="button" class="btn btn-clear" id="pwSetClearBtn"
							style="display:none;"><?= _h('pwset.clear') ?></button>
						<button type="button" class="btn btn-clear" id="pwSetClearAllBtn"
							style="display:none;"><?= _h('pwset.clear_all') ?></button>
						<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
					</div>
				</form>
			</div>
		</div>

		<div class="captcha-overlay" id="collOverlay">
			<div class="captcha-box coll-box">
				<h3><?= _h('panel.cc.title') ?></h3>
				<p><?= _h('panel.cc.selected') ?> <strong id="collCount">0</strong></p>
				<form id="collForm">
					<div class="coll-field">
						<label for="collName"><?= _h('panel.cc.name') ?></label>
						<input type="text" id="collName" class="pw-set-input" placeholder="<?= _h('panel.cc.name_ph') ?>" maxlength="255">
					</div>
					<div id="collLocked" class="coll-locked" style="display:none;">
						<strong><i class="fa-solid fa-lock"></i> <?= _h('panel.cc.locked_title') ?></strong>
						<p><?= _h('panel.cc.locked_intro') ?></p>
						<div id="collLockedList"></div>
					</div>
					<div class="coll-row">
						<div class="coll-field">
							<label for="collExpiry"><?= _h('panel.fo.expiry') ?></label>
							<input type="number" id="collExpiry" class="pw-set-input" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
						</div>
						<div class="coll-field">
							<label for="collMaxDl"><?= _h('panel.fo.max_dl') ?></label>
							<input type="number" id="collMaxDl" class="pw-set-input" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
						</div>
					</div>
					<div class="coll-field">
						<label for="collLimitAction"><?= _h('panel.fo.on_limit') ?></label>
						<select id="collLimitAction" class="pw-set-input">
							<option value="keep"><?= _h('panel.cc.on_limit_keep') ?></option>
							<option value="delete"><?= _h('panel.fo.on_limit_coll_delete') ?></option>
						</select>
					</div>
					<label class="coll-check">
						<input type="checkbox" id="collOneTime">
						<span><i class="fa-solid fa-fire coll-onetime-icon"></i> <?= _h('panel.fo.onetime') ?></span>
					</label>
					<div class="coll-field">
						<label for="collPassword"><?= _h('panel.cc.password') ?></label>
						<input type="password" id="collPassword" class="pw-set-input" maxlength="1024" placeholder="<?= _h('panel.cc.pw_none') ?>"
							autocomplete="new-password">
					</div>
					<?= passwordChecklist('coll', 8, 'pw-set-reqs') ?>
					<input type="password" id="collPassword2" class="pw-set-input" maxlength="1024" placeholder="<?= _h('pwd.repeat') ?>"
						aria-label="<?= _h('pwd.repeat') ?>" autocomplete="new-password">
					<div id="collPassMatch" class="field-status"></div>
					<div id="collError" class="pw-set-error" role="alert" style="display:none;"></div>
					<div class="pw-set-actions">
						<button type="button" class="btn" id="collCancelBtn"><?= _h('common.cancel') ?></button>
						<button type="submit" class="btn btn-primary"><?= _h('panel.cc.create') ?></button>
					</div>
				</form>
			</div>
		</div>

	<?= PublicPage::data('indexBootstrap', [
		'appUrl' => $appUrl,
		'apiUrl' => $appUrl . '/api.php',
		'uploadUrl' => $appUrl . '/api/upload',
		'partSize' => (int) Database::getSetting('upload_resume_hours', 24) > 0
			? max(1, (int) Database::getSetting('upload_part_mb', 16)) * 1048576
			: 0,
		'guestLimitMB' => $guestLimitMB,
		'userLimitMB' => $userLimitMB,
		'maxSizeMB' => $maxSizeMB,
		'blockedExtensions' => UploadRefusal::blockedExtensions(),
		'parallel' => SiteOptions::number('upload_parallel'),
		'keepResults' => SiteOptions::on('upload_keep_results'),
		'batchFiles' => SiteOptions::number('upload_batch'),
		'recentDays' => $recentDays,
		'folders' => SiteOptions::on('upload_folders'),
		'collectionMax' => CollectionRepository::MAX_MEMBERS,
		'collectionScripts' => $collectionScripts,
		'collUploadExempt' =>
			Database::getSetting('collection_upload_exempt', '1') === '1',
	]) ?>
	<script src="<?= $appUrl ?>/assets/js/util.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/api.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/ui.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/notifications.js?v=<?= APP_VERSION ?>" defer></script>
	<script src="<?= $appUrl ?>/assets/js/file-icons.js?v=<?= APP_VERSION ?>"></script>
	<?php ?>
	<script src="<?= $appUrl ?>/assets/js/upload-options.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/upload-sources.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/upload-session.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/upload-parts.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/uploader.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/recent-uploads.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/upload-results.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/upload-password.js?v=<?= APP_VERSION ?>"></script>
	<?php foreach ($currentUser ? $collectionScripts : [] as $address): ?>
		<script src="<?= $address ?>"></script>
	<?php endforeach; ?>
	<script src="<?= $appUrl ?>/assets/js/index.js?v=<?= APP_VERSION ?>"></script>
	<?= AdRenderer::scripts() ?>

</body>

</html>
