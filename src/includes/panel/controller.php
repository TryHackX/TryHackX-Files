<?php

/**
 * @var array<string, mixed> $currentUser
 * @var bool $isAdmin
 * @var string $appUrl
 * @var string $error
 */
if (!defined('APP_ROOT')) {
	exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['action'])) {
	return;
}

if (!csrfValidate()) {
	$error = __('api.csrf');
	return;
}

$action = $_POST['action'];

if (!$isAdmin) {
	return;
}

// These forms can send every password-reset letter somewhere else, so the password is asked for.
if (in_array($action, ['save_settings', 'save_cron'], true) && !hasRecentAuthentication()) {
	http_response_code(403);
	$reauthUsername = (string) ($currentUser['username'] ?? '');
	$reauthNotice = __('panel.reauth.settings_msg');
	require APP_ROOT . '/includes/panel_reauth_page.php';
	exit;
}

require_once APP_ROOT . '/includes/SettingsSaver.php';

$group = match ($action) {
	'save_settings' => (string) ($_POST['setting_group'] ?? 'general'),
	'save_cron' => 'cron',
	'save_notification_timing' => 'notifications',
	default => null,
};
if ($group !== null) {
	$tab = 'settings';
	if ($action === 'save_settings' && !in_array($group, ['general', 'site', 'storage', 'security', 'email'], true)) {
		$error = __('api.invalid_request');
		return;
	}
	if ($action === 'save_settings' && !isset($_POST['settings_state'])) {
		$error = __('panel.ctl.form_older');
		return;
	}
	$saved = SettingsSaver::save($group, $_POST);
	if ($saved->error !== '') {
		$error = $saved->error;
		$settingsDraft = $saved->draft;
		$state = (string) ($_POST['settings_state'] ?? '');
		if (!$saved->overtaken && preg_match('/\A[a-f0-9]{64}\z/', $state)) {
			$settingsState = $state;
		}
		return;
	}
	$_SESSION['panel_notice'] = ['success' => $saved->message, 'error' => $saved->warning];
	$subTab = is_string($_GET['stab'] ?? null) && preg_match('/\A[a-z]{1,32}\z/', $_GET['stab']) ? $_GET['stab'] : 'general';
	header('Location: ' . $appUrl . '/panel.php?tab=settings&stab=' . $subTab, true, 303);
	exit;
}
