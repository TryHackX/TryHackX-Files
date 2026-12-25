<?php

final class IpBan
{
	public static function current(): ?array
	{
		$ban = BanRepository::details('ip', getClientIP());
		if ($ban === null) {
			return null;
		}
		$user = getCurrentUser();
		return $user && !empty($user['is_admin']) ? null : $ban;
	}

	public static function message(array $ban): string
	{
		$message = !empty($ban['expires_at'])
			? __('api.ip_banned_until', ['until' => Clock::moment((int) $ban['expires_at'])])
			: __('api.ip_banned');
		return (string) $ban['reason'] !== ''
			? $message . ' ' . __('api.ip_banned_reason', ['reason' => $ban['reason']])
			: $message;
	}

	public static function guardPage(): void
	{
		$ban = self::current();
		if ($ban === null) {
			return;
		}
		http_response_code(403);
		header('Cache-Control: no-store');
		$pageTitle = __('error.denied_title');
		$pageIcon = 'fa-ban';
		$pageHeading = __('error.banned_heading');
		$pageMessage = __('error.banned_message');
		$pageMeta = [
			__('error.ban_reason') => $ban['reason'] ?: __('error.ban_reason_none'),
			__('error.ban_expires') => $ban['expires_at'] ? Clock::moment($ban['expires_at']) : __('error.ban_never'),
		];
		require __DIR__ . '/error_page.php';
		exit;
	}
}
