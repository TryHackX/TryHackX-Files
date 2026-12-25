<?php

final class PaymentStatsTest extends RepoTestCase
{
	private int $userA = 0;
	private int $userB = 0;
	private int $planId = 0;

	protected function setUp(): void
	{
		$this->truncate('payments', 'plans');
		FakeProvider::configure('payu');
		$pdo = Database::getInstance();
		$pdo->prepare(
			'INSERT INTO `' . Database::table('plans') . '`
			 (`name`, `enabled`, `created_at`) VALUES (?, 1, ?)'
		)->execute(['Statistics fixture', time()]);
		$this->planId = (int) $pdo->lastInsertId();
		$this->userA = $this->makeUser();
		$this->userB = $this->makeUser();
	}

	protected function tearDown(): void
	{
		FakeProvider::forget();
	}

	private function payment(int $userId, int $minor, string $currency, string $status, int $ageDays = 0): string
	{
		$ext = PaymentRepository::start('payu', $this->planId, $userId, $minor, $currency);
		$pdo = Database::getInstance();
		$pdo->prepare('UPDATE `' . Database::table('payments') . '`
			SET `status` = ?, `created_at` = ? WHERE `ext_order_id` = ?')
			->execute([$status, time() - ($ageDays * 86400), $ext]);
		return $ext;
	}

	public function testOnlyPaidOrdersCountAsRevenue(): void
	{
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		$this->payment($this->userA, 5000, 'PLN', PaymentRepository::PENDING);
		$this->payment($this->userB, 9900, 'PLN', PaymentRepository::CANCELED);

		$s = PaymentStats::totals(30);
		$this->assertCount(1, $s['revenue']);
		$this->assertSame(1900, $s['revenue'][0]['minor'], 'a started checkout is not a sale');
		$this->assertSame(1, $s['orders']);
		$this->assertSame(1, $s['pending']);
		$this->assertSame(1, $s['canceled']);
		$this->assertSame(1, $s['buyers']);
	}

	public function testMoneyFromTheTestModeIsNotRevenue(): void
	{
		$real = $this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		FakeProvider::configure('payu', 'sandbox');
		$test = $this->payment($this->userB, 9900, 'PLN', PaymentRepository::COMPLETED);
		$this->assertSame([0, 1], [(int) PaymentRepository::byExtOrderId($real)['is_test'], (int) PaymentRepository::byExtOrderId($test)['is_test']]);

		$s = PaymentStats::totals(30);
		$this->assertSame([[1900], 1, 1], [array_column($s['revenue'], 'minor'), $s['orders'], $s['buyers']]);
		$this->assertSame(19.0, array_sum(PaymentStats::series(30)['revenue']));
		$this->assertCount(2, PaymentStats::browse()['payments'], 'both stay on the list');
	}

	public function testCurrenciesAreReportedSeparately(): void
	{
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		$this->payment($this->userB, 1900, 'EUR', PaymentRepository::COMPLETED);

		$s = PaymentStats::totals(30);
		$this->assertCount(2, $s['revenue'], '19 PLN + 19 EUR is not 38 of anything');
		$byCurrency = [];
		foreach ($s['revenue'] as $r) {
			$byCurrency[$r['currency']] = $r['minor'];
		}
		$this->assertSame(1900, $byCurrency['PLN']);
		$this->assertSame(1900, $byCurrency['EUR']);
		$this->assertSame(2, $s['orders'], 'the order count still spans both');
		$this->assertSame(2, $s['buyers']);
	}

	public function testTheSameBuyerCountsOnce(): void
	{
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);

		$s = PaymentStats::totals(30);
		$this->assertSame(2, $s['orders']);
		$this->assertSame(1, $s['buyers'], 'two purchases by one person is one buyer');
		$this->assertSame(3800, $s['revenue'][0]['minor']);
	}

	public function testTheRangeExcludesOlderPayments(): void
	{
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED, 2);
		$this->payment($this->userB, 9900, 'PLN', PaymentRepository::COMPLETED, 60);

		$this->assertSame(1900, PaymentStats::totals(7)['revenue'][0]['minor']);
		$this->assertSame(11800, PaymentStats::totals(90)['revenue'][0]['minor']);
	}

	public function testSeriesHasOneEntryPerDayIncludingEmptyOnes(): void
	{
		$this->payment($this->userA, 2500, 'PLN', PaymentRepository::COMPLETED);

		$series = PaymentStats::series(7);
		$this->assertCount(7, $series['days']);
		$this->assertCount(7, $series['revenue']);
		$this->assertSame('PLN', $series['currency']);
		$this->assertSame(25.0, $series['revenue'][6]);
		$this->assertSame(0.0, $series['revenue'][0], 'a quiet day is a real zero');
	}

	public function testBrowseFiltersByStatus(): void
	{
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::CANCELED);

		$this->assertSame(2, PaymentStats::browse()['total']);
		$this->assertSame(1, PaymentStats::browse(['status' => PaymentRepository::COMPLETED])['total']);
		$this->assertSame(1, PaymentStats::browse(['status' => PaymentRepository::CANCELED])['total']);
	}

	public function testBulkBuyerCandidatesFreezeOnlyCompletedPurchasesInRange(): void
	{
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		$this->payment($this->userA, 1900, 'PLN', PaymentRepository::COMPLETED);
		$this->payment($this->userB, 1900, 'PLN', PaymentRepository::COMPLETED, 60);
		$this->payment($this->userB, 1900, 'PLN', PaymentRepository::PENDING);

		$ids = PaymentStats::bulkGrantCandidates([
			'source' => 'buyers',
			'from' => time() - (7 * 86400),
			'to' => time() + 86400,
			'purchased_plan_id' => $this->planId,
		]);

		$this->assertSame([$this->userA], $ids, 'duplicates, pending payments and old buyers are excluded');
	}
}
