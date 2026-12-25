<?php

final class FakeProvider
{
	/** @var list<array{method: string, path: string, body: mixed}> */
	public array $calls = [];

	/** @param array<string, array{0: int, 1: mixed}|Closure> $answers */
	public function __construct(public array $answers = [])
	{
		ProviderHttp::setTransport($this->answer(...));
	}

	/**
	 * @param list<string> $headers
	 * @return array{status: int, body: string}
	 */
	private function answer(string $url, string $method, string $body, array $headers): array
	{
		$path = (string) parse_url($url, PHP_URL_PATH);
		if (str_ends_with($path, '/oauth/authorize')) {
			return ['status' => 200, 'body' => '{"access_token":"fake","expires_in":43199}'];
		}
		$decoded = json_decode($body, true) ?? $body;
		$this->calls[] = ['method' => $method, 'path' => $path, 'body' => $decoded];
		foreach ($this->answers as $pattern => $answer) {
			[$wanted, $glob] = explode(' ', $pattern, 2);
			if ($wanted === $method && fnmatch($glob, $path)) {
				[$status, $json] = $answer instanceof Closure ? $answer($decoded, $path) : $answer;
				return ['status' => $status, 'body' => (string) json_encode($json)];
			}
		}
		return ['status' => 0, 'body' => ''];
	}

	/** @return list<mixed> */
	public function bodiesOf(string $method, string $glob): array
	{
		return array_column(array_filter(
			$this->calls,
			static fn(array $call): bool => $call['method'] === $method && fnmatch($glob, $call['path'])
		), 'body');
	}

	public static function configure(string $provider, string $environment = 'production', string $currency = 'PLN'): void
	{
		$fields = $provider === 'payu'
			? ['pos_id' => '300746', 'client_id' => '300746', 'client_secret' => 'payu-secret', 'md5' => 'payu-md5']
			: ['merchant_id' => '123456', 'pos_id' => '123456', 'crc' => 'p24-crc', 'api_key' => 'p24-key'];
		if (!PaymentPlugins::save($provider, $fields + ['currency' => $currency, 'environment' => $environment])) {
			throw new RuntimeException('Could not configure ' . $provider);
		}
	}

	public static function forget(): void
	{
		ProviderHttp::setTransport(null);
		Database::getInstance()->exec('DELETE FROM `' . Database::table('settings') . "` WHERE `setting_key` LIKE 'payplugin\\_%' OR `setting_key` LIKE 'payu\\_%' OR `setting_key` = 'payment_builtin_provider'");
		Database::invalidateSettingsCache();
	}
}
