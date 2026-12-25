<?php

final class TrafficRepositoryTest extends RepoTestCase
{
	protected function setUp(): void
	{
		$this->truncate('traffic_logs', 'traffic_daily', 'files');
	}

	public function testStatsSumOverWindow(): void
	{
		$this->insertTraffic('10.0.0.1', 1000, 'download', null, null);
		$this->insertTraffic('10.0.0.1', 500, 'upload', null, null);
		$this->assertSame(1500, Database::getTrafficStats('day'));
	}

	public function testTopIpsAndSuspicious(): void
	{
		$this->insertTraffic('10.0.0.1', 5000, 'download', null, null);
		$this->insertTraffic('10.0.0.2', 100, 'download', null, null);

		$top = Database::getTopTrafficIPs(24, 10);
		$this->assertSame('10.0.0.1', $top[0]['ip_address']);
		$this->assertSame(5000, (int) $top[0]['total_traffic']);

		$suspicious = Database::getSuspiciousIPs(1000, 24);
		$this->assertCount(1, $suspicious);
		$this->assertSame('10.0.0.1', $suspicious[0]['ip_address']);
	}

	public function testSeriesHasOneEntryPerDay(): void
	{
		$this->insertTraffic('10.0.0.1', 200, 'download', null, null);
		$series = TrafficRepository::seriesRange(strtotime('today') - 6 * 86400, time(), 'day');
		$this->assertCount(7, $series);
		$today = end($series);
		$this->assertSame(200, (int) $today['download']);
	}

	public function testTopFilesByDownloads(): void
	{
		$this->insertFile('t_low', null, ['downloads' => 1]);
		$this->insertFile('t_high', null, ['downloads' => 50]);
		$top = Database::getTopFiles(5);
		$this->assertSame('t_high', $top[0]['id']);
	}

	public function testPartsOfOneDownloadAreNotSeveralInTheRanking(): void
	{
		foreach (['whole' => [1000, 1000], 'parts' => [250, 250, 250, 260], 'broken' => [400, 400], 'nearly' => [950]] as $id => $sizes) {
			$this->insertFile($id, null, ['size' => 1000]);
			foreach ($sizes as $size) {
				$this->insertTraffic('10.0.0.1', $size, 'download', $id, null);
			}
		}
		$this->assertEquals(
			['whole' => 2, 'parts' => 1, 'nearly' => 1],
			array_column(Database::getTopFiles(5, time() - 60, time() + 60), 'downloads', 'id')
		);
	}

	public function testOldDetailsAreAggregatedBeforeTheyArePruned(): void
	{
		$pdo = Database::getInstance();
		$logs = Database::table('traffic_logs');
		$createdAt = strtotime('-40 days 12:00');
		$stmt = $pdo->prepare(
			"INSERT INTO `{$logs}`
			 (`ip_address`, `transfer_size`, `transfer_type`, `created_at`)
			 VALUES (?, ?, ?, ?), (?, ?, ?, ?)"
		);
		$stmt->execute([
			'10.0.0.7', 1200, 'download', $createdAt,
			'10.0.0.8', 300, 'upload', $createdAt,
		]);

		$result = TrafficRepository::aggregateAndPrune(30, 730);

		$this->assertSame(2, $result['deleted']);
		$this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM `{$logs}`")->fetchColumn());
		$this->assertSame(1500, Database::getTrafficStats('year'));

		$series = TrafficRepository::seriesRange(
			strtotime('-41 days'),
			strtotime('-39 days'),
			'day'
		);
		$day = date('Y-m-d', $createdAt);
		$bucket = array_values(array_filter($series, static fn(array $row): bool => $row['date'] === $day));
		$this->assertCount(1, $bucket);
		$this->assertSame(1200, (int) $bucket[0]['download']);
		$this->assertSame(300, (int) $bucket[0]['upload']);
	}

	public function testOneRunFoldsExactlyTheOldestDay(): void
	{
		$pdo = Database::getInstance();
		$logs = Database::table('traffic_logs');
		$oldDay = strtotime('-45 days 00:00:00');
		$stmt = $pdo->prepare(
			"INSERT INTO `{$logs}` (`ip_address`, `transfer_size`, `transfer_type`, `created_at`)
			 VALUES ('10.0.0.1', 10, 'download', ?), ('10.0.0.1', 20, 'download', ?),
			        ('10.0.0.1', 40, 'download', ?), ('10.0.0.1', 80, 'download', ?)"
		);
		$nextDay = strtotime('+1 day', $oldDay);
		$stmt->execute([$oldDay, $nextDay - 1, $nextDay, time()]);

		$result = TrafficRepository::aggregateAndPrune(30, 730);
		$this->assertSame(2, $result['deleted']);
		$daily = $pdo->query(
			"SELECT `day`, `transfer_size` FROM `" . Database::table('traffic_daily') . "`"
		)->fetchAll(PDO::FETCH_ASSOC);
		$this->assertCount(1, $daily);
		$this->assertSame(date('Y-m-d', $oldDay), (string) $daily[0]['day']);
		$this->assertSame(30, (int) $daily[0]['transfer_size']);
		$this->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM `{$logs}`")->fetchColumn());
	}

	public function testTopFilesPeriodsFollowTheDetailRetention(): void
	{
		Database::setSetting('traffic_detail_days', '30');
		Database::invalidateSettingsCache();
		$this->assertSame(['week', 'month'], array_keys(TrafficRepository::rankablePeriods()));
		Database::setSetting('traffic_detail_days', '400');
		Database::invalidateSettingsCache();
		$this->assertSame(['week', 'month', '3months', '6months', 'year'], array_keys(TrafficRepository::rankablePeriods()));
		Database::setSetting('traffic_detail_days', '30');
		Database::invalidateSettingsCache();
	}
}
