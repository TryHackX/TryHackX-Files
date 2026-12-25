<?php

require_once dirname(__DIR__) . '/SystemHealth.php';

final class HealthController
{
	public static function handleHealth(): void
	{
		$payload = SystemHealth::outside(($_GET['all'] ?? '') === '1');
		http_response_code($payload['success'] ? 200 : 503);
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		echo json_encode($payload);
	}

	public static function handleAdminHealth(): void
	{
		$rows = [];
		foreach (SystemHealth::checks() as $name => $check) {
			$rows[] = ['name' => __('panel.health.' . $name)] + $check;
		}
		echo json_encode(['success' => true, 'checks' => $rows]);
	}
}
