<?php

final class PaymentCheckout
{
	public const NOTICE_ICONS = [
		'error' => 'fa-circle-exclamation',
		'success' => 'fa-circle-check',
		'info' => 'fa-circle-info',
		'warning' => 'fa-triangle-exclamation',
	];

	private const NOTICE_KINDS = [
		'done' => 'success', 'renewed' => 'success', 'boosted' => 'success',
		'pending' => 'info', 'refunded' => 'info',
		'held' => 'warning', 'canceled' => 'error',
	];

	/** @return array{state: string, kind: string, text: string, order: string}|null */
	public static function notice(string $extOrderId, int $userId, bool $providerError = false): ?array
	{
		$payment = PaymentRepository::byExtOrderId($extOrderId);
		if (!$payment || $userId < 1 || (int) ($payment['user_id'] ?? 0) !== $userId
			|| in_array($payment['kind'], PaymentRepository::LEDGER_ONLY, true)) {
			return null;
		}
		$state = PaymentRepository::returnNotice($payment, $providerError);
		$isAd = $payment['kind'] !== PaymentRepository::KIND_PURCHASE;
		$until = 0;
		if ($isAd && $state === 'done') {
			$ad = AdRepository::get((int) ($payment['ad_id'] ?? 0)) ?? [];
			if ((PaymentRepository::product($payment)['kind'] ?? '') === 'boost') {
				$state = 'boosted';
				$until = (int) ($ad['boost_until'] ?? 0);
			} elseif ($payment['kind'] === PaymentRepository::KIND_AD
				&& !empty($ad['approved_at']) && (int) $ad['approved_at'] <= (int) $payment['created_at']) {
				$state = 'renewed';
				$until = (int) ($ad['ends_at'] ?? 0);
			}
		}
		return [
			'state' => $state,
			'kind' => self::NOTICE_KINDS[$state],
			'text' => __($isAd ? 'myads.order_' . $state : 'premium.order_' . $state, ['until' => $until > 0 ? Clock::date($until) : '']),
			'order' => $extOrderId,
		];
	}

	/** @param array<string, mixed> $product */
	public static function problem(?string $provider, array $product): ?string
	{
		if ($provider === null || (PaymentPlugins::isTestMode($provider) && empty($_SESSION['is_admin']))) {
			return 'unconfigured';
		}
		$currency = strtoupper((string) ($product['currency'] ?? '')) ?: 'PLN';
		return $currency !== PaymentPlugins::currency($provider) ? 'currency' : null;
	}

	/** @param array<string, mixed> $payment */
	public static function resumeUrl(array $payment): string
	{
		$url = (string) (PaymentRepository::meta($payment)['checkout_url'] ?? '');
		return CheckoutHtml::isHandOffUrl($url) ? $url : '';
	}

	public static function provider(): ?string
	{
		$provider = PaymentPlugins::builtinProvider();
		$configured = $provider === 'przelewy24' ? P24::isConfigured() : PayU::isConfigured();
		return $configured ? $provider : null;
	}

	/**
	 * @param array{amount_minor: int, currency: string, description: string, customer_ip: string, continue_url: string} $order
	 * @param array<string, mixed> $user
	 * @return array{success: bool, redirectUri?: string, error?: string}
	 */
	public static function begin(
		string $provider,
		string $extOrderId,
		array $order,
		array $user,
		string $subject,
		string $auditPrefix = ''
	): array {
		$request = $order + [
			'ext_order_id' => $extOrderId,
			'buyer_email' => (string) ($user['email'] ?? ''),
			'buyer_name' => (string) ($user['username'] ?? ''),
			'language' => Lang::current(),
			'notify_url' => APP_URL . '/api.php?action=' . ($provider === 'przelewy24' ? 'p24_notify' : 'payu_notify'),
		];
		$res = $provider === 'przelewy24' ? P24::createOrder($request) : PayU::createOrder($request);

		if (!empty($res['success']) && !CheckoutHtml::isHandOffUrl((string) ($res['redirectUri'] ?? ''))) {
			$res = ['success' => false, 'error' => 'unusable_payment_url'];
		}
		$userId = (int) ($user['id'] ?? 0);
		if (empty($res['success'])) {
			$error = (string) ($res['error'] ?? '?');
			PaymentRepository::setStatus($extOrderId, PaymentRepository::CANCELED);
			Database::logAudit($auditPrefix . 'payment_start_failed', $provider . ', ' . $subject . ', ' . $error, $userId);
			return ['success' => false, 'error' => $error];
		}

		if (!empty($res['orderId'])) {
			PaymentRepository::setProviderOrderId($extOrderId, (string) $res['orderId']);
		}
		PaymentRepository::mergeMeta($extOrderId, ['checkout_url' => (string) $res['redirectUri']]);
		PaymentRepository::setStatus($extOrderId, PaymentRepository::PENDING);
		Database::logAudit($auditPrefix . 'payment_started', $provider . ', ' . $subject . ', order ' . $extOrderId, $userId);
		return ['success' => true, 'redirectUri' => (string) $res['redirectUri']];
	}
}
