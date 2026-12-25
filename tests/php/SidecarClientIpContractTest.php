<?php

use PHPUnit\Framework\TestCase;

require_once PROJECT_ROOT . '/src/includes/ClientIp.php';

final class SidecarClientIpContractTest extends TestCase
{
	/** @return array<string, mixed> */
	private static function vectors(): array
	{
		$raw = file_get_contents(PROJECT_ROOT . '/tests/fixtures/client-ip.json');
		return json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
	}

	public function testThrottleKeysMatchTheSharedVectors(): void
	{
		$vectors = self::vectors()['throttle_keys'];
		$this->assertNotEmpty($vectors);
		foreach ($vectors as [$ip, $key]) {
			$this->assertSame($key, filehostThrottleKey($ip), "throttle key of '{$ip}'");
			$this->assertLessThanOrEqual(45, strlen(filehostThrottleKey($ip)), 'fits every address column');
		}
	}

	public function testClientAddressResolutionMatchesTheSharedVectors(): void
	{
		$cases = self::vectors()['resolve'];
		$this->assertNotEmpty($cases);
		foreach ($cases as $case) {
			$this->assertSame(
				$case['expected'],
				filehostResolveClientIp($case['server'], $case['trusted'], $case['header']),
				$case['case']
			);
		}
	}
}
