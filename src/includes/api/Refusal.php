<?php

final class ApiRefusal
{
	private const CHECKOUT_CODES = [
		'signed_out' => 'login',
		'csrf' => 'csrf',
		'rate_limited' => 'busy',
		'repeat' => 'repeat',
		'maintenance' => 'maintenance',
		'banned' => 'banned',
	];

	/**
	 * @param array<string, mixed> $extra
	 * @param array<string, string|int> $headers
	 * @param array<string, mixed>|null $route
	 */
	public static function send(int $status, string $message, array $extra = [], array $headers = [], ?array $route = null): never
	{
		foreach ($headers as $name => $value) {
			header($name . ': ' . $value);
		}
		$code = (string) ($extra['code'] ?? '');
		if (!empty($route['refusal_url'])) {
			header('Location: ' . rtrim(APP_URL, '/') . $route['refusal_url'] . (self::CHECKOUT_CODES[$code] ?? ''), true, 303);
			exit;
		}
		if (self::isPageVisit()) {
			self::showPage($status, $message, $code);
		}
		http_response_code($status);
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode(['success' => false, 'error' => $message] + $extra);
		exit;
	}

	public static function isPageVisit(): bool
	{
		$mode = (string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
		return $mode !== ''
			? $mode === 'navigate'
			: str_starts_with(ltrim((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'text/html');
	}

	public static function textFor(int $status): string
	{
		return __(match (true) {
			$status === 503 => 'api.unavailable',
			$status >= 500 => 'common.error',
			$status === 404 => 'api.not_found',
			$status === 403 => 'api.unauthorized',
			$status === 413 => 'api.request_too_large',
			default => 'api.invalid_request',
		});
	}

	private static function showPage(int $status, string $message, string $code): never
	{
		if ($code === 'maintenance') {
			MaintenanceMode::guardPage();
		}
		http_response_code($status);
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		$pageIcon = match (true) {
			$status === 401 => 'fa-user-lock',
			$status === 403 => 'fa-ban',
			$status === 404 => 'fa-magnifying-glass',
			$status === 429 => 'fa-hourglass-half',
			default => 'fa-triangle-exclamation',
		};
		$pageHeading = __(match (true) {
			$code === 'banned' => 'error.banned_heading',
			$status === 401 => 'error.sign_in_heading',
			$status === 404 => 'error.not_found_heading',
			$status === 429 => 'error.too_many_heading',
			default => 'error.refused_heading',
		});
		$pageTitle = $pageHeading;
		$pageMessage = $code === 'banned' ? __('error.banned_message') : $message;
		$pageLink = $status === 401
			? ['href' => APP_URL . '/?action=login', 'label' => __('nav.login'), 'icon' => 'fa-right-to-bracket']
			: ['href' => APP_URL . '/', 'label' => __('common.back_home'), 'icon' => 'fa-arrow-left'];
		require __DIR__ . '/../error_page.php';
		exit;
	}
}
