<?php

require_once __DIR__ . '/../AdsSettings.php';
require_once __DIR__ . '/../AdCreative.php';
require_once __DIR__ . '/../AdErrors.php';

final class MyAdsController
{
	public static function handleAdPackages()
	{
		if (!AdsSettings::sellingEnabled()) {
			echo json_encode(['success' => false, 'error' => __('ads.err_disabled')]);
			return;
		}
		$disabledForView = AdsSettings::disabledZones();
		$view = function ($p) use ($disabledForView) {
			$zone = (string) $p['zone'];
			$spec = AdRenderer::ZONES[$zone] ?? null;
			[$w, $h] = $spec ? AdRenderer::zoneDims($zone) : [0, 0];
			$addons = [];
			foreach (json_decode((string) ($p['addon_zones'] ?? ''), true) ?: [] as $az => $price) {
				if (!isset(AdRenderer::ZONES[$az]) || in_array($az, $disabledForView, true)) {
					continue;
				}
				[$aw, $ah] = AdRenderer::zoneDims($az);
				$addons[] = [
					'zone' => $az,
					'label' => __(AdRenderer::ZONES[$az]['label']),
					'pageLabel' => __(AdRenderer::PAGES[AdRenderer::ZONES[$az]['page']]),
					'dims' => $aw . '×' . $ah,
					'w' => $aw,
					'h' => $ah,
					'amountMinor' => max(0, (int) $price),
				];
			}
			return [
				'id' => (int) $p['id'],
				'name' => (string) $p['name'],
				'description' => (string) $p['description'],
				'kind' => (string) ($p['kind'] ?? 'placement'),
				'zone' => $zone,
				'zoneLabel' => $spec ? __($spec['label']) : $zone,
				'zoneDims' => $w ? $w . '×' . $h : '',
				'zoneW' => $w,
				'zoneH' => $h,
				'full' => $zone !== '' && !AdsSettings::zoneHasRoom($zone),
				'addonZones' => $addons,
				'durationDays' => (int) $p['duration_days'],
				'amountMinor' => (int) $p['amount_minor'],
				'currency' => (string) $p['currency'],
				'priority' => (int) ($p['priority'] ?? 10),
				'weightBonus' => (int) ($p['weight_bonus'] ?? 0),
			];
		};
		$disabled = AdsSettings::disabledZones();
		$placements = array_filter(
			AdPackageRepository::enabled('placement'),
			fn($p) => !in_array((string) $p['zone'], $disabled, true)
		);
		echo json_encode([
			'success' => true,
			'packages' => array_map($view, array_values($placements)),
			'boosts' => array_map($view, AdPackageRepository::enabled('boost')),
		]);
	}

	public static function handleMyAds()
	{
		$now = time();
		$grace = max(0, (int) Database::getSetting('ads_grace_days', 14));
		$selling = AdsSettings::sellingEnabled();
		$ads = array_map(function ($ad) use ($now, $grace, $selling) {
			$addonPrices = json_decode((string) ($ad['addon_zones'] ?? ''), true) ?: [];
			$adId = (int) $ad['id'];
			$standing = AdPricing::hasStandingPurchase($adId);
			$paidChildren = AdPricing::paidChildIds($adId);
			$children = array_map(function ($c) use ($ad, $addonPrices, $paidChildren) {
				[$w, $h] = AdRenderer::zoneDims((string) $c['zone']);
				return [
					'zoneW' => $w,
					'zoneH' => $h,
					'endsAt' => $c['ends_at'] !== null ? (int) $c['ends_at'] : null,
					'rejectReason' => (string) ($c['reject_reason'] ?? ''),
					'removable' => $c['status'] === 'draft'
						|| ($c['status'] === 'rejected' && $paidChildren !== null && !in_array((int) $c['id'], $paidChildren, true)),
					'id' => (int) $c['id'],
					'zone' => (string) $c['zone'],
					'zoneLabel' => isset(AdRenderer::ZONES[$c['zone']]) ? __(AdRenderer::ZONES[$c['zone']]['label']) : $c['zone'],
					'zoneDims' => $w ? $w . '×' . $h : '',
					'hasOwnBanner' => !empty($c['image_path']) && empty($c['banner_inherited']),
					'imageUrl' => !empty($c['image_path'])
						? APP_URL . '/api.php?action=ad_banner&id=' . (int) $c['id'] : '',
					'status' => (string) $c['status'],
					'renewable' => AdPricing::renewableWith($c, (string) $ad['status']) && array_key_exists((string) $c['zone'], $addonPrices),
				];
			}, $ad['children'] ?? []);
			$package = $selling ? AdPackageRepository::get((int) ($ad['package_id'] ?? 0)) : null;
			$drafts = array_filter($ad['children'] ?? [], static fn(array $c): bool => $c['status'] === 'draft');
			$topUp = null;
			if ($package && $standing && $drafts !== [] && in_array($ad['status'], ['active', 'pending'], true)) {
				$priced = AdPricing::priceCheckout($adId, $package, true);
				$topUp = $priced['children'] === [] ? null : [
					'amount' => PaymentRefunds::amountLabel(['amount_minor' => $priced['amount'], 'currency' => $package['currency']]),
					'free' => $priced['amount'] === 0,
					'until' => $priced['until'],
					'days' => $priced['days'],
				];
			}
			$offers = [];
			$taken = [(string) $ad['zone'], ...array_column($ad['children'] ?? [], 'zone')];
			$sellsMore = $package && !empty($package['enabled']) && ($ad['status'] === 'draft'
				|| ($standing && in_array($ad['status'], ['active', 'pending'], true)));
			foreach ($sellsMore ? $addonPrices : [] as $zone => $surcharge) {
				if (!isset(AdRenderer::ZONES[$zone]) || in_array($zone, $taken, true) || in_array($zone, AdsSettings::disabledZones(), true)) {
					continue;
				}
				$until = $ad['status'] !== 'draft' && $ad['ends_at'] !== null ? (int) $ad['ends_at'] : null;
				$quote = AdPricing::surcharge((int) $surcharge, $until, (int) $package['duration_days']);
				[$zw, $zh] = AdRenderer::zoneDims($zone);
				$offers[] = [
					'zone' => $zone,
					'label' => __(AdRenderer::ZONES[$zone]['label']),
					'pageLabel' => __(AdRenderer::PAGES[AdRenderer::ZONES[$zone]['page']]),
					'dims' => $zw . '×' . $zh,
					'w' => $zw,
					'h' => $zh,
					'amountMinor' => $quote['amount'],
					'days' => $quote['days'],
					'until' => $until,
				];
			}
			$open = PaymentRepository::openOrderForAd($adId, 30 * 86400);
			$resumable = $open && (int) $open['created_at'] > $now - AdCheckoutController::OPEN_ORDER_HOLD;
			[$zoneW, $zoneH] = AdRenderer::zoneDims((string) $ad['zone']);
			return [
				'topUp' => $topUp,
				'addonOffers' => $offers,
				'resumeUrl' => $resumable ? PaymentCheckout::resumeUrl($open) : '',
				'paymentOpen' => $open !== null,
				'deletable' => $open === null && ($ad['status'] === 'draft' || ($ad['status'] === 'rejected' && !$standing)),
				'rebuyable' => $selling && $ad['status'] === 'rejected' && !$standing,
				'zoneW' => $zoneW,
				'zoneH' => $zoneH,
				'periodDays' => max(1, (int) ($ad['duration_days'] ?? $ad['purchase_duration_days'] ?? 30)),
				'id' => (int) $ad['id'],
				'name' => (string) $ad['name'],
				'status' => (string) $ad['status'],
				'zone' => (string) $ad['zone'],
				'zoneLabel' => isset(AdRenderer::ZONES[$ad['zone']]) ? __(AdRenderer::ZONES[$ad['zone']]['label']) : $ad['zone'],
				'package' => (string) ($ad['package_name'] ?? ''),
				'packageId' => (int) ($ad['package_id'] ?? 0),
				'amountMinor' => (int) ($ad['amount_minor'] ?? 0),
				'currency' => (string) ($ad['currency'] ?? 'PLN'),
				'orderId' => (string) ($ad['order_id'] ?? ''),
				'paymentStatus' => (string) ($ad['payment_status'] ?? ''),
				'imageUrl' => !empty($ad['image_path'])
					? APP_URL . '/api.php?action=ad_banner&id=' . (int) $ad['id']
					: (string) $ad['image_url'],
				'targetUrl' => (string) $ad['target_url'],
				'altText' => (string) $ad['alt_text'],
				'endsAt' => $ad['ends_at'] !== null ? (int) $ad['ends_at'] : null,
				'rejectReason' => (string) ($ad['reject_reason'] ?? ''),
				'boostUntil' => (!empty($ad['boost_until']) && (int) $ad['boost_until'] > $now) ? (int) $ad['boost_until'] : null,
				'boostWeight' => (!empty($ad['boost_until']) && (int) $ad['boost_until'] > $now) ? (int) $ad['boost_weight'] : 0,
				'selfPaused' => !empty($ad['self_paused']),
				'graceUntil' => ($ad['status'] === 'expired' && $ad['ends_at'] !== null && $grace > 0)
					? (int) $ad['ends_at'] + $grace * 86400 : null,
				'children' => $children,
				'addonPrices' => $addonPrices,
				'createdAt' => (int) $ad['created_at'],
			];
		}, AdRepository::forOwner((int) $_SESSION['user_id']));
		echo json_encode([
			'success' => true,
			'ads' => $ads,
			'selling' => $selling,
			'invoicesEnabled' => Database::getSetting('invoice_enabled', '0') === '1',
		]);
	}

	public static function handleMyAdToggle()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		$paused = !empty($input['paused']);
		if (!AdLifecycle::setSelfPaused($id, (int) $_SESSION['user_id'], $paused)) {
			echo json_encode(['success' => false, 'error' => __('ads.err_not_found')]);
			return;
		}
		Database::logAudit($paused ? 'ad_self_paused' : 'ad_self_resumed', '#' . $id, (int) $_SESSION['user_id']);
		echo json_encode(['success' => true]);
	}

	public static function handleMyAdSave()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$data = AdCreative::validate($input, false);
		if (isset($data['error'])) {
			echo json_encode(['success' => false, 'error' => $data['error']]);
			return;
		}
		$data['image_url'] = '';
		$userId = (int) $_SESSION['user_id'];
		$id = (int) ($input['id'] ?? 0);
		if (!$id && !AdsSettings::sellingEnabled()) {
			echo json_encode(['success' => false, 'error' => __('ads.err_disabled')]);
			return;
		}
		if (!AdsSettings::sellingEnabled()) {
			$input['addons'] = [];
		}
		if ($id) {
			$existing = AdRepository::get($id);
			$open = $existing && $existing['status'] !== 'draft' ? PaymentRepository::openOrderForAd($id, 72 * 3600) : null;
			if ($open && empty($input['confirm_open_order'])) {
				echo json_encode(['success' => false, 'openOrder' => true, 'error' => __('ads.err_edit_open_order')]);
				return;
			}
			$res = AdLifecycle::updateOwn($id, $userId, $data);
			if (empty($res['success'])) {
				AdErrors::deny((string) ($res['error'] ?? 'not_found'));
				return;
			}
			if (!empty($res['pending']) && $existing && $existing['status'] !== 'draft') {
				Notifications::tellStaff('ad.resubmitted', [
					'subject' => (string) ($data['name'] ?? $existing['name']),
					'link' => APP_URL . '/panel.php?tab=moderate&mstab=ads&astab=queue',
				]);
			}
			$zones = array_values(array_diff(
				array_filter(array_map('strval', (array) ($input['addons'] ?? []))),
				AdsSettings::disabledZones()
			));
			if ($zones && $existing) {
				$package = AdPackageRepository::get((int) ($existing['package_id'] ?? 0));
				$maySell = $existing['status'] === 'draft'
					|| (in_array($existing['status'], ['active', 'pending'], true) && AdPricing::hasStandingPurchase($id));
				if ($package && !empty($package['enabled']) && $maySell) {
					$created = AdLifecycle::addPlacements($id, $package, $zones);
					if ($created) {
						$res['newChildren'] = array_map(
							fn($cid, $zone) => ['id' => $cid, 'zone' => $zone],
							array_keys($created), array_values($created)
						);
						$res['needPay'] = $existing['status'] !== 'draft';
					}
				}
			}
			echo json_encode($res);
			return;
		}
		$package = AdPackageRepository::get((int) ($input['package_id'] ?? 0));
		if (!$package || empty($package['enabled']) || ($package['kind'] ?? 'placement') !== 'placement'
			|| in_array((string) $package['zone'], AdsSettings::disabledZones(), true)) {
			echo json_encode(['success' => false, 'error' => __('ads.err_package')]);
			return;
		}
		$data['addons'] = array_values(array_diff(
			array_filter(array_map('strval', (array) ($input['addons'] ?? []))),
			AdsSettings::disabledZones()
		));
		$res = AdLifecycle::createDraft($userId, $package, $data);
		if (empty($res['success'])) {
			AdErrors::deny((string) ($res['error'] ?? 'db'));
			return;
		}
		$res['children'] = array_map(fn($c) => [
			'id' => (int) $c['id'],
			'zone' => (string) $c['zone'],
		], AdRepository::childrenOf((int) $res['id']));
		echo json_encode($res);
	}

	public static function handleMyAdDelete(): void
	{
		$ad = self::ownAdFromRequest();
		if ($ad === null) {
			return;
		}
		$adId = (int) $ad['id'];
		if (!in_array($ad['status'], ['draft', 'rejected'], true)
			|| ($ad['status'] === 'rejected' && AdPricing::hasStandingPurchase($adId))) {
			AdErrors::deny('not_deletable');
			return;
		}
		$result = AdRepository::delete($adId);
		if ($result !== 'deleted') {
			AdErrors::deny($result === 'blocked' ? 'open_order' : 'not_found');
			return;
		}
		Database::logAudit('ad_draft_deleted', '#' . $adId . ' ' . $ad['name'], (int) $_SESSION['user_id']);
		echo json_encode(['success' => true]);
	}

	public static function handleMyAdRemoveZone(): void
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if (!AdLifecycle::removePlacement($id, (int) $_SESSION['user_id'])) {
			AdErrors::deny('zone_not_removable');
			return;
		}
		Database::logAudit('ad_zone_removed', '#' . $id, (int) $_SESSION['user_id']);
		echo json_encode(['success' => true]);
	}

	public static function handleMyAdRebuy(): void
	{
		$ad = self::ownAdFromRequest();
		if ($ad === null) {
			return;
		}
		if (!AdsSettings::sellingEnabled()) {
			AdErrors::deny('disabled');
			return;
		}
		if (!AdLifecycle::reopen((int) $ad['id'], (int) $_SESSION['user_id'])) {
			AdErrors::deny('not_found');
			return;
		}
		Database::logAudit('ad_reopened', '#' . $ad['id'], (int) $_SESSION['user_id']);
		echo json_encode(['success' => true]);
	}

	/** @return array<string, mixed>|null */
	private static function ownAdFromRequest(): ?array
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$ad = AdRepository::get((int) ($input['id'] ?? 0));
		if (!$ad || (int) ($ad['owner_id'] ?? 0) !== (int) $_SESSION['user_id'] || !empty($ad['parent_ad_id'])) {
			AdErrors::deny('not_found');
			return null;
		}
		return $ad;
	}

	public static function handleMyAdMetrics()
	{
		$ad = AdRepository::get((int) ($_GET['id'] ?? 0));
		if (!$ad || (int) ($ad['owner_id'] ?? 0) !== (int) $_SESSION['user_id']) {
			echo json_encode(['success' => false, 'error' => __('ads.err_not_found')]);
			return;
		}
		$days = max(1, min(90, (int) ($_GET['days'] ?? 30)));
		sendCachedJson(['success' => true] + AdStats::forAd((int) $ad['id'], $days));
	}
}
