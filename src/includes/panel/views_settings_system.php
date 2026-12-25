<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$sysUsers = 0;
	try {
		$sysUsers = (int) Database::getInstance()->query('SELECT COUNT(*) FROM `' . Database::table('users') . '`')->fetchColumn();
	} catch (Throwable $e) {
	}
	$sysMaintenance = (($settings['maintenance_mode'] ?? '0') === '1');
	$sysRetention = (int) ($settings['audit_retention_days'] ?? 30);
	?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-chart-simple"></i> <?= _h('panel.set.overview') ?></h2>
		<div class="stats">
			<div class="stat"><strong><?= number_format($sysUsers) ?></strong><p><?= _h('panel.set.stat_users') ?></p></div>
			<div class="stat"><strong><?= number_format((int) ($stats['total_files'] ?? 0)) ?></strong><p><?= _h('panel.set.stat_files') ?></p></div>
			<div class="stat"><strong><?= formatSize($stats['total_size'] ?? 0) ?></strong><p><?= _h('panel.set.stat_storage') ?></p></div>
			<div class="stat"><strong><?= number_format((int) ($stats['total_downloads'] ?? 0)) ?></strong><p><?= _h('panel.set.stat_downloads') ?></p></div>
		</div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-circle-info"></i> <?= _h('panel.set.sysinfo') ?></h2>
		<div class="sysinfo-box">
			<p>
				<strong><?= _h('panel.set.version') ?>:</strong> <?= APP_VERSION ?><br>
				<strong><?= _h('panel.set.php_version') ?>:</strong> <?= phpversion() ?><br>
				<strong><?= _h('panel.set.server') ?>:</strong> <?= htmlspecialchars($_SERVER['SERVER_SOFTWARE'] ?? __('panel.set.unknown')) ?><br>
				<strong><?= _h('panel.set.db_host') ?>:</strong> <?= htmlspecialchars(DB_HOST) ?><br>
				<strong><?= _h('panel.set.uploads_path') ?>:</strong> <?= htmlspecialchars(UPLOADS_DIR) ?><br>
				<strong><?= _h('panel.set.maintenance') ?>:</strong>
				<?php if ($sysMaintenance): ?>
					<span class="badge badge-danger"><?= _h('panel.set.maint_on') ?></span>
				<?php else: ?>
					<span class="badge badge-success"><?= _h('panel.set.maint_off') ?></span>
				<?php endif; ?><br>
				<strong><?= _h('panel.audit.title') ?>:</strong>
				<?= $sysRetention > 0 ? htmlspecialchars(Lang::days($sysRetention)) : _h('panel.set.audit_retention_off') ?>
			</p>
		</div>
	</div>

	<?php
	$cronState = Housekeeping::status(Database::getInstance());
	$cronLast = $cronState['last_run'];
	?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-clock-rotate-left"></i> <?= _h('panel.set.cron_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 14px;"><?= __('panel.set.cron_intro') ?></p>
		<form method="POST" data-settings-form>
			<input type="hidden" name="_csrf" value="<?= $csrf ?>">
			<input type="hidden" name="action" value="save_cron">
			<div class="form-group">
				<label class="form-check">
					<input <?= SettingsForm::switchField('cron_enabled', $settings) ?>>
					<span><?= _h('panel.set.cron_enabled') ?></span>
				</label>
				<small><?= _h('panel.set.cron_enabled_hint') ?></small>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.set.cron_interval') ?></label>
					<input <?= SettingsForm::numberField('cron_interval', $settings) ?>>
					<small><?= _h('panel.set.cron_interval_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.cron_php') ?></label>
					<input type="text" <?= SettingsForm::textField('cron_php_binary', $settings) ?> placeholder="<?= htmlspecialchars(PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY) . '\\php.exe' : PHP_BINDIR . '/php') ?>">
					<small><?= __('panel.set.cron_php_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.set.health_alert') ?></label>
					<input <?= SettingsForm::numberField('health_alert_minutes', $settings) ?>>
					<small><?= _h('panel.set.health_alert_hint') ?></small>
				</div>
			</div>
			<?= $saveBar() ?>
		</form>
		<p style="color: var(--text-muted); font-size: 0.9rem; margin: 14px 0 0;">
			<i class="fa-solid fa-<?= $cronLast ? 'circle-check' : 'circle-info' ?>"></i>
			<?= $cronLast
				? __('panel.set.cron_last', ['when' => AdminWarnings::date($cronLast)])
				: _h('panel.set.cron_never') ?>
		</p>
		<?php if ($cronState['error'] !== ''): ?>
			<div class="alert alert-error" style="margin: 14px 0 0;">
				<i class="fa-solid fa-triangle-exclamation"></i>
				<?= _h('panel.warn.cleanup_failed', [
					'when' => AdminWarnings::date($cronState['last_attempt']),
					'error' => $cronState['error'],
				]) ?>
			</div>
		<?php endif; ?>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-list"></i> <?= _h('panel.hist.title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 14px;"><?= _h('panel.hist.intro', ['n' => SettingsHistory::KEPT]) ?></p>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-date"><?= _h('panel.audit.th_when') ?></th>
						<th class="col-primary"><?= _h('panel.hist.th_where') ?></th>
						<th class="col-text"><?= _h('panel.hist.th_changes') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="settingsHistoryBody"><tr><td colspan="4" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
			<div class="pagination" id="settingsHistoryPagination"></div>
		</div>
	</div>

	<div class="settings-section">
		<p style="color: var(--text-muted); font-size: 0.9rem; margin: 0;">
			<i class="fa-solid fa-circle-info"></i>
			<?= __('panel.set.pw_moved', ['tab' => '<strong>' . _h('panel.nav.account') . '</strong>']) ?>
		</p>
	</div>
