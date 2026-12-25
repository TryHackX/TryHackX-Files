<?php

final class PaymentPlugins
{
	private const SECRET_FIELDS = ['crc', 'api_key', 'secret', 'client_secret', 'md5'];

	private const MASK = '••••••••';

	public const ENVIRONMENTS = ['sandbox', 'production'];

	public const CURRENCIES = ['PLN', 'EUR', 'USD', 'GBP', 'CZK', 'RON', 'BGN', 'CHF', 'SEK', 'NOK', 'DKK', 'UAH'];

	/** @return array<string, array<string, mixed>> */
	public static function all(): array
	{
		return [
			'link' => [
				'name' => __('panel.plug.name_link'),
				'icon' => 'fa-link',
				'methods' => 'Stripe Payment Link · PayPal.me · Gumroad · Buy Me a Coffee',
				'type' => 'link',
				'server_side' => false,
				'docs' => 'https://docs.stripe.com/payment-links',
				'url_template' => '{{checkout_url}}',
				'fields' => ['checkout_url'],
				'notes' => 'panel.plug.notes_link',
			],
			'przelewy24' => [
				'name' => 'Przelewy24',
				'icon' => 'fa-building-columns',
				'methods' => __('panel.plug.methods_p24'),
				'type' => 'builtin',
				'server_side' => true,
				'built_in' => true,
				'docs' => 'https://developers.przelewy24.pl/',
				'fields' => ['merchant_id', 'pos_id', 'crc', 'api_key', 'currency', 'environment'],
				'notes' => 'panel.plug.notes_p24',
			],
			'payu' => [
				'name' => 'PayU',
				'icon' => 'fa-wallet',
				'methods' => __('panel.plug.methods_payu'),
				'type' => 'builtin',
				'server_side' => true,
				'built_in' => true,
				'docs' => 'https://developers.payu.com/europe/pl/docs/testing/sandbox/',
				'fields' => ['pos_id', 'client_id', 'client_secret', 'md5', 'currency', 'environment'],
				'notes' => 'panel.plug.notes_payu',
			],
			'transfer' => [
				'name' => __('panel.plug.name_transfer'),
				'icon' => 'fa-money-bill-transfer',
				'methods' => __('panel.plug.methods_transfer'),
				'type' => 'html',
				'server_side' => false,
				'docs' => '',
				'fields' => ['account_name', 'account_number', 'title'],
				'notes' => 'panel.plug.notes_transfer',
			],
		];
	}

	/** @return list<array{key: string, label: string, type: string, options: list<string>, value: string, saved: bool}> */
	public static function form(string $plugin): array
	{
		$values = self::values($plugin);
		$out = [];
		foreach (self::all()[$plugin]['fields'] ?? [] as $field) {
			$secret = self::isSecret($field);
			$value = $values[$field] ?? '';
			$options = [];
			if ($field === 'environment') {
				$options = self::ENVIRONMENTS;
				$value = strtolower($value) === 'production' ? 'production' : 'sandbox';
			} elseif ($field === 'currency') {
				$value = strtoupper($value) ?: 'PLN';
				$options = array_values(array_unique([...self::CURRENCIES, $value]));
			}
			$out[] = [
				'key' => $field,
				'label' => __('panel.plug.field_' . $field),
				'type' => $secret ? 'secret' : ($options !== [] ? 'select' : 'text'),
				'options' => $options,
				'value' => $secret ? '' : $value,
				'saved' => $value !== '',
			];
		}
		return $out;
	}

	private static function key(string $plugin, string $field): string
	{
		return 'payplugin_' . $plugin . '_' . $field;
	}

	private static function isSecret(string $field): bool
	{
		return in_array($field, self::SECRET_FIELDS, true);
	}

	/** @return array<string, string> */
	public static function values(string $plugin, bool $reveal = false): array
	{
		$out = [];
		foreach (self::all()[$plugin]['fields'] ?? [] as $field) {
			if (self::isSecret($field)) {
				$stored = (string) Database::getSecretSetting(self::key($plugin, $field), '');
				$out[$field] = $reveal ? $stored : ($stored !== '' ? self::MASK : '');
			} else {
				$out[$field] = (string) Database::getSetting(self::key($plugin, $field), '');
			}
		}
		return $out;
	}

	/** @param array<string, mixed> $values */
	public static function problem(string $plugin, array $values): ?string
	{
		$catalog = self::all();
		if (!isset($catalog[$plugin])) {
			return 'unknown';
		}
		foreach ($catalog[$plugin]['fields'] as $field) {
			$value = trim((string) ($values[$field] ?? ''));
			if ($value === '') {
				continue;
			}
			if (self::isSecret($field)) {
				if ($value !== self::MASK && mb_strpos($value, '•') !== false) {
					return 'masked';
				}
			} elseif ($field === 'environment' && !in_array(strtolower($value), self::ENVIRONMENTS, true)) {
				return 'environment';
			} elseif ($field === 'currency' && preg_match('/\A[A-Za-z]{3}\z/', $value) !== 1) {
				return 'currency';
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<string> $clear
	 */
	public static function save(string $plugin, array $values, array $clear = []): bool
	{
		if (self::problem($plugin, $values) !== null) {
			return false;
		}
		$definition = self::all()[$plugin];
		$pdo = Database::getInstance();
		if (!$pdo) {
			return false;
		}
		$ownsTransaction = !$pdo->inTransaction();
		try {
			if ($ownsTransaction) {
				$pdo->beginTransaction();
			}
			foreach ($definition['fields'] as $field) {
				$value = trim((string) ($values[$field] ?? ''));
				if (self::isSecret($field)) {
					$delete = in_array($field, $clear, true);
					if (!$delete && ($value === '' || $value === self::MASK)) {
						continue;
					}
					if (!Database::setSecretSetting(self::key($plugin, $field), $delete ? '' : $value)) {
						throw new RuntimeException("Could not store payment field {$field}.");
					}
					continue;
				}
				if (!array_key_exists($field, $values)) {
					continue;
				}
				if ($field === 'environment') {
					$value = strtolower($value) ?: 'sandbox';
				} elseif ($field === 'currency') {
					$value = strtoupper($value) ?: 'PLN';
				}
				if (!Database::setSetting(self::key($plugin, $field), $value)) {
					throw new RuntimeException("Could not store payment field {$field}.");
				}
			}
			if (!empty($definition['built_in'])
				&& !Database::setSetting('payment_builtin_provider', $plugin)) {
				throw new RuntimeException('Could not select the built-in payment provider.');
			}
			if ($plugin === 'payu') {
				if (!Database::setSecretSetting('payu_access_token', '')
					|| !Database::setSetting('payu_token_expires', '0')
					|| !Database::setSetting('payu_token_config_hash', '')) {
					throw new RuntimeException('Could not invalidate the PayU OAuth cache.');
				}
			}
			if ($ownsTransaction) {
				$pdo->commit();
				Database::invalidateSettingsCache();
			}
			return true;
		} catch (Throwable $e) {
			if ($ownsTransaction && $pdo->inTransaction()) {
				$pdo->rollBack();
				Database::invalidateSettingsCache();
			}
			error_log('Payment plugin configuration failed: ' . $e->getMessage());
			return false;
		}
	}

	/** @return array{checkout_type: string, checkout_url: string, checkout_html: string}|null */
	public static function checkoutFor(string $plugin): ?array
	{
		$catalog = self::all();
		if (!isset($catalog[$plugin])) {
			return null;
		}
		$def = $catalog[$plugin];
		$values = self::values($plugin, true);
		$url = (string) ($def['url_template'] ?? '');
		foreach ($values as $field => $value) {
			$url = str_replace('{{' . $field . '}}', $value, $url);
		}

		return [
			'checkout_type' => $def['type'],
			'checkout_url' => $url,
			'checkout_html' => $plugin === 'transfer' ? self::transferBlock($values) : '',
		];
	}

	/** @param array<string, string> $values */
	private static function transferBlock(array $values): string
	{
		$language = (string) Database::getSetting('default_language', 'pl');
		$text = static fn(string $key): string => htmlspecialchars(Lang::translateFor($language, $key), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$value = static fn(string $field): string => htmlspecialchars($values[$field] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		return '<p><strong>' . $text('panel.plug.transfer_heading') . '</strong><br>' . "\n"
			. $value('account_name') . "<br>\n"
			. $value('account_number') . "<br>\n"
			. $text('panel.plug.transfer_title') . ' ' . $value('title') . '</p>';
	}

	public static function isTestMode(?string $provider = null): bool
	{
		$provider ??= self::builtinProvider();
		return ($provider === 'przelewy24' ? P24::config() : PayU::config())['sandbox'];
	}

	public static function currency(?string $provider = null): string
	{
		$provider ??= self::builtinProvider();
		return ($provider === 'przelewy24' ? P24::config() : PayU::config())['currency'];
	}

	public static function builtinProvider(): string
	{
		$selected = strtolower(trim((string) Database::getSetting('payment_builtin_provider', '')));
		if ($selected === 'przelewy24' && P24::isConfigured()) {
			return 'przelewy24';
		}
		if ($selected === 'payu' && PayU::isConfigured()) {
			return 'payu';
		}
		if (PayU::isConfigured()) {
			return 'payu';
		}
		if (P24::isConfigured()) {
			return 'przelewy24';
		}
		return $selected === 'przelewy24' ? 'przelewy24' : 'payu';
	}
}
