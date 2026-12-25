<?php

require_once __DIR__ . '/SiteOptions.php';
require_once __DIR__ . '/FilePasswords.php';
require_once __DIR__ . '/StorageSettings.php';
require_once __DIR__ . '/SystemHealth.php';

final class SettingsForm
{
	private const BUYER_YEARS = ['number', 6, 0, 50, 'panel.prem.invoice_buyer_years'];

	private const FIELDS = [
		'premium' => ['invoice_buyer_years' => self::BUYER_YEARS],
		'general' => [
			'app_name' => ['text', '', 200, 'panel.set.app_name'],
			'detect_browser_language' => ['switch', '1', 'panel.set.language_detect'],
			'maintenance_mode' => ['switch', '0', 'panel.set.maintenance'],
			'maintenance_message' => ['text', '', 1000, 'panel.set.maintenance_msg'],
			'audit_retention_days' => ['number', 30, 0, 3650, 'panel.set.audit_retention'],
			'report_retention_months' => ['number', 12, 0, 120, 'panel.set.report_retention'],
			'traffic_detail_days' => ['number', 30, 1, 365, 'panel.set.traffic_detail'],
			'traffic_daily_days' => ['number', 730, 30, 3650, 'panel.set.traffic_daily'],
		],
		'security' => [
			'login_remember_enabled' => ['switch', '1', 'panel.set.remember_enabled'],
			'login_remember_max_days' => ['number', 30, 1, 365, 'panel.set.remember_max_days'],
			'session_idle_hours' => ['number', SessionAuth::IDLE_HOURS, 1, SessionAuth::IDLE_HOURS_MAX, 'panel.set.session_idle'],
			'panel_reauth_minutes' => ['number', 30, 5, SessionAuth::PANEL_MINUTES_MAX, 'panel.set.panel_reauth_minutes', true],
			'panel_reauth_scope' => ['choice', 'staff', [
				'staff' => 'panel.set.panel_reauth_staff', 'all' => 'panel.set.panel_reauth_all',
			], 'panel.set.panel_reauth_scope'],
			'registration_enabled' => ['switch', '1', 'panel.set.registration'],
			'user_activation_mode' => ['choice', 'auto', [
				'auto' => 'panel.set.activation_auto', 'email' => 'panel.set.activation_email', 'admin' => 'panel.set.activation_admin',
			], 'panel.set.activation_mode'],
			'email_verification_lifetime' => ['number', 24, 1, 720, 'panel.set.verify_lifetime'],
			'unconfirmed_account_days' => ['number', 7, 0, 365, 'panel.set.unconfirmed_days'],
			'input_username_min' => ['number', InputLimits::USERNAME_MIN, 1, InputLimits::HARD_USERNAME_MAX, 'panel.set.username_min'],
			'input_username_max' => ['number', InputLimits::USERNAME_MAX, 1, InputLimits::HARD_USERNAME_MAX, 'panel.set.username_max'],
			'input_email_max' => ['number', InputLimits::EMAIL_MAX, 64, InputLimits::HARD_EMAIL_MAX, 'panel.set.email_max'],
			'input_password_min' => ['number', InputLimits::ACCOUNT_PASSWORD_MIN, 8, InputLimits::ACCOUNT_PASSWORD_MAX, 'panel.set.password_min'],
			'input_password_max' => ['number', InputLimits::ACCOUNT_PASSWORD_MAX, 8, InputLimits::ACCOUNT_PASSWORD_MAX, 'panel.set.password_max'],
			'email_domain_mode' => ['choice', 'off', [
				'off' => 'panel.set.domain_mode_off', 'whitelist' => 'panel.set.domain_mode_whitelist', 'blacklist' => 'panel.set.domain_mode_blacklist',
			], 'panel.set.domain_mode'],
			'email_domain_list' => ['text', '', 20000, 'panel.set.domain_list'],
			'reg_ip_limit' => ['number', 0, 0, 1000, 'panel.set.ip_limit'],
			'reg_ip_window_days' => ['number', 90, 1, 3650, 'panel.set.ip_window'],
			'email_release_days' => ['number', 0, 0, 3650, 'panel.set.email_release'],
			'recovery_attempts_limit' => ['number', 5, 1, 1000, 'panel.set.recovery_limit'],
			'recovery_window_hours' => ['number', 48, 1, 720, 'panel.set.recovery_window'],
			'file_password_attempts' => ['number', FilePasswords::FAIL_LIMIT, 3, 1000, 'panel.set.file_password_attempts'],
			'password_checks_per_minute' => ['number', FilePasswords::CHECKS_PER_MINUTE, 10, 1000, 'panel.set.password_checks'],
			'email_change_token_lifetime' => ['number', 60, 5, 1440, 'panel.set.email_change_minutes'],
			'hide_protected_names' => ['switch', '1', 'panel.set.hide_names'],
			'safe_browsing_enabled' => ['switch', '1', 'panel.set.safe_browsing_enabled'],
			'recaptcha_enabled' => ['switch', '0', 'panel.set.recaptcha_on'],
			'captcha_provider' => ['choice', CaptchaService::DEFAULT_PROVIDER, [
				CaptchaService::PROVIDER_TURNSTILE => 'panel.set.captcha_turnstile',
				CaptchaService::PROVIDER_RECAPTCHA_V3 => 'panel.set.captcha_recaptcha_v3',
				CaptchaService::PROVIDER_RECAPTCHA_V2 => 'panel.set.captcha_recaptcha_v2',
				CaptchaService::PROVIDER_HCAPTCHA => 'panel.set.captcha_hcaptcha',
			], 'panel.set.captcha_provider'],
			'recaptcha_site_key' => ['text', '', 255, 'panel.set.site_key'],
			'recaptcha_v3_site_key' => ['text', '', 255, 'panel.set.site_key'],
			'turnstile_site_key' => ['text', '', 255, 'panel.set.site_key'],
			'hcaptcha_site_key' => ['text', '', 255, 'panel.set.site_key'],
			'recaptcha_min_score' => ['decimal', '0.5', 0, 1, 'panel.set.captcha_min_score'],
			'recaptcha_token_lifetime' => ['number', 120, 1, 1440, 'panel.set.token_lifetime'],
			'recaptcha_max_files_per_session_guest' => ['number', 0, 0, 100000, 'panel.set.max_files_session_guest'],
			'recaptcha_max_files_per_session_auth' => ['number', 0, 0, 100000, 'panel.set.max_files_session_user'],
			'recaptcha_on_admin' => ['switch', '0', 'panel.set.recaptcha_login_on'],
			'recaptcha_login_attempt_threshold' => ['number', 1, -1, 1000, 'panel.set.login_failed'],
			'recaptcha_delete_token_threshold' => ['number', 1, -1, 1000, 'panel.set.delete_failed'],
			'recaptcha_file_password_threshold' => ['number', 3, -1, 1000, 'panel.set.file_password_failed'],
			'recaptcha_download_threshold' => ['number', 0, -1, 1000, 'panel.set.before_download'],
			'embed_without_captcha' => ['switch', '1', 'panel.set.embed_free'],
			'recaptcha_register_always' => ['choice', '1', ['1' => 'panel.set.reg_always', '0' => 'panel.set.reg_never'], 'panel.set.reg_captcha'],
			'recaptcha_report_threshold_count' => ['number', 5, -1, 1000, 'panel.set.report_threshold'],
			'recaptcha_security_window' => ['number', 60, 1, 1440, 'panel.set.security_window'],
		],
		'email' => [
			'email_method' => ['choice', 'php', [
				'php' => 'panel.set.mail_php', 'local' => 'panel.set.mail_local', 'smtp' => 'panel.set.mail_smtp',
			], 'panel.set.mail_method'],
			'email_from' => ['text', '', 254, 'panel.set.mail_from'],
			'email_from_name' => ['text', '', 120, 'panel.set.mail_from_name'],
			'email_resend_cooldown' => ['number', 30, 1, 1440, 'panel.set.resend_cooldown'],
			'email_retry_hours' => ['number', MailService::RETRY_HOURS, 1, 168, 'panel.set.mail_retry'],
			'email_php_mail_guard' => ['choice', 'fail', [
				'fail' => 'panel.set.mail_guard_fail', 'local' => 'panel.set.mail_guard_local', 'off' => 'panel.set.mail_guard_off',
			], 'panel.set.mail_guard'],
			'smtp_host' => ['text', '', 255, 'panel.set.smtp_host'],
			'smtp_port' => ['number', 587, 1, 65535, 'panel.set.smtp_port'],
			'smtp_user' => ['text', '', 255, 'panel.set.smtp_user'],
			'smtp_encryption' => ['choice', 'tls', ['tls' => 'TLS', 'ssl' => 'SSL', '' => 'panel.set.smtp_none'], 'panel.set.smtp_enc'],
		],
		'cron' => [
			'cron_enabled' => ['switch', '0', 'panel.set.cron_enabled'],
			'cron_interval' => ['number', 15, 1, 1440, 'panel.set.cron_interval'],
			'cron_php_binary' => ['text', '', 500, 'panel.set.cron_php'],
			'health_alert_minutes' => ['number', SystemHealth::ALERT_MINUTES, 0, 1440, 'panel.set.health_alert'],
		],
		'notifications' => [
			'notify_expiry_days' => ['number', 3, 0, 90, 'notif.warn_files'],
			'notify_expiry_batch_days' => ['number', 7, 0, 90, 'notif.warn_batch'],
			'notify_plan_days' => ['number', 7, 0, 90, 'notif.warn_plan'],
		],
		'ads' => [
			'invoice_buyer_years' => self::BUYER_YEARS,
			'ads_warn_days' => ['number', 3, 0, 30, 'panel.ads.warn_days'],
			'ads_max_banner_kb' => ['number', 5120, 64, 20480, 'panel.ads.max_banner'],
			'ads_zone_max' => ['number', 0, 0, 100, 'panel.ads.zone_max'],
			'ads_grace_days' => ['number', 14, 0, 365, 'panel.ads.grace_days'],
			'ads_review_comp_days' => ['number', 3, 0, 30, 'panel.ads.review_comp'],
			'ads_max_drafts' => ['number', 5, 0, 100, 'panel.ads.max_drafts'],
			'ads_draft_days' => ['number', 14, 0, 365, 'panel.ads.draft_days'],
		],
	];

	/** @var array<string, string|int> */
	public array $values = [];
	/** @var list<string> */
	private array $kept = [];
	/** @var list<string> */
	private array $moved = [];

	/** @param array<string, mixed> $form */
	public function __construct(private readonly array $form)
	{
	}

	/** @return array<string, array<int, mixed>> */
	private static function fields(string $group): array
	{
		return match ($group) {
			'site' => SiteOptions::fields(),
			'storage' => StorageSettings::fields(),
			'general' => self::FIELDS['general'] + [
				'default_language' => ['choice', 'pl', Lang::available(), 'panel.set.language'],
				'app_timezone' => [
					'choice', '',
					['' => 'panel.set.timezone_server'] + array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()),
					'panel.set.timezone',
				],
			],
			default => self::FIELDS[$group] ?? [],
		};
	}

	public static function label(string $key): string
	{
		$field = self::field($key);
		return __($field[['switch' => 2, 'choice' => 3, 'text' => 3][$field[0]] ?? 4]);
	}

	public static function inWords(string $key, string $value): string
	{
		$field = self::field($key);
		return match ($field[0]) {
			'switch' => __($value === '1' ? 'panel.hist.on' : 'panel.hist.off'),
			'choice' => isset($field[2][$value]) ? self::optionName($field[2][$value]) : $value,
			'size' => $value === '0' ? '0' : formatSize((int) $value * 1048576),
			default => $value,
		};
	}

	/** @return array<int, mixed> */
	private static function field(string $key): array
	{
		foreach (array_merge(array_keys(self::FIELDS), ['site', 'storage']) as $group) {
			$fields = self::fields($group);
			if (isset($fields[$key])) {
				return $fields[$key];
			}
		}
		throw new InvalidArgumentException("Unknown setting: {$key}");
	}

	public static function defaults(string $group): array
	{
		return array_map(static fn(array $field): string => (string) $field[1], self::fields($group));
	}

	/** @param array<string, mixed> $form */
	public static function read(string $group, array $form): self
	{
		$read = new self($form);
		foreach (self::fields($group) as $key => $field) {
			$read->values[$key] = match ($field[0]) {
				'number' => $read->number($key),
				'size' => $read->size($key),
				'decimal' => $read->decimal($key),
				'switch' => isset($form[$key]) ? '1' : '0',
				'choice' => $read->choice($key, $field),
				default => $read->text($key, $field),
			};
		}
		return $read;
	}

	/**
	 * @param array<string, string> $replaced
	 * @return array<string, string>
	 */
	public static function filledIn(string $group, array $replaced): array
	{
		$form = [];
		foreach (self::fields($group) as $key => $field) {
			$value = $replaced[$key] ?? (string) Database::getSetting($key, $field[1]);
			if ($field[0] !== 'switch' || $value === '1') {
				$form[$key] = $value;
			}
		}
		return $form;
	}

	private function typed(string $key, string $label): ?float
	{
		if (!array_key_exists($key, $this->form)) {
			return null;
		}
		$typed = is_scalar($this->form[$key]) ? str_replace(',', '.', trim((string) $this->form[$key])) : '';
		if (!is_numeric($typed)) {
			$this->kept[] = __($label);
			return null;
		}
		return max(-2147483648.0, min(2147483647.0, (float) $typed));
	}

	public function number(string $key): int
	{
		[, $default, $lowest, $highest, $label] = $field = self::field($key);
		$limit = static fn(int $value): int => $value === 0 && !empty($field[5]) ? 0 : max($lowest, min($highest, $value));
		$typed = $this->typed($key, $label);
		if ($typed === null) {
			return $limit((int) Database::getSetting($key, $default));
		}
		$value = $limit((int) round($typed));
		if ((float) $value !== $typed) {
			$this->moved[] = __($label) . ' (' . $value . ')';
		}
		return $value;
	}

	private function size(string $key): int
	{
		[, $default, $lowest, $highest, $label, $unit] = self::field($key);
		$typed = $this->typed($key, $label);
		if ($typed === null) {
			return max($lowest, min($highest, (int) Database::getSetting($key, $default)));
		}
		$factor = ['GB' => 1024, 'TB' => 1048576][(string) ($this->form[$unit] ?? 'MB')] ?? 1;
		$wanted = round($typed * $factor);
		$value = (int) max($lowest, min($highest, $wanted));
		if ((float) $value !== $wanted) {
			$this->moved[] = __($label) . ' (' . $value . ' MiB)';
		}
		return $value;
	}

	private function decimal(string $key): string
	{
		[, $default, $lowest, $highest, $label] = self::field($key);
		$typed = $this->typed($key, $label) ?? (float) Database::getSetting($key, $default);
		$value = number_format(max($lowest, min($highest, $typed)), 2, '.', '');
		if ($typed < $lowest || $typed > $highest) {
			$this->moved[] = __($label) . ' (' . $value . ')';
		}
		return $value;
	}

	public function raise(string $upper, string $lower): void
	{
		if ($this->values[$upper] < $this->values[$lower]) {
			$this->values[$upper] = $this->values[$lower];
			$this->moved[] = __(self::field($upper)[4]) . ' (' . $this->values[$upper] . ')';
		}
	}

	/** @param array<int, mixed> $field */
	private function choice(string $key, array $field): string
	{
		foreach ([$this->form[$key] ?? null, Database::getSetting($key, $field[1])] as $value) {
			if (is_scalar($value) && isset($field[2][(string) $value])) {
				return (string) $value;
			}
		}
		return (string) $field[1];
	}

	/** @param array<int, mixed> $field */
	private function text(string $key, array $field): string
	{
		if (!is_string($this->form[$key] ?? null)) {
			return (string) Database::getSetting($key, $field[1]);
		}
		return mb_substr(trim($this->form[$key]), 0, $field[2]);
	}

	public function notes(): string
	{
		return implode('', array_filter([
			$this->kept !== [] ? ' ' . __('panel.ctl.numbers_kept', ['names' => implode(', ', $this->kept)]) : '',
			$this->moved !== [] ? ' ' . __('panel.ctl.numbers_moved', ['names' => implode(', ', $this->moved)]) : '',
		]));
	}

	public static function state(string $group): string
	{
		$stored = [];
		foreach (self::fields($group) as $key => $field) {
			$stored[$key] = (string) Database::getSetting($key, $field[1]);
		}
		if ($group === 'storage') {
			$stored['uploads_path'] = defined('UPLOADS_DIR') ? UPLOADS_DIR : '';
		}
		ksort($stored);
		return hash('sha256', (string) json_encode($stored));
	}

	/** @param array<string, mixed> $settings */
	private static function shown(string $key, array $settings): string
	{
		return (string) ($settings[$key] ?? self::field($key)[1]);
	}

	/** @param array<string, mixed> $settings */
	public static function numberField(string $key, array $settings, bool $mayHide = false): string
	{
		[, , $lowest, $highest] = $field = self::field($key);
		return sprintf(
			'type="number" name="%s" value="%d" min="%d"%s',
			$key,
			(int) self::shown($key, $settings),
			empty($field[5]) ? $lowest : 0,
			$mayHide ? '' : sprintf(' max="%d" required', $highest)
		);
	}

	/** @param array<string, mixed> $settings */
	public static function switchField(string $key, array $settings): string
	{
		return sprintf('type="checkbox" name="%s"%s', $key, self::shown($key, $settings) === '1' ? ' checked' : '');
	}

	/** @param array<string, mixed> $settings */
	public static function textField(string $key, array $settings): string
	{
		return sprintf(
			'name="%s" maxlength="%d" value="%s"',
			$key,
			self::field($key)[2],
			htmlspecialchars(self::shown($key, $settings), ENT_QUOTES)
		);
	}

	/** @param array<string, mixed> $settings */
	public static function option(string $key, string $value, array $settings): string
	{
		return sprintf('value="%s"%s', htmlspecialchars($value, ENT_QUOTES), self::shown($key, $settings) === $value ? ' selected' : '');
	}
	/** @param array<string, mixed> $settings */
	public static function options(string $key, array $settings): string
	{
		$options = '';
		foreach (self::field($key)[2] as $value => $name) {
			$options .= '<option ' . self::option($key, (string) $value, $settings) . '>' . htmlspecialchars(self::optionName($name), ENT_QUOTES) . '</option>';
		}
		return $options;
	}

	private static function optionName(string $name): string
	{
		return __($name, ['zone' => Clock::serverZone()]);
	}
}
