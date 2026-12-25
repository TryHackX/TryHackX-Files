<?php

require_once __DIR__ . '/Markdown.php';

final class SitePages
{
	public const PAGES = ['rules' => 'fa-scale-balanced', 'privacy' => 'fa-user-shield', 'contact' => 'fa-envelope'];
	public const LONGEST = 60000;
	private const INDEX = 'site_pages_index';

	private static function table(): string
	{
		return Database::table('site_pages');
	}

	public static function url(string $page): string
	{
		return APP_URL . '/' . $page;
	}

	/** @return list<string> */
	public static function shown(): array
	{
		$index = self::index();
		return array_values(array_filter(array_keys(self::PAGES), static fn(string $page): bool => !empty($index[$page])));
	}

	/** @return array<string, list<string>> */
	private static function index(): array
	{
		$index = json_decode((string) Database::getSetting(self::INDEX, ''), true);
		return is_array($index) ? $index : [];
	}

	/** @return array{lang: string, body: string, updated_at: int}|null */
	public static function find(string $page): ?array
	{
		$written = self::index()[$page] ?? [];
		foreach ([Lang::current(), (string) Database::getSetting('default_language', 'pl'), 'en', ...$written] as $language) {
			$found = in_array($language, $written, true) ? self::stored($page, $language) : null;
			if ($found !== null) {
				return ['lang' => $language, 'body' => $found['body'], 'updated_at' => $found['updated_at']];
			}
		}
		return null;
	}

	/** @return array{body: string, updated_at: int, updated_by: string}|null */
	public static function stored(string $page, string $language): ?array
	{
		$pdo = Database::getInstance();
		if (!$pdo) {
			return null;
		}
		$stmt = $pdo->prepare(
			'SELECT p.`body`, p.`updated_at`, u.`username` FROM `' . self::table() . '` p
			 LEFT JOIN `' . Database::table('users') . '` u ON u.`id` = p.`updated_by` WHERE p.`page` = ? AND p.`lang` = ?'
		);
		$stmt->execute([$page, $language]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? ['body' => (string) $row['body'], 'updated_at' => (int) $row['updated_at'], 'updated_by' => (string) $row['username']] : null;
	}

	public static function save(string $page, string $language, string $body, int $userId): void
	{
		$pdo = Database::getInstance() ?? throw new RuntimeException('no connection');
		if (trim($body) === '') {
			$pdo->prepare('DELETE FROM `' . self::table() . '` WHERE `page` = ? AND `lang` = ?')->execute([$page, $language]);
		} else {
			$pdo->prepare(
				'INSERT INTO `' . self::table() . '` (`page`, `lang`, `body`, `updated_at`, `updated_by`) VALUES (?, ?, ?, ?, ?)
				 ON DUPLICATE KEY UPDATE `body` = VALUES(`body`), `updated_at` = VALUES(`updated_at`), `updated_by` = VALUES(`updated_by`)'
			)->execute([$page, $language, $body, time(), $userId ?: null]);
		}
		$index = [];
		foreach (self::states() as $name => $languages) {
			$index[$name] = array_keys($languages, 'shown', true);
		}
		Database::setSetting(self::INDEX, (string) json_encode(array_filter($index)));
	}

	/** @return array<string, array<string, string>> */
	public static function states(): array
	{
		$states = array_fill_keys(array_keys(self::PAGES), []);
		$rows = Database::getInstance()?->query('SELECT `page`, `lang`, `body` FROM `' . self::table() . '` ORDER BY `lang`') ?: [];
		foreach ($rows as $row) {
			if (isset($states[$row['page']])) {
				$states[$row['page']][(string) $row['lang']] = self::gaps((string) $row['body']) === [] ? 'shown' : 'draft';
			}
		}
		return $states;
	}

	/** @return list<string> */
	public static function gaps(string $body): array
	{
		preg_match_all('/\[\[([^\[\]]*)\]\]/u', $body, $found);
		return $found[1];
	}

	public static function template(string $page, string $language): string
	{
		foreach ([$language, 'en'] as $folder) {
			$file = APP_ROOT . "/pages/{$folder}/{$page}.md";
			if (preg_match('/\A[a-z]{2,3}\z/', $folder) && is_file($file)) {
				return (string) file_get_contents($file);
			}
		}
		return '';
	}

	public static function html(string $body): string
	{
		return Markdown::render(self::fill($body));
	}

	/** @return array<string, string> */
	public static function values(): array
	{
		foreach (['AdminWarnings', 'AdRenderer', 'AdsSettings', 'FileQuarantine', 'PremiumSettings'] as $needed) {
			require_once __DIR__ . "/{$needed}.php";
		}
		$setting = static fn(string $key, int $default): int => (int) Database::getSetting($key, $default);
		$days = static fn(int $n): string => $n > 0 ? Lang::days($n) : '';
		$audit = $setting('audit_retention_days', 30);
		$provider = CaptchaService::provider();
		return [
			'site' => APP_NAME,
			'address' => (string) parse_url(APP_URL, PHP_URL_HOST),
			'email' => SiteOptions::text('contact_email'),
			'file_days' => $days($setting('auto_delete_days', 0)),
			'recent_days' => $days(SiteOptions::number('recent_uploads_days')),
			'trash_days' => $days(FileQuarantine::retentionDays()),
			'log_days' => $days($setting('traffic_detail_days', 30)),
			'report_months' => ($months = $setting('report_retention_months', 12)) > 0 ? Lang::months($months) : '',
			'audit_days' => $audit > 0 ? Lang::days($audit) : __('panel.set.audit_retention_off'),
			'captcha' => Database::isRecaptchaEnabled() ? AdminWarnings::captchaName($provider) : '',
			'payments' => implode(', ', self::paymentNames()),
			'google_ads' => AdRenderer::asksForConsent() ? 'Google AdSense' : '',
		];
	}

	/** @return list<string> */
	private static function paymentNames(): array
	{
		$provider = PremiumSettings::isEnabled() || AdsSettings::isEnabled() ? PaymentCheckout::provider() : null;
		return $provider === null ? [] : [(string) (PaymentPlugins::all()[$provider]['name'] ?? $provider)];
	}

	private static function fill(string $body): string
	{
		$values = self::values();
		$lines = [];
		foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $body)) as $line) {
			preg_match_all('/\{([a-z_]+)\}/', $line, $asked);
			if (in_array('', array_intersect_key($values, array_flip($asked[1])), true)) {
				continue;
			}
			$lines[] = (string) preg_replace_callback('/\{([a-z_]+)\}/', static fn(array $name): string => $values[$name[1]] ?? $name[0], $line);
		}
		return implode("\n", $lines);
	}

	public static function consent(string $key): string
	{
		$links = [];
		foreach (array_intersect(['rules', 'privacy'], self::shown()) as $page) {
			$links[] = '<a href="' . htmlspecialchars(self::url($page), ENT_QUOTES) . '" target="_blank" rel="noopener">' . _h('legal.accept_' . $page) . '</a>';
		}
		return $links === [] ? '' : strtr(_h($key), [':pages' => implode(' ' . _h('legal.and') . ' ', $links)]);
	}
}
