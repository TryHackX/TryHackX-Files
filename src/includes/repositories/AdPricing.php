<?php

final class AdPricing
{
	public static function hasStandingPurchase(int $adId): bool
	{
		$pdo = Database::getInstance();
		if (!$pdo || $adId <= 0) {
			return false;
		}
		try {
			$stmt = $pdo->prepare("SELECT `product_snapshot` FROM `" . Database::table('payments') . "`
				WHERE `ad_id` = ? AND `kind` = ? AND `status` = ?");
			$stmt->execute([$adId, PaymentRepository::KIND_AD, PaymentRepository::COMPLETED]);
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
				if (!AdLifecycle::isBoostOrder($order)) {
					return true;
				}
			}
			return false;
		} catch (PDOException $e) {
			return false;
		}
	}

	/** @return list<int>|null */
	public static function paidChildIds(int $adId): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo || $adId <= 0) {
			return [];
		}
		try {
			$stmt = $pdo->prepare("SELECT `meta`, `product_snapshot` FROM `" . Database::table('payments') . "`
				WHERE `ad_id` = ? AND `kind` IN (?, ?) AND `status` = ?");
			$stmt->execute([$adId, PaymentRepository::KIND_AD, PaymentRepository::KIND_AD_ADDON, PaymentRepository::COMPLETED]);
			$paid = [];
			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
				if (AdLifecycle::isBoostOrder($order)) {
					continue;
				}
				$children = PaymentRepository::meta($order)['children'] ?? null;
				if (!is_array($children)) {
					return null;
				}
				foreach ($children as $childId) {
					$paid[(int) $childId] = true;
				}
			}
			return array_keys($paid);
		} catch (PDOException $e) {
			return [];
		}
	}

	/**
	 * @param list<int> $dropIds
	 * @return array{amount: int, children: list<int>, until: ?int, days: int, unavailable: list<string>}
	 */
	public static function priceCheckout(int $adId, array $package, bool $addonTopUp, array $dropIds = []): array
	{
		$allowed = json_decode((string) ($package['addon_zones'] ?? ''), true) ?: [];
		$amount = $addonTopUp ? 0 : (int) ($package['amount_minor'] ?? 0);
		$primary = AdRepository::get($adId) ?? [];
		$primaryStatus = (string) ($primary['status'] ?? '');
		$renewal = !$addonTopUp && in_array($primaryStatus, ['active', 'expired'], true);
		$period = max(1, (int) ($package['duration_days'] ?? 30));
		$until = $addonTopUp && !empty($primary['ends_at']) ? (int) $primary['ends_at'] : null;
		$days = self::surcharge(0, $until, $period)['days'];
		$children = [];
		$unavailable = [];
		foreach (AdRepository::childrenOf($adId) as $child) {
			$childId = (int) $child['id'];
			if ($addonTopUp) {
				$charged = $child['status'] === 'draft';
			} elseif ($renewal) {
				$charged = self::renewableWith($child, $primaryStatus) && !in_array($childId, $dropIds, true);
			} else {
				$charged = !in_array($childId, $dropIds, true);
			}
			if (!$charged) {
				continue;
			}
			$zone = (string) $child['zone'];
			if (!array_key_exists($zone, $allowed)) {
				$unavailable[] = $zone;
				continue;
			}
			$amount += self::surcharge((int) $allowed[$zone], $until, $period)['amount'];
			$children[] = $childId;
		}
		return ['amount' => $amount, 'children' => $children, 'until' => $until, 'days' => $days, 'unavailable' => $unavailable];
	}

	/** @return array{amount: int, days: int} */
	public static function surcharge(int $price, ?int $until, int $periodDays): array
	{
		$periodDays = max(1, $periodDays);
		$days = $until !== null ? max(0, (int) ceil(($until - time()) / AdLifecycle::DAY)) : $periodDays;
		return ['amount' => (int) ceil(max(0, $price) * $days / $periodDays), 'days' => $days];
	}

	public static function renewableWith(array $child, string $primaryStatus): bool
	{
		$status = (string) ($child['status'] ?? '');
		return $primaryStatus === 'expired' ? $status === 'expired' : in_array($status, ['active', 'pending'], true);
	}
}
