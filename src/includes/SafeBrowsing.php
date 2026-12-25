<?php

require_once __DIR__ . '/repositories/ProviderHttp.php';

final class SafeBrowsing
{
	private const API = 'https://safebrowsing.googleapis.com/v5/urls:search';
	private const EVERY = 86400;
	private const AGAIN = 3600;
	private const KNOWN = ['MALWARE', 'SOCIAL_ENGINEERING', 'UNWANTED_SOFTWARE', 'POTENTIALLY_HARMFUL_APPLICATION'];

	public static function active(): bool
	{
		return Database::getSetting('safe_browsing_enabled', '1') === '1'
			&& (string) Database::getSecretSetting('safe_browsing_key', '') !== '';
	}

	/** @return array{checked_at: int, threats: list<string>, error: string} */
	public static function state(): array
	{
		$stored = json_decode((string) Database::getSetting('safe_browsing_state', ''), true) ?: [];
		return [
			'checked_at' => (int) ($stored['checked_at'] ?? 0),
			'threats' => array_values(array_map('strval', (array) ($stored['threats'] ?? []))),
			'error' => (string) ($stored['error'] ?? ''),
		];
	}

	/** @param list<string> $threats */
	public static function names(array $threats): array
	{
		return array_values(array_unique(array_map(
			static fn(string $threat): string => 'panel.health.threat_' . (in_array($threat, self::KNOWN, true) ? strtolower($threat) : 'other'),
			$threats
		)));
	}

	public static function sweep(?int $now = null): string
	{
		$now ??= time();
		$before = self::state();
		if (!self::active()) {
			if ($before['checked_at'] > 0) {
				Database::setSetting('safe_browsing_state', '');
			}
			return 'switched off';
		}
		$calm = $before['threats'] === [] && $before['error'] === '';
		if ($now - $before['checked_at'] < ($calm ? self::EVERY : self::AGAIN)) {
			return 'not due';
		}
		[$threats, $error] = self::ask();
		$threats ??= $before['threats'];
		Database::setSetting('safe_browsing_state', (string) json_encode(['checked_at' => $now, 'threats' => $threats, 'error' => $error]));
		if (($threats === []) !== ($before['threats'] === [])) {
			Notifications::tellStaff('system.flagged', [
				'data' => $threats === [] ? ['variant' => 'cleared'] : ['threats' => ['texts' => self::names($threats)]],
				'link' => filehostUrl('/panel.php?tab=dashboard'),
			]);
		}
		return $error !== '' ? 'no answer, ' . $error : 'threats=' . count($threats);
	}

	/** @return array{0: list<string>|null, 1: string} */
	private static function ask(): array
	{
		$answer = ProviderHttp::send(
			self::API . '?' . http_build_query([
				'urls' => filehostUrl('/'),
				'alt' => 'json',
				'key' => (string) Database::getSecretSetting('safe_browsing_key', ''),
			]),
			'GET',
			null,
			['Accept: application/json']
		);
		$body = json_decode($answer['body'], true);
		if ($answer['status'] !== 200 || !is_array($body)) {
			$reason = is_array($body) ? (string) ($body['error']['message'] ?? '') : $answer['error'];
			return [null, mb_substr($reason !== '' ? $reason : 'HTTP ' . $answer['status'], 0, 300)];
		}
		$types = array_merge([], ...array_column((array) ($body['threats'] ?? []), 'threatTypes'));
		return [array_values(array_unique(array_filter($types, 'is_string'))), ''];
	}
}
