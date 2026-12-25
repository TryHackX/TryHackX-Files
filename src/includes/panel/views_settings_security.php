<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-user-clock"></i> <?= _h('panel.set.sessions') ?></h2>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('login_remember_enabled', $settings) ?>>
				<span><?= _h('panel.set.remember_enabled') ?></span>
			</label>
			<small><?= _h('panel.set.remember_enabled_hint') ?></small>
		</div>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.remember_max_days') ?></label>
				<input <?= SettingsForm::numberField('login_remember_max_days', $settings) ?>>
				<small><?= _h('panel.set.remember_max_days_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.session_idle') ?></label>
				<input <?= SettingsForm::numberField('session_idle_hours', $settings) ?>>
				<small><?= _h('panel.set.session_idle_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.panel_reauth_minutes') ?></label>
				<input <?= SettingsForm::numberField('panel_reauth_minutes', $settings) ?>>
				<small><?= _h('panel.set.panel_reauth_minutes_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.panel_reauth_scope') ?></label>
				<select name="panel_reauth_scope" class="input">
					<?= SettingsForm::options('panel_reauth_scope', $settings) ?>
				</select>
				<small><?= _h('panel.set.panel_reauth_scope_hint') ?></small>
			</div>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-lock"></i> <?= _h('panel.set.access') ?></h2>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('registration_enabled', $settings) ?>>
				<span><?= _h('panel.set.registration') ?></span>
			</label>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.activation_mode') ?></label>
			<select name="user_activation_mode" class="input">
				<?= SettingsForm::options('user_activation_mode', $settings) ?>
			</select>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.verify_lifetime') ?></label>
			<input <?= SettingsForm::numberField('email_verification_lifetime', $settings) ?>>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.unconfirmed_days') ?></label>
			<input <?= SettingsForm::numberField('unconfirmed_account_days', $settings) ?>>
			<small><?= _h('panel.set.unconfirmed_days_hint') ?></small>
		</div>
		<h3 style="margin:24px 0 8px;"><?= _h('panel.set.input_limits') ?></h3>
		<p class="text-muted" style="margin:0 0 16px;"><?= _h('panel.set.input_limits_hint') ?></p>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.username_min') ?></label>
				<input <?= SettingsForm::numberField('input_username_min', $settings) ?>>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.username_max') ?></label>
				<input <?= SettingsForm::numberField('input_username_max', $settings) ?>>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.email_max') ?></label>
				<input <?= SettingsForm::numberField('input_email_max', $settings) ?>>
			</div>
		</div>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.password_min') ?></label>
				<input <?= SettingsForm::numberField('input_password_min', $settings) ?>>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.password_max') ?></label>
				<input <?= SettingsForm::numberField('input_password_max', $settings) ?>>
			</div>
		</div>
		<p class="text-muted"><?= _h('panel.set.password_max_hint') ?></p>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-user-shield"></i> <?= _h('panel.set.abuse') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 16px;"><?= _h('panel.set.abuse_intro') ?></p>

		<div class="form-group">
			<label><?= _h('panel.set.domain_mode') ?></label>
			<select name="email_domain_mode" class="input">
				<?= SettingsForm::options('email_domain_mode', $settings) ?>
			</select>
			<small><?= _h('panel.set.domain_mode_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.domain_list') ?></label>
			<textarea name="email_domain_list" rows="3" class="auth-input"
				placeholder="gmail.com, example.org"><?= htmlspecialchars($settings['email_domain_list'] ?? '') ?></textarea>
			<small><?= _h('panel.set.domain_list_hint') ?></small>
		</div>

		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.ip_limit') ?></label>
				<input <?= SettingsForm::numberField('reg_ip_limit', $settings) ?>>
				<small><?= _h('panel.set.ip_limit_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.ip_window') ?></label>
				<input <?= SettingsForm::numberField('reg_ip_window_days', $settings) ?>>
				<small><?= _h('panel.set.ip_window_hint') ?></small>
			</div>
		</div>

		<div class="form-group">
			<label><?= _h('panel.set.email_release') ?></label>
			<input <?= SettingsForm::numberField('email_release_days', $settings) ?>>
			<small><?= _h('panel.set.email_release_hint') ?></small>
		</div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-hand"></i> <?= _h('panel.set.flood') ?></h2>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.recovery_limit') ?></label>
				<input <?= SettingsForm::numberField('recovery_attempts_limit', $settings) ?>>
				<small><?= _h('panel.set.recovery_limit_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.recovery_window') ?></label>
				<input <?= SettingsForm::numberField('recovery_window_hours', $settings) ?>>
				<small><?= _h('panel.set.recovery_window_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.file_password_attempts') ?></label>
				<input <?= SettingsForm::numberField('file_password_attempts', $settings) ?>>
				<small><?= _h('panel.set.file_password_attempts_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.password_checks') ?></label>
				<input <?= SettingsForm::numberField('password_checks_per_minute', $settings) ?>>
				<small><?= _h('panel.set.password_checks_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.email_change_minutes') ?></label>
				<input <?= SettingsForm::numberField('email_change_token_lifetime', $settings) ?>>
				<small><?= _h('panel.set.email_change_minutes_hint') ?></small>
			</div>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-key"></i> <?= _h('panel.set.protected_files') ?></h2>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('hide_protected_names', $settings) ?>>
				<span><?= _h('panel.set.hide_names') ?></span>
			</label>
			<small><?= _h('panel.set.hide_names_hint') ?></small>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-robot"></i> <?= _h('panel.set.recaptcha') ?></h2>
		<p style="color: var(--text-secondary); margin-bottom: 16px; font-size: 0.9rem;">
			<?= _h('panel.set.captcha_intro') ?>
		</p>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('recaptcha_enabled', $settings) ?> id="recaptchaEnabled" data-fh-change="toggleRecaptchaFields()">
				<span><?= _h('panel.set.recaptcha_on') ?></span>
			</label>
		</div>
		<div id="recaptchaFields" style="<?= ($settings['recaptcha_enabled'] ?? '0') !== '1' ? 'display:none' : '' ?>">
			<?php
			$captchaProvider = CaptchaService::normaliseProvider($settings['captcha_provider'] ?? null);
			$captchaProviders = [
				CaptchaService::PROVIDER_TURNSTILE => [
					'label' => __('panel.set.captcha_turnstile'),
					'console' => 'https://dash.cloudflare.com/?to=/:account/turnstile',
				],
				CaptchaService::PROVIDER_RECAPTCHA_V3 => [
					'label' => __('panel.set.captcha_recaptcha_v3'),
					'console' => 'https://www.google.com/recaptcha/admin',
				],
				CaptchaService::PROVIDER_RECAPTCHA_V2 => [
					'label' => __('panel.set.captcha_recaptcha_v2'),
					'console' => 'https://www.google.com/recaptcha/admin',
				],
				CaptchaService::PROVIDER_HCAPTCHA => [
					'label' => __('panel.set.captcha_hcaptcha'),
					'console' => 'https://dashboard.hcaptcha.com/sites',
				],
			];
			?>
			<?php if (CaptchaService::missesKeys()): ?>
				<div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i> <?= _h('panel.warn.captcha_no_keys', ['provider' => AdminWarnings::captchaName(CaptchaService::provider())]) ?></div>
			<?php endif; ?>
			<div class="form-group">
				<label><?= _h('panel.set.captcha_provider') ?></label>
				<select name="captcha_provider" id="captchaProvider" class="input" data-fh-change="toggleCaptchaProviderFields()">
					<?= SettingsForm::options('captcha_provider', ['captcha_provider' => $captchaProvider]) ?>
				</select>
				<small><?= _h('panel.set.captcha_provider_hint') ?></small>
			</div>
			<?php foreach ($captchaProviders as $providerId => $meta): ?>
				<div id="captchaFields-<?= htmlspecialchars($providerId) ?>" data-captcha-provider="<?= htmlspecialchars($providerId) ?>" style="<?= $captchaProvider === $providerId ? '' : 'display:none' ?>">
					<p style="color: var(--text-secondary); margin-bottom: 12px; font-size: 0.9rem;">
						<?= __('panel.set.captcha_keys_intro', [
							'provider' => htmlspecialchars($meta['label']),
							'url' => htmlspecialchars($meta['console']),
						]) ?>
					</p>
					<div class="form-row">
						<div class="form-group">
							<label><?= _h('panel.set.site_key') ?></label>
							<input type="text" name="<?= htmlspecialchars(CaptchaService::siteKeySetting($providerId)) ?>" value="<?= htmlspecialchars($settings[CaptchaService::siteKeySetting($providerId)] ?? '') ?>">
						</div>
						<div class="form-group">
							<label><?= _h('panel.set.secret_key') ?></label>
							<input type="password" name="<?= htmlspecialchars(CaptchaService::secretKeySetting($providerId)) ?>" value="" maxlength="1024" autocomplete="new-password" placeholder="<?= Database::getSecretSetting(CaptchaService::secretKeySetting($providerId), '') !== '' ? _h('panel.set.captcha_secret_kept') : '' ?>">
							<small><?= _h('panel.set.captcha_secret_hint') ?></small>
						</div>
					</div>
					<?php if ($providerId === CaptchaService::PROVIDER_RECAPTCHA_V3): ?>
						<div class="form-row">
							<div class="form-group">
								<label><?= _h('panel.set.captcha_min_score') ?></label>
								<input type="number" name="recaptcha_min_score" value="<?= htmlspecialchars((string) ($settings['recaptcha_min_score'] ?? '0.5')) ?>" min="0" max="1" step="0.05">
								<small><?= _h('panel.set.captcha_min_score_hint') ?></small>
							</div>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<hr style="border-color: var(--border); margin: 24px 0;">
			<h3 style="margin: 24px 0 16px 0;"><?= _h('panel.set.session_settings') ?></h3>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.token_lifetime') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_token_lifetime', $settings, true) ?>>
					<small><?= _h('panel.set.token_lifetime_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.max_files_session_guest') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_max_files_per_session_guest', $settings, true) ?>>
					<small><?= _h('panel.set.unlimited_0') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.max_files_session_user') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_max_files_per_session_auth', $settings, true) ?>>
					<small><?= _h('panel.set.unlimited_0') ?></small>
				</div>
			</div>
			<hr style="border-color: var(--border); margin: 24px 0;">
			<h3 style="margin: 24px 0 8px 0;"><?= _h('panel.set.thresholds') ?></h3>
			<p class="text-muted" style="font-size: 0.9em; margin-bottom: 16px;"><?= __('panel.set.thresholds_hint') ?></p>
			<div class="form-group">
				<label class="form-check">
					<input <?= SettingsForm::switchField('recaptcha_on_admin', $settings) ?>>
					<span><?= _h('panel.set.recaptcha_login_on') ?></span>
				</label>
				<small><?= _h('panel.set.recaptcha_login_on_hint') ?></small>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.login_failed') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_login_attempt_threshold', $settings, true) ?>>
					<small><?= __('panel.set.threshold_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.delete_failed') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_delete_token_threshold', $settings, true) ?>>
					<small><?= __('panel.set.threshold_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.file_password_failed') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_file_password_threshold', $settings, true) ?>>
					<small><?= __('panel.set.threshold_hint') ?></small>
				</div>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.before_download') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_download_threshold', $settings, true) ?>>
					<small><?= __('panel.set.before_download_hint') ?></small>
				</div>
				<div class="form-group">
					<label class="form-check">
						<input <?= SettingsForm::switchField('embed_without_captcha', $settings) ?>>
						<span><?= _h('panel.set.embed_free') ?></span>
					</label>
					<small><?= _h('panel.set.embed_free_hint') ?></small>
				</div>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.reg_captcha') ?></label>
					<select name="recaptcha_register_always" class="input">
						<?= SettingsForm::options('recaptcha_register_always', $settings) ?>
					</select>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.report_threshold') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_report_threshold_count', $settings, true) ?>>
					<small><?= __('panel.set.report_threshold_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.security_window') ?></label>
					<input <?= SettingsForm::numberField('recaptcha_security_window', $settings, true) ?>>
					<small><?= _h('panel.set.security_window_hint') ?></small>
				</div>
			</div>
		</div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-shield-virus"></i> <?= _h('panel.set.safe_browsing') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 14px;"><?= _h('panel.set.safe_browsing_intro') ?></p>
		<div class="form-group">
			<label><?= _h('panel.set.safe_browsing_key') ?></label>
			<input type="password" name="safe_browsing_key" value="" maxlength="1024" autocomplete="new-password"
				placeholder="<?= Database::getSecretSetting('safe_browsing_key', '') !== '' ? _h('panel.set.captcha_secret_kept') : '' ?>">
			<small><?= _h('panel.set.safe_browsing_key_hint') ?></small>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('safe_browsing_enabled', $settings) ?>>
				<span><?= _h('panel.set.safe_browsing_enabled') ?></span>
			</label>
		</div>
	</div>
