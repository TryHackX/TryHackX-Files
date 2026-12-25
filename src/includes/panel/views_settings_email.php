<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-envelope"></i> <?= _h('panel.set.mail_config') ?></h2>
		<?php
		$mailRuntime = MailService::runtime();
		?>
		<div class="form-group">
			<?php if ($mailRuntime === null): ?>
				<small><i class="fa-solid fa-circle-question"></i> <?= _h('panel.set.mail_worker_unknown') ?></small>
			<?php else: ?>
				<small>
					<i class="fa-solid fa-<?= !empty($mailRuntime['stale']) ? 'triangle-exclamation' : 'circle-check' ?>"></i>
					<?= _h(!empty($mailRuntime['stale']) ? 'panel.set.mail_worker_stale' : 'panel.set.mail_worker_live') ?>
					<?= htmlspecialchars(Clock::moment((int) $mailRuntime['at']), ENT_QUOTES, 'UTF-8') ?>
					&middot; PHP <?= htmlspecialchars((string) ($mailRuntime['php'] ?? '?'), ENT_QUOTES, 'UTF-8') ?>
					&middot; <?= _h('panel.set.mail_worker_hardening') ?>:
					<strong><?= _h(!empty($mailRuntime['no_new_privs']) ? 'panel.set.mail_worker_strict' : 'panel.set.mail_worker_relaxed') ?></strong>
					<br>
					<?= _h(!empty($mailRuntime['no_new_privs']) ? 'panel.set.mail_worker_switch' : 'panel.set.mail_worker_switch_back') ?>
					<br><?= _h('panel.set.mail_worker_run_in_app_dir') ?>
				</small>
				<ul class="mail-worker-commands">
					<li><code>sudo bash scripts/mail-worker-hardening.sh status</code>
						<small><?= _h('panel.set.mail_worker_cmd_status') ?></small></li>
					<li><code>sudo bash scripts/mail-worker-hardening.sh relaxed</code>
						<small><?= _h('panel.set.mail_worker_cmd_relaxed') ?></small></li>
					<li><code>sudo bash scripts/mail-worker-hardening.sh strict</code>
						<small><?= _h('panel.set.mail_worker_cmd_strict') ?></small></li>
				</ul>
			<?php endif; ?>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.mail_method') ?></label>
			<select name="email_method" id="emailMethod" data-fh-change="toggleEmailFields()" class="input">
				<?= SettingsForm::options('email_method', $settings) ?>
			</select>
		</div>
		<div class="form-row">
			<div class="form-group">
				<label for="emailFrom"><?= _h('panel.set.mail_from') ?></label>
				<input type="email" id="emailFrom" class="input" <?= SettingsForm::textField('email_from', $settings) ?> required placeholder="noreply@<?= htmlspecialchars((string) parse_url($appUrl, PHP_URL_HOST)) ?>">
				<small><?= _h('panel.set.mail_from_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.mail_from_name') ?></label>
				<input type="text" name="email_from_name" value="<?= htmlspecialchars($settings['email_from_name'] ?? filehostAppName()) ?>" placeholder="TryHackX Files">
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.resend_cooldown') ?></label>
				<input <?= SettingsForm::numberField('email_resend_cooldown', $settings) ?>>
				<small><?= _h('panel.set.resend_cooldown_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.mail_retry') ?></label>
				<input <?= SettingsForm::numberField('email_retry_hours', $settings) ?>>
				<small><?= _h('panel.set.mail_retry_hint') ?></small>
			</div>
		</div>
		<div id="phpMailGuardField" class="form-group" style="<?= ($settings['email_method'] ?? 'php') !== 'php' ? 'display:none' : '' ?>">
			<label><?= _h('panel.set.mail_guard') ?></label>
			<select name="email_php_mail_guard" class="input">
				<?= SettingsForm::options('email_php_mail_guard', $settings) ?>
			</select>
			<small><?= _h('panel.set.mail_guard_hint') ?></small>
		</div>
		<div id="smtpFields" style="<?= ($settings['email_method'] ?? 'php') !== 'smtp' ? 'display:none' : '' ?>">
			<hr style="border-color: var(--border); margin: 24px 0;">
			<h3 style="margin-bottom: 20px;"><?= _h('panel.set.smtp_details') ?></h3>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.smtp_host') ?></label>
					<input type="text" <?= SettingsForm::textField('smtp_host', $settings) ?> placeholder="smtp.gmail.com">
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.smtp_port') ?></label>
					<input <?= SettingsForm::numberField('smtp_port', $settings, true) ?>>
				</div>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.smtp_user') ?></label>
					<input type="text" id="smtpUser" <?= SettingsForm::textField('smtp_user', $settings) ?> data-fh-input="toggleEmailFields()">
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.smtp_pass') ?></label>
					<input type="password" name="smtp_pass" value="" maxlength="1024" autocomplete="new-password"
						placeholder="<?= _h(Database::getSecretSetting('smtp_pass', '') !== '' ? 'panel.set.smtp_pass_set' : 'panel.set.smtp_pass_none') ?>">
					<small><?= _h('panel.set.smtp_pass_hint') ?></small>
				</div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.smtp_enc') ?></label>
				<select name="smtp_encryption" id="smtpEncryption" class="input" data-fh-change="toggleEmailFields()">
					<?= SettingsForm::options('smtp_encryption', $settings) ?>
				</select>
				<small id="smtpPlainNote" class="unsaved-note" hidden><i class="fa-solid fa-triangle-exclamation"></i> <?= _h('panel.set.smtp_plain_note') ?></small>
			</div>
		</div>
	</div>
