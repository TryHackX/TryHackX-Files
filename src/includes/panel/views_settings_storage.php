<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$upDir = UPLOADS_DIR;
	$upLocked = defined('UPLOADS_PATH_LOCKED') && UPLOADS_PATH_LOCKED;
	$upExists = @is_dir($upDir);
	$upWritable = $upExists && @is_writable($upDir);
	$upReadable = $upExists && @is_readable($upDir);
	$probe = null;
	if ($upWritable) {
		$probeFile = rtrim($upDir, '/\\') . '/.perm-check-' . bin2hex(random_bytes(4));
		$probe = @file_put_contents($probeFile, 'x') !== false;
		if ($probe) {
			@unlink($probeFile);
		}
	}
	$housekeeping = Housekeeping::status(Database::getInstance());
	$storageReport = AdminWarnings::storageReport();
	$keepsCopies = (int) ($settings['file_quarantine_days'] ?? 0);
	$sizeField = static function (string $name, string $text) use ($settings): void {
		[, $default, $min, , , $unitName] = StorageSettings::fields()[$name];
		$value = (int) ($settings[$name] ?? $default);
		$unit = 'MB';
		foreach (['TB' => 1048576, 'GB' => 1024] as $candidate => $size) {
			if ($value >= $size && $value % $size === 0) {
				$unit = $candidate;
				$value = intdiv($value, $size);
				break;
			}
		}
		?>
		<div class="form-group">
			<label><?= _h('panel.set.' . $text) ?></label>
			<div style="display: flex; gap: 8px;">
				<input type="number" name="<?= $name ?>" value="<?= $value ?>" min="<?= $min ?>" step="0.1" required style="flex:1">
				<select name="<?= $unitName ?>" class="input" style="width: 80px;" aria-label="<?= _h('common.unit_of', ['field' => __('panel.set.' . $text)]) ?>">
					<?php foreach (['MB' => 'MiB', 'GB' => 'GiB', 'TB' => 'TiB'] as $option => $label): ?>
						<option value="<?= $option ?>" <?= $unit === $option ? 'selected' : '' ?>><?= $label ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<small><?= _h('panel.set.' . $text . '_hint') ?></small>
		</div>
		<?php
	};
	$serverProblem = UploadServer::storageProblem();
	$upFree = $upExists ? @disk_free_space($upDir) : false;
	$upTotal = $upExists ? @disk_total_space($upDir) : false;
	$okIcon = '<span class="badge badge-success"><i class="fa-solid fa-check"></i> ' . _h('panel.set.path_ok') . '</span>';
	$badIcon = '<span class="badge badge-danger"><i class="fa-solid fa-xmark"></i> ' . _h('panel.set.path_bad') . '</span>';
	?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-folder-tree"></i> <?= _h('panel.set.uploads_location') ?></h2>
		<div class="form-group">
			<label><?= _h('panel.set.uploads_path') ?></label>
			<input type="text" name="uploads_path" value="<?= htmlspecialchars((string) ($settings['uploads_path'] ?? $upDir)) ?>"
				placeholder="<?= htmlspecialchars(PROJECT_ROOT . '/uploads') ?>" <?= $upLocked ? 'readonly' : '' ?>>
			<small>
				<?= _h('panel.set.uploads_path_hint') ?>
				<?php if ($upLocked): ?>
					<br><strong><i class="fa-solid fa-lock"></i> <?= _h('panel.set.uploads_path_locked') ?></strong>
				<?php endif; ?>
			</small>
		</div>

		<div class="table-wrap" style="margin-top:14px;">
			<table>
				<thead>
					<tr>
						<th><?= _h('panel.set.path_check') ?></th>
						<th><?= _h('panel.set.path_status') ?></th>
					</tr>
				</thead>
				<tbody>
					<tr><td><?= _h('panel.set.chk_exists') ?></td><td><?= $upExists ? $okIcon : $badIcon ?></td></tr>
					<tr><td><?= _h('panel.set.chk_readable') ?></td><td><?= $upReadable ? $okIcon : $badIcon ?></td></tr>
					<tr><td><?= _h('panel.set.chk_writable') ?></td><td><?= $upWritable ? $okIcon : $badIcon ?></td></tr>
					<tr><td><?= _h('panel.set.chk_create') ?></td><td><?= $probe ? $okIcon : $badIcon ?></td></tr>
					<tr>
						<td><?= _h('panel.set.chk_server') ?></td>
						<td>
							<?= $serverProblem === '' ? $okIcon : $badIcon ?>
							<?php if ($serverProblem !== ''): ?>
								<small style="display:block;margin-top:4px;"><?= htmlspecialchars($serverProblem) ?></small>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<td><?= _h('panel.set.chk_free') ?></td>
						<td>
							<?php if ($upFree !== false): ?>
								<strong><?= formatSize((int) $upFree) ?></strong>
								<?php if ($upTotal) : ?>
									<span style="color:var(--text-muted)"> / <?= formatSize((int) $upTotal) ?></span>
								<?php endif; ?>
							<?php else: ?>
								<?= $badIcon ?>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<?php if ($storageReport['checked_at'] > 0): ?>
			<p style="margin:14px 0 0;">
				<i class="fa-solid fa-<?= $storageReport['orphan_count'] + $storageReport['missing_count'] > 0 ? 'triangle-exclamation' : 'circle-check' ?>"></i>
				<?= _h('panel.set.storage_report', [
					'when' => AdminWarnings::date($storageReport['checked_at']),
					'missing' => $storageReport['missing_count'],
					'orphans' => $storageReport['orphan_count'],
					'size' => formatSize($storageReport['orphan_bytes']),
				]) ?>
			</p>
			<?php foreach (['missing', 'orphans'] as $kind): ?>
				<?php if ($storageReport[$kind] !== []): ?>
					<small style="display:block;margin-top:6px;">
						<?= _h('panel.set.storage_' . $kind) ?>
						<code><?= htmlspecialchars(implode(', ', $storageReport[$kind])) ?></code>
					</small>
				<?php endif; ?>
			<?php endforeach; ?>
		<?php endif; ?>
		<small style="display:block;margin-top:10px;"><?= __('panel.set.uploads_path_docs') ?></small>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-hard-drive"></i> <?= _h('panel.set.storage_title') ?></h2>
		<div class="form-row">
			<?php $sizeField('min_free_disk_mb', 'disk_reserve'); ?>
			<?php $sizeField('max_upload_folder_mb', 'folder_limit'); ?>
		</div>
		<div class="form-row">
			<?php $sizeField('guest_daily_upload_mb', 'guest_daily'); ?>
			<div class="form-group">
				<label><?= _h('panel.set.thumb_size') ?></label>
				<input <?= SettingsForm::numberField('thumbnail_max_px', $settings) ?>>
				<small><?= _h('panel.set.thumb_size_hint') ?></small>
			</div>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-trash"></i> <?= _h('panel.set.removal') ?></h2>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.autodelete') ?></label>
				<input <?= SettingsForm::numberField('auto_delete_days', $settings) ?>>
				<small><?= _h('panel.set.autodelete_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.storage_grace') ?></label>
				<input <?= SettingsForm::numberField('storage_grace_days', $settings) ?>>
				<small><?= _h('panel.set.storage_grace_hint') ?></small>
			</div>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('storage_enforce', $settings) ?>>
				<span><?= _h('panel.set.storage_enforce') ?></span>
			</label>
			<small><?= _h('panel.set.storage_enforce_hint') ?></small>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('storage_enforce_file_size', $settings) ?>>
				<span><?= _h('panel.set.storage_enforce_files') ?></span>
			</label>
			<small><?= _h('panel.set.storage_enforce_files_hint') ?></small>
		</div>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.quarantine_days') ?></label>
				<input <?= SettingsForm::numberField('file_quarantine_days', $settings) ?>>
				<small><?= _h('panel.set.quarantine_days_hint') ?></small>
			</div>
			<?php $sizeField('file_quarantine_max_mb', 'quarantine_max'); ?>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('trash_for_users', $settings) ?>>
				<span><?= _h('panel.set.trash_users') ?></span>
			</label>
			<small><?= _h('panel.set.trash_users_hint') ?></small>
		</div>
		<?php if ($keepsCopies > 0 && $housekeeping['overdue']): ?>
			<div class="alert alert-error">
				<i class="fa-solid fa-triangle-exclamation"></i>
				<?= _h('panel.set.quarantine_needs_cleanup', ['n' => $housekeeping['waiting']]) ?>
			</div>
		<?php endif; ?>
		<p class="prem-csp-note">
			<i class="fa-solid fa-circle-info"></i>
			<span><?= _h('panel.set.removal_by_hand') ?> <a href="?tab=files"><?= _h('panel.nav.files') ?></a></span>
		</p>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-ban"></i> <?= _h('panel.set.restrictions') ?></h2>
		<div class="form-group">
			<label><?= _h('panel.set.blocked_ext') ?></label>
			<textarea name="blocked_extensions" class="input" rows="3" style="font-family: monospace;" placeholder="exe, php, ..."><?= htmlspecialchars($settings['blocked_extensions'] ?? '') ?></textarea>
			<small><?= __('panel.set.blocked_ext_hint') ?></small>
		</div>
		<?php $sizeField('system_max_file_size_mb', 'system_max'); ?>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-cloud-arrow-up"></i> <?= _h('panel.set.upload_parts_title') ?></h2>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.upload_resume') ?></label>
				<input <?= SettingsForm::numberField('upload_resume_hours', $settings) ?>>
				<small><?= _h('panel.set.upload_resume_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.upload_part') ?></label>
				<input <?= SettingsForm::numberField('upload_part_mb', $settings) ?>>
				<small><?= _h('panel.set.upload_part_hint') ?></small>
			</div>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-rotate-right"></i> <?= _h('panel.set.resume_title') ?></h2>
		<div class="form-row">
			<div class="form-group">
				<label><?= _h('panel.set.resume_hours') ?></label>
				<input <?= SettingsForm::numberField('download_resume_hours', $settings) ?>>
				<small><?= _h('panel.set.resume_hours_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.finish_minutes') ?></label>
				<input <?= SettingsForm::numberField('download_finish_minutes', $settings) ?>>
				<small><?= _h('panel.set.finish_minutes_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.set.embed_cache') ?></label>
				<input <?= SettingsForm::numberField('embed_cache_minutes', $settings) ?>>
				<small><?= _h('panel.set.embed_cache_hint') ?></small>
			</div>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('previews_by_server', $settings) ?>>
				<span><?= _h('panel.set.previews_by_server') ?></span>
			</label>
			<small><?= _h('panel.set.previews_by_server_hint') ?></small>
		</div>
	</div>
	<div class="settings-section">
		<h2><i class="fa-solid fa-box-archive"></i> <?= _h('panel.set.collections_title') ?></h2>
		<?php ?>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('collection_counts_file_downloads', $settings) ?>>
				<span><?= _h('panel.set.coll_counts') ?></span>
			</label>
			<small><?= _h('panel.set.coll_counts_hint') ?></small>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input <?= SettingsForm::switchField('collection_upload_exempt', $settings) ?>>
				<span><?= _h('panel.set.coll_exempt') ?></span>
			</label>
			<small><?= _h('panel.set.coll_exempt_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.set.coll_protected_policy') ?></label>
			<select name="collection_protected_file_policy" class="input">
				<?= SettingsForm::options('collection_protected_file_policy', $settings) ?>
			</select>
			<small><?= _h('panel.set.coll_protected_policy_hint') ?></small>
		</div>
	</div>

	<?php ?>
