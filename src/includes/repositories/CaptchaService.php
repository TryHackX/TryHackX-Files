<?php

final class CaptchaService
{
	public const PROVIDER_RECAPTCHA_V2 = 'recaptcha_v2';
	public const PROVIDER_RECAPTCHA_V3 = 'recaptcha_v3';
	public const PROVIDER_TURNSTILE = 'turnstile';
	public const PROVIDER_HCAPTCHA = 'hcaptcha';

	public const DEFAULT_PROVIDER = self::PROVIDER_RECAPTCHA_V2;

	private const PROVIDERS = [
		self::PROVIDER_RECAPTCHA_V2 => [
			'verify' => 'https://www.google.com/recaptcha/api/siteverify',
			'site' => 'recaptcha_site_key',
			'secret' => 'recaptcha_secret_key',
			'origins' => ['https://www.google.com', 'https://www.gstatic.com'],
		],
		self::PROVIDER_RECAPTCHA_V3 => [
			'verify' => 'https://www.google.com/recaptcha/api/siteverify',
			'site' => 'recaptcha_v3_site_key',
			'secret' => 'recaptcha_v3_secret_key',
			'origins' => ['https://www.google.com', 'https://www.gstatic.com'],
		],
		self::PROVIDER_TURNSTILE => [
			'verify' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			'site' => 'turnstile_site_key',
			'secret' => 'turnstile_secret_key',
			'origins' => ['https://challenges.cloudflare.com'],
		],
		self::PROVIDER_HCAPTCHA => [
			'verify' => 'https://api.hcaptcha.com/siteverify',
			'site' => 'hcaptcha_site_key',
			'secret' => 'hcaptcha_secret_key',
			'origins' => ['https://js.hcaptcha.com', 'https://newassets.hcaptcha.com', 'https://hcaptcha.com'],
		],
	];

	/** @return list<string> */
	public static function providers(): array
	{
		return array_keys(self::PROVIDERS);
	}

	public static function provider(): string
	{
		$stored = (string) Database::getSetting('captcha_provider', self::DEFAULT_PROVIDER);
		return isset(self::PROVIDERS[$stored]) ? $stored : self::DEFAULT_PROVIDER;
	}

	public static function normaliseProvider(?string $candidate): string
	{
		$candidate = trim((string) $candidate);
		return isset(self::PROVIDERS[$candidate]) ? $candidate : self::DEFAULT_PROVIDER;
	}

	public static function siteKeySetting(?string $provider = null): string
	{
		return self::PROVIDERS[self::normaliseProvider($provider ?? self::provider())]['site'];
	}

	public static function secretKeySetting(?string $provider = null): string
	{
		return self::PROVIDERS[self::normaliseProvider($provider ?? self::provider())]['secret'];
	}

	public static function siteKey(?string $provider = null): string
	{
		return trim((string) Database::getSetting(self::siteKeySetting($provider), ''));
	}

	/** @return array{enabled: bool, captcha_provider: string, recaptcha_site_key: string, lifetime: int} */
	public static function browserConfig(): array
	{
		$enabled = self::isEnabled();
		return [
			'enabled' => $enabled,
			'captcha_provider' => self::provider(),
			'recaptcha_site_key' => $enabled ? self::siteKey() : '',
			'lifetime' => max(1, (int) Database::getSetting('recaptcha_token_lifetime', 120)),
		];
	}

	public static function secretKey(?string $provider = null): string
	{
		return trim((string) Database::getSecretSetting(self::secretKeySetting($provider), ''));
	}

	/** @return list<string> */
	public static function cspOrigins(?array $settings = null): array
	{
		$enabled = $settings === null
			? (string) Database::getSetting('recaptcha_enabled', '0')
			: (string) ($settings['recaptcha_enabled'] ?? '0');
		if ($enabled !== '1') {
			return [];
		}
		$provider = $settings === null
			? self::provider()
			: self::normaliseProvider((string) ($settings['captcha_provider'] ?? self::DEFAULT_PROVIDER));

		return self::PROVIDERS[$provider]['origins'];
	}

	public static function verify(string $response, string $ip): bool
	{
		$provider = self::provider();
		$secretKey = self::secretKey($provider);
		if ($secretKey === '') {
			return (string) Database::getSetting('recaptcha_enabled', '0') !== '1';
		}
		if ($response === '') {
			return false;
		}

		$json = self::postToVerifier(self::verifyUrl($provider), [
			'secret' => $secretKey,
			'response' => $response,
			'remoteip' => $ip,
		]);
		if ($json === null) {
			return false;
		}

		if (($json['success'] ?? false) !== true) {
			$codes = is_array($json['error-codes'] ?? null)
				? implode(',', array_map('strval', $json['error-codes']))
				: 'invalid-response';
			error_log('Captcha rejected (' . $provider . '): ' . substr($codes, 0, 200));
			return false;
		}

		return self::checkHostname($json, $provider)
			&& self::checkScore($json, $provider)
			&& self::checkAction($json, $provider);
	}

	private static function verifyUrl(string $provider): string
	{
		if (getenv('FH_TEST_MODE') === '1') {
			$testHost = (string) getenv('TEST_CAPTCHA_HOST');
			if (preg_match('#\Ahttp://127\.0\.0\.1:\d+\z#D', $testHost) === 1) {
				return $testHost . '/siteverify';
			}
		}
		return self::PROVIDERS[$provider]['verify'];
	}

	public static function isEnabled(): bool
	{
		$enabled = (string) Database::getSetting('recaptcha_enabled', '0');
		if ($enabled !== '1') {
			return false;
		}
		$provider = self::provider();

		return self::siteKey($provider) !== '' && self::secretKey($provider) !== '';
	}

	public static function missesKeys(): bool
	{
		return (string) Database::getSetting('recaptcha_enabled', '0') === '1' && !self::isEnabled();
	}

	/**
	 * @param array<string, string> $fields
	 * @return array<string, mixed>|null
	 */
	private static function postToVerifier(string $url, array $fields): ?array
	{
		$data = http_build_query($fields);

		for ($attempt = 1; $attempt <= 2; $attempt++) {
			$ch = curl_init($url);
			if ($ch === false) {
				return null;
			}
			curl_setopt_array($ch, [
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => $data,
				CURLOPT_TIMEOUT => 8,
				CURLOPT_CONNECTTIMEOUT => 5,
			]);
			$result = curl_exec($ch);
			$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$transportError = curl_error($ch);
			unset($ch);

			if ($result === false || $httpCode !== 200) {
				if ($attempt === 1) {
					continue;
				}
				error_log('Captcha verification failed: connection error'
					. ($transportError !== '' ? ' (' . substr($transportError, 0, 120) . ')' : '')
					. ' HTTP ' . $httpCode);
				return null;
			}

			$json = json_decode((string) $result, true);
			if (!is_array($json)) {
				error_log('Captcha verification failed: malformed response');
				return null;
			}
			return $json;
		}

		return null;
	}

	/** @param array<string, mixed> $json */
	private static function checkHostname(array $json, string $provider): bool
	{
		$expectedHost = strtolower(trim((string) Database::getSetting(
			'recaptcha_expected_hostname',
			(string) (parse_url(filehostUrl(), PHP_URL_HOST) ?: '')
		)));
		if ($expectedHost === '' || !isset($json['hostname'])) {
			return true;
		}
		$returnedHost = strtolower(trim((string) $json['hostname']));
		if ($returnedHost === '' || hash_equals($expectedHost, $returnedHost)) {
			return true;
		}
		error_log('Captcha rejected (' . $provider . '): hostname mismatch');

		return false;
	}

	/** @param array<string, mixed> $json */
	private static function checkScore(array $json, string $provider): bool
	{
		if ($provider !== self::PROVIDER_RECAPTCHA_V3 || !isset($json['score'])) {
			return true;
		}
		$minimum = max(0.0, min(1.0, (float) Database::getSetting('recaptcha_min_score', '0.5')));
		if ((float) $json['score'] >= $minimum) {
			return true;
		}
		error_log('Captcha rejected (' . $provider . '): score '
			. (float) $json['score'] . ' below threshold ' . $minimum);

		return false;
	}

	/** @param array<string, mixed> $json */
	private static function checkAction(array $json, string $provider): bool
	{
		if ($provider !== self::PROVIDER_RECAPTCHA_V3 && $provider !== self::PROVIDER_TURNSTILE) {
			return true;
		}
		$expectedAction = trim((string) Database::getSetting('recaptcha_expected_action', ''));
		if ($expectedAction === '') {
			return true;
		}
		if (hash_equals($expectedAction, (string) ($json['action'] ?? ''))) {
			return true;
		}
		error_log('Captcha rejected (' . $provider . '): action mismatch');

		return false;
	}
}
