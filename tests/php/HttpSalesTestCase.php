<?php

abstract class HttpSalesTestCase extends HttpTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		self::emptyTables('audit_log', 'notifications', 'promo_reservations', 'promo_codes', 'payment_events', 'payments', 'ad_stats_daily', 'ads', 'ad_packages');
		self::restoreSystemGroups();
		$this->answers([]);
		$this->provider('payu');
	}

	/** @return array<string, string> */
	protected static function serverEnvironment(): array
	{
		$port = self::reserveFreePort();
		self::startProcess('payments', [
			PHP_BINARY, '-S', '127.0.0.1:' . $port, PROJECT_ROOT . '/tests/php/fixtures/fake_payments.php',
		], PROJECT_ROOT . '/tests/php/fixtures', ['FAKE_PAYMENTS_DIR' => TEST_HTTP_DATA]);
		return ['TEST_PAYU_HOST' => 'http://127.0.0.1:' . $port, 'TEST_P24_HOST' => 'http://127.0.0.1:' . $port];
	}

	/** @param array<string, array{0: int, 1: mixed}> $answers */
	protected function answers(array $answers): void
	{
		file_put_contents(TEST_HTTP_DATA . '/answers.json', json_encode((object) $answers));
		file_put_contents(TEST_HTTP_DATA . '/calls.jsonl', '');
	}

	/** @return list<mixed> */
	protected function sentTo(string $method, string $glob): array
	{
		$calls = array_map(
			static fn(string $line): array => json_decode($line, true),
			file(TEST_HTTP_DATA . '/calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []
		);
		return array_column(array_filter(
			$calls,
			static fn(array $call): bool => $call['method'] === $method && fnmatch($glob, $call['path'])
		), 'body');
	}

	protected function provider(string $name, string $environment = 'production'): void
	{
		FakeProvider::configure($name, $environment);
		self::serverSettingsChanged();
	}

	/** @return array<string, mixed> */
	protected function lastOrder(): array
	{
		return Database::getInstance()->query('SELECT * FROM `' . Database::table('payments') . '` ORDER BY `id` DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
	}

	protected function row(string $ext): array
	{
		return PaymentRepository::byExtOrderId($ext) ?? [];
	}

	/** @param array<string, mixed> $body */
	protected function payuNotify(array $body, string $key = 'payu-md5'): int
	{
		$raw = (string) json_encode($body);
		return self::request('POST', '/api.php?action=payu_notify', $raw, [
			'Content-Type: application/json',
			'OpenPayu-Signature: sender=checkout;signature=' . md5($raw . $key) . ';algorithm=MD5;content=DOCUMENT',
		])['status'];
	}

	/** @param array<string, mixed> $order */
	protected function paid(array $order, array $changes = []): array
	{
		return ['order' => $changes + [
			'orderId' => $order['provider_order_id'], 'extOrderId' => $order['ext_order_id'],
			'totalAmount' => (string) $order['amount_minor'], 'currencyCode' => $order['currency'], 'status' => 'COMPLETED',
		]];
	}
}
