<?php

final class PreviewAddress
{
	private const VALID_SECONDS = 21600;

	private static function key(): string
	{
		return (string) Database::getSetting('preview_key', '');
	}

	public static function on(): bool
	{
		return Database::getSetting('previews_by_server', '1') === '1' && self::key() !== '';
	}

	public static function isMedia(string $mime): bool
	{
		return str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/');
	}

	public static function of(string $fileId, string $mime, string $mode, int $userId, string $ip, string $passwordHash, ?int $until = null): string
	{
		$fields = [
			'id' => $fileId,
			'until' => $until ?? (intdiv(time(), self::VALID_SECONDS) + 2) * self::VALID_SECONDS,
			'mode' => $mode,
			'user' => $userId,
			'type' => $mime,
		];
		$signed = [...array_map('strval', array_values($fields)), filehostThrottleKey($ip), $passwordHash];
		$fields['sign'] = hash_hmac('sha256', implode('|', $signed), self::key());
		return APP_URL . '/api/preview?' . http_build_query($fields);
	}
}
