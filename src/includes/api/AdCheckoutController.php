<?php

require_once __DIR__ . '/../AdsSettings.php';

final class AdCheckoutController
{
	public const OPEN_ORDER_HOLD = 900;

	public static function handleAdCheckout()
	{
		$back = APP_URL . '/panel.php?tab=myads';

		if (!AdsSettings::sellingEnabled()) {
			self::bounce($back, 'disabled');
		}
		if (!Permissions::has('ads.buy')) {
			self::bounce($back, 'denied');
		}
		$ad = AdRepository::get((int) ($_GET['ad'] ?? 0));
		if (!$ad || (int) ($ad['owner_id'] ?? 0) !== (int) $_SESSION['user_id']) {
			self::bounce($back, 'ad');
		}

		$boostPkgId = (int) ($_GET['pkg'] ?? 0);
		$renewal = false;
		$addonTopUp = !empty($_GET['extra']);
		$paidChildren = null;
		$paidUntil = null;
		$dropIds = [];
		if ($addonTopUp) {
			$package = AdPackageRepository::get((int) ($ad['package_id'] ?? 0));
			if (!$package || empty($package['enabled']) || ($package['kind'] ?? 'placement') !== 'placement') {
				self::bounce($back, 'package');
			}
			if (!in_array($ad['status'], ['active', 'pending'], true) || !AdPricing::hasStandingPurchase((int) $ad['id'])) {
				self::bounce($back, 'ad');
			}
			$priced = AdPricing::priceCheckout((int) $ad['id'], $package, true);
			if ($priced['unavailable'] !== []) {
				self::bounce($back, 'zone_off');
			}
			if ($priced['children'] === []) {
				self::bounce($back, 'ad');
			}
			if ($priced['until'] !== null && $priced['days'] < 1) {
				self::bounce($back, 'ended');
			}
			AdBanner::copyToChildren((int) $ad['id']);
			$amount = $priced['amount'];
			$paidChildren = $priced['children'];
			$paidUntil = $priced['until'];
		} elseif ($boostPkgId > 0) {
			$package = AdPackageRepository::get($boostPkgId);
			if (!$package || empty($package['enabled']) || ($package['kind'] ?? '') !== 'boost') {
				self::bounce($back, 'package');
			}
			if ($ad['status'] !== 'active') {
				self::bounce($back, 'ad');
			}
			if (AdRepository::activeBoost($ad) > (int) $package['weight_bonus']) {
				self::bounce($back, 'boost_weaker');
			}
			$amount = (int) $package['amount_minor'];
			$paidChildren = [];
		} else {
			$package = AdPackageRepository::get((int) ($ad['package_id'] ?? 0));
			if (!$package || empty($package['enabled']) || ($package['kind'] ?? 'placement') !== 'placement') {
				self::bounce($back, 'package');
			}
			$renewal = in_array($ad['status'], ['active', 'expired'], true);
			if (!$renewal && $ad['status'] !== 'draft') {
				self::bounce($back, 'ad');
			}
			if (empty($ad['image_path'])) {
				self::bounce($back, 'creative');
			}
			if (!$renewal) {
				AdBanner::copyToChildren((int) $ad['id']);
			}
			$dropIds = [];
			if ($renewal && !empty($_GET['drop'])) {
				$childIds = array_map(fn($c) => (int) $c['id'], AdRepository::childrenOf((int) $ad['id']));
				$dropIds = array_values(array_intersect(
					array_filter(array_map('intval', explode(',', (string) $_GET['drop']))),
					$childIds
				));
			}
			$priced = AdPricing::priceCheckout((int) $ad['id'], $package, false, $dropIds);
			if (!$renewal && $priced['unavailable'] !== []) {
				self::bounce($back, 'zone_off');
			}
			$amount = $priced['amount'];
			$paidChildren = $priced['children'];
		}
		$zoneProblem = self::zoneProblem($ad, $paidChildren, $addonTopUp, !$renewal && $boostPkgId === 0);
		if ($zoneProblem !== null) {
			self::bounce($back, $zoneProblem);
		}
		if ($addonTopUp && $amount === 0) {
			if (!AdLifecycle::markAddonsPaid((int) $ad['id'], $paidChildren, $paidUntil)
				|| !PaymentRepository::recordFreeAddons((int) $ad['id'], (int) $package['id'], (int) $_SESSION['user_id'], $paidChildren, (string) $package['currency'])) {
				self::bounce($back, 'internal');
			}
			Notifications::tellStaff('ad.submitted', [
				'subject' => (string) $ad['name'],
				'link' => APP_URL . '/panel.php?tab=moderate&mstab=ads&astab=queue',
			]);
			header('Location: ' . $back . '&adok=submitted', true, 303);
			exit;
		}
		if ($amount <= 0) {
			self::bounce($back, 'amount');
		}
		if (PaymentRepository::openOrderForAd((int) $ad['id'], self::OPEN_ORDER_HOLD) !== null) {
			self::bounce($back, 'open_order');
		}
		$provider = PaymentCheckout::provider();
		$problem = PaymentCheckout::problem($provider, $package);
		if ($provider === null || $problem !== null) {
			self::bounce($back, $problem ?? 'unconfigured');
		}
		$user = Database::getUserById((int) $_SESSION['user_id']);
		if (!$user) {
			self::bounce($back, 'login');
		}

		$currency = strtoupper((string) ($package['currency'] ?? 'PLN'));
		$orderMeta = [];
		if (!empty($dropIds)) {
			$orderMeta['drop'] = $dropIds;
		}
		if ($paidChildren !== null) {
			$orderMeta['children'] = $paidChildren;
		}
		if ($paidUntil !== null) {
			$orderMeta['paid_until'] = $paidUntil;
		}
		$extOrderId = PaymentRepository::startAd(
			$provider, (int) $ad['id'], (int) $package['id'], (int) $user['id'], $amount, $currency,
			$addonTopUp ? PaymentRepository::KIND_AD_ADDON : PaymentRepository::KIND_AD,
			$orderMeta
		);
		if ($extOrderId === null) {
			self::bounce($back, 'internal');
		}

		$res = PaymentCheckout::begin($provider, $extOrderId, [
			'amount_minor' => $amount,
			'currency' => $currency,
			'description' => (string) $package['name'],
			'customer_ip' => getClientIP(),
			'continue_url' => $back . '&order=' . urlencode($extOrderId),
		], $user, 'ad #' . $ad['id'], 'ad_');
		if (empty($res['success'])) {
			self::bounce($back, ($res['error'] ?? '') === 'email_long' ? 'email_long' : 'provider');
		}

		CheckoutHtml::sendHandOff((string) $res['redirectUri']);
		exit;
	}

	/**
	 * @param array<string, mixed> $ad
	 * @param list<int>|null $childIds
	 */
	private static function zoneProblem(array $ad, ?array $childIds, bool $addonsOnly, bool $needsRoom): ?string
	{
		$zones = $addonsOnly ? [] : [(string) $ad['zone']];
		foreach (AdRepository::childrenOf((int) $ad['id']) as $child) {
			if (in_array((int) $child['id'], $childIds ?? [], true)) {
				$zones[] = (string) $child['zone'];
			}
		}
		if (array_intersect($zones, AdsSettings::disabledZones()) !== []) {
			return 'zone_off';
		}
		foreach ($needsRoom ? $zones : [] as $zone) {
			if (!AdsSettings::zoneHasRoom($zone, (int) $ad['id'])) {
				return 'zone_full';
			}
		}
		return null;
	}

	private static function bounce(string $back, string $code): never
	{
		header('Location: ' . $back . (strpos($back, '?') !== false ? '&' : '?') . 'aderr=' . rawurlencode($code));
		exit;
	}
}
