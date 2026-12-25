<?php

require_once PROJECT_ROOT . '/src/includes/api/ApiSupport.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookUrlSecurityTest extends TestCase
{
	public function testPublicAddressOnDefaultPortsIsAccepted(): void
	{
		$this->assertSame('', webhookUrlProblem('https://8.8.8.8/hook'));
		$this->assertSame('', webhookUrlProblem('https://8.8.8.8:443/hook'));
		$this->assertSame('', webhookUrlProblem('http://1.1.1.1/hook?event=upload'));
	}

	#[DataProvider('unsafeUrlProvider')]
	public function testInternalAndAmbiguousDestinationsAreRejectedWithTheReason(string $url, string $reason): void
	{
		$this->assertSame($reason, webhookUrlProblem($url));
	}

	public static function unsafeUrlProvider(): array
	{
		return [
			'loopback v4' => ['http://127.0.0.1/hook', 'private'],
			'loopback v6' => ['http://[::1]/hook', 'private'],
			'private' => ['https://10.0.0.1/hook', 'private'],
			'home network' => ['http://192.168.1.10/hook', 'private'],
			'link local metadata' => ['http://169.254.169.254/latest/meta-data', 'private'],
			'unspecified' => ['http://0.0.0.0/hook', 'private'],
			'multicast' => ['http://224.0.0.1/hook', 'private'],
			'shared carrier range' => ['http://100.64.0.1/hook', 'private'],
			'non-default port' => ['https://8.8.8.8:8443/hook', 'port'],
			'the port of the other scheme' => ['http://8.8.8.8:443/hook', 'port'],
			'embedded credentials' => ['https://user:pass@8.8.8.8/hook', 'format'],
			'non-http scheme' => ['file:///etc/passwd', 'format'],
			'no scheme' => ['example.com/hook', 'format'],
			'no such domain' => ['https://hook.invalid/hook', 'dns'],
		];
	}
}
