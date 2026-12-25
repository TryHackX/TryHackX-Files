<?php

final class UploadServer
{
	private const ADDRESS = 'http://127.0.0.1:8001';

	private static function address(): string
	{
		return getenv('FH_TEST_MODE') === '1' ? (string) getenv('TEST_UPLOAD_SERVER') : self::ADDRESS;
	}

	/** @return array{status: int, body: array<string, mixed>|null} */
	public static function get(string $path, int $timeoutMs = 1000, int $connectMs = 200): array
	{
		if (!function_exists('curl_init')) {
			return ['status' => 0, 'body' => null];
		}
		$request = curl_init(self::address() . $path);
		curl_setopt_array($request, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT_MS => $timeoutMs,
			CURLOPT_CONNECTTIMEOUT_MS => min($connectMs, $timeoutMs),
			CURLOPT_NOPROXY => '*',
		]);
		$answer = curl_exec($request);
		$body = is_string($answer) ? json_decode($answer, true) : null;
		return [
			'status' => $answer === false ? 0 : (int) curl_getinfo($request, CURLINFO_HTTP_CODE),
			'body' => is_array($body) ? $body : null,
		];
	}

	/** @param array{status: int, body: array<string, mixed>|null}|null $ready */
	public static function storageProblem(?array $ready = null): string
	{
		$ready ??= self::get('/ready', 1000);
		if ($ready['status'] === 0) {
			return __('panel.set.server_silent');
		}
		$used = (string) ($ready['body']['uploads_dir'] ?? '');
		if ($ready['status'] === 200 && filehostRealPath($used) !== filehostRealPath(UPLOADS_DIR)) {
			return __('panel.set.server_elsewhere', ['path' => $used]);
		}
		if ($ready['status'] === 200) {
			return '';
		}
		$storage = $ready['body']['storage'] ?? [];
		return trim(implode(' ', array_filter([
			(string) ($storage['path'] ?? ''),
			(string) ($storage['reason'] ?? $ready['body']['detail'] ?? 'HTTP ' . $ready['status']) . '.',
			(string) ($storage['hint'] ?? ''),
		])));
	}

	public static function reload(): bool
	{
		return self::get('/reload', 3000)['status'] === 200;
	}
}
