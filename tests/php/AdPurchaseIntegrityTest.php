<?php

require_once dirname(__DIR__, 2) . '/src/includes/AdCreative.php';

final class AdPurchaseIntegrityTest extends AdTestCase
{
	private function edit(int $adId): array
	{
		$res = AdLifecycle::updateOwn($adId, $this->userId, [
			'name' => 'Campaign v2',
			'image_url' => '',
			'target_url' => 'https://example.com/v2',
			'alt_text' => 'Campaign v2',
		]);
		$this->assertTrue($res['success']);
		return $res;
	}

	public function testUnpaidPlacementsStayDraftsAcrossAnEditAndItsReReview(): void
	{
		$adId = $this->liveAd();
		$this->add($adId, ['download_top', 'premium_top']);
		$this->assertTrue($this->edit($adId)['pending']);
		$this->assertSame('pending', AdRepository::get($adId)['status']);
		$this->assertSame(['download_top' => 'draft', 'premium_top' => 'draft'], $this->statusByZone($adId));

		$this->assertNotNull(AdReview::approve($adId, $this->userId));
		$this->assertSame('active', AdRepository::get($adId)['status']);
		$this->assertSame(['download_top' => 'draft', 'premium_top' => 'draft'], $this->statusByZone($adId));
	}

	public function testARefundedRejectionCannotReturnToTheQueue(): void
	{
		$adId = $this->draft();
		$ext = $this->checkout($adId);
		$this->assertTrue($this->pay($ext));
		$this->assertTrue(AdReview::reject($adId, 'not acceptable'));
		$this->refund($ext);

		$this->assertFalse($this->edit($adId)['pending']);
		$this->assertSame('rejected', AdRepository::get($adId)['status']);
		Database::getInstance()->prepare("UPDATE `" . Database::table('ads') . "` SET `status` = 'pending' WHERE `id` = ?")
			->execute([$adId]);
		$this->assertNull(AdReview::approve($adId, $this->userId));
		$this->assertSame('pending', AdRepository::get($adId)['status']);
	}

	public function testARejectionWithoutRefundCanBeResubmitted(): void
	{
		$adId = $this->draft();
		$ext = $this->checkout($adId);
		$this->assertTrue($this->pay($ext));
		$this->assertTrue(AdReview::reject($adId, 'fix the text'));
		$this->assertTrue($this->edit($adId)['pending']);
		$this->assertNotNull(AdReview::approve($adId, $this->userId));
		$this->assertSame('active', AdRepository::get($adId)['status']);
	}

	public function testATopUpPaidAfterAnEditStillPromotesItsPlacements(): void
	{
		$adId = $this->liveAd();
		$this->add($adId, ['download_top']);
		$ext = $this->checkout($adId, true);
		$this->edit($adId);
		$this->assertTrue($this->pay($ext));
		$this->assertSame(['download_top' => 'pending'], $this->statusByZone($adId));

		$this->assertNotNull(AdReview::approve($adId, $this->userId));
		$this->assertSame(['download_top' => 'active'], $this->statusByZone($adId));
	}

	public function testASecondPaidOrderForOneDraftIsParkedAndAnnounced(): void
	{
		$adminName = 'adadmin' . bin2hex(random_bytes(3));
		Database::createAdmin($adminName, 'Str0ng!pass', $adminName . '@example.com');
		$this->truncate('audit_log');
		$adId = $this->draft();
		$first = $this->checkout($adId);
		$second = $this->checkout($adId);
		$this->assertTrue($this->pay($first));
		$this->assertFalse(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId($second), 1000, 'PLN', 'notify'));

		$row = PaymentRepository::byExtOrderId($second);
		$this->assertTrue(PaymentReconciler::isPermanentError($row['fulfillment_last_error']), (string) $row['fulfillment_last_error']);
		$this->assertSame(1, (int) $row['fulfillment_attempts']);
		$this->assertSame(0, PaymentReconciler::sweepPending()['checked'], 'a parked order leaves the sweep');
		$count = static fn(string $sql): int => (int) Database::getInstance()->query($sql)->fetchColumn();
		$this->assertSame(1, $count(
			"SELECT COUNT(*) FROM `" . Database::table('notifications') . "` WHERE `type` = 'payment.stuck'"
		));
		$this->assertSame(1, $count(
			"SELECT COUNT(*) FROM `" . Database::table('audit_log') . "` WHERE `action` = 'ad_payment_orphan'"
		), 'the failure is on record, not rolled back with the attempt');
	}

	public function testAnOpenOrderOfTheSameAdIsFound(): void
	{
		$adId = $this->draft();
		$this->assertNull(PaymentRepository::openOrderForAd($adId, 900));
		$ext = $this->checkout($adId);
		$this->assertSame($ext, PaymentRepository::openOrderForAd($adId, 900)['ext_order_id'] ?? null);
		PaymentRepository::setStatus($ext, PaymentRepository::CANCELED);
		$this->assertNull(PaymentRepository::openOrderForAd($adId, 900));
	}

	public function testARenewalChargesAndRenewsOnlyTheLivePlacements(): void
	{
		$adId = $this->liveAd(['premium_top']);
		$this->add($adId, ['download_top']);
		$priced = AdPricing::priceCheckout($adId, $this->package, false);
		$this->assertSame(6000, $priced['amount'], 'base + the live placement, not the draft');
		$liveChild = null;
		foreach (AdRepository::childrenOf($adId) as $child) {
			if ($child['zone'] === 'premium_top') {
				$liveChild = (int) $child['id'];
			}
		}
		$this->assertSame([$liveChild], $priced['children']);

		$before = (int) AdRepository::get($adId)['ends_at'];
		$ext = PaymentRepository::startAd('payu', $adId, (int) $this->package['id'], $this->userId, $priced['amount'], 'PLN',
			PaymentRepository::KIND_AD, ['children' => $priced['children']]);
		$this->assertTrue($this->pay($ext));
		$this->assertSame($before + 30 * 86400, (int) AdRepository::get($adId)['ends_at']);
		$this->assertSame(['download_top' => 'draft', 'premium_top' => 'active'], $this->statusByZone($adId));
		foreach (AdRepository::childrenOf($adId) as $child) {
			if ($child['zone'] === 'premium_top') {
				$this->assertSame($before + 30 * 86400, (int) $child['ends_at']);
			}
		}
	}

	public function testPlacementsAddedAfterCheckoutDoNotRideTheBaseOrder(): void
	{
		$adId = $this->draft();
		$this->assertSame(
			['amount' => 1000, 'children' => [], 'until' => null, 'days' => 30, 'unavailable' => []],
			AdPricing::priceCheckout($adId, $this->package, false)
		);
		$ext = $this->checkout($adId);

		$this->assertCount(2, $this->add($adId, ['download_top', 'premium_top']));
		$this->assertTrue($this->pay($ext));

		$this->assertSame('pending', AdRepository::get($adId)['status']);
		$this->assertSame(['download_top' => 'draft', 'premium_top' => 'draft'], $this->statusByZone($adId));
		$this->assertSame(10000, AdPricing::priceCheckout($adId, $this->package, true)['amount']);
	}

	public function testPricedAddonsFollowTheirOrder(): void
	{
		$adId = $this->draft(['download_top']);
		$priced = AdPricing::priceCheckout($adId, $this->package, false);
		$this->assertSame(6000, $priced['amount']);
		$ext = $this->checkout($adId);
		$this->assertTrue($this->pay($ext));
		$this->assertSame(['download_top' => 'pending'], $this->statusByZone($adId));
	}

	public function testTopUpActivatesOnlyThePlacementsItPaidFor(): void
	{
		$adId = $this->liveAd();

		$this->add($adId, ['download_top']);
		$ext = $this->checkout($adId, true);
		$this->add($adId, ['premium_top']);

		$this->assertTrue($this->pay($ext));
		$this->assertSame(['download_top' => 'pending', 'premium_top' => 'draft'], $this->statusByZone($adId));
	}

	public function testRefundLookupIsScopedToTheKindOfPurchase(): void
	{
		$adId = $this->draft();
		$base = $this->checkout($adId);
		$this->assertTrue($this->pay($base));
		$this->assertNotNull(AdReview::approve($adId, $this->userId));
		$this->add($adId, ['download_top']);
		$topUp = $this->checkout($adId, true);
		$this->assertTrue($this->pay($topUp));
		$renewal = PaymentRepository::startAd('payu', $adId, (int) $this->package['id'], $this->userId, 1000, 'PLN');
		$this->assertTrue($this->pay((string) $renewal));

		$this->assertSame($topUp, PaymentRepository::latestCompletedForAd($adId, PaymentRepository::KIND_AD_ADDON)['ext_order_id']);
		$this->assertSame($renewal, PaymentRepository::latestCompletedForAd($adId)['ext_order_id']);
	}

	public function testOnlyAdministratorsMayAuthorMarkupCreatives(): void
	{
		$saved = $_SESSION ?? [];
		try {
			$_SESSION = ['user_id' => $this->userId];
			$this->assertTrue(AdCreative::mayAuthorMarkup('image'));
			$this->assertFalse(AdCreative::mayAuthorMarkup('html'));
			$this->assertFalse(AdCreative::mayAuthorMarkup('adsense'));
			$_SESSION['is_admin'] = true;
			$this->assertTrue(AdCreative::mayAuthorMarkup('html'));
		} finally {
			$_SESSION = $saved;
		}
	}
}
