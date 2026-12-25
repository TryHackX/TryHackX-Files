<?php

require_once __DIR__ . '/LocalConfig.php';
require_once __DIR__ . '/UploadServer.php';
require_once __DIR__ . '/StorageLocation.php';
require_once __DIR__ . '/StorageImpact.php';
require_once __DIR__ . '/SettingsHistory.php';

final class SettingsSaver
{
	private const LOGGED = [
		'cron' => 'cron_settings_saved',
		'notifications' => 'notification_timing_saved',
		'ads' => 'ads_settings_saved',
		'premium' => 'premium_settings_saved',
	];

	public string $error = '';
	public string $warning = '';
	public string $message = '';
	public string $notes = '';
	public bool $overtaken = false;
	/** @var list<string> */
	public array $impact = [];
	/** @var array<string, mixed> */
	public array $draft = [];
	/** @var array<string, string|int> */
	private array $values = [];
	/** @var array<string, string> */
	private array $secrets = [];
	private ?string $folder = null;

	/** @param array<string, mixed> $input */
	private function __construct(private readonly string $group, private readonly array $input, private readonly ?int $undoes)
	{
	}

	/** @param array<string, mixed> $input */
	public static function save(string $group, array $input, ?int $undoes = null): self
	{
		$saver = new self($group, $input, $undoes);
		match ($group) {
			'storage' => $saver->storage(),
			'ads' => [$saver->values, $saver->notes, $saver->error] = AdsSettings::submitted($input),
			'premium' => [$saver->values, $saver->notes] = PremiumSettings::submitted('premium', PremiumSettings::SETTINGS, $input),
			default => $saver->form(),
		};
		$saver->draft = $saver->values + $saver->draft;
		if ($saver->error === '') {
			$saver->check();
		}
		if ($saver->error === '') {
			$saver->store();
		}
		return $saver;
	}

	private function typed(string $field): string
	{
		return is_string($this->input[$field] ?? null) ? $this->input[$field] : '';
	}

	private function form(): void
	{
		$form = SettingsForm::read($this->group, $this->input);
		if ($this->group === 'security') {
			$form->raise('input_username_max', 'input_username_min');
			$form->raise('input_password_max', 'input_password_min');
		}
		$this->values = $form->values;
		$this->notes = $form->notes();
		match ($this->group) {
			'general' => $this->general(),
			'security' => $this->security(),
			'email' => $this->email(),
			'site' => $this->site(),
			'cron' => $this->cron(),
			default => null,
		};
	}

	private function storage(): void
	{
		$form = new StorageSettings($this->input);
		$this->values = $form->values;
		$this->notes = $form->notes();
		$this->error = $form->error;
		if ($this->error === '' && empty($this->input['impact_confirmed'])) {
			$this->impact = StorageImpact::ofSettings($form->values);
			if ($this->impact !== []) {
				$this->error = implode(' ', $this->impact) . ' ' . __('panel.impact.not_saved');
			}
		}
		if (!isset($this->input['uploads_path']) || (defined('UPLOADS_PATH_LOCKED') && UPLOADS_PATH_LOCKED)) {
			return;
		}
		$typed = rtrim(str_replace('\\', '/', trim($this->typed('uploads_path'))), '/');
		$this->draft = ['uploads_path' => $typed];
		if ($typed === '' || self::folderShown($typed) === self::folderShown(UPLOADS_DIR)) {
			return;
		}
		$this->folder = $typed;
		$problem = $this->error === '' ? StorageLocation::problemWith($typed, PROJECT_ROOT, DATA_DIR) : '';
		if ($problem !== '') {
			$this->error = __('panel.ctl.uploads_path_' . $problem, ['path' => self::folderShown($typed)]);
		}
	}

	private static function folderShown(string $path): string
	{
		return filehostResolveStoragePath($path, UPLOADS_DIR, PROJECT_ROOT);
	}

	private function general(): void
	{
		$typedName = (string) $this->values['app_name'];
		$this->values['app_name'] = InputLimits::appName($typedName) ?: PRODUCT_NAME;
		if ($typedName !== '' && $this->values['app_name'] !== $typedName) {
			$this->notes .= ' ' . __('panel.ctl.app_name_cleaned', ['max' => InputLimits::APP_NAME_MAX]);
		}
		if (!Lang::supported((string) $this->values['default_language'])) {
			$this->values['default_language'] = (string) Database::getSetting('default_language', 'pl');
		}
	}

	private function security(): void
	{
		foreach (CaptchaService::providers() as $provider) {
			$this->secret(CaptchaService::secretKeySetting($provider), trim($this->typed(CaptchaService::secretKeySetting($provider))));
		}
		if ($this->secret('safe_browsing_key', trim($this->typed('safe_browsing_key')))) {
			$this->values['safe_browsing_state'] = '';
		}
		$provider = (string) $this->values['captcha_provider'];
		$secretField = CaptchaService::secretKeySetting($provider);
		if ($this->values['recaptcha_enabled'] === '1' && ($this->values[CaptchaService::siteKeySetting($provider)] === ''
			|| ($this->secrets[$secretField] ?? (string) Database::getSecretSetting($secretField, '')) === '')) {
			$this->error = __('panel.ctl.captcha_no_keys', ['provider' => AdminWarnings::captchaName($provider)]);
		}
	}

	private function email(): void
	{
		$this->secret('smtp_pass', $this->typed('smtp_pass'));
		if (!InputLimits::validEmail((string) $this->values['email_from'])) {
			$this->error = __('panel.ctl.mail_from_bad');
		} elseif ($this->values['email_method'] === 'smtp' && $this->values['smtp_host'] === '') {
			$this->error = __('panel.ctl.smtp_host_missing');
		}
	}

	private function site(): void
	{
		$contact = (string) $this->values['contact_email'];
		if ($contact !== '' && !InputLimits::validEmail($contact)) {
			$this->error = __('panel.ctl.contact_bad');
		}
	}

	private function cron(): void
	{
		$binary = (string) $this->values['cron_php_binary'];
		if ($binary !== '' && !(@is_file($binary) && @is_executable($binary))) {
			$this->warning = __('panel.ctl.cron_php_missing', ['path' => $binary]);
		} elseif (preg_match('/fpm|cgi/i', basename(str_replace('\\', '/', $binary))) === 1) {
			$this->warning = __('panel.ctl.cron_php_wrong', ['path' => $binary]);
		}
	}

	private function secret(string $setting, string $typed): bool
	{
		if ($typed !== '') {
			$this->secrets[$setting] = $typed;
		}
		return $typed !== '';
	}

	private function check(): void
	{
		if (array_filter($this->secrets, static fn(string $secret): bool => strlen($secret) > InputLimits::PASSWORD_MAX) !== []) {
			$this->error = __('api.password_too_long');
		} elseif (isset($this->input['settings_state']) && !hash_equals(SettingsForm::state($this->group), $this->typed('settings_state'))) {
			$this->overtaken = true;
			$this->error = __('panel.ctl.changed_elsewhere');
		}
	}

	private function store(): void
	{
		$before = [
			'thumbnail_max_px' => (int) Database::getSetting('thumbnail_max_px', 400),
			'maintenance_mode' => (string) Database::getSetting('maintenance_mode', '0'),
			'login_remember_enabled' => (string) Database::getSetting('login_remember_enabled', '1'),
		];
		if ($this->folder !== null && !filehostWriteLocalConstant('UPLOADS_PATH', $this->folder, null, $problem)) {
			$this->error = __('panel.ctl.uploads_path_' . $problem, ['path' => self::folderShown($this->folder)]);
			return;
		}
		$outside = $this->folder === null ? [] : ['uploads_path' => [UPLOADS_DIR, self::folderShown($this->folder)]];
		if (!Database::setSettings($this->values, $this->secrets, new SettingsHistory($this->group, $this->undoes, $outside))) {
			if ($this->folder !== null) {
				filehostWriteLocalConstant('UPLOADS_PATH', defined('UPLOADS_PATH') ? (string) constant('UPLOADS_PATH') : UPLOADS_DIR);
			}
			$this->error = __('panel.ctl.save_failed');
			return;
		}
		$this->message = __($this->folder === null ? 'panel.ctl.saved' : 'panel.ctl.uploads_path_ok') . $this->notes;
		if ($this->undoes !== null) {
			Database::logAudit('settings_undone', 'group: ' . $this->group . ', save of ' . date('Y-m-d H:i:s', $this->undoes));
		} else {
			Database::logAudit(self::LOGGED[$this->group] ?? 'settings_saved', match ($this->group) {
				'cron' => $this->values['cron_enabled'] === '1' ? 'on' : 'off',
				'ads', 'premium', 'notifications' => '',
				default => 'group: ' . $this->group,
			});
		}
		$this->follow($before);
	}

	/** @param array{thumbnail_max_px: int, maintenance_mode: string, login_remember_enabled: string} $before */
	private function follow(array $before): void
	{
		$changed = fn(string $key): bool => isset($this->values[$key]) && (string) $this->values[$key] !== (string) $before[$key];
		if ($changed('login_remember_enabled') && $this->values['login_remember_enabled'] === '0') {
			$revoked = RememberTokenRepository::forgetAll();
			if ($revoked > 0) {
				Database::logAudit('remember_tokens_revoked', "persistent sign-in disabled; {$revoked} device(s) signed out");
			}
		}
		if ($changed('maintenance_mode')) {
			UploadServer::reload();
		}
		if ($changed('thumbnail_max_px')) {
			UploadServer::reload();
			$removed = ThumbnailCache::clear();
			Database::logAudit('thumbs_resized', "size {$before['thumbnail_max_px']}px → {$this->values['thumbnail_max_px']}px, cache cleared ({$removed})");
		}
		if ($this->folder !== null) {
			Database::logAudit('uploads_path_changed', $this->folder);
		}
		if ($this->group === 'ads') {
			AdRepository::refreshAdsenseActive();
		}
	}
}
