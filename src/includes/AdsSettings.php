<?php

require_once __DIR__ . '/PremiumSettings.php';

final class AdsSettings
{
	public const SETTINGS = [
		'ads_enabled' => '0',
		'ads_adsense_client' => '',
		'ads_adsense_auto' => '0',
		'ads_consent_mode' => 'off',
		'ads_track_impressions' => '1',
		'ads_track_clicks' => '1',
		'ads_txt_content' => '',
		'ads_csp_extra' => '',
		'ads_admin_preview' => '1',
		'ads_selling_enabled' => '0',
		'ads_warn_days' => '3',
		'ads_max_banner_kb' => '5120',
		'ads_zone_max' => '0',
		'ads_zones_disabled' => '',
		'ads_zone_dims' => '',
		'ads_contact' => '',
		'ads_grace_days' => '14',
		'ads_review_comp_days' => '3',
		'ads_max_drafts' => '5',
		'ads_draft_days' => '14',
	];

	public static function all(): array
	{
		$out = [];
		foreach (self::SETTINGS as $key => $default) {
			$out[$key] = (string) Database::getSetting($key, $default);
		}
		return $out;
	}

	public static function isEnabled(): bool
	{
		return Database::getSetting('ads_enabled', '0') === '1';
	}

	public static function sellingEnabled(): bool
	{
		return self::isEnabled() && Database::getSetting('ads_selling_enabled', '0') === '1';
	}

	public static function myAdsVisible(int $userId): bool
	{
		return Permissions::has('ads.buy') && (self::sellingEnabled() || AdRepository::ownsAny($userId));
	}

	public static function disabledZones(): array
	{
		return array_values(array_filter(array_map('trim',
			explode(',', (string) Database::getSetting('ads_zones_disabled', '')))));
	}

	public static function zoneCatalog(): array
	{
		$disabled = self::disabledZones();
		$out = [];
		foreach (AdRenderer::ZONES as $id => $meta) {
			[$w, $h] = AdRenderer::zoneDims($id);
			$out[] = [
				'id' => $id,
				'page' => $meta['page'],
				'pageLabel' => __(AdRenderer::PAGES[$meta['page']]),
				'label' => __($meta['label']),
				'dims' => $w ? $w . '×' . $h : '',
				'w' => $w,
				'h' => $h,
				'defaultW' => (int) $meta['w'],
				'defaultH' => (int) $meta['h'],
				'disabled' => in_array($id, $disabled, true),
			];
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{0: array<string, string>, 1: string, 2: string}
	 */
	public static function submitted(array $input): array
	{
		if (array_key_exists('ads_adsense_client', $input)) {
			$client = trim((string) $input['ads_adsense_client']);
			if ($client !== '' && !preg_match('/^ca-pub-\d{6,20}$/', $client)) {
				return [[], '', __('ads.err_adsense_client')];
			}
			$input['ads_adsense_client'] = $client;
		}
		if (array_key_exists('ads_csp_extra', $input)) {
			$input['ads_csp_extra'] = self::sanitizeCspExtra((string) $input['ads_csp_extra']);
		}
		if (array_key_exists('ads_consent_mode', $input)) {
			$input['ads_consent_mode'] = in_array($input['ads_consent_mode'], ['off', 'bar', 'google'], true)
				? $input['ads_consent_mode'] : 'off';
		}
		if (array_key_exists('ads_zone_dims', $input)) {
			$raw = json_decode((string) $input['ads_zone_dims'], true);
			$clean = [];
			foreach (is_array($raw) ? $raw : [] as $zone => $dims) {
				if (isset(AdRenderer::ZONES[$zone]) && is_array($dims)) {
					$w = max(100, min(2000, (int) ($dims[0] ?? 0)));
					$h = max(40, min(1200, (int) ($dims[1] ?? 0)));
					$clean[$zone] = [$w, $h];
				}
			}
			$input['ads_zone_dims'] = $clean ? json_encode($clean) : '';
		}
		if (array_key_exists('ads_zones_disabled', $input)) {
			$known = array_keys(AdRenderer::ZONES);
			$ids = array_filter(array_map('trim', explode(',', (string) $input['ads_zones_disabled'])));
			$input['ads_zones_disabled'] = implode(',', array_values(array_intersect($ids, $known)));
		}

		return [...PremiumSettings::submitted('ads', self::SETTINGS, $input), ''];
	}

	public static function sanitizeCspExtra(string $raw): string
	{
		$kept = [];
		foreach (preg_split('/\s+/', trim($raw)) ?: [] as $token) {
			if ($token !== '' && preg_match('~^https://[a-z0-9*][a-z0-9.*-]*(:\d{1,5})?$~i', $token)) {
				$kept[] = $token;
			}
		}
		return implode(' ', array_unique($kept));
	}

	public static function zoneHasRoom(string $zone, int $excludeId = 0): bool
	{
		$cap = (int) Database::getSetting('ads_zone_max', 0);
		return $cap <= 0 || AdRepository::activeCountInZone($zone, $excludeId) < $cap;
	}
}
