<?php

require_once __DIR__ . '/LanguagePack.php';

class Lang
{
	public const NAMES = [
		'pl' => 'Polski', 'en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français',
		'es' => 'Español', 'it' => 'Italiano', 'nl' => 'Nederlands', 'pt' => 'Português',
		'ru' => 'Русский', 'uk' => 'Українська', 'cs' => 'Čeština', 'sk' => 'Slovenčina',
		'ja' => '日本語', 'zh' => '中文', 'ko' => '한국어', 'tr' => 'Türkçe', 'ar' => 'العربية',
	];

	private const FALLBACK = 'pl';
	private const COOKIE = 'lang';
	public const PICKED = 'language_override';

	public const BUILT_IN = ['pl', 'en'];
	public const SHIPPED = ['pl', 'en', 'es', 'zh'];

	public const LIST_SWITCHER = 'switcher_languages';
	public const LIST_USERS = 'user_languages';

	private static string $current = self::FALLBACK;
	private static bool $booted = false;
	private static ?array $available = null;
	private static ?array $enabled = null;
	private static array $lists = [];
	/** @var array<string, array<string, string>> */
	private static array $loaded = [];

	public static function init(): void
	{
		self::$booted = true;
		$asked = $_GET['lang'] ?? null;
		if (is_string($asked) && self::supported($asked)) {
			self::remember($asked);
			self::$current = $asked;
			return;
		}
		foreach ([$_SESSION[self::PICKED] ?? null, $_SESSION['user_language'] ?? null, $_COOKIE[self::COOKIE] ?? null] as $chosen) {
			if (is_string($chosen) && self::supported($chosen)) {
				self::$current = $chosen;
				return;
			}
		}
		$default = (string) Database::getSetting('default_language', '');
		self::$current = (Database::getSetting('detect_browser_language', '1') === '1' ? self::fromAcceptLanguage() : null)
			?? (self::supported($default) ? $default : self::FALLBACK);
	}

	public static function speak(string $code): void
	{
		self::$booted = true;
		self::$current = $code;
	}

	private static function remember(string $code): void
	{
		if (!headers_sent()) {
			setcookie(self::COOKIE, $code, [
				'expires' => time() + 31536000,
				'path' => '/',
				'secure' => function_exists('isRequestSecure') ? isRequestSecure() : false,
				'httponly' => false,
				'samesite' => 'Lax',
			]);
		}
		$_COOKIE[self::COOKIE] = $code;
		if (!empty($_SESSION['user_id'])) {
			$_SESSION[self::PICKED] = $code;
		}
	}

	private static function ready(): void
	{
		if (!self::$booted) {
			self::init();
		}
	}

	public static function available(): array
	{
		if (self::$available !== null) {
			return self::$available;
		}
		$out = [];
		foreach (array_merge(self::SHIPPED, LanguagePack::codes()) as $code) {
			$out[$code] = self::NAMES[$code] ?? strtoupper($code);
		}
		return self::$available = $out;
	}

	public static function enabled(): array
	{
		if (self::$enabled !== null) {
			return self::$enabled;
		}
		$all = self::available();

		$raw = (string) Database::getSetting('enabled_languages', '');
		if (trim($raw) === '') {
			return self::$enabled = $all;
		}

		$allow = array_filter(array_map('trim', explode(',', $raw)));
		$allow = array_merge($allow, self::BUILT_IN);

		$out = [];
		foreach ($all as $code => $name) {
			if (in_array($code, $allow, true)) {
				$out[$code] = $name;
			}
		}
		return self::$enabled = ($out ?: $all);
	}

	public static function subset(string $listKey): array
	{
		if (isset(self::$lists[$listKey])) {
			return self::$lists[$listKey];
		}
		$all = self::enabled();

		$raw = (string) Database::getSetting($listKey, '');
		if (trim($raw) === '') {
			return self::$lists[$listKey] = $all;
		}

		$allow = array_filter(array_map('trim', explode(',', $raw)));
		$out = [];
		foreach ($all as $code => $name) {
			if (in_array($code, $allow, true)) {
				$out[$code] = $name;
			}
		}
		return self::$lists[$listKey] = ($out ?: $all);
	}

	public static function forSwitcher(): array
	{
		return self::subset(self::LIST_SWITCHER);
	}

	public static function forUsers(): array
	{
		return self::subset(self::LIST_USERS);
	}

	public static function invalidateCache(): void
	{
		self::$available = null;
		self::$enabled = null;
		self::$lists = [];
		self::$loaded = [];
	}

	public static function supported(string $code): bool
	{
		return isset(self::enabled()[$code]);
	}

	public static function installed(string $code): bool
	{
		return isset(self::available()[$code]);
	}

	public static function current(): string
	{
		self::ready();
		return self::$current;
	}

	/** @return array<string, string> */
	public static function shipped(string $code): array
	{
		return in_array($code, self::SHIPPED, true) ? require dirname(__DIR__) . '/lang/' . $code . '.php' : [];
	}

	/** @return array<string, string> */
	public static function strings(string $code): array
	{
		return self::$loaded[$code] ??= (in_array($code, self::BUILT_IN, true) ? [] : LanguagePack::read($code)) + self::shipped($code);
	}

	private static function find(string $code, string $key): ?string
	{
		return self::strings($code)[$key] ?? self::strings('en')[$key] ?? self::strings(self::FALLBACK)[$key] ?? null;
	}

	private static function fill(string $text, array $params): string
	{
		$values = [];
		foreach ($params as $name => $value) {
			$values[':' . $name] = (string) $value;
		}
		return strtr($text, $values);
	}

	private static function fromAcceptLanguage(): ?string
	{
		$offerable = self::forUsers();
		$header = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';
		$candidates = [];
		foreach (explode(',', $header) as $position => $part) {
			$segments = array_map('trim', explode(';', $part));
			$tag = strtolower((string) array_shift($segments));
			$quality = 1.0;
			foreach ($segments as $parameter) {
				if (preg_match('/\Aq\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)\z/iD', $parameter, $match)) {
					$quality = (float) $match[1];
					break;
				}
			}
			if ($quality <= 0.0) {
				continue;
			}
			$code = explode('-', $tag)[0];
			if (isset($offerable[$code])) {
				$candidates[] = ['code' => $code, 'q' => $quality, 'position' => $position];
			}
		}
		usort($candidates, static function (array $a, array $b): int {
			$quality = $b['q'] <=> $a['q'];
			return $quality !== 0 ? $quality : $a['position'] <=> $b['position'];
		});
		if ($candidates !== []) {
			return $candidates[0]['code'];
		}
		return null;
	}

	public static function t(string $key, array $params = []): string
	{
		self::ready();
		return self::fill(self::find(self::$current, $key) ?? $key, $params);
	}

	public static function translateFor(?string $language, string $key, array $params = []): string
	{
		$language = strtolower(trim((string) $language));
		if (!self::installed($language)) {
			$language = self::FALLBACK;
		}
		return self::fill(self::find($language, $key) ?? $key, $params);
	}

	private static function form(int $n): string
	{
		return match (true) {
			$n === 1 => 'one',
			self::current() === 'pl' && $n % 10 >= 2 && $n % 10 <= 4 && intdiv($n % 100, 10) !== 1 => 'few',
			default => 'many',
		};
	}

	public static function days(int $n): string
	{
		return self::t('time.days_' . self::form($n), ['n' => $n]);
	}

	public static function months(int $n): string
	{
		return self::t('time.months_' . self::form($n), ['n' => $n]);
	}

	public static function has(string $key): bool
	{
		self::ready();
		return self::find(self::$current, $key) !== null;
	}

	public static function e(string $key, array $params = []): string
	{
		return htmlspecialchars(self::t($key, $params), ENT_QUOTES);
	}

	public static function all(): array
	{
		self::ready();
		return self::strings(self::$current) + self::strings('en') + self::strings(self::FALLBACK);
	}

	public const PUBLIC_PREFIXES = [
		'common.', 'nav.theme', 'theme.', 'home.', 'up.', 'qr.', 'pwset.', 'pwprompt.', 'pwd.', 'captcha.', 'download.',
		'report.', 'auth.', 'js.', 'fpw.', 'time.days_', 'collection.skipped_protected', 'drop.thanks',
		'notif.ago_', 'notif.empty', 'notif.title', 'notif.filter_unread',
		'panel.cc.locked_ph', 'panel.cc.rejected', 'api.pass_change_error',
	];

	public const SCRIPT_PREFIXES = [
		'panel' => [
			'common.', 'nav.theme', 'theme.', 'time.days_', 'js.duration_', 'js.session_', 'captcha.', 'pwd.match_', 'api.bad_password', 'collection.next_page', 'collection.previous_page',
			'notif.ago_', 'notif.empty', 'notif.title', 'notif.filter_unread', 'panel.nav.', 'panel.cmd.', 'panel.pick.', 'panel.files.pager_label', 'panel.coll.copy_failed', 'panel.ctl.saved',
			'panel.modal.confirm', 'panel.modal.password', 'panel.modal.leave', 'panel.modal.only_once', 'panel.modal.email_',
			'panel.reauth.action_msg', 'panel.reauth.title',
		],
		'panel-notifications' => [
			'notif.broadcast_', 'notif.clear', 'notif.desc.', 'notif.type.', 'notif.locked', 'notif.not_loaded', 'notif.pager_label', 'notif.prefs_none',
			'api.notif_bad_message',
		],
		'panel-docs' => ['panel.doc.load_error'],
		'panel-chart' => ['panel.chart.'],
		'panel-account-tools' => ['panel.2fa.', 'panel.apikey.', 'panel.wh.', 'qr.alt'],
		'file-passwords' => ['fpw.'],
		'panel-file-tools' => [
			'panel.files.', 'panel.coll.', 'panel.my.badge_', 'panel.my.options_tooltip', 'panel.atc.tooltip', 'panel.cc.edit_tooltip', 'panel.cc.del_', 'panel.flt.c_empty_hint',
			'panel.fo.closed_', 'panel.modal.del_file',
		],
		'panel-filters' => ['panel.flt.', 'panel.mflt.', 'panel.coll.owner_'],
		'panel-files' => ['panel.files.', 'panel.coll.', 'panel.flt.'],
		'panel-myfiles' => ['panel.files.', 'panel.coll.', 'panel.flt.', 'panel.mflt.scope_hint_', 'panel.my.'],
		'panel-collections' => [
			'panel.atc.', 'panel.cc.', 'panel.coll.', 'panel.cs.', 'panel.fo.pw_', 'panel.my.badge_pw',
			'collection.', 'home.collection_hint', 'pwprompt.wrong', 'qr.alt',
		],
		'panel-file-options' => ['panel.fo.', 'pwprompt.wrong', 'download.link_conn_error'],
		'panel-bulk-options' => ['panel.bo.', 'panel.fo.pw_'],
		'panel-boxes' => ['panel.boxes.', 'panel.fo.pw_mismatch', 'panel.cc.pw_'],
		'panel-trash' => ['panel.blocked.block', 'panel.blocked.done', 'panel.trash.', 'panel.files.no_match', 'panel.coll.owner_'],
		'panel-users' => ['panel.users.', 'panel.ua.', 'panel.mu.', 'panel.modal.', 'panel.flt.show_all', 'panel.prem.grant_title'],
		'panel-settings' => ['panel.acct.', 'panel.modal.cleanup_', 'panel.ctl.cleanup_done', 'panel.set.save', 'panel.set.zero_', 'api.invalid_request'],
		'panel-languages' => ['panel.lang.', 'panel.acct.language_saved'],
		'panel-groups' => ['panel.grp.', 'panel.mu.', 'api.group_default_locked'],
		'panel-moderation' => ['panel.blocked.', 'panel.files.no_match', 'panel.mod.', 'panel.modal.', 'panel.audit.none', 'panel.files.pager_events', 'auth.email'],
		'panel-dashboard' => ['panel.dash.', 'panel.top.', 'panel.health.state_', 'panel.warn.details', 'panel.coll.owner_guest'],
		'panel-my-premium' => [
			'panel.prem.', 'panel.grp.quota', 'panel.grp.max_file_size', 'panel.grp.files_session', 'panel.grp.concurrent', 'panel.my.quota_title',
			'premium.auto_name_free', 'premium.limit_', 'premium.transfer_period_',
		],
		'panel-premium' => ['panel.prem.', 'panel.ads.refund_', 'panel.coll.owner_deleted', 'panel.dash.no_data', 'panel.users.active', 'panel.users.inactive'],
		'panel-plans' => ['panel.prem.', 'panel.plug.', 'panel.promo.', 'panel.users.active', 'panel.users.inactive'],
		'panel-mail' => ['panel.mail.'],
		'panel-settings-history' => ['panel.hist.'],
		'panel-pages' => ['panel.pages.'],
		'panel-icons' => ['panel.icons.'],
		'panel-ads-common' => ['panel.ads.', 'panel.dash.no_data'],
		'panel-ads' => ['panel.ads.', 'ads.err_', 'panel.myads.addon_', 'panel.coll.owner_deleted', 'panel.users.active', 'panel.users.inactive'],
		'panel-myads' => ['panel.myads.', 'panel.ads.', 'panel.prem.invoice_btn'],
	];

	/** @param string|list<string> $scope */
	public static function forBrowser(string|array $scope = 'full'): array
	{
		$all = self::all();
		$prefixes = $scope === 'public' ? self::PUBLIC_PREFIXES : null;
		if (is_array($scope)) {
			$prefixes = array_merge(...array_values(array_intersect_key(self::SCRIPT_PREFIXES, array_flip($scope))));
		}
		if ($prefixes === null) {
			return $all;
		}
		return array_filter(
			$all,
			static function ($key) use ($prefixes): bool {
				foreach ($prefixes as $prefix) {
					if (strncmp((string) $key, $prefix, strlen($prefix)) === 0) {
						return true;
					}
				}
				return false;
			},
			ARRAY_FILTER_USE_KEY
		);
	}
}

if (!function_exists('__')) {
	function __(string $key, array $params = []): string
	{
		return Lang::t($key, $params);
	}
}

if (!function_exists('_h')) {
	function _h(string $key, array $params = []): string
	{
		return Lang::e($key, $params);
	}
}
