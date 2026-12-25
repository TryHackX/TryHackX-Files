<?php

require_once __DIR__ . '/../AdsSettings.php';
require_once __DIR__ . '/../AdEvents.php';

final class AdsPublicController
{
	private static function isPubliclyActiveAd(array $ad): bool
	{
		$now = time();
		return AdsSettings::isEnabled()
			&& ($ad['status'] ?? '') === 'active'
			&& empty($ad['self_paused'])
			&& (empty($ad['starts_at']) || (int) $ad['starts_at'] <= $now)
			&& (empty($ad['ends_at']) || (int) $ad['ends_at'] > $now);
	}

	public static function handleAdBanner()
	{
		$ad = AdRepository::get((int) ($_GET['id'] ?? 0));
		if (!$ad || empty($ad['image_path'])) {
			http_response_code(404);
			exit;
		}
		$isPublic = self::isPubliclyActiveAd($ad)
			&& AdBanner::signatureValid($ad, (string) ($_GET['sig'] ?? ''));
		$sessionUserId = (int) ($_SESSION['user_id'] ?? 0);
		$canPreview = $sessionUserId > 0
			&& ((int) ($ad['owner_id'] ?? 0) === $sessionUserId
				|| Permissions::has('ads.manage')
				|| (Permissions::has('ads.approve') && ($ad['status'] ?? '') !== 'draft'));
		if (!$isPublic && !$canPreview) {
			http_response_code(404);
			exit;
		}
		$file = AdBanner::dir() . '/' . $ad['image_path'];
		if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|gif)$/', (string) $ad['image_path']) || !is_file($file)) {
			http_response_code(404);
			exit;
		}
		$size = (int) filesize($file);
		$slot = FileStreamer::acquireStreamSlot(getClientIP(), $size <= FileStreamer::SMALL_STREAM_BYTES);
		if (!$slot['ok']) {
			http_response_code($slot['status']);
			header('Retry-After: 2');
			header('Cache-Control: no-store');
			exit;
		}
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}
		header('Content-Type: ' . ($ad['image_mime'] ?: 'application/octet-stream'));
		header('Content-Length: ' . $size);
		header('Cache-Control: ' . ($isPublic ? 'public, max-age=86400, immutable' : 'private, no-store'));
		header('X-Content-Type-Options: nosniff');
		readfile($file);
		FileStreamer::releaseStreamSlot($slot['locks']);
		exit;
	}

	public static function handleAdTrack()
	{
		if (!AdsSettings::isEnabled() || Database::getSetting('ads_track_impressions', '1') !== '1') {
			echo json_encode(['success' => false]);
			return;
		}
		if (AdEvents::isLikelyBot()) {
			echo json_encode(['success' => true]);
			return;
		}
		try {
			$input = readBoundedJsonBody(65536);
		} catch (Throwable $e) {
			http_response_code($e instanceof LengthException ? 413 : 400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$events = is_array($input['events'] ?? null) ? $input['events'] : [];
		if (count($events) > 10) {
			http_response_code(413);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$now = time();
		$seen = $_SESSION['ad_imp'] ?? [];
		foreach ($events as $event) {
			if (!is_array($event)) {
				continue;
			}
			$id = (int) ($event['id'] ?? 0);
			$token = (string) ($event['token'] ?? '');
			if ($id < 1 || AdEvents::consume($token, $id, 'impression') !== 1) {
				continue;
			}
			$ad = AdRepository::get($id);
			if (!$ad || !self::isPubliclyActiveAd($ad)) {
				continue;
			}
			if (($seen[$id] ?? 0) > $now - AdEvents::IMPRESSION_TTL) {
				continue;
			}
			AdStats::bump($id, 1, 0);
			$seen[$id] = $now;
		}
		$_SESSION['ad_imp'] = array_filter($seen, fn($t) => $t > $now - AdEvents::IMPRESSION_TTL);
		echo json_encode(['success' => true]);
	}

	public static function handleAdClick()
	{
		if (!AdsSettings::isEnabled()) {
			http_response_code(404);
			exit;
		}
		$ad = AdRepository::get((int) ($_GET['id'] ?? 0));
		$target = $ad ? trim((string) $ad['target_url']) : '';
		$clickTokenState = $ad
			? AdEvents::consume(
				(string) ($_GET['et'] ?? ''),
				(int) $ad['id'],
				'click'
			)
			: 0;
		if (
			!$ad
			|| $ad['type'] !== 'image'
			|| !self::isPubliclyActiveAd($ad)
			|| $target === ''
		) {
			http_response_code(404);
			exit;
		}
		if (
			$clickTokenState === 1
			&& Database::getSetting('ads_track_clicks', '1') === '1'
			&& !AdEvents::isLikelyBot()
		) {
			$id = (int) $ad['id'];
			$now = time();
			if (($_SESSION['ad_clk'][$id] ?? 0) <= $now - AdEvents::CLICK_TTL) {
				AdStats::bump($id, 0, 1);
				$_SESSION['ad_clk'][$id] = $now;
			}
		}
		header('X-Robots-Tag: noindex');
		header('Referrer-Policy: no-referrer');
		header('Cache-Control: private, no-store');
		header('Location: ' . $target, true, 302);
		exit;
	}
}
