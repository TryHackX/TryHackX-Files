<?php

final class P24
{
	private const HOST_SANDBOX = 'https://sandbox.przelewy24.pl';
	private const HOST_LIVE = 'https://secure.przelewy24.pl';
	private const EMAIL_MAX = 50;

	public static function config(): array
	{
		$v = PaymentPlugins::values('przelewy24', true);
		$merchantId = trim((string) ($v['merchant_id'] ?? ''));
		$posId = trim((string) ($v['pos_id'] ?? '')) ?: $merchantId;
		return [
			'merchant_id' => $merchantId,
			'pos_id' => $posId,
			'crc' => trim((string) ($v['crc'] ?? '')),
			'api_key' => trim((string) ($v['api_key'] ?? '')),
			'currency' => strtoupper(trim((string) ($v['currency'] ?? ''))) ?: 'PLN',
			'sandbox' => strtolower(trim((string) ($v['environment'] ?? 'sandbox'))) !== 'production',
		];
	}

	public static function isConfigured(): bool
	{
		$c = self::config();
		return ctype_digit($c['merchant_id'])
			&& ctype_digit($c['pos_id'])
			&& $c['crc'] !== ''
			&& $c['api_key'] !== '';
	}

	public static function testAccess(): bool
	{
		$res = self::request('/api/v1/testAccess', 'GET');
		$data = json_decode((string) $res['body'], true) ?: [];
		return ($res['status'] ?? 0) === 200
			&& (!array_key_exists('responseCode', $data) || (int) $data['responseCode'] === 0)
			&& ($data['data'] ?? false) === true;
	}

	/** @return array{success:bool,redirectUri?:string,token?:string,error?:string} */
	public static function createOrder(array $order): array
	{
		if (!self::isConfigured()) {
			return ['success' => false, 'error' => 'unconfigured'];
		}
		$c = self::config();
		$amount = (int) ($order['amount_minor'] ?? 0);
		$currency = strtoupper((string) ($order['currency'] ?? $c['currency']));
		$sessionId = (string) ($order['ext_order_id'] ?? '');
		if ($amount <= 0 || $sessionId === '' || !preg_match('/^[A-Z]{3}$/', $currency)) {
			return ['success' => false, 'error' => 'invalid_order'];
		}
		if (mb_strlen((string) ($order['buyer_email'] ?? '')) > self::EMAIL_MAX) {
			return ['success' => false, 'error' => 'email_long'];
		}

		$payload = [
			'merchantId' => (int) $c['merchant_id'],
			'posId' => (int) $c['pos_id'],
			'sessionId' => mb_substr($sessionId, 0, 100),
			'amount' => $amount,
			'currency' => $currency,
			'description' => mb_substr((string) ($order['description'] ?? ''), 0, 1024),
			'email' => (string) ($order['buyer_email'] ?? ''),
			'client' => mb_substr((string) ($order['buyer_name'] ?? ''), 0, 40),
			'country' => self::country((string) ($order['country'] ?? 'PL')),
			'language' => self::language((string) ($order['language'] ?? 'pl')),
			'urlReturn' => mb_substr((string) ($order['continue_url'] ?? ''), 0, 250),
			'urlStatus' => mb_substr((string) ($order['notify_url'] ?? ''), 0, 250),
			'timeLimit' => 0,
		];
		$payload['sign'] = self::checksum([
			'sessionId' => $payload['sessionId'],
			'merchantId' => $payload['merchantId'],
			'amount' => $payload['amount'],
			'currency' => $payload['currency'],
			'crc' => $c['crc'],
		]);

		$res = self::request('/api/v1/transaction/register', 'POST', $payload);
		$data = json_decode((string) $res['body'], true) ?: [];
		$token = trim((string) ($data['data']['token'] ?? ''));
		if (($res['status'] ?? 0) === 200 && (int) ($data['responseCode'] ?? -1) === 0 && $token !== '') {
			return [
				'success' => true,
				'token' => $token,
				'redirectUri' => self::host() . '/trnRequest/' . rawurlencode($token),
			];
		}
		self::log('register_failed', self::errorDetail($res, $data));
		return ['success' => false, 'error' => self::errorCode($res, $data)];
	}

	public static function verifyNotification(array $body): bool
	{
		$c = self::config();
		if (!self::isConfigured() || trim((string) ($body['sign'] ?? '')) === '') {
			return false;
		}
		if ((int) ($body['merchantId'] ?? 0) !== (int) $c['merchant_id']
			|| (int) ($body['posId'] ?? 0) !== (int) $c['pos_id']) {
			return false;
		}
		$expected = self::checksum([
			'merchantId' => (int) ($body['merchantId'] ?? 0),
			'posId' => (int) ($body['posId'] ?? 0),
			'sessionId' => (string) ($body['sessionId'] ?? ''),
			'amount' => (int) ($body['amount'] ?? 0),
			'originAmount' => (int) ($body['originAmount'] ?? 0),
			'currency' => (string) ($body['currency'] ?? ''),
			'orderId' => (int) ($body['orderId'] ?? 0),
			'methodId' => (int) ($body['methodId'] ?? 0),
			'statement' => (string) ($body['statement'] ?? ''),
			'crc' => $c['crc'],
		]);
		return hash_equals($expected, strtolower((string) $body['sign']));
	}

	public static function verifyTransaction(
		string $sessionId,
		int $orderId,
		int $amountMinor,
		string $currency
	): bool {
		$c = self::config();
		if (!self::isConfigured() || $sessionId === '' || $orderId < 1 || $amountMinor < 1) {
			return false;
		}
		$currency = strtoupper($currency);
		$payload = [
			'merchantId' => (int) $c['merchant_id'],
			'posId' => (int) $c['pos_id'],
			'sessionId' => $sessionId,
			'amount' => $amountMinor,
			'currency' => $currency,
			'orderId' => $orderId,
		];
		$payload['sign'] = self::checksum([
			'sessionId' => $sessionId,
			'orderId' => $orderId,
			'amount' => $amountMinor,
			'currency' => $currency,
			'crc' => $c['crc'],
		]);
		$res = self::request('/api/v1/transaction/verify', 'PUT', $payload);
		$data = json_decode((string) $res['body'], true) ?: [];
		$ok = ($res['status'] ?? 0) === 200
			&& (int) ($data['responseCode'] ?? -1) === 0
			&& strtolower((string) ($data['data']['status'] ?? '')) === 'success';
		if (!$ok) {
			self::log('verify_failed', $sessionId . ': ' . self::errorDetail($res, $data));
		}
		return $ok;
	}

	public static function orderStatus(string $sessionId): ?array
	{
		if (!self::isConfigured() || $sessionId === '') {
			return null;
		}
		$res = self::request('/api/v1/transaction/by/sessionId/' . rawurlencode($sessionId), 'GET');
		$data = json_decode((string) $res['body'], true) ?: [];
		$order = $data['data'] ?? null;
		if (($res['status'] ?? 0) !== 200 || (int) ($data['responseCode'] ?? -1) !== 0 || !is_array($order)) {
			self::log('status_failed', $sessionId . ': ' . self::errorDetail($res, $data));
			return null;
		}
		return [
			'status' => (int) ($order['status'] ?? 0),
			'orderId' => (int) ($order['orderId'] ?? 0),
			'sessionId' => (string) ($order['sessionId'] ?? $sessionId),
			'amount' => (int) ($order['amount'] ?? 0),
			'currency' => strtoupper((string) ($order['currency'] ?? '')),
		];
	}

	/** @return array{success:bool,unknown?:bool,requestId?:string,refundsUuid?:string,status?:string,error?:string} */
	public static function refund(
		int $orderId,
		string $sessionId,
		int $amountMinor,
		string $description,
		string $urlStatus,
		?string $requestId = null,
		?string $refundsUuid = null
	): array {
		if (!self::isConfigured() || $orderId < 1 || $sessionId === '' || $amountMinor < 1) {
			return ['success' => false, 'error' => 'invalid_refund'];
		}
		$requestId = $requestId ?: bin2hex(random_bytes(16));
		$refundsUuid = $refundsUuid ?: bin2hex(random_bytes(16));
		$payload = [
			'requestId' => $requestId,
			'refunds' => [[
				'orderId' => $orderId,
				'sessionId' => $sessionId,
				'amount' => $amountMinor,
				'description' => mb_substr($description !== '' ? $description : 'Refund', 0, 35),
			]],
			'refundsUuid' => $refundsUuid,
			'urlStatus' => mb_substr($urlStatus, 0, 250),
		];
		$res = self::request('/api/v1/transaction/refund', 'POST', $payload);
		$data = json_decode((string) $res['body'], true) ?: [];
		$item = is_array($data['data'][0] ?? null) ? $data['data'][0] : [];
		if (($res['status'] ?? 0) === 201
			&& (int) ($data['responseCode'] ?? -1) === 0
			&& ($item['status'] ?? false) === true) {
			return [
				'success' => true,
				'requestId' => $requestId,
				'refundsUuid' => $refundsUuid,
				'status' => 'accepted',
			];
		}
		self::log('refund_failed', $sessionId . ': ' . self::errorDetail($res, $data));
		$status = (int) ($res['status'] ?? 0);
		return [
			'success' => false,
			'unknown' => $status === 0 || $status >= 500,
			'error' => self::errorCode($res, $data),
		];
	}

	/** @return array{state: string, refundId: string} */
	public static function refundStatus(int $orderId, string $requestId, int $amountMinor): array
	{
		$unknown = ['state' => 'unknown', 'refundId' => ''];
		if (!self::isConfigured() || $orderId < 1) {
			return $unknown;
		}
		$res = self::request('/api/v1/refund/by/orderId/' . $orderId, 'GET');
		$status = (int) ($res['status'] ?? 0);
		if ($status === 404) {
			return ['state' => 'none', 'refundId' => ''];
		}
		$data = json_decode((string) ($res['body'] ?? ''), true) ?: [];
		if ($status !== 200 || (int) ($data['responseCode'] ?? -1) !== 0) {
			self::log('refund_status_failed', $orderId . ': ' . self::errorDetail($res, $data));
			return $unknown;
		}
		$list = is_array($data['data']['refunds'] ?? null) ? $data['data']['refunds'] : [];
		$found = ['state' => 'none', 'refundId' => ''];
		foreach ($list as $item) {
			if (!is_array($item)) {
				continue;
			}
			$row = [
				'state' => match ((int) ($item['status'] ?? 0)) {
					1 => 'done',
					4 => 'refused',
					default => 'pending',
				},
				'refundId' => (string) ($item['batchId'] ?? ''),
			];
			if ($requestId !== '' && (string) ($item['requestId'] ?? '') === $requestId) {
				return $row;
			}
			if ($row['state'] !== 'refused' && (int) ($item['amount'] ?? 0) === $amountMinor) {
				$found = $row;
			}
		}
		return $found;
	}

	public static function verifyRefundNotification(array $body): bool
	{
		$c = self::config();
		if (!self::isConfigured() || trim((string) ($body['sign'] ?? '')) === '') {
			return false;
		}
		if ((int) ($body['merchantId'] ?? 0) !== (int) $c['merchant_id']) {
			return false;
		}
		$expected = self::checksum([
			'orderId' => (int) ($body['orderId'] ?? 0),
			'sessionId' => (string) ($body['sessionId'] ?? ''),
			'refundsUuid' => (string) ($body['refundsUuid'] ?? ''),
			'merchantId' => (int) ($body['merchantId'] ?? 0),
			'amount' => (int) ($body['amount'] ?? 0),
			'currency' => (string) ($body['currency'] ?? ''),
			'status' => (int) ($body['status'] ?? -1),
			'crc' => $c['crc'],
		]);
		return hash_equals($expected, strtolower((string) $body['sign']));
	}

	public static function notificationEventId(array $body): string
	{
		$fields = [
			'merchantId' => (int) ($body['merchantId'] ?? 0),
			'posId' => (int) ($body['posId'] ?? 0),
			'sessionId' => (string) ($body['sessionId'] ?? ''),
			'amount' => (int) ($body['amount'] ?? 0),
			'originAmount' => (int) ($body['originAmount'] ?? 0),
			'currency' => (string) ($body['currency'] ?? ''),
			'orderId' => (int) ($body['orderId'] ?? 0),
			'methodId' => (int) ($body['methodId'] ?? 0),
			'statement' => (string) ($body['statement'] ?? ''),
			'sign' => (string) ($body['sign'] ?? ''),
		];
		return hash('sha256', self::json($fields));
	}

	public static function refundEventId(array $body): string
	{
		return hash('sha256', self::json([
			'orderId' => (int) ($body['orderId'] ?? 0),
			'sessionId' => (string) ($body['sessionId'] ?? ''),
			'refundsUuid' => (string) ($body['refundsUuid'] ?? ''),
			'merchantId' => (int) ($body['merchantId'] ?? 0),
			'amount' => (int) ($body['amount'] ?? 0),
			'currency' => (string) ($body['currency'] ?? ''),
			'status' => (int) ($body['status'] ?? -1),
			'sign' => (string) ($body['sign'] ?? ''),
		]));
	}

	private static function language(string $language): string
	{
		$language = strtolower(substr($language, 0, 2));
		return in_array($language, ['bg', 'cs', 'de', 'en', 'es', 'fr', 'hr', 'hu', 'it', 'nl', 'pl', 'pt', 'se', 'sk', 'ro'], true)
			? $language : 'en';
	}

	private static function country(string $country): string
	{
		$country = strtoupper(trim($country));
		return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : 'PL';
	}

	private static function checksum(array $orderedFields): string
	{
		return hash('sha384', self::json($orderedFields));
	}

	private static function json(array $value): string
	{
		$json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		return $json === false ? '' : $json;
	}

	private static function host(): string
	{
		if (getenv('FH_TEST_MODE') === '1') {
			$testHost = (string) getenv('TEST_P24_HOST');
			if (preg_match('#\Ahttp://127\.0\.0\.1:\d{2,5}\z#', $testHost) === 1) {
				return $testHost;
			}
		}
		return self::config()['sandbox'] ? self::HOST_SANDBOX : self::HOST_LIVE;
	}

	private static function request(string $path, string $method, ?array $payload = null): array
	{
		$c = self::config();
		$url = self::host() . $path;
		$body = $payload === null ? '' : self::json($payload);
		$headers = [
			'Accept: application/json',
			'Authorization: Basic ' . base64_encode($c['pos_id'] . ':' . $c['api_key']),
		];
		if ($payload !== null) {
			$headers[] = 'Content-Type: application/json';
		}
		$res = ProviderHttp::send($url, $method, $payload === null ? null : $body, $headers);
		if ($res['error'] !== '') {
			self::log('transport_error', $res['error']);
		}
		return ['status' => $res['status'], 'body' => $res['body']];
	}

	private static function errorCode(array $response, array $data): string
	{
		$error = $data['error'] ?? $data['data']['error'] ?? null;
		if (is_array($error)) {
			$error = $error[0]['message'] ?? 'provider_error';
		}
		$error = trim((string) $error);
		return $error !== '' ? mb_substr($error, 0, 120) : 'http_' . (int) ($response['status'] ?? 0);
	}

	private static function errorDetail(array $response, array $data): string
	{
		return 'HTTP ' . (int) ($response['status'] ?? 0) . ' ' . self::errorCode($response, $data);
	}

	private static function log(string $event, string $detail): void
	{
		Database::logAudit('p24_' . $event, mb_substr($detail, 0, 500));
	}
}
