<?php

final class MaintenanceMode
{
	public const OPEN_API_ACTIONS = [
		'user_login',
		'user_2fa_login',
		'user_logout',
		'session',
		'config',
		'health',
		'payu_notify',
		'p24_notify',
		'p24_refund_notify',
		'premium_activate',
	];

	public static function active(): bool
	{
		return Database::getSetting('maintenance_mode', '0') === '1';
	}

	public static function message(): string
	{
		$custom = trim((string) Database::getSetting('maintenance_message', ''));
		return $custom !== '' ? $custom : __('error.maintenance_message');
	}

	public static function guardPage(): void
	{
		if (!self::active()) {
			return;
		}
		$user = getCurrentUser();
		if ($user && !empty($user['is_admin'])) {
			return;
		}

		http_response_code(503);
		header('Cache-Control: no-store');
		header('Retry-After: 600');
		$appUrl = APP_URL;
		$currentUser = $user ? [
			'id' => (int) $user['id'],
			'username' => (string) ($user['username'] ?? ''),
			'is_admin' => false,
		] : null;
		$i18nScope = 'public';
		$pageTitle = __('error.maintenance_title');
		$pageIcon = 'fa-screwdriver-wrench';
		$pageHeading = __('error.maintenance_heading');
		$pageMessage = self::message();
		$pageSignIn = ($_GET['action'] ?? '') === 'login';
		$pageLink = $pageSignIn ? null : [
			'href' => APP_URL . '/?action=login',
			'label' => __('error.admin_sign_in'),
			'icon' => 'fa-right-to-bracket',
		];
		$authModalMaintenance = true;
		require __DIR__ . '/error_page.php';
		exit;
	}
}
