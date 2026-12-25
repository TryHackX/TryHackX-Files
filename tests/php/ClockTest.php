<?php

final class ClockTest extends AdTestCase
{
	private string $before = '';

	protected function setUp(): void
	{
		parent::setUp();
		$this->before = date_default_timezone_get();
		$this->truncate('traffic_logs', 'traffic_daily');
	}

	protected function tearDown(): void
	{
		Database::setSetting('app_timezone', '');
		date_default_timezone_set($this->before);
		parent::tearDown();
	}

	private function zone(string $zone): void
	{
		Database::setSetting('app_timezone', $zone);
		Clock::useSiteZone();
	}

	private static function utc(string $time): int
	{
		return (new DateTimeImmutable($time, new DateTimeZone('UTC')))->getTimestamp();
	}

	public function testTheSiteZoneIsUsedAndABadOneFallsBackToTheServer(): void
	{
		$evening = self::utc('2026-12-24 21:40');
		$this->zone('Europe/Warsaw');
		$this->assertSame('24 gru 2026, 22:40 CET', Clock::moment($evening, 'pl'));
		$this->assertSame('Jul 24, 2026, 23:40 CEST', Clock::moment(self::utc('2026-07-24 21:40'), 'en'));
		foreach (['', 'Mars/Olympus'] as $zone) {
			$this->zone($zone);
			$this->assertSame(Clock::serverZone(), date_default_timezone_get());
		}
	}

	public function testDaysAreCountedByTheCalendarAcrossAChangeOfTime(): void
	{
		$this->zone('Europe/Warsaw');
		$after = self::utc('2026-10-26 22:30');
		$days = Clock::lastDays(30, $after);
		$this->assertSame(['2026-09-27', '2026-10-24', '2026-10-25', '2026-10-26'], [$days[0], ...array_slice($days, -3)]);
		$this->assertCount(30, array_unique($days));
		$this->assertSame('2026-09-27 00:00', date('Y-m-d H:i', Clock::startOf(30, $after)));
		$this->assertSame(25 * 3600, Clock::endOfDay((int) Clock::day('2026-10-25')) + 1 - Clock::day('2026-10-25'));
		foreach (['2026-02-30', '2026-1-5', '', 'yesterday', ['2026-01-01'], null, '2026-01-01T00:00'] as $text) {
			$this->assertNull(Clock::day($text));
		}
	}

	public function testAChartPutsEveryTransferUnderItsLocalDay(): void
	{
		$times = [self::utc('2026-07-10 23:30'), self::utc('2026-01-10 23:30'), self::utc('2026-03-29 00:59'), self::utc('2026-10-25 01:30')];
		foreach (['Europe/Warsaw', 'UTC', 'Asia/Kolkata', 'Pacific/Chatham', 'America/St_Johns'] as $zone) {
			$this->zone($zone);
			foreach ($times as $at) {
				$this->truncate('traffic_logs');
				$this->transfer(700, $at);
				$found = array_filter(TrafficRepository::seriesRange($at - 3 * 86400, $at + 2 * 86400, 'day'), static fn(array $slot): bool => $slot['download'] > 0);
				$this->assertSame([[date('Y-m-d', $at), 700]], array_map(static fn(array $slot): array => [$slot['date'], $slot['download']], array_values($found)), $zone);
				$hour = array_values(array_filter(TrafficRepository::seriesRange($at - 7200, $at + 7200, 'hour'), static fn(array $slot): bool => $slot['download'] > 0));
				$this->assertSame(date('Y-m-d H:00', $at), $hour[0]['date'] ?? null, $zone);
			}
		}
	}

	public function testTilesTablesAndChartsCoverTheSameDays(): void
	{
		$this->zone('Europe/Warsaw');
		$this->insertRow('ads', ['name' => 'A', 'type' => 'text', 'zone' => 'home_top', 'status' => 'active', 'created_at' => time(), 'updated_at' => time()]);
		$ad = (int) Database::getInstance()->lastInsertId();
		$midnight = Clock::startOf(1);
		foreach ([0, 29, 30] as $ago) {
			$this->insertRow('ad_stats_daily', ['ad_id' => $ad, 'day' => date('Y-m-d', (new DateTimeImmutable())->setTimestamp($midnight)->modify("-{$ago} days")->getTimestamp()), 'impressions' => 100, 'clicks' => 1]);
		}
		$this->assertSame(200, AdStats::totals(30)['impressions']);
		$this->assertSame(200, array_sum(AdStats::series(30)['impressions']));
		$this->assertSame(200, AdStats::perAd(30)[0]['impressions']);

		foreach ([Clock::startOf(30) + 60, Clock::startOf(30) - 60, time() - 5] as $at) {
			$this->insertRow('payments', ['provider' => 'payu', 'ext_order_id' => bin2hex(random_bytes(8)), 'plan_id' => null, 'user_id' => self::makeUser(), 'amount_minor' => 1000, 'currency' => 'PLN',
				'status' => PaymentRepository::COMPLETED, 'kind' => PaymentRepository::KIND_PURCHASE, 'created_at' => $at, 'updated_at' => $at]);
		}
		$series = PaymentStats::series(30);
		$this->assertSame(2, PaymentStats::totals(30)['orders']);
		$this->assertSame([2, 20.0], [array_sum($series['orders']), array_sum($series['revenue'])]);
		$this->assertSame(Clock::lastDays(30), $series['days']);
	}

	private function transfer(int $bytes, int $at, string $ip = '198.51.100.3'): void
	{
		$this->insertRow('traffic_logs', ['ip_address' => $ip, 'transfer_size' => $bytes, 'transfer_type' => 'download', 'created_at' => $at]);
	}
}
