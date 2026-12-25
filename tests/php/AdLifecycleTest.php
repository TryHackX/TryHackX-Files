<?php

final class AdLifecycleTest extends AdTestCase
{
	protected function tearDown(): void
	{
		parent::tearDown();
		Database::getInstance()->exec("DELETE FROM `" . Database::table('settings') . "` WHERE `setting_key` IN ('ads_max_drafts', 'ads_max_banner_kb')");
		Database::invalidateSettingsCache();
		foreach (glob(AdBanner::dir() . '/*') ?: [] as $file) {
			unlink($file);
		}
	}

	private function approveAgain(int $adId, ?int $adminId = null): string
	{
		$problem = '';
		AdReview::approve($adId, $adminId ?? $this->userId, $problem);
		return $problem;
	}

	private function editText(int $adId, ?int $userId = null): array
	{
		return AdLifecycle::updateOwn($adId, $userId ?? $this->userId, ['name' => 'Campaign v2', 'target_url' => 'https://example.com/v2']);
	}

	public function testABuyerKeepsOnlySoManyUnpaidDrafts(): void
	{
		Database::setSetting('ads_max_drafts', 2);
		$this->draft(['download_top', 'premium_top']);
		$second = $this->draft();
		$more = static fn(int $userId, array $package): array => AdLifecycle::createDraft($userId, $package, ['name' => 'One more']);
		$this->assertSame(['success' => false, 'error' => 'too_many_drafts'], $more($this->userId, $this->package));
		$this->assertTrue($more(self::makeUser(), $this->package)['success'], 'the limit is counted for each account');

		$this->assertTrue($this->pay($this->checkout($second)));
		$this->assertTrue($more($this->userId, $this->package)['success'], 'a paid ad is not a draft any more');
		Database::setSetting('ads_max_drafts', 0);
		$this->assertTrue($more($this->userId, $this->package)['success'], 'zero switches the limit off');
	}

	public function testForgottenDraftsAreRemovedButNothingAnybodyPaidFor(): void
	{
		$old = time() - 20 * self::DAY;
		$forgotten = $this->draft(['download_top']);
		$fresh = $this->draft();
		$paying = $this->draft();
		$this->checkout($paying);
		$waiting = $this->paidAd();
		foreach ([$forgotten, $paying, $waiting] as $id) {
			$this->change($id, ['updated_at' => $old]);
		}
		$this->assertSame(0, AdLifecycle::purgeStaleDrafts(0));
		$this->assertSame(1, AdLifecycle::purgeStaleDrafts(14));
		$this->assertNull(AdRepository::get($forgotten));
		$this->assertSame([], AdRepository::childrenOf($forgotten));
		foreach ([$fresh, $paying, $waiting] as $id) {
			$this->assertNotNull(AdRepository::get($id));
		}
		$this->assertSame(1, $this->rowCount('audit_log', "`action` = 'ad_draft_purged' AND `details` LIKE ?", '#' . $forgotten . ' %'));
	}

	public function testDeletionSaysWhatHappened(): void
	{
		$this->assertSame('missing', AdRepository::delete(999999));
		$adId = $this->draft(['download_top']);
		$ext = $this->checkout($adId);
		$this->assertSame('blocked', AdRepository::delete($adId));
		PaymentRepository::setStatus($ext, PaymentRepository::CANCELED);
		$this->assertSame('deleted', AdRepository::delete($adId));
		$this->assertSame(0, $this->rowCount('ads', '1 = 1'));
	}

	public function testABuyerRemovesOnlyAPlaceNobodyPaidFor(): void
	{
		$adId = $this->liveAd(['premium_top']);
		$this->add($adId, ['download_top']);
		$paid = $this->childIn($adId, 'premium_top');
		$unpaid = $this->childIn($adId, 'download_top');
		$this->assertFalse(AdLifecycle::removePlacement($paid, $this->userId));
		$this->assertFalse(AdLifecycle::removePlacement($adId, $this->userId), 'the ad itself is not a place');
		$this->assertFalse(AdLifecycle::removePlacement($unpaid, self::makeUser()), 'somebody else');
		$order = $this->checkout($adId, true);
		$this->assertFalse(AdLifecycle::removePlacement($unpaid, $this->userId), 'it is being paid for');
		PaymentRepository::setStatus($order, PaymentRepository::CANCELED);
		$this->assertTrue(AdLifecycle::removePlacement($unpaid, $this->userId));
		$this->assertSame(['premium_top' => 'active'], $this->statusByZone($adId));

		$this->add($adId, ['download_top']);
		$order = $this->checkout($adId, true);
		$this->assertTrue($this->pay($order));
		$rejected = $this->childIn($adId, 'download_top');
		$this->assertTrue(AdReview::rejectChildren($adId, 'Blurry'));
		$this->assertFalse(AdLifecycle::removePlacement($rejected, $this->userId), 'paid, rejected, money not returned');
		$this->refund($order);
		$this->assertTrue(AdLifecycle::removePlacement($rejected, $this->userId));
	}

	public function testARefundedAdCanBeBoughtAgain(): void
	{
		$adId = $this->draft(['download_top']);
		$order = $this->checkout($adId);
		$this->assertTrue($this->pay($order));
		$this->assertTrue(AdReview::reject($adId, 'Not suitable'));
		$this->assertFalse(AdLifecycle::reopen($adId, $this->userId), 'the purchase still stands');
		$this->refund($order);
		$this->assertFalse(AdLifecycle::reopen($adId, self::makeUser()), 'somebody else');
		$this->assertTrue(AdLifecycle::reopen($adId, $this->userId));
		$ad = AdRepository::get($adId);
		$this->assertSame(['draft', null, null], [$ad['status'], $ad['reject_reason'], $ad['ends_at']]);
		$this->assertSame(['download_top' => 'draft'], $this->statusByZone($adId));

		$this->assertTrue($this->pay($this->checkout($adId)));
		$this->assertSame('', $this->approveAgain($adId));
		$this->assertSame(['download_top' => 'active'], $this->statusByZone($adId));
	}

	public function testDeletingAnAccountKeepsTheAdsItPaidFor(): void
	{
		$admin = self::makeUser(['role' => 'admin']);
		$this->userId = self::makeUser();
		$live = $this->liveAd(['download_top']);
		$waiting = $this->paidAd();
		$draft = $this->draft();
		$this->assertSame([$this->userId => 2], AdRepository::paidCounts([$admin, $this->userId]));
		$this->assertTrue(AdRepository::ownsAny($this->userId));
		$this->assertTrue(AccountAdministration::delete($this->userId));
		$this->assertNull(AdRepository::get($draft));
		foreach ([$live, $waiting] as $id) {
			$ad = AdRepository::get($id);
			$this->assertSame([null, 1], [$ad['owner_id'], (int) $ad['former_owner']]);
		}
		$this->assertNotNull(AdRepository::pickForZone('home_top'));
		$this->assertSame('', $this->approveAgain($waiting, $admin), 'a paid ad waits for its review as before');

		$this->change($live, ['ends_at' => time() - 20 * self::DAY]);
		$this->change($this->childIn($live, 'download_top'), ['ends_at' => time() - 20 * self::DAY]);
		$this->assertSame(2, AdLifecycle::expireEnded());
		$this->assertSame(1, AdLifecycle::purgeExpired(14));
		$this->assertNull(AdRepository::get($live));
	}

	public function testUnpaidDraftsGoAfterTheirDaysWithThePictureAndTheOwnOnesOfTheSiteStay(): void
	{
		require_once dirname(__DIR__, 2) . '/src/includes/Housekeeping.php';
		$this->userId = self::makeUser();
		$old = $this->draft();
		$fresh = $this->draft();
		$paid = $this->paidAd();
		$house = (int) AdRepository::save(null, ['name' => 'House', 'zone' => 'home_top', 'status' => 'draft', 'image_url' => 'https://cdn.example/a.png'])['id'];
		foreach ([$old, $paid, $house] as $id) {
			$this->change($id, ['updated_at' => time() - 15 * self::DAY]);
		}
		try {
			Database::setSetting('ads_draft_days', '0');
			Housekeeping::run(Database::getInstance());
			$this->assertNotNull(AdRepository::get($old), 'switched off');

			Database::setSetting('ads_draft_days', '14');
			$lines = Housekeeping::run(Database::getInstance())['lines'];
			$this->assertStringContainsString('drafts_purged=1', $lines['ads']);
			$this->assertSame(
				[null, true, true, true],
				[AdRepository::get($old), AdRepository::get($fresh) !== null, AdRepository::get($paid) !== null, AdRepository::get($house) !== null]
			);
		} finally {
			Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` = 'ads_draft_days'");
			Database::invalidateSettingsCache();
		}
	}

	public function testAnAdministratorsPauseGivesTheTimeBack(): void
	{
		$adId = $this->liveAd(['download_top']);
		$child = $this->childIn($adId, 'download_top');
		$ends = (int) AdRepository::get($adId)['ends_at'];
		$this->assertTrue(AdLifecycle::setPaused($child, true), 'pausing one place pauses the purchase');
		$this->assertSame('paused', AdRepository::get($adId)['status']);
		$this->assertSame(['download_top' => 'paused'], $this->statusByZone($adId));
		$this->assertNull(AdRepository::pickForZone('home_top'));
		$this->assertSame(['success' => false, 'error' => 'paused'], $this->editText($adId));
		$this->assertFalse(AdLifecycle::setPaused($adId, true), 'already paused');

		foreach ([$adId, $child] as $id) {
			$this->change($id, ['paused_at' => time() - 5 * self::DAY]);
		}
		$this->assertSame(0, AdLifecycle::expireEnded(), 'a paused ad does not run out');
		$this->assertTrue(AdLifecycle::setPaused($adId, false));
		foreach ([$adId, $child] as $id) {
			$ad = AdRepository::get($id);
			$this->assertSame(['active', null], [$ad['status'], $ad['paused_at']]);
			$this->assertEqualsWithDelta($ends + 5 * self::DAY, (int) $ad['ends_at'], 2);
		}

		$this->add($adId, ['premium_top']);
		$this->assertTrue($this->pay($this->checkout($adId, true)));
		$waiting = $this->childIn($adId, 'premium_top');
		$paidUntil = (int) AdRepository::get($waiting)['ends_at'];
		$this->assertTrue(AdLifecycle::setPaused($adId, true));
		$this->change($adId, ['paused_at' => time() - 3 * self::DAY]);
		$this->assertTrue(AdLifecycle::setPaused($adId, false));
		$this->assertEqualsWithDelta($paidUntil + 3 * self::DAY, (int) AdRepository::get($waiting)['ends_at'], 2, 'also for a place still waiting for its review');

		$house = (int) AdRepository::save(null, ['name' => 'House', 'zone' => 'home_top', 'status' => 'active', 'image_url' => 'https://cdn.example/a.png', 'ends_at' => $ends])['id'];
		$this->assertTrue(AdLifecycle::setPaused($house, true));
		$this->change($house, ['paused_at' => time() - 5 * self::DAY]);
		$this->assertTrue(AdLifecycle::setPaused($house, false));
		$this->assertSame($ends, (int) AdRepository::get($house)['ends_at'], 'the date of an own ad was typed by the administrator');
	}

	public function testAnEndedAdIsRenewedNotEdited(): void
	{
		$adId = $this->liveAd();
		$this->change($adId, ['ends_at' => time() - 10]);
		$this->assertSame(1, AdLifecycle::expireEnded());
		$this->assertSame(['success' => false, 'error' => 'expired'], $this->editText($adId));
		$this->assertSame(1, $this->rowCount('notifications', "`type` = 'ad.expired'"));
		$this->assertTrue($this->pay($this->checkout($adId)));
		$this->assertSame('active', AdRepository::get($adId)['status']);
		$this->assertEqualsWithDelta(time() + 30 * self::DAY, (int) AdRepository::get($adId)['ends_at'], 5);
	}

	public function testARenewalPaidAtAnyMomentIsAdded(): void
	{
		foreach (['pending' => fn(int $id) => $this->editText($id), 'paused' => fn(int $id) => AdLifecycle::setPaused($id, true), 'rejected' => function (int $id): void {
			$this->editText($id);
			AdReview::reject($id, 'Wrong text');
		}] as $state => $meanwhile) {
			$adId = $this->liveAd(['download_top']);
			$ends = (int) AdRepository::get($adId)['ends_at'];
			$order = $this->checkout($adId);
			$meanwhile($adId);
			$this->assertTrue($this->pay($order), $state);
			$ad = AdRepository::get($adId);
			$this->assertSame([$state, $ends + 30 * self::DAY], [$ad['status'], (int) $ad['ends_at']], 'the state stays, the time is longer');
			$this->assertSame($ends + 30 * self::DAY, (int) AdRepository::get($this->childIn($adId, 'download_top'))['ends_at']);
			$this->truncate('payments', 'ads');
		}
	}

	public function testAnAdRenewedAtTheLastMomentDoesNotEnd(): void
	{
		$adId = $this->liveAd();
		$this->change($adId, ['ends_at' => time() - 1]);
		$this->assertTrue(AdLifecycle::renew($adId, $this->package));
		$this->assertFalse(AdLifecycle::expire($adId), 'the housekeeping read its list a moment earlier');
		$this->assertSame('active', AdRepository::get($adId)['status']);
		$this->assertSame(0, $this->rowCount('notifications', "`type` = 'ad.expired'"));
	}

	public function testAPlaceLeftOutOfARenewalRunsToItsEndAndLeavesItsNumbers(): void
	{
		$adId = $this->liveAd(['download_top', 'premium_top']);
		$dropped = $this->childIn($adId, 'download_top');
		$kept = $this->childIn($adId, 'premium_top');
		$ends = (int) AdRepository::get($adId)['ends_at'];
		$priced = AdPricing::priceCheckout($adId, $this->package, false, [$dropped]);
		$this->assertSame([6000, [$kept]], [$priced['amount'], $priced['children']]);
		$this->assertTrue(AdLifecycle::renew($adId, $this->package, $priced['children']));
		$this->assertSame([$ends + 30 * self::DAY, $ends, $ends + 30 * self::DAY], array_map(
			static fn(int $id): int => (int) AdRepository::get($id)['ends_at'],
			[$adId, $dropped, $kept]
		));

		AdStats::bump($adId, 10, 1);
		AdStats::bump($dropped, 5, 2);
		$this->change($dropped, ['ends_at' => time() - 1]);
		$this->assertSame(1, AdLifecycle::expireEnded());
		$this->assertNull(AdRepository::get($dropped));
		$this->assertSame(0, $this->rowCount('notifications', "`type` = 'ad.expired'"), 'the purchase itself goes on');
		$stats = AdStats::forAd($adId);
		$this->assertSame([15, 3], [(int) $stats['impressions'], (int) $stats['clicks']]);
	}

	public function testAnAdWithoutAPictureIsNeverShown(): void
	{
		$save = static fn(array $fields): int => (int) AdRepository::save(null, $fields + ['name' => 'House', 'zone' => 'home_top', 'status' => 'active'])['id'];
		$save(['image_url' => '']);
		$this->assertNull(AdRepository::pickForZone('home_top'));
		$markup = $save(['type' => 'html', 'html' => '<b>Hello</b>']);
		$this->assertSame($markup, (int) AdRepository::pickForZone('home_top')['id']);
	}

	public function testReviewRefusesWithAReason(): void
	{
		$adId = $this->draft();
		$this->assertSame('not_pending', $this->approveAgain($adId));
		$order = $this->checkout($adId);
		$this->assertTrue($this->pay($order));
		$this->change($adId, ['image_path' => null]);
		$this->assertSame('no_image', $this->approveAgain($adId));
		$this->givePicture($adId);
		$this->refund($order);
		$this->change($adId, ['status' => 'pending']);
		$this->assertSame('not_paid', $this->approveAgain($adId));
		$this->assertSame('pending', AdRepository::get($adId)['status']);
	}

	public function testOnlyTheVersionThatWasSeenIsApproved(): void
	{
		$seen = static function (int $adId): string {
			$rows = array_filter(AdReview::pending(), static fn(array $row): bool => in_array($adId, [(int) $row['id'], (int) $row['parent_ad_id']], true));
			return AdReview::version([AdRepository::get($adId), ...array_filter($rows, static fn(array $row): bool => !empty($row['parent_ad_id']))]);
		};
		$approve = function (int $adId, string $version, bool $children = false): string {
			$problem = '';
			$children
				? AdReview::approveChildren($adId, $this->userId, $problem, $version)
				: AdReview::approve($adId, $this->userId, $problem, $version);
			return $problem;
		};
		$adId = $this->paidAd(['download_top']);
		$child = $this->childIn($adId, 'download_top');
		$this->change($child, ['banner_inherited' => 0]);
		foreach ([[$adId, 'target_url', 'https://bad.example/'], [$adId, 'name', 'Other'], [$adId, 'alt_text', 'Download'], [$adId, 'image_path', 'other.png'], [$child, 'image_path', 'other.png'], [$child, 'target_url', 'https://bad.example/']] as [$id, $column, $value]) {
			$version = $seen($adId);
			$this->change($id, [$column => $value]);
			$this->assertSame('changed', $approve($adId, $version), $column . ' of ' . ($id === $adId ? 'the ad' : 'its place'));
		}
		$this->assertSame('changed', $approve($adId, ''), 'an approval without a version is one nobody can stand behind');
		$this->assertSame('pending', AdRepository::get($adId)['status']);
		$this->assertSame('', $approve($adId, $seen($adId)));

		$this->add($adId, ['premium_top']);
		$this->assertTrue($this->pay($this->checkout($adId, true)));
		$place = $this->childIn($adId, 'premium_top');
		$this->change($place, ['banner_inherited' => 0]);
		$version = $seen($adId);
		$this->change($place, ['image_path' => 'other.png']);
		$this->assertSame('changed', $approve($adId, $version, true));
		$this->assertSame('', $approve($adId, $seen($adId), true));
	}

	public function testAnAddedPlaceWaitsForItsAd(): void
	{
		$adId = $this->liveAd();
		$this->add($adId, ['download_top']);
		$this->assertTrue($this->pay($this->checkout($adId, true)));
		$approve = function () use ($adId): string {
			$problem = '';
			AdReview::approveChildren($adId, $this->userId, $problem);
			return $problem;
		};
		$ends = (int) AdRepository::get($adId)['ends_at'];
		foreach ([['status' => 'paused'], ['status' => 'rejected'], ['status' => 'expired']] as $state) {
			$this->change($adId, $state);
			$this->assertSame('parent_not_active', $approve(), $state['status']);
		}
		$this->change($adId, ['status' => 'active', 'ends_at' => null]);
		$this->assertSame('parent_not_active', $approve(), 'a bought ad always has an end');
		$this->change($adId, ['ends_at' => time() - 1]);
		$this->assertSame('parent_ended', $approve());
		$this->change($adId, ['ends_at' => $ends]);
		$this->change($this->childIn($adId, 'download_top'), ['image_path' => null]);
		$this->assertSame('no_image', $approve());
		$this->givePicture($adId);
		$this->assertSame('', $approve());
		$this->assertSame($ends, (int) AdRepository::get($this->childIn($adId, 'download_top'))['ends_at'], 'the place ends with its ad');
	}

	public function testExtraPlacesArePaidForTheDaysThatAreLeft(): void
	{
		$adId = $this->liveAd();
		$this->change($adId, ['ends_at' => time() + 10 * self::DAY - 60]);
		$this->add($adId, ['download_top']);
		$priced = AdPricing::priceCheckout($adId, $this->package, true);
		$this->assertSame([1667, 10], [$priced['amount'], $priced['days']]);
		$this->assertSame(['amount' => 5000, 'days' => 30], AdPricing::surcharge(5000, null, 30));
		$this->assertSame(['amount' => 0, 'days' => 0], AdPricing::surcharge(5000, time() - 100, 30));

		$this->package['addon_zones'] = '{"premium_top":5000}';
		$priced = AdPricing::priceCheckout($adId, $this->package, true);
		$this->assertSame([0, [], ['download_top']], [$priced['amount'], $priced['children'], $priced['unavailable']], 'a place no longer sold is not free');
	}

	public function testBoostsAddUpWithoutLosingPaidTime(): void
	{
		$adId = $this->liveAd(['download_top']);
		$left = static fn(): float => ((int) AdRepository::get($adId)['boost_until'] - time()) / self::DAY;
		$this->assertTrue(AdLifecycle::applyBoost($adId, ['weight_bonus' => 10, 'duration_days' => 6]));
		$this->assertTrue(AdLifecycle::applyBoost($adId, ['weight_bonus' => 10, 'duration_days' => 4]));
		$this->assertEqualsWithDelta(10.0, $left(), 0.01, 'the same boost adds its days');
		$this->assertTrue(AdLifecycle::applyBoost($adId, ['weight_bonus' => 20, 'duration_days' => 7]));
		$this->assertSame(20, AdRepository::activeBoost(AdRepository::get($adId)));
		$this->assertEqualsWithDelta(12.0, $left(), 0.01, 'ten days at +10 are five days at +20');
		$this->assertTrue(AdLifecycle::applyBoost($adId, ['weight_bonus' => 10, 'duration_days' => 4]));
		$this->assertSame(20, AdRepository::activeBoost(AdRepository::get($adId)));
		$this->assertEqualsWithDelta(14.0, $left(), 0.01);
		$child = AdRepository::get($this->childIn($adId, 'download_top'));
		$this->assertSame(20, AdRepository::activeBoost($child), 'every place of the purchase gets it');

		$this->change($adId, ['boost_until' => time() - 1]);
		$this->assertSame(0, AdRepository::activeBoost(AdRepository::get($adId)));
		$this->assertTrue(AdLifecycle::applyBoost($adId, ['weight_bonus' => 5, 'duration_days' => 2]));
		$this->assertSame(5, AdRepository::activeBoost(AdRepository::get($adId)), 'a finished boost counts for nothing');
		$this->assertEqualsWithDelta(2.0, $left(), 0.01);
	}

	public function testASlowReviewGivesTheTimeBack(): void
	{
		foreach ([
			'quick' => [1, 20, 0],
			'slow' => [6, 20, 6],
			'ended while waiting' => [2, -1, 2],
		] as $case => [$waited, $daysLeft, $credit]) {
			$adId = $this->liveAd();
			$this->assertTrue($this->editText($adId)['pending']);
			$ends = time() + $daysLeft * self::DAY;
			$this->change($adId, ['resubmitted_at' => time() - $waited * self::DAY, 'ends_at' => $ends]);
			$this->assertSame('', $this->approveAgain($adId), $case);
			$this->assertEqualsWithDelta($ends + $credit * self::DAY, (int) AdRepository::get($adId)['ends_at'], 5, $case);
			AdRepository::delete($adId);
		}

		$adId = $this->liveAd();
		$this->editText($adId);
		$ends = time() + 20 * self::DAY;
		$this->change($adId, ['resubmitted_at' => time() - 6 * self::DAY, 'ends_at' => $ends]);
		$this->assertTrue(AdReview::reject($adId, 'Wrong text'));
		$this->assertEqualsWithDelta($ends + 6 * self::DAY, (int) AdRepository::get($adId)['ends_at'], 5, 'a late refusal costs the buyer nothing either');

		$adId = $this->liveAd();
		$ends = (int) AdRepository::get($adId)['ends_at'];
		$this->editText($adId);
		$this->change($adId, ['resubmitted_at' => time() - 2 * self::DAY]);
		AdReview::reject($adId, 'Wrong text');
		$this->change($adId, ['updated_at' => time() - 20 * self::DAY]);
		$this->editText($adId);
		$this->change($adId, ['resubmitted_at' => time() - self::DAY]);
		$this->assertSame('', $this->approveAgain($adId));
		$this->assertSame($ends, (int) AdRepository::get($adId)['ends_at'], 'the weeks the buyer took to answer are not the reviewer\'s');
	}

	public function testARejectedAdComesBackWithTheTimeItHad(): void
	{
		$adId = $this->liveAd(['download_top']);
		$this->assertTrue($this->editText($adId)['pending']);
		$this->assertTrue(AdReview::reject($adId, 'Wrong text'));
		$this->assertSame(['download_top' => 'rejected'], $this->statusByZone($adId));
		$ends = (int) AdRepository::get($adId)['ends_at'];
		$this->assertTrue($this->editText($adId)['pending']);
		$this->assertSame(['download_top' => 'pending'], $this->statusByZone($adId), 'the paid place goes back to review with its ad');
		$this->assertSame('', $this->approveAgain($adId));
		$this->assertSame($ends, (int) AdRepository::get($adId)['ends_at']);
		$this->assertSame(['download_top' => 'active'], $this->statusByZone($adId));
	}

	public function testAPlaceWithItsMoneyBackStaysRejected(): void
	{
		$adId = $this->liveAd();
		$this->add($adId, ['download_top']);
		$order = $this->checkout($adId, true);
		$this->assertTrue($this->pay($order));
		$boost = (string) PaymentRepository::startAd('payu', $adId, (int) $this->boost(10, 7)['id'], $this->userId, 1000, 'PLN');
		$this->assertTrue($this->pay($boost));
		$this->editText($adId);
		$this->assertTrue(AdReview::reject($adId, 'Wrong text'));
		$this->refund($order);
		$this->assertTrue($this->editText($adId)['pending']);
		$this->assertSame(['download_top' => 'rejected'], $this->statusByZone($adId), 'also when a boost was bought');
	}

	public function testOwnersHearOfAnEndInTimeButNotOnTheFirstDays(): void
	{
		$short = $this->liveAd();
		$this->change($short, ['purchase_duration_days' => 3, 'ends_at' => time() + 2 * self::DAY]);
		$this->assertSame(0, AdLifecycle::warnExpiring(7), 'two of three days are left');
		$this->change($short, ['ends_at' => time() + self::DAY - 60]);
		$this->assertSame(1, AdLifecycle::warnExpiring(7));
		$long = $this->liveAd();
		$this->change($long, ['ends_at' => time() + 6 * self::DAY]);
		$this->assertSame(2, AdLifecycle::warnExpiring(7));
		$this->assertSame(2, $this->rowCount('notifications', "`type` = 'ad.expiring'"), 'once for each end');
	}

	public function testARefundGivesBackOnlyWhatWasNeverShown(): void
	{
		$orders = static fn(int $id): array => array_column(AdLifecycle::refundableOrders($id), 'ext_order_id');
		$adId = $this->draft();
		$base = $this->checkout($adId);
		$this->assertTrue($this->pay($base));
		$this->assertSame([$base], $orders($adId));
		$this->assertSame('', $this->approveAgain($adId));
		$this->assertSame([], $orders($adId), 'an ad that runs is not refunded from the queue');

		$this->add($adId, ['download_top']);
		$extra = $this->checkout($adId, true);
		$this->assertTrue($this->pay($extra));
		$this->assertSame([$extra], $orders($adId), 'only the new place');
		$boost = (string) PaymentRepository::startAd('payu', $adId, (int) $this->boost(10, 7)['id'], $this->userId, 1000, 'PLN');
		$this->assertTrue($this->pay($boost));
		$this->assertSame([$extra], $orders($adId));

		$this->editText($adId);
		$this->assertSame([$extra], $orders($adId), 'an edited ad ran before, so its base order stays');
	}

	public function testAPlaceUnderReviewStillCountsAsTaken(): void
	{
		$adId = $this->liveAd();
		$this->assertSame(1, AdRepository::activeCountInZone('home_top'));
		$this->assertSame(0, AdRepository::activeCountInZone('home_top', $adId), 'not against itself');
		$this->editText($adId);
		$this->assertSame(1, AdRepository::activeCountInZone('home_top'));
		$this->paidAd();
		$this->assertSame(1, AdRepository::activeCountInZone('home_top'), 'a new purchase takes a place when it is approved');
	}

	public function testAPackageIsCheckedBeforeItIsSold(): void
	{
		$base = ['name' => 'Month', 'zone' => 'home_top', 'amount_minor' => 1000, 'currency' => 'PLN', 'duration_days' => 30, 'enabled' => 1];
		foreach ([
			'name' => [['name' => '  '], ['name' => str_repeat('a', 121)]],
			'price' => [['amount_minor' => 0], ['amount_minor' => -5]],
			'currency' => [['currency' => 'PL'], ['currency' => 'zloty']],
			'days' => [['duration_days' => 0], ['duration_days' => 'x'], ['duration_days' => 3651]],
			'surcharge' => [['addon_zones' => ['download_top' => -1]], ['addon_zones' => ['download_top' => '']], ['addon_zones' => ['download_top' => '1.5']]],
		] as $error => $cases) {
			foreach ($cases as $fields) {
				$this->assertSame(['success' => false, 'error' => $error], AdPackageRepository::save(null, $fields + $base), json_encode($fields));
			}
		}
		$this->assertTrue(AdPackageRepository::save(null, ['amount_minor' => 0, 'enabled' => 0] + $base)['success'], 'a switched off package may wait for its price');
		$saved = AdPackageRepository::save(null, ['currency' => 'eur', 'addon_zones' => ['download_top' => 0, 'home_top' => 5, 'nowhere' => 5]] + $base);
		$row = AdPackageRepository::get((int) $saved['id']);
		$this->assertSame(['EUR', '{"download_top":0}'], [$row['currency'], $row['addon_zones']]);
	}

	public function testAPackageWithAnOpenOrderIsOnlySwitchedOff(): void
	{
		$ext = $this->checkout($this->draft());
		$id = (int) $this->package['id'];
		$this->assertSame('missing', AdPackageRepository::delete(999999));
		$this->assertSame('disabled', AdPackageRepository::delete($id));
		$this->assertSame(0, (int) AdPackageRepository::get($id)['enabled']);
		PaymentRepository::setStatus($ext, PaymentRepository::CANCELED);
		$this->assertSame('deleted', AdPackageRepository::delete($id));
	}

	private function pictureFile(int $width, int $height, int $shade): array
	{
		$path = tempnam(DATA_DIR, 'banner');
		$image = imagecreatetruecolor($width, $height);
		imagefill($image, 0, 0, (int) imagecolorallocate($image, $shade, 20, 20));
		imagepng($image, $path);
		return ['error' => UPLOAD_ERR_OK, 'tmp_name' => $path];
	}

	public function testANewBannerReachesEveryPlaceThatHasNoneOfItsOwn(): void
	{
		$created = AdLifecycle::createDraft($this->userId, $this->package, ['name' => 'Pictures', 'addons' => ['download_top', 'premium_top']]);
		$adId = (int) $created['id'];
		$own = $this->childIn($adId, 'premium_top');
		$this->assertTrue(AdBanner::save($adId, $this->pictureFile(1920, 240, 10))['success']);
		$first = AdRepository::get($adId);
		$inherited = AdRepository::get($this->childIn($adId, 'download_top'));
		$this->assertSame(AdRenderer::zoneDims('home_top'), array_slice((array) getimagesize(AdBanner::dir() . '/' . $first['image_path']), 0, 2));
		$this->assertSame([1, 0], [(int) $inherited['banner_inherited'], (int) $first['banner_inherited']]);

		$this->assertTrue(AdBanner::save($own, $this->pictureFile(1920, 240, 90))['success']);
		$ownPath = AdRepository::get($own)['image_path'];
		$this->assertTrue(AdBanner::save($adId, $this->pictureFile(1920, 240, 200))['success']);
		$second = AdRepository::get($adId);
		$this->assertNotSame($first['image_path'], $second['image_path']);
		$this->assertNotSame($inherited['image_path'], AdRepository::get((int) $inherited['id'])['image_path'], 'the shared banner follows');
		$this->assertSame($ownPath, AdRepository::get($own)['image_path'], 'a banner chosen for the place stays');

		AdBanner::processDeletionQueue();
		$this->assertCount(3, glob(AdBanner::dir() . '/*') ?: [], 'replaced files are gone');
		$this->assertNotSame(AdBanner::url($first), AdBanner::url($second), 'a new picture has a new address');
		parse_str((string) parse_url(AdBanner::url($second), PHP_URL_QUERY), $query);
		$this->assertTrue(AdBanner::signatureValid($second, $query['sig']));
		$this->assertFalse(AdBanner::signatureValid($first, $query['sig']), 'a link to one version does not open another');
		$this->assertFalse(AdBanner::signatureValid($second, ''));

		AdBanner::drop($own);
		$this->assertNull(AdRepository::get($own)['image_path']);
	}

	public function testTheShownLimitIsTheOneThatApplies(): void
	{
		Database::setSetting('ads_max_banner_kb', 700);
		$this->assertSame(700 * 1024, AdBanner::maxBytes());
		Database::setSetting('ads_max_banner_kb', 1536);
		$this->assertSame(1536 * 1024, AdBanner::maxBytes());
		Database::setSetting('ads_max_banner_kb', 102400);
		sscanf((string) ini_get('upload_max_filesize'), '%d%c', $number, $unit);
		$php = $number * ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3][strtoupper((string) $unit)];
		$this->assertSame(min(102400 * 1024, $php), AdBanner::maxBytes(), 'PHP may allow less than the setting');
	}
}
