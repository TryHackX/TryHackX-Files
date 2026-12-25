<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php ?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-bell"></i> <?= _h('notif.admin_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('notif.admin_intro') ?></p>
		<div class="table-wrap">
			<table class="notif-prefs">
				<thead>
					<tr>
						<th><?= _h('notif.th_type') ?></th>
						<th title="<?= _h('notif.th_enabled_hint') ?>"><?= _h('notif.th_enabled') ?></th>
						<th><?= _h('notif.th_default_app') ?></th>
						<th><?= _h('notif.th_default_mail') ?></th>
					</tr>
				</thead>
				<tbody id="notifDefaultsBody"><tr><td colspan="4" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
		<div style="margin-top:14px; display:flex; justify-content:center;">
			<button class="btn btn-primary" style="padding: 12px 28px;" data-notification-action="saveDefaults"><i class="fa-solid fa-floppy-disk"></i> <?= _h('common.save') ?></button>
		</div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-clock"></i> <?= _h('notif.warn_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 14px;"><?= _h('notif.warn_intro') ?></p>
		<form method="POST" data-settings-form>
			<input type="hidden" name="_csrf" value="<?= $csrf ?>">
			<input type="hidden" name="action" value="save_notification_timing">
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('notif.warn_files') ?></label>
					<input <?= SettingsForm::numberField('notify_expiry_days', $settings) ?>>
					<small><?= _h('notif.warn_files_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('notif.warn_batch') ?></label>
					<input <?= SettingsForm::numberField('notify_expiry_batch_days', $settings) ?>>
					<small><?= _h('notif.warn_batch_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('notif.warn_plan') ?></label>
					<input <?= SettingsForm::numberField('notify_plan_days', $settings) ?>>
					<small><?= _h('notif.warn_plan_hint') ?></small>
				</div>
			</div>
			<?= $saveBar() ?>
		</form>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-bullhorn"></i> <?= _h('notif.broadcast_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 14px;"><?= _h('notif.broadcast_intro') ?></p>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('notif.broadcast_channel') ?></label>
				<select id="notifBroadcastChannel">
					<option value="app"><?= _h('notif.broadcast_channel_app') ?></option>
					<option value="email"><?= _h('notif.broadcast_channel_email') ?></option>
					<option value="both"><?= _h('notif.broadcast_channel_both') ?></option>
				</select>
			</div>
			<div class="form-group" id="notifBroadcastFormatGroup" hidden>
				<label><?= _h('notif.broadcast_format') ?></label>
				<select id="notifBroadcastFormat">
					<option value="standard"><?= _h('notif.broadcast_format_standard') ?></option>
					<option value="html"><?= _h('notif.broadcast_format_html') ?></option>
				</select>
			</div>
		</div>
		<div class="form-group" id="notifBroadcastAppGroup">
			<label><?= _h('notif.broadcast_label') ?></label>
			<input type="text" id="notifBroadcastText" maxlength="255" placeholder="<?= _h('notif.broadcast_ph') ?>">
		</div>
		<div id="notifBroadcastEmailFields" hidden>
			<div class="form-group">
				<label><?= _h('notif.broadcast_subject') ?></label>
				<input type="text" id="notifBroadcastSubject" maxlength="180" placeholder="<?= _h('notif.broadcast_subject_ph') ?>">
			</div>
			<div class="form-group">
				<label><?= _h('notif.broadcast_email_body') ?></label>
				<textarea id="notifBroadcastEmailBody" maxlength="20000" rows="9" placeholder="<?= _h('notif.broadcast_email_body_ph') ?>"></textarea>
				<small id="notifBroadcastFormatHint"><?= _h('notif.broadcast_standard_hint') ?></small>
			</div>
			<p style="color:var(--text-muted);font-size:.84rem;margin:-4px 0 14px;">
				<?= _h('notif.broadcast_preferences_hint') ?>
			</p>
		</div>
		<div style="display:flex; justify-content:center;">
			<button class="btn btn-primary" style="padding: 12px 28px;" data-notification-action="broadcast">
				<i class="fa-solid fa-paper-plane"></i> <?= _h('notif.broadcast_send') ?>
			</button>
		</div>
	</div>
