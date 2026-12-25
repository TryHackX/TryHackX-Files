<?php

final class PlanSalesTest extends SalesTestCase
{
	/** @param array<string, mixed> $fields */
	private function refused(array $fields): string
	{
		$result = PlanRepository::save(null, $fields + ['name' => 'Pro', 'group_id' => (int) $this->plan['group_id'], 'enabled' => 1, 'checkout_type' => 'builtin', 'amount_minor' => 100]);
		return $result['success'] ? '' : (string) $result['error'];
	}

	public function testWhatCanBeSold(): void
	{
		$this->assertSame('', $this->refused([]));
		$this->assertSame(__('api.plan_needs_amount'), $this->refused(['amount_minor' => 0]));
		$this->assertSame('', $this->refused(['amount_minor' => 0, 'enabled' => 0]), 'a draft may wait for its price');
		$this->assertSame('', $this->refused(['amount_minor' => 0, 'checkout_type' => 'link']));
		foreach (['guest', 'user'] as $slug) {
			$group = GroupRepository::getBySlug($slug);
			$this->assertSame(__('api.plan_group_free'), $this->refused(['group_id' => (int) $group['id']]), $slug);
			$this->assertSame('', $this->refused(['group_id' => (int) $group['id'], 'kind' => $slug === 'guest' ? 'guest' : 'free']), 'a showcase card may show it');
		}
		$this->assertTrue(PlanRepository::isSold((int) $this->plan['group_id']));
		$this->assertFalse(PlanRepository::isSold((int) GroupRepository::getBySlug('user')['id']));
	}

	public function testAPlanWithAnOpenOrderIsOnlySwitchedOff(): void
	{
		$id = (int) $this->plan['id'];
		$ext = $this->order();
		$this->assertSame('missing', PlanRepository::delete(999999));
		$this->assertSame('disabled', PlanRepository::delete($id));
		$this->assertSame(0, (int) PlanRepository::get($id)['enabled']);
		$this->assertTrue(PaymentReconciler::fulfil($this->row($ext), 1900, 'PLN', 'notify'), 'the buyer still gets it');
		$this->assertSame('deleted', PlanRepository::delete($id));
		$this->assertNull(PlanRepository::get($id));
	}

	public function testWhichPlanAnAccountHas(): void
	{
		$this->assertNull(PlanRepository::heldBy($this->userId));
		$group = (int) $this->plan['group_id'];
		$year = $this->makePlan(['name' => 'Pro for a year', 'group_id' => $group, 'duration_days' => 365]);
		$this->bought('payu', $year);
		$this->assertSame([(int) $year['id'], 'Pro for a year'], array_slice(array_values(PlanRepository::heldBy($this->userId) ?? []), 0, 2), 'two plans may sell one group');

		PlanRepository::save((int) $year['id'], ['name' => 'Renamed', 'group_id' => $group, 'enabled' => 0, 'checkout_type' => 'builtin', 'amount_minor' => 1900]);
		$this->assertSame('Pro for a year', PlanRepository::heldBy($this->userId)['name'] ?? '', 'what was bought keeps its name');

		$this->changeBuyer(['group_payment_ext_order_id' => null]);
		PaymentRepository::recordAdminAction(PaymentRepository::KIND_ADMIN_GRANT, (int) $this->plan['id'], $this->userId, $this->adminId);
		$this->assertSame((int) $this->plan['id'], PlanRepository::heldBy($this->userId)['plan_id'] ?? 0, 'a plan given by hand');

		$this->truncate('payments');
		$this->assertSame((int) $this->plan['id'], PlanRepository::heldBy($this->userId)['plan_id'] ?? 0, 'the only one on offer for that group');
		PlanRepository::save((int) $year['id'], ['name' => 'Renamed', 'group_id' => $group, 'enabled' => 1, 'checkout_type' => 'builtin', 'amount_minor' => 1900]);
		$this->assertSame([0, (string) GroupRepository::getById($group)['name']], array_slice(array_values(PlanRepository::heldBy($this->userId) ?? []), 0, 2), 'no guessing between two');

		$this->changeBuyer(['group_expires_at' => time() - 5]);
		$this->assertNull(PlanRepository::heldBy($this->userId), 'a plan that ran out');
	}

	public function testWhatAPurchaseWouldTakeAway(): void
	{
		$group = (int) $this->plan['group_id'];
		$better = $this->makePlan(['name' => 'Max']);
		$this->assertSame(['forever' => false, 'loses' => null, 'until' => null], PlanRepository::changeFor($this->userId, $group));
		$this->bought();
		$until = $this->holds()[1];
		$this->assertSame(['forever' => false, 'loses' => null, 'until' => $until], PlanRepository::changeFor($this->userId, $group), 'the same plan is extended');
		$this->assertSame(['forever' => false, 'loses' => 'Pro', 'until' => $until], PlanRepository::changeFor($this->userId, (int) $better['group_id']));
		$this->changeBuyer(['group_expires_at' => null]);
		$this->assertSame(['forever' => true, 'loses' => null, 'until' => null], PlanRepository::changeFor($this->userId, $group), 'nothing to extend');
		$this->assertSame('Pro', PlanRepository::changeFor($this->userId, (int) $better['group_id'])['loses']);
	}

	public function testBulkGrantsKnowWhoHasAnotherPlan(): void
	{
		$better = $this->makePlan(['name' => 'Max']);
		$ids = [$this->userId, $this->adminId, self::makeUser(['group_id' => (int) $better['group_id'], 'group_expires_at' => time() + 100]), self::makeUser(['group_id' => (int) $better['group_id'], 'group_expires_at' => time() - 100])];
		$this->bought();
		$this->assertSame([$ids[2]], PlanRepository::holdersOfOtherPlans($ids, (int) $this->plan['group_id']));
		$this->assertSame([$ids[0]], PlanRepository::holdersOfOtherPlans($ids, (int) $better['group_id']));
		$this->assertSame([], PlanRepository::holdersOfOtherPlans([], (int) $better['group_id']));
	}

	public function testSubscribersHearOfTheEndInItsLastThird(): void
	{
		$week = $this->makePlan(['duration_days' => 7]);
		$this->bought('payu', $week);
		$this->assertSame(0, PlanRepository::warnExpiring(7), 'not on the day it was bought');
		$this->changeBuyer(['group_expires_at' => time() + 2 * self::DAY]);
		$this->assertSame(1, PlanRepository::warnExpiring(7));
		$this->assertSame(1, PlanRepository::warnExpiring(7));
		$this->assertSame(1, count(array_keys($this->notices($this->userId), 'plan.expiring', true)), 'one message for one end');

		$this->truncate('payments', 'notifications');
		$this->changeBuyer(['group_expires_at' => time() + 6 * self::DAY]);
		$this->assertSame(1, PlanRepository::warnExpiring(7), 'nobody knows how long it was given for');
	}

	public function testACodeTakesAWholePercent(): void
	{
		foreach ([0, -5, 91, '10.5', 'ten', ''] as $percent) {
			$this->assertSame('percent', PromoCodeRepository::save(null, ['code' => 'BAD', 'percent_off' => $percent, 'enabled' => 1])['error'] ?? '', (string) $percent);
		}
		foreach ([1, '90'] as $percent) {
			$this->assertTrue(PromoCodeRepository::save(null, ['code' => 'GOOD' . $percent, 'percent_off' => $percent, 'enabled' => 1])['success']);
		}
	}

	public function testAPriceAfterADiscount(): void
	{
		foreach ([[1, 1900, 1881], [90, 1900, 190], [95, 1900, 190], [50, 1, 1], [33, 999, 669], [10, 5, 5]] as [$percent, $amount, $expected]) {
			$this->assertSame($expected, PromoCodeRepository::discountedAmount(['percent_off' => $percent], $amount), "{$percent}% of {$amount}");
		}
	}

	public function testAGrantFromAnotherSystemIsRecordedOnce(): void
	{
		$first = PaymentRepository::recordExternalGrant($this->plan, $this->userId, 'shop-order-1');
		$this->assertNotNull($first);
		$this->assertNull(PaymentRepository::recordExternalGrant($this->plan, $this->userId, 'shop-order-1'));
		$row = $this->row((string) $first);
		$this->assertSame([PaymentRepository::KIND_EXTERNAL_GRANT, PaymentRepository::COMPLETED, 0], [$row['kind'], $row['status'], (int) $row['amount_minor']]);
		$this->assertSame(0, PaymentStats::totals(30)['orders'], 'no money came through here');
		$this->assertSame(30, PaymentRepository::latestGrantDays($this->userId));
	}

	public function testTheListOfOrdersThatNeedAttention(): void
	{
		$fine = $this->bought();
		$parked = $this->order();
		PaymentReconciler::fulfil($this->row($parked), 5, 'PLN', 'notify');
		$canceled = $this->order();
		$this->change($canceled, ['status' => PaymentRepository::CANCELED]);
		$list = static fn(array $opts): array => array_column(PaymentStats::browse($opts)['payments'], 'ext_order_id');
		$this->assertSame([$parked], $list(['status' => 'STUCK']));
		$this->assertSame([$canceled], $list(['status' => PaymentRepository::CANCELED]));
		$this->assertSame([], $list(['status' => PaymentRepository::PENDING]), 'a parked order is not "waiting for payment"');
		$this->assertSame([$fine], $list(['search' => $fine]));
		$this->assertCount(3, $list([]));
		$this->assertSame([], $list(['kind' => 'ads']));
		$this->assertCount(3, $list(['kind' => PaymentRepository::KIND_PURCHASE]));
		$row = PaymentStats::browse(['status' => 'STUCK'])['payments'][0];
		$this->assertSame([true, 'amount_or_currency_mismatch', 'Pro'], [$row['stuck'], $row['stuck_reason'], $row['plan_name']]);
		$this->assertArrayNotHasKey('processing_token', $row);
	}
}
