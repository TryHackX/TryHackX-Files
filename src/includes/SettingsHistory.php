<?php

require_once __DIR__ . '/SettingsForm.php';
require_once __DIR__ . '/AdsSettings.php';
require_once __DIR__ . '/PremiumSettings.php';
require_once __DIR__ . '/AdminWarnings.php';

final class SettingsHistory
{
	public const KEPT = 50;
	private const PER_PAGE = 10;
	private const EXCERPT = 90;

	private const PLACES = [
		'general' => 'panel.set.general',
		'site' => 'panel.set.site',
		'storage' => 'panel.set.storage',
		'security' => 'panel.set.security',
		'email' => 'panel.set.email',
		'premium' => 'panel.prem.tab',
		'ads' => 'panel.ads.tab',
		'notifications' => 'notif.title',
		'cron' => 'panel.set.cron_title',
	];

	private const OTHERS = [
		'uploads_path' => ['text', 'panel.set.uploads_path'],
		'premium_enabled' => ['switch', 'panel.prem.enabled'],
		'premium_title' => ['text', 'panel.prem.page_title'],
		'premium_intro' => ['text', 'panel.prem.page_intro'],
		'premium_footer' => ['text', 'panel.prem.page_footer'],
		'premium_show_header' => ['switch', 'panel.prem.where_header'],
		'premium_show_home' => ['switch', 'panel.prem.where_home'],
		'premium_show_panel' => ['switch', 'panel.prem.where_panel'],
		'invoice_enabled' => ['switch', 'panel.prem.invoice_enabled'],
		'invoice_seller' => ['text', 'panel.prem.invoice_seller'],
		'invoice_prefix' => ['text', 'panel.prem.invoice_prefix'],
		'invoice_footer' => ['text', 'panel.prem.invoice_footer'],
		'ads_enabled' => ['switch', 'panel.ads.enabled'],
		'ads_admin_preview' => ['switch', 'panel.ads.admin_preview'],
		'ads_track_impressions' => ['switch', 'panel.ads.track_impressions'],
		'ads_track_clicks' => ['switch', 'panel.ads.track_clicks'],
		'ads_adsense_client' => ['text', 'panel.ads.adsense_client'],
		'ads_adsense_auto' => ['switch', 'panel.ads.adsense_auto'],
		'ads_consent_mode' => ['consent', 'panel.ads.consent_mode'],
		'ads_selling_enabled' => ['switch', 'panel.ads.selling_enabled'],
		'ads_zones_disabled' => ['zones', 'panel.hist.zones_off'],
		'ads_zone_dims' => ['sizes', 'panel.hist.zone_sizes'],
		'ads_contact' => ['text', 'panel.ads.contact'],
		'ads_txt_content' => ['text', 'panel.ads.adstxt'],
		'ads_csp_extra' => ['text', 'panel.ads.csp_extra'],
	];

	/** @param array<string, array{0: string, 1: string}> $outside */
	public function __construct(private readonly string $scope, private readonly ?int $undoes = null, private readonly array $outside = [])
	{
	}

	/** @return array<string, string> */
	private static function defaults(string $scope): array
	{
		return match ($scope) {
			'ads' => AdsSettings::SETTINGS + PremiumSettings::INVOICE_SETTINGS,
			'premium' => PremiumSettings::SETTINGS,
			default => SettingsForm::defaults($scope),
		};
	}

	/**
	 * @param array<string, string> $before
	 * @param array<string, string> $after
	 * @param list<string> $secrets
	 */
	public function write(PDO $pdo, array $before, array $after, array $secrets): void
	{
		$defaults = self::defaults($this->scope);
		$changes = [];
		foreach ($after as $key => $value) {
			$old = $before[$key] ?? $defaults[$key] ?? null;
			if (in_array($key, $secrets, true)) {
				$changes[] = ['key' => $key];
			} elseif ($old !== null && isset($defaults[$key]) && !self::same($old, $value)) {
				$changes[] = ['key' => $key, 'before' => $old, 'after' => $value];
			}
		}
		foreach ($this->outside as $key => [$old, $value]) {
			$changes[] = ['key' => $key, 'before' => $old, 'after' => $value];
		}
		if ($changes === []) {
			return;
		}
		$table = Database::table('settings_history');
		$pdo->prepare("INSERT INTO `{$table}` (`saved_at`, `username`, `scope`, `undoes`, `changes`) VALUES (?, ?, ?, ?, ?)")
			->execute([
				time(),
				$_SESSION['user_name'] ?? null,
				$this->scope,
				$this->undoes,
				json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
			]);
		$pdo->exec(
			"DELETE FROM `{$table}` WHERE `id` <= (
				SELECT `id` FROM (SELECT `id` FROM `{$table}` ORDER BY `id` DESC LIMIT 1 OFFSET " . self::KEPT . ') AS `last`
			)'
		);
	}

	private static function same(string $old, string $new): bool
	{
		return $old === $new || (str_contains($new, '.') && is_numeric($old) && is_numeric($new) && (float) $old === (float) $new);
	}

	/** @return array{total: int, rows: list<array<string, mixed>>} */
	public static function page(int $page): array
	{
		$table = Database::table('settings_history');
		$pdo = Database::getInstance();
		$total = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
		$last = max(1, (int) ceil($total / self::PER_PAGE));
		$rows = $pdo->query(
			"SELECT * FROM `{$table}` ORDER BY `id` DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (max(1, min($page, $last)) - 1) * self::PER_PAGE
		)->fetchAll(PDO::FETCH_ASSOC);
		return ['total' => $total, 'rows' => array_map(self::row(...), $rows)];
	}

	/**
	 * @param array<string, mixed> $stored
	 * @return array<string, mixed>
	 */
	private static function row(array $stored): array
	{
		$scope = (string) $stored['scope'];
		$changes = self::changes($stored);
		$undo = [];
		foreach (self::toRestore($scope, $changes) as $key => $value) {
			$undo[] = self::label($key) . ': ' . self::shown($key, $value, (string) Database::getSetting($key, ''));
		}
		return [
			'id' => (int) $stored['id'],
			'at' => (int) $stored['saved_at'],
			'who' => (string) $stored['username'],
			'where' => isset(self::PLACES[$scope]) ? __(self::PLACES[$scope]) : $scope,
			'undoes' => (int) $stored['undoes'],
			'changes' => array_map(static fn(array $change): array => ['label' => self::label($change['key'])] + (isset($change['before']) ? [
				'before' => self::shown($change['key'], $change['before'], $change['after']),
				'after' => self::shown($change['key'], $change['after'], $change['before']),
			] : []), $changes),
			'undo' => $undo,
		];
	}

	/**
	 * @param array<string, mixed> $stored
	 * @return list<array{key: string, before?: string, after?: string}>
	 */
	private static function changes(array $stored): array
	{
		return json_decode((string) $stored['changes'], true) ?: [];
	}

	/**
	 * @param list<array{key: string, before?: string, after?: string}> $changes
	 * @return array<string, string>
	 */
	private static function toRestore(string $scope, array $changes): array
	{
		$known = isset(self::PLACES[$scope]) ? self::defaults($scope) : [];
		$back = [];
		foreach ($changes as $change) {
			$key = $change['key'];
			if (isset($change['before'], $known[$key]) && (string) Database::getSetting($key, $known[$key]) !== $change['before']) {
				$back[$key] = $change['before'];
			}
		}
		return $back;
	}

	public static function undo(int $id, bool $confirmed): ?SettingsSaver
	{
		$stmt = Database::getInstance()->prepare('SELECT * FROM `' . Database::table('settings_history') . '` WHERE `id` = ?');
		$stmt->execute([$id]);
		$stored = $stmt->fetch(PDO::FETCH_ASSOC);
		$scope = (string) ($stored['scope'] ?? '');
		$input = $stored === false ? [] : self::toRestore($scope, self::changes($stored));
		if ($input === []) {
			return null;
		}
		if (!in_array($scope, ['ads', 'premium'], true)) {
			$input = SettingsForm::filledIn($scope, $input);
		}
		return SettingsSaver::save($scope, $input + ['impact_confirmed' => $confirmed], (int) $stored['saved_at']);
	}

	private static function label(string $key): string
	{
		return isset(self::OTHERS[$key]) ? __(self::OTHERS[$key][1]) : (AdminWarnings::keyName($key) ?? SettingsForm::label($key));
	}

	private static function shown(string $key, string $value, string $beside): string
	{
		$text = match (self::OTHERS[$key][0] ?? '') {
			'' => SettingsForm::inWords($key, $value),
			'switch' => __($value === '1' ? 'panel.hist.on' : 'panel.hist.off'),
			'consent' => __('panel.ads.consent_mode_' . $value),
			'zones' => implode(', ', array_map(self::zone(...), array_filter(explode(',', $value)))),
			'sizes' => self::sizes(json_decode($value, true) ?: []),
			default => $value,
		};
		if ($text === '') {
			return __('panel.hist.empty');
		}
		if (mb_strlen($text) <= self::EXCERPT) {
			return $text;
		}
		$same = strspn($value ^ $beside, "\0");
		$from = $text === $value ? max(0, mb_strlen(mb_strcut($value, 0, $same)) - 20) : 0;
		$part = mb_substr($text, $from, self::EXCERPT);
		return ($from > 0 ? '…' : '') . trim($part) . ($from + self::EXCERPT < mb_strlen($text) ? '…' : '');
	}

	/** @param array<string, list<int>> $sizes */
	private static function sizes(array $sizes): string
	{
		return implode(', ', array_map(
			static fn(string $zone): string => self::zone($zone) . ' ' . implode('×', $sizes[$zone]),
			array_keys($sizes)
		));
	}

	private static function zone(string $id): string
	{
		return isset(AdRenderer::ZONES[$id]) ? __(AdRenderer::ZONES[$id]['label']) : $id;
	}
}
