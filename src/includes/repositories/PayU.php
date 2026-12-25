<?php

final class PayU
{
	private const HOST_SANDBOX = 'https://secure.snd.payu.com';
	private const HOST_LIVE    = 'https://secure.payu.com';

	private const LANGUAGES = ['pl', 'en', 'cs', 'de', 'es', 'it', 'nl', 'pt', 'sk'];

	private const REFUND_EXISTS = '9108';

	public static function config(): array
	{
		$v = PaymentPlugins::values('payu', true);
		$posId = trim((string) ($v['pos_id'] ?? ''));
		return [
			'pos_id' => $posId,
			'client_id' => trim((string) ($v['client_id'] ?? '')) ?: $posId,
			'client_secret' => trim((string) ($v['client_secret'] ?? '')),
			'md5' => trim((string) ($v['md5'] ?? '')),
			'currency' => strtoupper(trim((string) ($v['currency'] ?? ''))) ?: 'PLN',
			'sandbox' => strtolower(trim((string) ($v['environment'] ?? 'sandbox'))) !== 'production',
		];
	}

	public static function isConfigured(): bool
	{
		$c = self::config();
		return $c['pos_id'] !== '' && $c['client_secret'] !== '' && $c['md5'] !== '';
	}

	private static function host(): string
	{
		if (getenv('FH_TEST_MODE') === '1') {
			$testHost = (string) getenv('TEST_PAYU_HOST');
			if (preg_match('#\Ahttp://127\.0\.0\.1:\d{2,5}\z#', $testHost) === 1) {
				return $testHost;
			}
		}
		return self::config()['sandbox'] ? self::HOST_SANDBOX : self::HOST_LIVE;
	}

	public static function accessToken(bool $force = false): ?string
	{
		$c = self::config();
		$configHash = hash('sha256', json_encode([
			$c['pos_id'],
			$c['client_id'],
			$c['client_secret'],
			$c['sandbox'],
		], JSON_UNESCAPED_SLASHES));
		$cached = (string) Database::getSecretSetting('payu_access_token', '');
		$expires = (int) Database::getSetting('payu_token_expires', 0);
		$cachedHash = (string) Database::getSetting('payu_token_config_hash', '');
		if (!$force && $cached !== '' && hash_equals($configHash, $cachedHash)
			&& $expires > time() + 60) {
			return $cached;
		}

		if ($c['client_id'] === '' || $c['client_secret'] === '') {
			return null;
		}

		$res = self::request(
			self::host() . '/pl/standard/user/oauth/authorize',
			'POST',
			http_build_query([
				'grant_type' => 'client_credentials',
				'client_id' => $c['client_id'],
				'client_secret' => $c['client_secret'],
			]),
			['Content-Type: application/x-www-form-urlencoded']
		);

		$data = json_decode((string) $res['body'], true);
		if (($res['status'] ?? 0) !== 200 || empty($data['access_token'])) {
			self::log('oauth_failed', 'HTTP ' . ($res['status'] ?? 0) . ' ' . substr((string) $res['body'], 0, 200));
			return null;
		}

		$token = (string) $data['access_token'];
		Database::setSecretSetting('payu_access_token', $token);
		Database::setSetting('payu_token_expires', time() + max(60, (int) ($data['expires_in'] ?? 3600)));
		Database::setSetting('payu_token_config_hash', $configHash);
		return $token;
	}

	/** @return array{success: bool, redirectUri?: string, orderId?: string, error?: string} */
	public static function createOrder(array $order): array
	{
		$token = self::accessToken();
		if ($token === null) {
			return ['success' => false, 'error' => 'oauth'];
		}
		$c = self::config();

		$amount = (int) $order['amount_minor'];
		$payload = [
			'notifyUrl' => (string) $order['notify_url'],
			'continueUrl' => (string) $order['continue_url'],
			'customerIp' => (string) $order['customer_ip'],
			'merchantPosId' => $c['pos_id'],
			'description' => mb_substr((string) $order['description'], 0, 255),
			'currencyCode' => (string) $order['currency'],
			'totalAmount' => (string) $amount,
			'extOrderId' => (string) $order['ext_order_id'],
			'buyer' => [
				'email' => (string) $order['buyer_email'],
				'firstName' => (string) ($order['buyer_name'] ?? ''),
				'lastName' => (string) ($order['buyer_name'] ?? ''),
				'language' => self::language((string) ($order['language'] ?? 'pl')),
			],
			'products' => [[
				'name' => mb_substr((string) $order['description'], 0, 255),
				'unitPrice' => (string) $amount,
				'quantity' => '1',
			]],
		];

		$res = self::request(
			self::host() . '/api/v2_1/orders',
			'POST',
			json_encode($payload, JSON_UNESCAPED_UNICODE),
			['Content-Type: application/json', 'Authorization: Bearer ' . $token],
			false
		);

		$data = json_decode((string) $res['body'], true) ?: [];
		$code = (string) ($data['status']['statusCode'] ?? '');

		if (in_array($res['status'] ?? 0, [200, 201, 302], true) && $code === 'SUCCESS' && !empty($data['redirectUri'])) {
			return [
				'success' => true,
				'redirectUri' => (string) $data['redirectUri'],
				'orderId' => (string) ($data['orderId'] ?? ''),
			];
		}

		if (($res['status'] ?? 0) === 401 && empty($order['_retried'])) {
			self::accessToken(true);
			$order['_retried'] = true;
			return self::createOrder($order);
		}

		self::log('order_failed', 'HTTP ' . ($res['status'] ?? 0) . ' ' . substr((string) $res['body'], 0, 300));
		return [
			'success' => false,
			'error' => $data['status']['codeLiteral'] ?? ('http_' . ($res['status'] ?? 0)),
		];
	}

	public static function orderStatus(string $orderId): ?array
	{
		$token = self::accessToken();
		if ($token === null || $orderId === '') {
			return null;
		}

		$res = self::request(
			self::host() . '/api/v2_1/orders/' . rawurlencode($orderId),
			'GET',
			'',
			['Authorization: Bearer ' . $token]
		);

		if (($res['status'] ?? 0) === 401) {
			self::accessToken(true);
			$res = self::request(
				self::host() . '/api/v2_1/orders/' . rawurlencode($orderId),
				'GET',
				'',
				['Authorization: Bearer ' . self::accessToken()]
			);
		}

		$data = json_decode((string) $res['body'], true) ?: [];
		$order = $data['orders'][0] ?? null;
		if (!is_array($order)) {
			self::log('status_failed', $orderId . ': HTTP ' . ($res['status'] ?? 0) . ' ' . substr((string) $res['body'], 0, 200));
			return null;
		}
		return $order;
	}

	public static function captureOrder(string $orderId): bool
	{
		$token = self::accessToken();
		if ($token === null || $orderId === '') {
			return false;
		}

		$res = self::request(
			self::host() . '/api/v2_1/orders/' . rawurlencode($orderId) . '/status',
			'PUT',
			json_encode(['orderId' => $orderId, 'orderStatus' => 'COMPLETED']),
			['Content-Type: application/json', 'Authorization: Bearer ' . $token]
		);

		$data = json_decode((string) $res['body'], true) ?: [];
		$ok = ($data['status']['statusCode'] ?? '') === 'SUCCESS';
		if (!$ok) {
			self::log('capture_failed', $orderId . ': HTTP ' . ($res['status'] ?? 0) . ' ' . substr((string) $res['body'], 0, 200));
		}
		return $ok;
	}

	/** @return array{success: bool, unknown?: bool, refundId?: string, status?: string, error?: string} */
	public static function refund(string $orderId, string $description, string $extRefundId): array
	{
		$token = self::accessToken();
		if ($token === null || $orderId === '') {
			return ['success' => false, 'error' => 'oauth'];
		}
		$refund = [
			'description' => mb_substr($description !== '' ? $description : 'Refund', 0, 255),
			'extRefundId' => $extRefundId,
		];
		$call = fn(string $bearer) => self::request(
			self::host() . '/api/v2_1/orders/' . rawurlencode($orderId) . '/refunds',
			'POST',
			json_encode(['refund' => $refund], JSON_UNESCAPED_UNICODE),
			['Content-Type: application/json', 'Authorization: Bearer ' . $bearer]
		);
		$res = $call($token);
		if (($res['status'] ?? 0) === 401) {
			$fresh = self::accessToken(true);
			if ($fresh !== null) {
				$res = $call($fresh);
			}
		}

		$data = json_decode((string) $res['body'], true) ?: [];
		$code = (string) ($data['status']['statusCode'] ?? '');
		if (in_array($res['status'] ?? 0, [200, 201], true) && $code === 'SUCCESS') {
			return [
				'success' => true,
				'refundId' => (string) ($data['refund']['refundId'] ?? ''),
				'status' => (string) ($data['refund']['status'] ?? ''),
			];
		}
		self::log('refund_failed', $orderId . ': HTTP ' . ($res['status'] ?? 0) . ' ' . substr((string) $res['body'], 0, 300));
		$status = (int) ($res['status'] ?? 0);
		return [
			'success' => false,
			'unknown' => $status === 0 || $status >= 500 || (string) ($data['status']['code'] ?? '') === self::REFUND_EXISTS,
			'error' => $data['status']['codeLiteral'] ?? ('http_' . $status),
		];
	}

	/** @return array{state: string, refundId: string} */
	public static function refundStatus(string $orderId, string $extRefundId, string $refundId, int $amountMinor): array
	{
		$token = self::accessToken();
		$unknown = ['state' => 'unknown', 'refundId' => $refundId];
		if ($token === null || $orderId === '') {
			return $unknown;
		}
		$res = self::request(
			self::host() . '/api/v2_1/orders/' . rawurlencode($orderId) . '/refunds',
			'GET',
			'',
			['Authorization: Bearer ' . $token]
		);
		if ($res['status'] === 404) {
			return ['state' => 'none', 'refundId' => ''];
		}
		$data = json_decode($res['body'], true);
		if ($res['status'] !== 200 || !is_array($data)) {
			self::log('refund_status_failed', $orderId . ': HTTP ' . $res['status']);
			return $unknown;
		}
		$list = is_array($data['refunds'] ?? null) ? $data['refunds'] : $data;
		$found = ['state' => 'none', 'refundId' => ''];
		foreach ($list as $item) {
			if (!is_array($item)) {
				continue;
			}
			$id = (string) ($item['refundId'] ?? '');
			$row = [
				'state' => match (strtoupper((string) ($item['status'] ?? ''))) {
					'FINALIZED' => 'done',
					'CANCELED' => 'refused',
					default => 'pending',
				},
				'refundId' => $id,
			];
			if (($extRefundId !== '' && (string) ($item['extRefundId'] ?? '') === $extRefundId)
				|| ($refundId !== '' && $id === $refundId)) {
				return $row;
			}
			if ($row['state'] !== 'refused' && (int) ($item['amount'] ?? 0) === $amountMinor) {
				$found = $row;
			}
		}
		return $found;
	}

	private static function language(string $language): string
	{
		$language = strtolower(substr($language, 0, 2));
		return in_array($language, self::LANGUAGES, true) ? $language : 'en';
	}

	public static function verifyNotification(string $rawBody, string $signatureHeader): bool
	{
		$key = self::config()['md5'];
		if ($key === '' || $rawBody === '' || $signatureHeader === '') {
			return false;
		}

		$parts = [];
		foreach (explode(';', $signatureHeader) as $chunk) {
			$chunk = trim($chunk);
			if ($chunk === '' || strpos($chunk, '=') === false) {
				continue;
			}
			[$k, $v] = explode('=', $chunk, 2);
			$parts[strtolower(trim($k))] = trim($v);
		}

		$supplied = (string) ($parts['signature'] ?? '');
		if ($supplied === '') {
			return false;
		}

		$algorithm = strtoupper((string) ($parts['algorithm'] ?? 'MD5'));
		$expected = match ($algorithm) {
			'SHA-256', 'SHA256' => hash('sha256', $rawBody . $key),
			'SHA-1', 'SHA1' => sha1($rawBody . $key),
			'MD5' => md5($rawBody . $key),
			default => '',
		};

		return $expected !== '' && hash_equals($expected, strtolower($supplied));
	}

	/** @return array{status: int, body: string} */
	private static function request(string $url, string $method, string $body, array $headers, bool $follow = true): array
	{
		$res = ProviderHttp::send($url, $method, $body, $headers, $follow);
		if ($res['error'] !== '') {
			self::log('transport_error', $res['error']);
		}
		return ['status' => $res['status'], 'body' => $res['body']];
	}

	private static function log(string $event, string $detail): void
	{
		Database::logAudit('payu_' . $event, $detail);
	}
}
