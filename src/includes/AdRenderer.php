<?php

require_once __DIR__ . '/AdsSettings.php';
require_once __DIR__ . '/AdEvents.php';

final class AdRenderer
{
	public const ZONES = [
		'home_top'          => ['page' => 'home',       'label' => 'ads.zone.home_top',          'w' => 960, 'h' => 120],
		'home_below_hero'   => ['page' => 'home',       'label' => 'ads.zone.home_below_hero',   'w' => 960, 'h' => 200],
		'home_bottom'       => ['page' => 'home',       'label' => 'ads.zone.home_bottom',       'w' => 960, 'h' => 120],
		'download_top'      => ['page' => 'download',   'label' => 'ads.zone.download_top',      'w' => 960, 'h' => 120],
		'download_bottom'   => ['page' => 'download',   'label' => 'ads.zone.download_bottom',   'w' => 960, 'h' => 120],
		'collection_top'    => ['page' => 'collection', 'label' => 'ads.zone.collection_top',    'w' => 960, 'h' => 120],
		'collection_bottom' => ['page' => 'collection', 'label' => 'ads.zone.collection_bottom', 'w' => 960, 'h' => 120],
		'premium_top'       => ['page' => 'premium',    'label' => 'ads.zone.premium_top',       'w' => 960, 'h' => 120],
		'premium_bottom'    => ['page' => 'premium',    'label' => 'ads.zone.premium_bottom',    'w' => 960, 'h' => 120],
	];

	/** @return array{0: int, 1: int} */
	public static function zoneDims(string $zone): array
	{
		$spec = self::ZONES[$zone] ?? null;
		if (!$spec) {
			return [0, 0];
		}
		static $overrides = null;
		if ($overrides === null) {
			$raw = json_decode((string) Database::getSetting('ads_zone_dims', ''), true);
			$overrides = is_array($raw) ? $raw : [];
		}
		$o = $overrides[$zone] ?? null;
		if (is_array($o) && (int) ($o[0] ?? 0) >= 100 && (int) ($o[1] ?? 0) >= 40) {
			return [(int) $o[0], (int) $o[1]];
		}
		return [(int) $spec['w'], (int) $spec['h']];
	}

	public const PAGES = [
		'home'       => 'ads.page.home',
		'download'   => 'ads.page.download',
		'collection' => 'ads.page.collection',
		'premium'    => 'ads.page.premium',
	];

	private static array $rendered = [];

	private static bool $adsenseNeeded = false;

	private static bool $pageHasAds = false;

	public static function zone(string $zone): string
	{
		if (!AdsSettings::isEnabled() || !isset(self::ZONES[$zone])) {
			return '';
		}
		if (in_array($zone, AdsSettings::disabledZones(), true)) {
			return '';
		}
		if (self::viewerExempt()) {
			return self::adminPlaceholder($zone);
		}
		$ad = AdRepository::pickForZone($zone);
		if (!$ad) {
			return '';
		}
		$html = self::render($ad, $zone);
		if ($html !== '') {
			self::$rendered[] = (int) $ad['id'];
		}
		return $html;
	}

	public static function styles(): string
	{
		if (!AdsSettings::isEnabled()) {
			return '';
		}
		if (self::viewerExempt() && Database::getSetting('ads_admin_preview', '1') !== '1') {
			return '';
		}
		self::$pageHasAds = true;
		return '<link rel="stylesheet" href="' . htmlspecialchars(APP_URL)
			. '/assets/css/ads.css?v=' . APP_VERSION . '">' . "\n";
	}

	public static function scripts(): string
	{
		if (!AdsSettings::isEnabled() || self::viewerExempt()) {
			return '';
		}
		$out = '';
		$client = trim((string) Database::getSetting('ads_adsense_client', ''));
		$auto = Database::getSetting('ads_adsense_auto', '0') === '1';
		$src = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' . rawurlencode($client);
		$needed = $client !== '' && (self::$adsenseNeeded || $auto);
		if (self::asksForConsent()) {
			$out .= self::consentGate($needed ? $src : '');
		}
		if ($needed) {
			if (!self::asksForConsent()) {
				$out .= '<script async src="' . htmlspecialchars($src) . '" crossorigin="anonymous"></script>' . "\n";
			}
			$out .= '<script src="' . htmlspecialchars(APP_URL)
				. '/assets/js/adsense-slots.js?v=' . APP_VERSION . '" defer></script>' . "\n";
		}
		if (self::$rendered !== [] && Database::getSetting('ads_track_impressions', '1') === '1') {
			$out .= '<script src="' . htmlspecialchars(APP_URL)
				. '/assets/js/ads.js?v=' . APP_VERSION . '" defer></script>' . "\n";
		}
		return $out;
	}

	public static function asksForConsent(): bool
	{
		return self::$pageHasAds && !self::viewerExempt()
			&& trim((string) Database::getSetting('ads_adsense_client', '')) !== ''
			&& Database::getSetting('ads_consent_mode', 'off') === 'bar';
	}

	private static function consentGate(string $loaderSrc): string
	{
		$bar = '<div class="ads-consent" id="fhAdsConsent" hidden role="region" aria-live="polite" data-loader-src="'
			. htmlspecialchars($loaderSrc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" aria-label="'
			. _h('ads.consent.title') . '">'
			. '<span class="ads-consent-text">' . _h('ads.consent.text') . '</span>'
			. '<span class="ads-consent-actions">'
			. '<button type="button" class="btn btn-sm" id="fhAdsConsentDecline">' . _h('ads.consent.decline') . '</button>'
			. '<button type="button" class="btn btn-sm btn-primary" id="fhAdsConsentAccept">' . _h('ads.consent.accept') . '</button>'
			. '</span></div>' . "\n";
		return $bar . '<script src="' . htmlspecialchars(APP_URL)
			. '/assets/js/ads-consent.js?v=' . APP_VERSION . '" defer></script>' . "\n";
	}

	private static function viewerExempt(): bool
	{
		return !empty($_SESSION['user_id']) && Permissions::has('ads.exempt');
	}

	private static function adminPlaceholder(string $zone): string
	{
		if (empty($_SESSION['is_admin']) || Database::getSetting('ads_admin_preview', '1') !== '1') {
			return '';
		}
		return '<div class="ad-slot ad-slot--placeholder">'
			. '<span>' . _h('ads.preview_prefix') . ' ' . _h(self::ZONES[$zone]['label']) . '</span>'
			. '</div>' . "\n";
	}

	private static function render(array $ad, string $zone): string
	{
		$id = (int) $ad['id'];
		$label = '<span class="ad-slot-label">' . _h('ads.label') . '</span>';
		$impressionToken = AdEvents::issue($id, 'impression');
		$trackingAttrs = ' role="complementary" aria-label="' . _h('ads.label') . '" data-ad-id="' . $id . '" data-ad-impression="'
			. htmlspecialchars($impressionToken) . '"';

		switch ($ad['type']) {
			case 'image':
				$src = !empty($ad['image_path'])
					? AdBanner::url($ad)
					: (string) $ad['image_url'];
				if ($src === '') {
					return '';
				}
				[$width, $height] = AdBanner::dimensions($ad) ?? self::zoneDims($zone);
				$alt = trim((string) $ad['alt_text']);
				$img = '<img src="' . htmlspecialchars($src) . '" alt="' . htmlspecialchars($alt)
					. '" width="' . $width . '" height="' . $height . '"'
					. (str_ends_with($zone, '_bottom') ? ' loading="lazy"' : '') . '>';
				$target = trim((string) $ad['target_url']);
				$host = (string) parse_url($target, PHP_URL_HOST);
				$body = $target !== ''
					? '<a href="' . htmlspecialchars(APP_URL) . '/api.php?action=ad_click&id=' . $id
						. '&et=' . rawurlencode(AdEvents::issue($id, 'click'))
						. '" target="_blank" rel="nofollow noopener sponsored"'
						. ($alt === '' ? ' aria-label="' . _h('ads.link_to', ['host' => $host]) . '"' : '') . '>' . $img . '</a>'
					: $img;
				return '<div class="ad-slot ad-slot--image"' . $trackingAttrs . '>' . $label . $body . '</div>' . "\n";

			case 'html':
				if (trim((string) $ad['html']) === '') {
					return '';
				}
				return '<div class="ad-slot ad-slot--html"' . $trackingAttrs . '>'
					. $label . $ad['html'] . '</div>' . "\n";

			case 'adsense':
				$client = trim((string) Database::getSetting('ads_adsense_client', ''));
				$slot = trim((string) $ad['adsense_slot']);
				if ($client === '' || $slot === '') {
					return '';
				}
				self::$adsenseNeeded = true;
				return '<div class="ad-slot ad-slot--adsense"' . $trackingAttrs . '>' . $label
					. '<ins class="adsbygoogle" style="display:block" data-ad-client="' . htmlspecialchars($client)
					. '" data-ad-slot="' . htmlspecialchars($slot)
					. '" data-ad-format="auto" data-full-width-responsive="true"></ins>'
					. '</div>' . "\n";
		}
		return '';
	}
}
