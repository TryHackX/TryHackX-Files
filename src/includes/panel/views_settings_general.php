<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-tag"></i> <?= _h('panel.set.identity') ?></h2>
		<div class="form-group">
			<label><?= _h('panel.set.app_name') ?></label>
			<input type="text" name="app_name" maxlength="<?= InputLimits::APP_NAME_MAX ?>" value="<?= htmlspecialchars((string) ($settings['app_name'] ?? PRODUCT_NAME)) ?>" placeholder="TryHackX Files">
			<small><?= _h('panel.set.app_name_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.language') ?></label>
			<select name="default_language" class="input">
				<?= SettingsForm::options('default_language', $settings) ?>
			</select>
			<small><?= _h('panel.set.language_hint') ?></small>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('detect_browser_language', $settings) ?>>
				<span><?= _h('panel.set.language_detect') ?></span>
			</label>
			<small><?= _h('panel.set.language_detect_hint') ?></small>
		</div>
		<div class="form-group">
			<label for="appTimezone"><?= _h('panel.set.timezone') ?></label>
			<select name="app_timezone" id="appTimezone" class="input">
				<option <?= SettingsForm::option('app_timezone', '', $settings) ?>><?= _h('panel.set.timezone_server', ['zone' => Clock::serverZone()]) ?></option>
				<?php
				$zones = [];
				foreach (DateTimeZone::listIdentifiers() as $zone) {
					$zones[explode('/', $zone)[0]][] = $zone;
				}
				foreach ($zones as $region => $names): ?>
					<optgroup label="<?= $region ?>">
						<?php foreach ($names as $zone): ?>
							<option <?= SettingsForm::option('app_timezone', $zone, $settings) ?>><?= str_replace('_', ' ', $zone) ?></option>
						<?php endforeach; ?>
					</optgroup>
				<?php endforeach; ?>
			</select>
			<small><?= _h('panel.set.timezone_hint', ['now' => Clock::moment(time())]) ?></small>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-triangle-exclamation"></i> <?= _h('panel.set.maintenance') ?></h2>
		<div class="form-group">
			<label class="form-check" style="padding: 12px 14px; border: 1px solid var(--border); border-radius: 8px; background: var(--bg-secondary); cursor: pointer; display: flex; align-items: center;">
				<input <?= SettingsForm::switchField('maintenance_mode', $settings) ?> style="width: 18px; height: 18px; accent-color: var(--accent);">
				<div style="margin-left: 12px; display: flex; flex-direction: column;">
					<span style="font-weight: 500; font-size: 0.95rem; color: var(--text);"><?= _h('panel.set.maintenance_on') ?></span>
					<small style="margin: 2px 0 0 0; font-size: 0.85rem; color: var(--text-muted);"><?= _h('panel.set.maintenance_hint') ?></small>
				</div>
			</label>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.maintenance_msg') ?></label>
			<input type="text" <?= SettingsForm::textField('maintenance_message', $settings) ?> placeholder="<?= _h('panel.set.maintenance_msg_ph') ?>">
			<small><?= _h('panel.set.maintenance_msg_hint') ?></small>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-scroll"></i> <?= _h('panel.set.logs') ?></h2>
		<div class="form-group">
			<label><?= _h('panel.set.audit_retention') ?></label>
			<input <?= SettingsForm::numberField('audit_retention_days', $settings) ?>>
			<small><?= _h('panel.set.audit_retention_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.report_retention') ?></label>
			<input <?= SettingsForm::numberField('report_retention_months', $settings) ?>>
			<small><?= _h('panel.set.report_retention_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.traffic_detail') ?></label>
			<input <?= SettingsForm::numberField('traffic_detail_days', $settings) ?>>
			<small><?= _h('panel.set.traffic_detail_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.traffic_daily') ?></label>
			<input <?= SettingsForm::numberField('traffic_daily_days', $settings) ?>>
			<small><?= _h('panel.set.traffic_daily_hint') ?></small>
		</div>
	</div>
