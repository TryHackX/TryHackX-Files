<?php

final class PaymentFulfilmentFailureTest extends RepoTestCase
{
	private int $groupId = 0;
	private int $userId = 0;
	private int $planId = 0;

	protected function setUp(): void
	{
		$this->truncate('notifications', 'notification_prefs', 'promo_reservations', 'promo_codes', 'payments', 'plans', 'users', 'security_events', 'audit_log');
		applyTestNotificationDefaults();
		$group = Database::saveGroup(null, ['name' => 'Failure plan ' . bin2hex(random_bytes(3))]);
		$this->groupId = (int) $group['id'];
		$this->userId = self::makeUser();
		$plan = PlanRepository::save(null, [
			'name' => 'Failure plan',
			'group_id' => $this->groupId,
			'duration_days' => 30,
			'enabled' => 1,
		]);
		$this->planId = (int) $plan['id'];
	}

	protected function tearDown(): void
	{
		$this->truncate('notifications', 'promo_reservations', 'promo_codes', 'payments', 'plans', 'security_events');
		if ($this->groupId > 0) {
			Database::deleteGroup($this->groupId);
		}
	}

	private function heldNotices(): int
	{
		return (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('notifications') . "` WHERE `type` = 'payment.held'"
		)->fetchColumn();
	}

	public function testPromoOrderPaidAfterTheGiveUpSweepIsStillDelivered(): void
	{
		PromoCodeRepository::save(null, ['code' => 'LATE', 'percent_off' => 25, 'max_uses' => 1, 'enabled' => 1]);
		$ext = PaymentRepository::start('przelewy24', $this->planId, $this->userId, 750, 'PLN', PromoCodeRepository::findByCode('LATE'));
		$this->assertNotNull($ext);
		PaymentRepository::setStatus((string) $ext, PaymentRepository::CANCELED);
		$this->assertSame(0, (int) PromoCodeRepository::findByCode('LATE')['reserved_count']);
		$other = (string) PaymentRepository::start('przelewy24', $this->planId, self::makeUser(), 750, 'PLN', PromoCodeRepository::findByCode('LATE'));
		$this->assertTrue(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId($other), 750, 'PLN', 'p24-notify'));
		$this->assertSame(1, (int) PromoCodeRepository::findByCode('LATE')['used_count']);

		$this->assertTrue(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId((string) $ext), 750, 'PLN', 'p24-notify'));
		$row = PaymentRepository::byExtOrderId((string) $ext);
		$this->assertSame(PaymentRepository::COMPLETED, $row['status']);
		$this->assertNotNull($row['granted_at']);
		$code = PromoCodeRepository::findByCode('LATE');
		$this->assertSame(2, (int) $code['used_count']);
		$this->assertSame(0, (int) $code['reserved_count']);
		$this->assertSame(0, $this->heldNotices());
	}

	public function testOrderWhoseGroupVanishedIsParkedAndAnnouncedOnce(): void
	{
		$ext = (string) PaymentRepository::start('payu', $this->planId, $this->userId, 1000, 'PLN');
		Database::getInstance()->exec('UPDATE `' . Database::table('plans') . '` SET `enabled` = 0');
		$this->assertSame(
			['success' => false, 'error' => 'api.group_has_pending_payments'],
			Database::deleteGroup($this->groupId),
			'a group with a paid order in flight must not be deletable'
		);
		Database::getInstance()->prepare("DELETE FROM `" . Database::table('groups') . "` WHERE `id` = ?")
			->execute([$this->groupId]);
		$deletedGroup = $this->groupId;
		$this->groupId = 0;

		for ($i = 0; $i < 3; $i++) {
			$this->assertFalse(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId($ext), 1000, 'PLN', 'notify'));
		}
		$row = PaymentRepository::byExtOrderId($ext);
		$this->assertNull($row['granted_at']);
		$this->assertTrue(PaymentReconciler::isPermanentError($row['fulfillment_last_error']));
		$this->assertSame(1, $this->heldNotices(), 'the buyer hears about it once, not on every attempt');

		$sweep = PaymentReconciler::sweepPending();
		$this->assertSame(0, $sweep['checked'], 'a parked order leaves the polling sweep');
		$this->assertGreaterThan(0, $deletedGroup);
	}

	public function testAPassingFailureIsAnnouncedOnlyWhenItLasts(): void
	{
		$ext = (string) PaymentRepository::start('payu', $this->planId, $this->userId, 1000, 'PLN');
		$pdo = Database::getInstance();
		$pdo->exec(
			'CREATE TRIGGER `fh_test_grant_fail` BEFORE UPDATE ON `' . Database::table('users') . "`
			 FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced grant failure'"
		);
		try {
			for ($i = 0; $i < 2; $i++) {
				$this->assertFalse(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId($ext), 1000, 'PLN', 'notify'));
			}
			$this->assertSame(0, $this->heldNotices(), 'most of these pass by the next quarter of an hour');
			PaymentRepository::mergeMeta($ext, ['_paid_at' => time() - 3601]);
			for ($i = 0; $i < 2; $i++) {
				$this->assertFalse(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId($ext), 1000, 'PLN', 'notify'));
			}
		} finally {
			$pdo->exec('DROP TRIGGER IF EXISTS `fh_test_grant_fail`');
		}
		$row = PaymentRepository::byExtOrderId($ext);
		$this->assertNull($row['granted_at']);
		$this->assertFalse(PaymentReconciler::isPermanentError($row['fulfillment_last_error']));
		$this->assertSame(1, $this->heldNotices());

		$this->assertTrue(PaymentReconciler::fulfil($row, 1000, 'PLN', 'notify'));
		$this->assertSame(PaymentRepository::COMPLETED, PaymentRepository::byExtOrderId($ext)['status']);
	}

	private function administrator(): int
	{
		return self::makeUser(['role' => 'admin']);
	}

	private function stuckNotices(): int
	{
		return (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('notifications') . "` WHERE `type` = 'payment.stuck'"
		)->fetchColumn();
	}

	public function testAShortPaymentIsParkedAndAnnouncedOnce(): void
	{
		$this->administrator();
		$ext = (string) PaymentRepository::start('payu', $this->planId, $this->userId, 1000, 'PLN');
		for ($i = 0; $i < 3; $i++) {
			$this->assertFalse(PaymentReconciler::fulfil(PaymentRepository::byExtOrderId($ext), 10, 'PLN', 'poll'));
		}
		$row = PaymentRepository::byExtOrderId($ext);
		$this->assertTrue(PaymentReconciler::isPermanentError($row['fulfillment_last_error']));
		$this->assertSame(0, PaymentReconciler::sweepPending()['checked']);
		$this->assertSame(1, $this->stuckNotices());
		$this->assertSame(1, (int) Database::getInstance()->query(
			"SELECT COUNT(*) FROM `" . Database::table('audit_log') . "` WHERE `action` = 'payment_amount_mismatch'"
		)->fetchColumn());
	}

	public function testAnOrderWhoseBuyerIsGoneIsParked(): void
	{
		$this->administrator();
		$buyerId = self::makeUser();
		$ext = (string) PaymentRepository::start('payu', $this->planId, $buyerId, 1000, 'PLN');
		$this->assertTrue(AccountAdministration::delete($buyerId));
		$payment = PaymentRepository::byExtOrderId($ext);
		$this->assertNull($payment['user_id'], 'the order outlives its buyer');

		$this->assertFalse(PaymentReconciler::fulfil($payment, 1000, 'PLN', 'notify'));
		$row = PaymentRepository::byExtOrderId($ext);
		$this->assertSame('permanent:buyer_gone', $row['fulfillment_last_error']);
		$this->assertSame(1, (int) $row['fulfillment_attempts']);
		$this->assertSame(1, $this->stuckNotices());
		$this->assertSame(0, PaymentReconciler::sweepPending()['checked']);
	}

}
