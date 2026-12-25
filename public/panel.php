<?php

ini_set('display_errors', 0);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/FilePasswords.php';
require_once __DIR__ . '/../src/includes/Markdown.php';
require_once __DIR__ . '/../src/includes/PremiumSettings.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';
require_once __DIR__ . '/../src/includes/AdminWarnings.php';
require_once __DIR__ . '/../src/includes/UploadServer.php';
require_once __DIR__ . '/../src/includes/SettingsHistory.php';

$appUrl = APP_URL;
$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && is_array($_SESSION['panel_notice'] ?? null)) {
	$error = (string) ($_SESSION['panel_notice']['error'] ?? '');
	$success = (string) ($_SESSION['panel_notice']['success'] ?? '');
	unset($_SESSION['panel_notice']);
}
$tab = $_GET['tab'] ?? 'dashboard';
$settingsTab = $_GET['stab'] ?? 'general';
$modTab = $_GET['mstab'] ?? 'reports';

if ($tab === 'tracking' || $tab === 'audit') {
	$modTab = $tab;
	$tab = 'moderate';
}

$currentUser = getCurrentUser();
$loggedIn = $currentUser !== null;
$isAdmin = $currentUser && $currentUser['is_admin'];

$wantedView = array_filter(
	array_intersect_key($_GET, array_flip(['tab', 'stab', 'mstab', 'astab'])),
	static fn(mixed $value): bool => is_string($value) && preg_match('/\A[a-z_]{1,32}\z/', $value) === 1
);

if (!$loggedIn) {
	header('Location: ' . $appUrl . '/?' . http_build_query(
		['action' => 'login'] + ($wantedView !== [] ? ['next' => http_build_query($wantedView)] : [])
	));
	exit;
}

MaintenanceMode::guardPage();
IpBan::guardPage();

require_once __DIR__ . '/../src/includes/api/ApiSupport.php';
require_once __DIR__ . '/../src/includes/RateLimiter.php';
$reauthError = '';
$reauthLocked = false;

$reauthUserId = (int) $currentUser['id'];
$reauthCaptchaRequired = accountPasswordCaptchaDue($reauthUserId);

if (($_POST['action'] ?? '') === 'panel_reauth') {
	if (!$isAdmin && !panelReauthApplies($currentUser)) {
		header('Location: ' . $appUrl . '/panel.php');
		exit;
	}
	$quota = RateLimiter::hit(
		'reauth:' . $reauthUserId . ':' . filehostThrottleKey(getClientIP()),
		'auth'
	);
	if (!$quota['allowed']) {
		$reauthLocked = true;
		$reauthError = __('panel.reauth.throttled', [
			'minutes' => (string) max(1, (int) ceil(($quota['reset'] - time()) / 60)),
		]);
		$reauthThrottled = Database::getSecurityEvent('user:' . $reauthUserId, 'panel_reauth_throttled');
		Database::incrementSecurityEvent('user:' . $reauthUserId, 'panel_reauth_throttled');
		if ($reauthThrottled === 0) {
			Database::logAudit(
				'panel_reauth_throttled',
				'attempt rate exceeded at the panel gate',
				$reauthUserId,
				(string) ($currentUser['username'] ?? '')
			);
		}
	} elseif (accountPasswordGuessesExhausted($reauthUserId)) {
		$reauthLocked = true;
		$reauthError = __('panel.reauth.throttled', [
			'minutes' => (string) max(1, (int) ceil(RateLimiter::secondsLeft('reauth_account') / 60)),
		]);
	} elseif (!csrfValidate()) {
		$reauthError = __('api.csrf');
	} elseif ($reauthCaptchaRequired
		&& !Database::verifyRecaptcha((string) ($_POST['captcha_response'] ?? ''), getClientIP())) {
		$reauthError = __('panel.reauth.captcha_failed');
	} elseif (!Database::verifyUserPassword($reauthUserId, (string) ($_POST['password'] ?? ''))) {
		recordWrongAccountPassword($reauthUserId);
		$reauthCaptchaRequired = accountPasswordCaptchaDue($reauthUserId);
		$reauthError = __('api.bad_password');
		Database::logAudit(
			'panel_reauth_failed',
			'wrong password at the panel gate',
			$reauthUserId,
			(string) ($currentUser['username'] ?? '')
		);
	} else {
		$_SESSION['panel_auth_at'] = time();
		$_SESSION['recent_auth_at'] = time();
		$return = $wantedView;
		foreach (['aderr' => '/\A[a-z_]{1,32}\z/', 'adok' => '/\A[a-z_]{1,32}\z/', 'order' => '/\A[A-Za-z0-9_-]{1,64}\z/'] as $param => $pattern) {
			$value = $_GET[$param] ?? null;
			if (is_string($value) && preg_match($pattern, $value)) {
				$return[$param] = $value;
			}
		}
		header('Location: ' . $appUrl . '/panel.php' . ($return ? '?' . http_build_query($return) : ''));
		exit;
	}
}
$reauthRefused = $reauthError !== '';
if ($reauthRefused || !panelAuthorizationValid($currentUser)) {
	$reauthUsername = (string) ($currentUser['username'] ?? '');
	if (in_array($_POST['action'] ?? '', ['save_settings', 'save_cron', 'save_notification_timing'], true)) {
		$reauthNotice = __('panel.reauth.settings_msg');
	}
	if ($reauthRefused && panelAuthorizationValid($currentUser)) {
		http_response_code(403);
		if (($_POST['reauth_reason'] ?? '') === 'settings') {
			$reauthNotice = __('panel.reauth.settings_msg');
		}
	}
	require __DIR__ . '/../src/includes/panel_reauth_page.php';
	exit;
}
touchPanelAuthorization();

$userRole = $currentUser['role'] ?? 'user';
$isMod = $isAdmin || $userRole === 'moderator';
$canReports = Permissions::has('moderation.reports.view');
$canTraffic = Permissions::has('moderation.traffic.view');
$canAudit = Permissions::has('moderation.audit.view');
$canPremiumPanel = PremiumSettings::isEnabled() && (
	Permissions::has('premium.metrics')
	|| Permissions::has('premium.payments')
	|| Permissions::has('premium.subscribers')
);

$canAdsPanel = $isAdmin || Permissions::has('ads.manage') || Permissions::has('ads.approve')
	|| Permissions::has('ads.metrics') || Permissions::has('ads.packages');
$canBlockFiles = Permissions::has('moderation.files.delete');
$canModerationPanel = $canReports || $canTraffic || $canAudit || $canPremiumPanel || $canAdsPanel;
$adsTab = $_GET['astab'] ?? '';

if ($tab === 'ads') {
	$modTab = 'ads';
	$tab = 'moderate';
}

if ($tab === 'premium' && $isAdmin && PremiumSettings::isEnabled()) {
	$modTab = 'premium';
	$tab = 'moderate';
}

$modTabs = [
	'reports' => [$canReports, 'fa-flag', 'panel.nav.mod_general'],
	'tracking' => [$canTraffic, 'fa-chart-column', 'panel.nav.tracking'],
	'audit' => [$canAudit, 'fa-scroll', 'panel.nav.audit'],
	'trash' => [$isAdmin, 'fa-trash', 'panel.nav.trash'],
	'blocked' => [$canBlockFiles, 'fa-ban', 'panel.nav.blocked'],
	'premium' => [$canPremiumPanel, 'fa-gem', 'premium.nav'],
	'ads' => [$canAdsPanel, 'fa-rectangle-ad', 'panel.ads.nav'],
];
if (empty($modTabs[$modTab][0])) {
	$modTab = array_key_first(array_filter($modTabs, static fn(array $part): bool => (bool) $part[0])) ?? 'reports';
}

$ownTrash = FileQuarantine::openToUsers();
$myParts = array_filter([
	'myfiles' => ['fa-folder-open', 'panel.nav.files'],
	'trash' => $ownTrash ? ['fa-trash', 'panel.nav.trash'] : null,
	'boxes' => DropBoxes::offered() ? ['fa-inbox', 'panel.nav.boxes'] : null,
]);
if (in_array($tab, ['trash', 'boxes'], true) && !isset($myParts[$tab])) {
	$tab = 'myfiles';
}

$canBrowseAll = $isAdmin || Permissions::has('files.view_all');

require __DIR__ . '/../src/includes/panel/controller.php';

if (
	!$isAdmin
	&& $tab !== 'myfiles' && $tab !== 'user' && $tab !== 'premium' && $tab !== 'notifications'
	&& $tab !== 'myads' && !isset($myParts[$tab])
	&& !($tab === 'files' && $canBrowseAll)
	&& !($tab === 'moderate' && $canModerationPanel)
) {
	$tab = 'myfiles';
}

if ($tab === 'premium' && !PremiumSettings::isEnabled()) {
	$tab = $isAdmin ? 'dashboard' : 'myfiles';
}

if ($tab === 'myads' && !AdsSettings::myAdsVisible((int) $currentUser['id'])) {
	$tab = $isAdmin ? 'dashboard' : 'myfiles';
}

$myAdsNotice = null;
if ($tab === 'myads') {
	$adErr = preg_replace('/[^a-z_]/', '', (string) ($_GET['aderr'] ?? ''));
	if ($adErr !== '' && Lang::has('myads.err_' . $adErr)) {
		$myAdsNotice = ['state' => 'error', 'kind' => 'error', 'text' => __('myads.err_' . $adErr), 'order' => ''];
	} elseif (($_GET['adok'] ?? '') === 'submitted') {
		$myAdsNotice = ['state' => 'done', 'kind' => 'success', 'text' => __('myads.order_done'), 'order' => ''];
	} elseif (!empty($_GET['order'])) {
		$myAdsNotice = PaymentCheckout::notice((string) $_GET['order'], (int) $currentUser['id'], isset($_GET['error']));
	}
}

$stats = $isAdmin && ($tab === 'files' || $tab === 'settings') ? FileBrowser::getStats() : [];
$settings = $isAdmin ? ($settingsDraft ?? []) + Database::getAllSettings() : [];

$userStats = ($tab === 'myfiles' || $tab === 'user')
	? Database::getUserStats((int) $currentUser['id'])
	: ['files_count' => 0, 'total_size' => 0, 'total_downloads' => 0];
$tabs = [
	'dashboard' => [$isAdmin, 'fa-gauge-high', 'panel.nav.dashboard'],
	'files' => [$canBrowseAll, 'fa-folder', 'panel.nav.files'],
	'users' => [$isAdmin, 'fa-users', 'panel.nav.users'],
	'moderate' => [$canModerationPanel, 'fa-shield-halved', 'panel.nav.moderate'],
	'settings' => [$isAdmin, 'fa-gear', 'panel.nav.settings'],
	'myfiles' => [true, 'fa-folder-open fa-own-files', 'panel.nav.myfiles'],
	'premium' => [!$isAdmin && PremiumSettings::isEnabled(), 'fa-gem', 'premium.nav'],
	'myads' => [!$isAdmin && AdsSettings::myAdsVisible((int) $currentUser['id']), 'fa-rectangle-ad', 'panel.myads.nav'],
	'notifications' => [true, 'fa-bell', 'notif.title'],
	'user' => [true, 'fa-user', 'panel.nav.account'],
];
if (!isset($tabs[$tab]) && !isset($myParts[$tab])) {
	$tab = $isAdmin ? 'dashboard' : 'myfiles';
}
$settingsTabs = [
	'general' => 'panel.set.general',
	'site' => 'panel.set.site',
	'storage' => 'panel.set.storage',
	'security' => 'panel.set.security',
	'email' => 'panel.set.email',
	'groups' => 'panel.users.groups',
	'languages' => 'panel.lang.tab',
	'premium' => 'panel.prem.tab',
	'ads' => 'panel.ads.tab',
	'notifications' => 'notif.title',
	'system' => 'panel.set.system',
];
if (!isset($settingsTabs[$settingsTab])) {
	$settingsTab = 'general';
}
$pages = [];
foreach ($tabs as $key => [$offered, $icon, $label]) {
	if (!$offered) {
		continue;
	}
	$pages[] = ['?tab=' . $key, $icon, __($label)];
	foreach ($key === 'settings' ? $settingsTabs : [] as $part => $partLabel) {
		$pages[] = ['?tab=settings&stab=' . $part, $icon, __($label) . ' › ' . __($partLabel)];
	}
	foreach ($key === 'moderate' ? array_filter($modTabs, static fn(array $part): bool => (bool) $part[0]) : [] as $part => [, $partIcon, $partLabel]) {
		$pages[] = ['?tab=moderate&mstab=' . $part, $partIcon, __($label) . ' › ' . __($partLabel)];
	}
	foreach ($key === 'myfiles' ? array_slice($myParts, 1, null, true) : [] as $part => [$partIcon, $partLabel]) {
		$pages[] = ['?tab=' . $part, $partIcon, __($label) . ' › ' . __($partLabel)];
	}
}
$tabOnBar = isset($myParts[$tab]) ? 'myfiles' : $tab;
$tabName = $tabs[$tab][2] ?? $myParts[$tab][1];

$inAds = ($tab === 'moderate' && $modTab === 'ads') || ($tab === 'settings' && $settingsTab === 'ads');
$inSales = $tab === 'users' || ($tab === 'premium' && $canPremiumPanel) || ($tab === 'moderate' && $modTab === 'premium');
$listsFiles = in_array($tab, ['files', 'myfiles'], true);
$scripts = array_keys(array_filter([
	'util' => true,
	'api' => true,
	'reauth' => true,
	'ui' => true,
	'captcha' => true,
	'file-icons' => true,
	'notifications' => true,
	'panel-dialogs' => true,
	'panel-lists' => true,
	'panel-notifications' => $tab === 'notifications' || ($tab === 'settings' && $settingsTab === 'notifications'),
	'panel-docs' => in_array($tab, ['settings', 'premium', 'myfiles'], true) || $inSales,
	'panel-account-tools' => $tab === 'myfiles' || $tab === 'user',
	'file-passwords' => $listsFiles,
	'panel-file-tools' => $listsFiles,
	'panel-filters' => $listsFiles,
	'panel-files' => $tab === 'files',
	'panel-myfiles' => $tab === 'myfiles',
	'panel-collections' => $listsFiles,
	'panel-file-options' => $listsFiles,
	'panel-bulk-options' => $listsFiles,
	'panel-trash' => $tab === 'trash' || ($tab === 'moderate' && $modTab === 'trash'),
	'panel-boxes' => $tab === 'boxes',
	'panel-users' => $tab === 'users',
	'panel-settings' => in_array($tab, ['files', 'user', 'settings'], true),
	'panel-languages' => $tab === 'user' || ($tab === 'settings' && $settingsTab === 'languages'),
	'panel-groups' => $tab === 'users' || ($tab === 'settings' && $settingsTab === 'groups'),
	'panel-moderation' => $tab === 'moderate' || $tab === 'users',
	'panel-chart' => $tab === 'dashboard' || $tab === 'myads' || ($inAds && $tab === 'moderate') || ($inSales && $tab !== 'users'),
	'panel-dashboard' => $tab === 'dashboard',
	'panel-my-premium' => $inSales || $tab === 'premium',
	'panel-premium' => $inSales,
	'panel-plans' => $tab === 'settings' && $settingsTab === 'premium',
	'panel-mail' => $tab === 'settings' && $settingsTab === 'email',
	'panel-settings-history' => $tab === 'settings' && $settingsTab === 'system',
	'panel-pages' => $tab === 'settings' && $settingsTab === 'site',
	'panel-icons' => $tab === 'settings' && $settingsTab === 'site',
	'panel-ads-common' => $inAds || $tab === 'myads',
	'panel-ads' => $inAds,
	'panel-myads' => $tab === 'myads',
	'order-status' => $tab === 'myads',
	'panel' => true,
	'panel-table-sort' => true,
	'panel-table-fit' => true,
	'panel-tabs' => true,
	'panel-events' => true,
]));
require_once __DIR__ . '/../src/includes/password_checklist.php';

?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<?= Theme::script(APP_URL) ?>
	<title><?= _h($tabName) ?> - <?= _h('panel.title') ?> - <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
	<link rel="stylesheet" href="<?= $appUrl . htmlspecialchars(IconPacks::stylesheet(), ENT_QUOTES) ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel-tables.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel-forms.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel-shell.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel-features.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel-premium.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/panel-ads-admin.css?v=<?= APP_VERSION ?>">
	<?php ?>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/notifications.css?v=<?= APP_VERSION ?>">
	<?php require __DIR__ . '/../src/includes/site_footer_assets.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php $i18nScope = $scripts; ?>
	<?php require_once __DIR__ . '/../src/includes/i18n_head.php'; ?>
</head>

<body data-lang-reload>

	<div class="container">
		<?php $backgroundStill = $withCommandPalette = true; ?>
		<?php require __DIR__ . '/../src/includes/header_ui.php'; ?>

		<?php require __DIR__ . '/../src/includes/panel/views.php'; ?>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>

	<div class="auth-modal" id="authModal">
		<div class="auth-box">
			<button class="auth-close" type="button" data-panel-action="close-auth" aria-label="<?= _h('common.close') ?>">
				<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2">
					<line x1="18" y1="6" x2="6" y2="18" />
					<line x1="6" y1="6" x2="18" y2="18" />
				</svg>
			</button>
			<div id="authUser" style="display: block;">
				<h3><?= _h('auth.logged_in') ?></h3>
				<div class="auth-user">
					<div class="auth-user-icon"><?= strtoupper(substr($currentUser['username'] ?? '?', 0, 1)) ?></div>
					<div class="auth-user-info">
						<div class="auth-user-name"><?= htmlspecialchars($currentUser['username'] ?? _h('auth.role_user')) ?></div>
						<div class="auth-user-role"><?= $isAdmin ? _h('auth.role_admin') : _h('auth.role_user') ?></div>
					</div>
				</div>
				<div class="user-stats-grid" id="userStats" style="display:none;">
					<div class="user-stat-card"><span><?= _h('auth.stat_files') ?></span><strong id="statFiles">0</strong></div>
					<div class="user-stat-card"><span><?= _h('auth.stat_size') ?></span><strong id="statSize">0</strong></div>
					<div class="user-stat-card"><span><?= _h('auth.stat_downloads') ?></span><strong id="statDownloads">0</strong></div>
				</div>
				<div class="auth-links">
					<a href="<?= $appUrl ?>/" class="auth-link">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
							<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
							<polyline points="9 22 9 12 15 12 15 22"></polyline>
						</svg>
						<?= _h('auth.home') ?>
					</a>
					<a href="<?= $appUrl ?>/panel.php?tab=myfiles" class="auth-link">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
							<path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z" />
						</svg>
						<?= _h('panel.title') ?>
					</a>
					<a href="#" class="auth-link danger" data-panel-action="logout">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
							<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
							<polyline points="16 17 21 12 16 7" />
							<line x1="21" y1="12" x2="9" y2="12" />
						</svg>
						<?= _h('auth.logout') ?>
					</a>
				</div>
			</div>
		</div>
	</div>

	<?php require __DIR__ . '/../src/includes/panel/modals.php'; ?>

	<?= PublicPage::data('panelBootstrap', [
		'appUrl' => $appUrl,
		'apiUrl' => $appUrl . '/api.php',
		'host' => (string) parse_url($appUrl, PHP_URL_HOST),
		'tab' => $tab,
		'modTab' => $modTab,
		'isAdmin' => (bool) $isAdmin,
		'isMod' => (bool) $isMod,
		'timeZone' => date_default_timezone_get(),
		'adsMaxBytes' => AdBanner::maxBytes(),
		'adsMaxLabel' => formatSize(AdBanner::maxBytes()),
		'inputLimits' => [
			'usernameMin' => InputLimits::usernameMin(),
			'usernameMax' => InputLimits::usernameMax(),
			'emailMax' => InputLimits::emailMax(),
			'passwordMin' => InputLimits::accountPasswordMin(),
			'passwordMax' => InputLimits::accountPasswordMax(),
		],
		'trashDays' => $isAdmin || $ownTrash ? FileQuarantine::retentionDays() : 0,
		'recentAuthLeft' => recentAuthenticationLeft(),
		'panelAuthLeft' => panelAuthorizationLeft($currentUser),
		'perms' => Permissions::forCurrentUser(),
		'pages' => $pages,
	]) ?>
	<?php foreach ($scripts as $script): ?>
		<script src="<?= $appUrl ?>/assets/js/<?= $script ?>.js?v=<?= APP_VERSION ?>"></script>
	<?php endforeach; ?>
</body>

</html>
