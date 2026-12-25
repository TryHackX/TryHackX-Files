<?php

use PHPUnit\Framework\TestCase;

require_once PROJECT_ROOT . '/src/includes/Lang.php';
require_once PROJECT_ROOT . '/src/includes/SystemHealth.php';

final class HealthPayloadTest extends TestCase
{
	public function testRelayKeepsOnlyUpOrDown(): void
	{
		$payload = SystemHealth::working([
			'status' => 'ok',
			'version' => '9.9.9',
			'schema_version' => Database::CURRENT_SCHEMA_VERSION,
			'uploads_dir' => '/srv/files/uploads',
			'config_exists' => true,
			'database_configured' => true,
			'database_connected' => true,
		], true);

		$this->assertSame(
			[
				'success' => true,
				'php' => ['database_connected' => true],
				'python' => ['status' => 'ok', 'database_connected' => true],
				'python_running' => true,
			],
			$payload
		);
		$this->assertStringNotContainsString('/srv/files', (string) json_encode($payload));
	}

	public function testStoppedUploadServerIsReportedAsDown(): void
	{
		$this->assertSame(
			[
				'success' => false,
				'php' => ['database_connected' => false],
				'python' => null,
				'python_running' => false,
			],
			SystemHealth::working(null, false)
		);
	}

	public function testUnexpectedSidecarFieldsCannotLeakThroughStatus(): void
	{
		$payload = SystemHealth::working(['status' => ['nested' => 'x']], true);

		$this->assertFalse($payload['success']);
		$this->assertSame('unknown', $payload['python']['status'] ?? null);
		$this->assertFalse($payload['python']['database_connected'] ?? true);
	}
}
