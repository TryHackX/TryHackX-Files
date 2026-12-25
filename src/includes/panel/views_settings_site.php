<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$siteNumber = static function (string $key) use ($settings): void {
		?>
		<div class="form-group">
			<label for="site_<?= $key ?>"><?= _h('site.' . $key) ?></label>
			<input id="site_<?= $key ?>" <?= SettingsForm::numberField($key, $settings) ?>>
			<small><?= _h('site.' . $key . '_hint') ?></small>
		</div>
		<?php
	};
	$siteSwitch = static function (string $key) use ($settings): void {
		?>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField($key, $settings) ?>>
				<span><?= _h('site.' . $key) ?></span>
			</label>
			<small><?= _h('site.' . $key . '_hint') ?></small>
		</div>
		<?php
	};
	?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-cloud-arrow-up"></i> <?= _h('panel.set.site_uploads') ?></h2>
		<?php
		$siteNumber('upload_parallel');
		$siteNumber('upload_batch');
		$siteNumber('recent_uploads_days');
		$siteSwitch('upload_keep_results');
		$siteSwitch('upload_options');
		$siteSwitch('upload_folders');
		?>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-inbox"></i> <?= _h('panel.nav.boxes') ?></h2>
		<p class="field-help"><?= _h('site.drop_box_intro') ?></p>
		<?php
		$siteNumber('drop_box_count');
		$siteNumber('drop_box_days');
		$siteNumber('drop_box_mb');
		?>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-palette"></i> <?= _h('panel.set.site_look') ?></h2>
		<div class="form-group">
			<label for="site_default_theme"><?= _h('site.default_theme') ?></label>
			<select id="site_default_theme" name="default_theme" class="input" style="max-width:280px;">
				<?php foreach (SiteOptions::choices('default_theme') as $value => $name): ?>
					<option value="<?= $value ?>"<?= ($settings['default_theme'] ?? 'auto') === $value ? ' selected' : '' ?>><?= _h($name) ?></option>
				<?php endforeach; ?>
			</select>
			<small><?= _h('site.default_theme_hint') ?></small>
		</div>
		<?php $siteSwitch('background_motion'); ?>
	</div>

	<div class="settings-section" id="iconSettings">
		<h2><i class="fa-solid fa-icons"></i> <?= _h('panel.icons.title') ?></h2>
		<p class="field-help"><?= _h('panel.icons.intro') ?></p>
		<?php foreach (['icon_pack', 'icon_style'] as $key): ?>
			<div class="form-group" id="<?= $key ?>_group">
				<label for="site_<?= $key ?>"><?= _h('site.' . $key) ?></label>
				<select id="site_<?= $key ?>" name="<?= $key ?>" class="input" style="max-width:360px;">
					<?php $chosen = (string) ($settings[$key] ?? ''); ?>
					<?php foreach (SiteOptions::choices($key) as $value => $name): ?>
						<option value="<?= htmlspecialchars((string) $value) ?>"<?= $chosen === (string) $value ? ' selected' : '' ?>><?= _h($name) ?></option>
					<?php endforeach; ?>
				</select>
				<small><?= _h('site.' . $key . '_hint') ?></small>
			</div>
		<?php endforeach; ?>
		<div id="icon_better_group"><?php $siteSwitch('icon_better'); ?></div>
		<iframe class="icon-preview" id="iconPreview" title="<?= _h('panel.icons.preview') ?>" tabindex="-1"></iframe>
		<div class="table-wrap" style="margin-top:18px;">
			<table>
				<thead>
					<tr>
						<th class="col-primary"><?= _h('panel.icons.th_package') ?></th>
						<th><?= _h('panel.icons.th_icons') ?></th>
						<th><?= _h('panel.icons.th_styles') ?></th>
						<th class="col-size"><?= _h('common.size') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="iconPacksBody"><tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
		<div class="section-head-actions is-centered" style="margin-top:18px;">
			<input type="file" id="iconPackFile" accept=".zip,application/zip" hidden>
			<button type="button" class="btn btn-primary" id="iconPackAdd" data-fh-click="chooseIconPack()"><i class="fa-solid fa-file-zipper" aria-hidden="true"></i> <?= _h('panel.icons.add') ?></button>
		</div>
		<div id="iconPackMessage" class="auth-message" style="margin-top:14px;"></div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-scale-balanced"></i> <?= _h('panel.pages.title') ?></h2>
		<p class="field-help"><?= _h('panel.pages.intro') ?></p>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-primary"><?= _h('panel.pages.th_page') ?></th>
						<th class="col-text"><?= _h('panel.pages.th_languages') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="sitePagesBody"><tr><td colspan="3" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
		<div class="form-group" style="margin-top:20px;">
			<label for="site_contact_email"><?= _h('site.contact_email') ?></label>
			<input type="email" id="site_contact_email" <?= SettingsForm::textField('contact_email', $settings) ?> placeholder="name@example.com">
			<small><?= _h('site.contact_email_hint') ?></small>
		</div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-link"></i> <?= _h('panel.set.site_links') ?></h2>
		<?php
		$siteSwitch('short_links');
		$siteSwitch('link_cards');
		$siteNumber('text_preview_kb');
		$siteSwitch('search_engines');
		?>
	</div>
