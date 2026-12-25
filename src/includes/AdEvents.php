<?php

final class AdEvents
{
	public const IMPRESSION_TTL = 1800;
	public const CLICK_TTL = 60;
	private const TOKEN_TTL = 900;
	private const TOKEN_LIMIT = 100;

	private const BOT_UA = '/bot|crawl|spider|slurp|preview|headless|lighthouse|pingdom|uptime|monitor|scan'
		. '|curl|wget|python|httpclient|okhttp|libwww|scrapy|phantomjs|selenium|playwright|puppeteer/i';

	public static function isLikelyBot(): bool
	{
		$ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
		return $ua === '' || preg_match(self::BOT_UA, $ua) === 1;
	}

	public static function issue(int $adId, string $event): string
	{
		if ($adId < 1 || !in_array($event, ['impression', 'click'], true)) {
			return '';
		}
		$now = time();
		$tokens = is_array($_SESSION['ad_event_tokens'] ?? null)
			? $_SESSION['ad_event_tokens']
			: [];
		foreach ($tokens as $hash => $entry) {
			if (!is_array($entry) || (int) ($entry['expires_at'] ?? 0) < $now) {
				unset($tokens[$hash]);
			}
		}
		while (count($tokens) >= self::TOKEN_LIMIT) {
			array_shift($tokens);
		}
		$token = bin2hex(random_bytes(24));
		$tokens[hash('sha256', $token)] = [
			'ad_id' => $adId,
			'event' => $event,
			'expires_at' => $now + self::TOKEN_TTL,
		];
		$_SESSION['ad_event_tokens'] = $tokens;
		return $token;
	}

	public static function consume(string $token, int $adId, string $event): int
	{
		if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
			return 0;
		}
		$tokens = is_array($_SESSION['ad_event_tokens'] ?? null)
			? $_SESSION['ad_event_tokens']
			: [];
		$key = hash('sha256', $token);
		$entry = $tokens[$key] ?? null;
		if (
			!is_array($entry)
			|| (int) ($entry['expires_at'] ?? 0) < time()
			|| (int) ($entry['ad_id'] ?? 0) !== $adId
			|| (string) ($entry['event'] ?? '') !== $event
		) {
			unset($tokens[$key]);
			$_SESSION['ad_event_tokens'] = $tokens;
			return 0;
		}
		if ($event === 'click') {
			$replay = !empty($entry['consumed']);
			$entry['consumed'] = true;
			$tokens[$key] = $entry;
			$_SESSION['ad_event_tokens'] = $tokens;
			return $replay ? 2 : 1;
		}
		unset($tokens[$key]);
		$_SESSION['ad_event_tokens'] = $tokens;
		return 1;
	}
}
