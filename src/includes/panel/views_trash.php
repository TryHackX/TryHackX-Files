<?php

if (!defined('APP_ROOT')) {
	exit;
}
$trashAll = $tab === 'moderate';
$trashDays = FileQuarantine::retentionDays();
$trashNow = FileQuarantine::trash($trashAll ? null : (int) $currentUser['id'], '', 1, 1);
$trashFree = $trashAll ? @disk_free_space(UPLOADS_DIR) : false;
?>
	<?php if ($trashAll && $trashDays === 0): ?>
		<div class="alert alert-warning">
			<i class="fa-solid fa-triangle-exclamation"></i>
			<span><?= _h('panel.trash.off') ?> <a href="?tab=settings&amp;stab=storage"><?= _h('panel.nav.settings') ?></a></span>
		</div>
	<?php endif; ?>
	<div class="stats">
		<div class="stat"><strong id="trashCount"><?= $trashNow['total'] ?></strong><p><?= _h('panel.trash.count') ?></p></div>
		<div class="stat"><strong id="trashSize"><?= formatSize($trashNow['bytes']) ?></strong><p><?= _h('panel.trash.size') ?></p></div>
		<?php if ($trashFree !== false): ?>
			<div class="stat"><strong><?= formatSize((int) $trashFree) ?></strong><p><?= _h('panel.trash.free') ?></p></div>
		<?php endif; ?>
	</div>
	<?php if ($trashDays > 0): ?>
		<p class="field-help"><?= _h($trashAll ? 'panel.trash.intro_all' : 'panel.trash.intro', ['n' => $trashDays]) ?></p>
	<?php endif; ?>

	<div class="filters">
		<input type="text" class="search" id="trashSearch" placeholder="<?= _h($trashAll ? 'panel.trash.search_all' : 'panel.my.search_ph') ?>" aria-label="<?= _h($trashAll ? 'panel.trash.search_all' : 'panel.my.search_ph') ?>">
		<button class="btn" data-fh-click="loadTrash()"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
		<div class="selection-bar">
			<?= $selectionButton('pickAllTrash', '', 'fa-list-check', 'panel.pick.all') ?>
			<?= $selectionButton('restoreTrashBtn', 'btn-primary', 'fa-rotate-left', 'panel.trash.restore', 'bulkRestoreTrash()') ?>
			<?= $selectionButton('purgeTrashBtn', 'btn-danger', 'fa-trash', 'panel.trash.purge', 'bulkPurgeTrash()') ?>
		</div>
	</div>

	<div class="table-wrap">
		<table class="files-table">
			<thead>
				<tr>
					<th class="col-check col-select"><input type="checkbox" id="trashSelectAll" title="<?= _h('panel.files.select_all') ?>"></th>
					<th class="col-primary"><?= _h('panel.dash.files') ?></th>
					<?php if ($trashAll): ?><th class="col-text"><?= _h('panel.trash.th_owner') ?></th><?php endif; ?>
					<th><?= _h('common.size') ?></th>
					<th class="col-date"><?= _h('panel.trash.th_deleted') ?></th>
					<th class="col-date"><?= _h('panel.trash.th_until') ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="trashBody"><tr><td colspan="<?= $trashAll ? 7 : 6 ?>" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="trashPagination"></div>
	</div>
