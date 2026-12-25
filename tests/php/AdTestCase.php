<?php

require_once dirname(__DIR__, 2) . '/src/includes/AdRenderer.php';

abstract class AdTestCase extends RepoTestCase
{
	protected const DAY = 86400;

	protected int $userId = 0;
	/** @var array<string, mixed> */
	protected array $package = [];

	protected function setUp(): void
	{
		$this->truncate('notifications', 'notification_prefs', 'audit_log', 'ad_file_deletion_queue', 'ad_stats_daily', 'payments', 'ads', 'ad_packages', 'users');
		applyTestNotificationDefaults();
		$this->userId = self::makeUser();
		$this->package = $this->package(['addon_zones' => ['download_top' => 5000, 'premium_top' => 5000]]);
	}

	protected function tearDown(): void
	{
		$this->truncate('notifications', 'ad_file_deletion_queue', 'ad_stats_daily', 'payments', 'ads', 'ad_packages');
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	protected function package(array $fields = []): array
	{
		$saved = AdPackageRepository::save(null, $fields + [
			'name' => 'Home banner',
			'zone' => 'home_top',
			'amount_minor' => 1000,
			'currency' => 'PLN',
			'duration_days' => 30,
			'enabled' => 1,
		]);
		$this->assertTrue($saved['success'], $saved['error'] ?? '');
		return AdPackageRepository::get((int) $saved['id']) ?? [];
	}

	/** @return array<string, mixed> */
	protected function boost(int $bonus, int $days): array
	{
		return $this->package(['name' => 'Boost', 'kind' => 'boost', 'weight_bonus' => $bonus, 'duration_days' => $days]);
	}

	/** @param list<string> $addons */
	protected function draft(array $addons = [], ?int $userId = null): int
	{
		$created = AdLifecycle::createDraft($userId ?? $this->userId, $this->package, [
			'name' => 'Campaign',
			'target_url' => 'https://example.com/',
			'alt_text' => 'Campaign',
			'addons' => $addons,
		]);
		$this->assertTrue($created['success'], $created['error'] ?? '');
		$this->givePicture((int) $created['id']);
		return (int) $created['id'];
	}

	protected function givePicture(int $adId): void
	{
		Database::getInstance()->prepare(
			'UPDATE `' . Database::table('ads') . "` SET `image_path` = 'fixture.png' WHERE (`id` = ? OR `parent_ad_id` = ?) AND `image_path` IS NULL"
		)->execute([$adId, $adId]);
	}

	/**
	 * @param list<string> $zones
	 * @return array<int, string>
	 */
	protected function add(int $adId, array $zones): array
	{
		$added = AdLifecycle::addPlacements($adId, $this->package, $zones);
		$this->givePicture($adId);
		return $added;
	}

	/** @param array<string, int|string|null> $columns */
	protected function change(int $adId, array $columns): void
	{
		Database::getInstance()->prepare(
			'UPDATE `' . Database::table('ads') . '` SET ' . implode(', ', array_map(static fn(string $column): string => "`{$column}` = ?", array_keys($columns)))
				. ' WHERE `id` = ?'
		)->execute([...array_values($columns), $adId]);
	}

	protected function checkout(int $adId, bool $addonTopUp = false): string
	{
		$priced = AdPricing::priceCheckout($adId, $this->package, $addonTopUp);
		$ext = PaymentRepository::startAd(
			'payu',
			$adId,
			(int) $this->package['id'],
			$this->userId,
			$priced['amount'],
			'PLN',
			$addonTopUp ? PaymentRepository::KIND_AD_ADDON : PaymentRepository::KIND_AD,
			['children' => $priced['children']] + ($priced['until'] !== null ? ['paid_until' => $priced['until']] : [])
		);
		$this->assertNotNull($ext);
		return (string) $ext;
	}

	protected function pay(string $ext): bool
	{
		$order = PaymentRepository::byExtOrderId($ext);
		return PaymentReconciler::fulfil($order, (int) $order['amount_minor'], (string) $order['currency'], 'notify');
	}

	protected function refund(string $ext): void
	{
		$token = RefundLedger::claim($ext);
		$this->assertNotNull($token);
		$this->assertTrue(RefundLedger::finalize($ext, (string) $token)['success']);
	}

	/** @param list<string> $addons */
	protected function paidAd(array $addons = []): int
	{
		$adId = $this->draft($addons);
		$this->assertTrue($this->pay($this->checkout($adId)));
		return $adId;
	}

	/** @param list<string> $addons */
	protected function liveAd(array $addons = []): int
	{
		$adId = $this->paidAd($addons);
		$problem = '';
		$this->assertNotNull(AdReview::approve($adId, $this->userId, $problem), $problem);
		return $adId;
	}

	protected function childIn(int $adId, string $zone): int
	{
		foreach (AdRepository::childrenOf($adId) as $child) {
			if ($child['zone'] === $zone) {
				return (int) $child['id'];
			}
		}
		$this->fail('no placement in ' . $zone);
	}

	/** @return array<string, string> */
	protected function statusByZone(int $adId): array
	{
		$out = array_column(AdRepository::childrenOf($adId), 'status', 'zone');
		ksort($out);
		return $out;
	}

	protected function rowCount(string $table, string $where, string ...$params): int
	{
		$stmt = Database::getInstance()->prepare('SELECT COUNT(*) FROM `' . Database::table($table) . "` WHERE {$where}");
		$stmt->execute($params);
		return (int) $stmt->fetchColumn();
	}
}
