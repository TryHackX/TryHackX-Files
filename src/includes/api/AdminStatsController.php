<?php

final class AdminStatsController
{

	public static function handleAdminActiveDownloads()
	{
		sendCachedJson([
			'success' => true,
			'downloads' => Database::getActiveDownloads(100),
			'uploads' => ActiveDownloadRepository::listActiveUploads(100),
			'now' => time(),
		]);
	}

	public static function handleAdminKillDownload()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}

		if (Database::killActiveDownload($id)) {
			Database::logAudit('download_killed', 'active_download #' . $id);
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.kill_download_failed')]);
		}
	}

	public static function handleAdminKillUpload()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}

		if (ActiveDownloadRepository::killUpload($id)) {
			Database::logAudit('upload_killed', 'active_upload #' . $id);
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.kill_download_failed')]);
		}
	}

	public static function handleAdminDashboard()
	{
		$stats = FileBrowser::getStats();
		sendCachedJson([
			'success' => true,
			'stats' => $stats,
			'top_files' => Database::getTopFiles(5),
			'active_downloads' => Database::getActiveDownloadCount(),
			'traffic_today' => Database::getTrafficStats('day'),
			'traffic_month' => Database::getTrafficStats('month'),
		]);
	}

	private static function resolvePeriod(string $period): array
	{
		$presets = [
			'week' => '-1 week', 'month' => '-1 month', '3months' => '-3 months',
			'6months' => '-6 months', 'year' => '-1 year',
		];
		if (isset($presets[$period])) {
			return [strtotime($presets[$period]), null];
		}
		if ($period === 'custom') {
			$from = trim((string) ($_GET['from'] ?? ''));
			$to = trim((string) ($_GET['to'] ?? ''));
			$fromTs = $from !== '' ? strtotime($from . ' 00:00:00') : null;
			$toTs = $to !== '' ? strtotime($to . ' 23:59:59') : null;
			return [$fromTs ?: null, $toTs ?: null];
		}
		return [null, null];
	}

	public static function handleAdminTraffic()
	{
		$range = (string) ($_GET['range'] ?? '7d');
		$now = time();
		$spans = [
			'24h' => 86400, '48h' => 172800, '7d' => 604800, '30d' => 2592000,
			'90d' => 7776000, '6m' => 15552000, '1y' => 31536000,
		];

		if ($range === 'custom') {
			$dates = array_filter(
				[$_GET['from'] ?? '', $_GET['to'] ?? ''],
				static fn(mixed $text): bool => !is_string($text) || trim($text) !== ''
			);
			$days = array_map(Clock::day(...), $dates);
			if (in_array(null, $days, true)) {
				http_response_code(422);
				echo json_encode(['success' => false, 'error' => __('api.bad_date')]);
				return;
			}
			if (count($days) === 2 && $days[0] > $days[1]) {
				$days = [$days[1], $days[0]];
			}
			$to = min(Clock::endOfDay($days[1] ?? $now), Clock::endOfDay(Clock::startOf(1)));
			$from = $days[0] ?? $to - 604800;
		} else {
			$from = $now - ($spans[$range] ?? $spans['7d']);
			$to = $now;
		}

		$from = min($to, max($from, $now - (5 * 31536000)));

		$span = $to - $from;
		$wanted = (string) ($_GET['bucket'] ?? '');
		$bucket = in_array($wanted, ['hour', 'day', 'month'], true)
			? $wanted
			: ($span <= 172800 ? 'hour' : ($span <= 10368000 ? 'day' : 'month'));
		if ($bucket === 'hour' && !TrafficRepository::hourly($from, $to)) {
			$bucket = 'day';
		}

		echo json_encode([
			'success' => true,
			'range' => $range,
			'bucket' => $bucket,
			'clamped' => $wanted === 'hour' && $bucket !== 'hour',
			'hourly_days' => min(TrafficRepository::HOURLY_DAYS, TrafficRepository::detailDays()),
			'detail_days' => TrafficRepository::detailDays(),
			'from' => $from,
			'to' => $to,
			'from_date' => date('Y-m-d', $from),
			'to_date' => date('Y-m-d', $to),
			'series' => Database::getTrafficSeriesRange($from, $to, $bucket),
		]);
	}

	public static function handleAdminTopFiles()
	{
		$period = (string) ($_GET['period'] ?? 'all');
		[$from, $to] = self::resolvePeriod($period);
		$limit = max(1, min(20, (int) ($_GET['limit'] ?? 5)));

		$clamped = false;
		$detailDays = TrafficRepository::detailDays();
		if ($from !== null || $to !== null) {
			$oldest = (int) strtotime('today') - $detailDays * 86400;
			if ($from === null || $from < $oldest) {
				$from = $oldest;
				$clamped = true;
			}
		}

		echo json_encode([
			'success' => true,
			'period' => $period,
			'from' => $from,
			'to' => $to,
			'clamped' => $clamped,
			'detail_days' => $detailDays,
			'top_files' => Database::getTopFiles($limit, $from, $to),
		]);
	}

	public static function handleAdminAuditLog()
	{
		$page = requestedPage();
		$data = Database::getAuditLog($page, 30);
		sendCachedJson(['success' => true] + $data);
	}
}
