<?php

final class HttpStatisticsTest extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::emptyTables('traffic_logs', 'traffic_daily');
		self::setting('app_timezone', 'Europe/Warsaw');
	}

	private static function transfer(string $ip, int $bytes, int $hoursAgo): void
	{
		self::insertRow('traffic_logs', ['ip_address' => $ip, 'transfer_size' => $bytes, 'transfer_type' => 'download', 'created_at' => time() - $hoursAgo * 3600]);
	}

	private static function traffic(string $query): array
	{
		return self::getJson('/api.php?action=admin_traffic&lang=en&' . $query);
	}

	public function testAChartOfDatesInTheWrongOrderIsTheSameChart(): void
	{
		self::signInAdmin();
		self::transfer('198.51.100.3', 5000, 72);
		$day = static fn(int $ago): string => (new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw')))->modify("-{$ago} days")->format('Y-m-d');
		$right = self::traffic("range=custom&from={$day(9)}&to={$day(1)}");
		$swapped = self::traffic("range=custom&from={$day(1)}&to={$day(9)}");
		$this->assertSame([$day(9), $day(1), 9], [$right['from_date'], $right['to_date'], count($right['series'])]);
		$this->assertSame($right, $swapped);
		$this->assertSame(5000, array_sum(array_column($right['series'], 'download')));
		$refused = self::traffic('range=custom&from=2026-02-31&to=2026-03-01');
		$this->assertSame([422, self::english('api.bad_date')], [$refused['status'], $refused['error']]);
		$this->assertSame($day(0), self::traffic("range=custom&from={$day(2)}")['to_date']);
		$this->assertSame($day(0), self::traffic("range=custom&from={$day(2)}&to=2099-01-01")['to_date'], 'no empty days ahead');
	}

	public function testHoursAreDrawnOnlyWhereTheyAreKnown(): void
	{
		self::signInAdmin();
		self::transfer('198.51.100.3', 5000, 30);
		self::insertRow('traffic_daily', ['day' => date('Y-m-d', time() - 200 * 86400), 'transfer_type' => 'download', 'transfer_size' => 7000, 'transfer_count' => 1]);
		$year = self::traffic('range=1y&bucket=hour');
		$this->assertSame(['day', true, 12000], [$year['bucket'], $year['clamped'], array_sum(array_column($year['series'], 'download'))]);
		$week = self::traffic('range=7d&bucket=hour');
		$this->assertSame(['hour', false, 5000], [$week['bucket'], $week['clamped'], array_sum(array_column($week['series'], 'download'))]);
		$old = date('Y-m-d', time() - 60 * 86400);
		$this->assertSame('day', self::traffic("range=custom&from={$old}&to={$old}")['bucket'], 'one day, but older than the log of single transfers');
		$this->assertSame(['hour', false], array_values(array_intersect_key(self::traffic('range=24h'), ['bucket' => 1, 'clamped' => 1])));
	}

	public function testTrackingAnswersTheQuestionThatWasAsked(): void
	{
		self::signInAdmin();
		self::transfer('198.51.100.3', 5000, 48);
		$page = static fn(string $query): string => self::request('GET', '/panel.php?tab=moderate&mstab=tracking&lang=en&' . $query)['body'];
		$title = static fn(string $hours): string => str_replace(':h', $hours, self::english('panel.track.top'));
		$this->assertStringContainsString($title('24'), $page(''));
		$this->assertStringNotContainsString('198.51.100.3', $page(''));
		$three = $page('period=72');
		$this->assertStringContainsString($title('72'), $three);
		$this->assertStringContainsString('198.51.100.3', $three);
		$this->assertStringContainsString($title('1'), $page('period=-5'));
		$this->assertStringContainsString($title('720'), $page('period=99999'));
		$this->assertStringContainsString('tab=users&search=198.51.100.3', $three);

		for ($i = 0; $i < TrafficRepository::SUSPICIOUS_LIMIT + 5; $i++) {
			self::transfer('203.0.' . intdiv($i, 250) . '.' . $i % 250, 2 * 1048576, 1);
		}
		$many = $page('threshold=1&unit=MB');
		$this->assertSame(TrafficRepository::SUSPICIOUS_LIMIT, substr_count($many, 'tab=users&search='));
		$this->assertStringContainsString('Showing 200 of 205 addresses', $many);
	}

	public function testAModeratorSeesTrueRetentionAndNoLinkThatLeadsNowhere(): void
	{
		$group = GroupRepository::getBySlug('moderator');
		$permissions = Permissions::parse($group['permissions']);
		Database::getInstance()->prepare('UPDATE `' . Database::table('groups') . "` SET `permissions` = ? WHERE `slug` = 'moderator'")
			->execute([implode(',', [...$permissions, 'moderation.audit.view'])]);
		self::setting('audit_retention_days', 365);
		self::transfer('198.51.100.3', 5000, 1);
		self::signInFresh('httpmodstat', ['role' => 'moderator', 'staff_group_id' => (int) $group['id']]);
		$tracking = self::request('GET', '/panel.php?tab=moderate&mstab=tracking&lang=en')['body'];
		$this->assertStringContainsString('198.51.100.3', $tracking);
		$this->assertStringNotContainsString('tab=users&search=', $tracking);
		$this->assertStringContainsString('365', strip_tags(strstr(self::request('GET', '/panel.php?tab=moderate&mstab=audit&lang=en')['body'], 'fa-clock-rotate-left') ?: ''));
		self::setting('audit_retention_days', 0);
		$this->assertStringNotContainsString('fa-clock-rotate-left', self::request('GET', '/panel.php?tab=moderate&mstab=audit&lang=en')['body']);
	}

	public function testReceiptsAndBansUseTheZoneOfTheSite(): void
	{
		$buyer = self::signInFresh('httpzone');
		self::setting('invoice_enabled', '1');
		$paid = (new DateTimeImmutable('2027-01-01 00:30', new DateTimeZone('Europe/Warsaw')))->getTimestamp();
		self::insertRow('payments', ['provider' => 'payu', 'ext_order_id' => 'zone-1', 'user_id' => $buyer, 'amount_minor' => 1000, 'currency' => 'PLN', 'status' => 'COMPLETED',
			'kind' => 'purchase', 'granted_at' => $paid, 'created_at' => $paid, 'updated_at' => $paid]);
		$receipt = self::request('GET', '/api.php?action=invoice&order=zone-1')['body'];
		$this->assertMatchesRegularExpression('#/2027/\d+#', $receipt);
		$this->assertStringContainsString('1 sty 2027', $receipt);

		$until = time() + 5 * 3600;
		self::insertRow('blacklists', ['type' => 'ip', 'value' => self::$ip, 'reason' => '', 'expires_at' => $until, 'created_at' => time()]);
		$local = (new DateTimeImmutable('@' . $until))->setTimezone(new DateTimeZone('Europe/Warsaw'));
		$month = explode(' ', Lang::shipped('pl')['common.months'])[(int) $local->format('n') - 1];
		$expected = $local->format('j ') . $month . $local->format(' Y, H:i T');
		$this->assertStringContainsString($expected, self::request('GET', '/index.php')['body']);
	}

	public function testTheZoneIsChosenInTheSettings(): void
	{
		self::signInAdmin();
		$page = self::request('GET', '/panel.php?tab=settings&stab=general&lang=en')['body'];
		$this->assertMatchesRegularExpression('/<option value="Europe\/Warsaw" selected>/', $page);
		$this->assertStringContainsString(' CET', $page . ' CEST');
		$this->assertStringContainsString('Asia/Ho Chi Minh', $page);
	}
}
