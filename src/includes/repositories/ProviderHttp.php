<?php

final class ProviderHttp
{
	private const CONNECT_TIMEOUT = 5;
	private const TIMEOUT = 15;

	private static ?Closure $transport = null;

	public static function setTransport(?Closure $transport): void
	{
		self::$transport = $transport;
	}

	/**
	 * @param list<string> $headers
	 * @return array{status: int, body: string, error: string}
	 */
	public static function send(string $url, string $method, ?string $body, array $headers, bool $follow = false): array
	{
		if (self::$transport !== null) {
			$answer = (self::$transport)($url, $method, (string) $body, $headers);
			$status = (int) ($answer['status'] ?? 0);
			return ['status' => $status, 'body' => (string) ($answer['body'] ?? ''), 'error' => $status === 0 ? 'no response' : ''];
		}
		$hasBody = $method !== 'GET';
		if (function_exists('curl_init')) {
			$ch = curl_init($url);
			if ($hasBody) {
				curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
			}
			curl_setopt_array($ch, [
				CURLOPT_CUSTOMREQUEST => $method,
				CURLOPT_HTTPHEADER => $headers,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => $follow,
				CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
				CURLOPT_TIMEOUT => self::TIMEOUT,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
			]);
			$out = curl_exec($ch);
			return [
				'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
				'body' => is_string($out) ? $out : '',
				'error' => $out === false ? curl_error($ch) : '',
			];
		}

		$ctx = stream_context_create(['http' => [
			'method' => $method,
			'header' => implode("\r\n", $headers),
			'timeout' => self::TIMEOUT,
			'follow_location' => $follow ? 1 : 0,
			'ignore_errors' => true,
		] + ($hasBody ? ['content' => (string) $body] : [])]);
		$http_response_header = [];
		$out = @file_get_contents($url, false, $ctx);
		$lines = function_exists('http_get_last_response_headers')
			? (http_get_last_response_headers() ?? [])
			: $http_response_header;
		$status = 0;
		foreach ($lines as $line) {
			if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
				$status = (int) $m[1];
			}
		}
		return [
			'status' => $status,
			'body' => is_string($out) ? $out : '',
			'error' => $out === false ? 'no response' : '',
		];
	}
}
