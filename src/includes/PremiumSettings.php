<?php

require_once __DIR__ . '/SettingsForm.php';

final class PremiumSettings
{
	public const SETTINGS = [
		'premium_enabled' => '0',
		'premium_title' => '',
		'premium_intro' => '',
		'premium_footer' => '',
		'premium_show_header' => '1',
		'premium_show_home' => '1',
		'premium_show_panel' => '1',
		'invoice_enabled' => '0',
		'invoice_seller' => '',
		'invoice_prefix' => 'FH',
		'invoice_footer' => '',
		'invoice_buyer_years' => '6',
	];

	public const INVOICE_SETTINGS = [
		'invoice_enabled' => '0',
		'invoice_seller' => '',
		'invoice_prefix' => 'FH',
		'invoice_footer' => '',
		'invoice_buyer_years' => '6',
	];

	public static function all(): array
	{
		$out = [];
		foreach (self::SETTINGS as $key => $default) {
			$out[$key] = (string) Database::getSetting($key, $default);
		}
		return $out;
	}

	public static function invoice(): array
	{
		$out = [];
		foreach (self::INVOICE_SETTINGS as $key => $default) {
			$out[$key] = (string) Database::getSetting($key, $default);
		}
		return $out;
	}

	/**
	 * @param array<string, string> $settings
	 * @param array<string, mixed> $input
	 * @return array{0: array<string, string>, 1: string}
	 */
	public static function submitted(string $group, array $settings, array $input): array
	{
		$numbers = SettingsForm::read($group, $input);
		$input = array_intersect_key($numbers->values, $input) + $input;
		$values = self::invoiceValues($input);
		foreach (array_diff_key($settings, self::INVOICE_SETTINGS) as $key => $default) {
			if (is_scalar($input[$key] ?? null)) {
				$values[$key] = is_bool($input[$key]) ? ($input[$key] ? '1' : '0') : (string) $input[$key];
			}
		}
		return [$values, $numbers->notes()];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, string>
	 */
	private static function invoiceValues(array $input): array
	{
		$values = [];
		foreach (self::INVOICE_SETTINGS as $key => $default) {
			if (!is_scalar($input[$key] ?? null)) {
				continue;
			}
			$value = (string) $input[$key];
			if ($key === 'invoice_enabled') {
				$value = in_array($value, ['1', 'true'], true) || $input[$key] === true ? '1' : '0';
			} elseif ($key === 'invoice_prefix') {
				$value = preg_replace('/[^A-Za-z0-9_-]/', '', trim($value)) ?: 'FH';
				$value = substr($value, 0, 12);
			} else {
				$value = mb_substr(trim($value), 0, 4000);
			}
			$values[$key] = $value;
		}
		return $values;
	}

	public static function isEnabled(): bool
	{
		return Database::getSetting('premium_enabled', '0') === '1';
	}

	/** @return array{ready: bool, test: bool, currency: string, currencies: list<string>} */
	public static function checkoutState(): array
	{
		$provider = PaymentCheckout::provider();
		return [
			'ready' => $provider !== null,
			'test' => $provider !== null && PaymentPlugins::isTestMode($provider),
			'currency' => PaymentPlugins::currency($provider),
			'currencies' => PaymentPlugins::CURRENCIES,
		];
	}
}
