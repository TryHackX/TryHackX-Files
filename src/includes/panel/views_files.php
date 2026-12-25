<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$pCanSearch  = Permissions::has('files.search_all');
	$pCanSort    = Permissions::has('files.sort_all');
	$pCanCollect = Permissions::has('files.collection_all');
	$pSeeOwner   = Permissions::has('files.see_owner');
	$pSeeIp      = Permissions::has('files.see_ip');
	$pFilters    = Permissions::has('files.advanced_filters');
	$colspan     = 5 + ($pSeeOwner ? 1 : 0) + ($pSeeIp ? 1 : 0) + ($isAdmin || $pCanCollect ? 1 : 0);
	$sortAttr    = fn(string $col) => $pCanSort ? ' data-sort="' . $col . '" data-fh-click="sortBy(\'' . $col . '\', event)"' : '';
	$sortIcon    = $pCanSort ? '<span class="sort-icon"></span>' : '';
	$collSort    = fn(string $col) => ' data-sort="' . $col . '" data-fh-click="sortAdminCollections(\'' . $col . '\', event)"';
	?>
	<?php if ($isAdmin): ?>
		<div class="stats">
			<div class="stat"><strong><?= $stats['total_files'] ?? 0 ?></strong><p><?= _h('panel.dash.files') ?></p></div>
			<div class="stat"><strong><?= formatSize($stats['total_size'] ?? 0) ?></strong><p><?= _h('panel.files.total_size') ?></p></div>
			<div class="stat"><strong><?= $stats['total_downloads'] ?? 0 ?></strong><p><?= _h('common.downloads') ?></p></div>
		</div>
	<?php endif; ?>

	<div class="filters">
		<?php ?>
		<?php if ($pCanSearch): ?>
			<input type="text" class="search" id="search" placeholder="<?= _h('panel.files.search_ph') ?>" aria-label="<?= _h('panel.files.search_ph') ?>">
		<?php endif; ?>
		<button class="btn" data-fh-click="reloadScopedList()"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
		<?php if ($pFilters): ?>
			<button type="button" class="btn" data-fh-click="openFiltersModal()">
				<i class="fa-solid fa-filter"></i> <?= _h('panel.flt.button') ?>
				<span class="filter-count" id="filterCount" style="display:none;">0</span>
			</button>
			<button type="button" class="btn btn-clear-filters" id="clearFiltersBtn" data-fh-click="clearAllFilters()"
				title="<?= _h('panel.flt.clear_all') ?>" style="display:none;">
				<i class="fa-solid fa-xmark"></i>
			</button>
		<?php endif; ?>
		<?php if ($isAdmin): ?>
			<button type="button" class="btn" data-scope-only="files" data-fh-click="confirmCleanup()"><i class="fa-solid fa-trash"></i> <?= _h('panel.files.cleanup') ?></button>
		<?php endif; ?>
		<?php ?>
		<div class="selection-bar">
		<?= $isAdmin ? $selectionButton('pickAllFiles', '', 'fa-list-check', 'panel.pick.all') : '' ?>
		<?= $pCanCollect ? $selectionButton('bulkCollectionBtn', 'btn-primary', 'fa-box-archive', 'panel.my.create_collection', 'openCollectionFromAll()') : '' ?>
		<?= $isAdmin ? $selectionButton('bulkOptionsBtn', '', 'fa-gear', 'panel.bo.button', 'openBulkOptions(false)') : '' ?>
		<?= $isAdmin ? $selectionButton('bulkDeleteBtn', 'btn-danger', 'fa-trash', 'panel.files.delete_selected', 'bulkDeleteFiles()') : '' ?>
		</div>
	</div>

	<?php if ($pFilters): ?>
		<div class="active-filters" id="activeFilters" style="display:none;"></div>
	<?php endif; ?>

	<div id="filesBlock">
	<div class="table-wrap">
		<table class="files-table">
			<thead>
				<tr>
					<?php if ($isAdmin || $pCanCollect): ?>
						<th class="col-select"><input type="checkbox" id="selectAllFiles" title="<?= _h('panel.files.select_all') ?>"></th>
					<?php endif; ?>
					<th class="col-primary"<?= $sortAttr('name') ?>><?= _h('panel.dash.files') ?><?= $sortIcon ?></th>
					<?php if ($pSeeOwner): ?>
						<th class="col-text"<?= $sortAttr('owner') ?>><?= _h('panel.users.th_user') ?><?= $sortIcon ?></th>
					<?php endif; ?>
					<th<?= $sortAttr('size') ?>><?= _h('common.size') ?><?= $sortIcon ?></th>
					<th class="col-date"<?= $sortAttr('uploadedAt') ?>><?= _h('common.date') ?><?= $sortIcon ?></th>
					<?php if ($pSeeIp): ?>
						<th<?= $sortAttr('ip') ?>>IP<?= $sortIcon ?></th>
					<?php endif; ?>
					<th class="col-downloads"<?= $sortAttr('downloads') ?>><?= _h('common.downloads') ?><?= $sortIcon ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="filesBody"><tr><td colspan="<?= $colspan ?>" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="filesPagination"></div>
	</div>
	</div>

	<?php if (Permissions::has('collections.view_all')): ?>
		<?php $pCollDelete = Permissions::has('collections.delete_all'); ?>
		<div id="collectionsBlock" style="display:none;">
			<div class="section-head" style="margin-top:28px;">
				<h2 style="margin:0;"><i class="fa-solid fa-box-archive"></i> <?= _h('panel.coll.all_title') ?></h2>
				<?php ?>
				<?php ?>
				<div class="section-head-actions">
					<button class="btn" data-fh-click="loadAdminCollections(1)"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
					<?php if ($pCollDelete): ?>
						<div class="selection-bar">
							<?= $selectionButton('pickAllCollections', '', 'fa-list-check', 'panel.pick.all') ?>
							<?= $selectionButton('collBulkDeleteBtn', 'btn-danger', 'fa-trash', 'panel.files.delete_selected', 'bulkDeleteCollections()') ?>
						</div>
					<?php endif; ?>
				</div>
			</div>
			<div class="table-wrap">
				<table class="collections-table">
					<thead>
						<tr>
							<?php if ($pCollDelete): ?>
								<th class="col-select"><input type="checkbox" id="selectAllCollections" title="<?= _h('panel.files.select_all') ?>"></th>
							<?php endif; ?>
							<th class="col-primary"<?= $collSort('name') ?>><?= _h('panel.coll.th_name') ?><span class="sort-icon"></span></th>
							<?php if ($pSeeOwner): ?>
								<th class="col-text"<?= $collSort('owner') ?>><?= _h('panel.users.th_user') ?><span class="sort-icon"></span></th>
							<?php endif; ?>
							<th<?= $collSort('files') ?>><?= _h('panel.coll.th_files') ?><span class="sort-icon"></span></th>
							<th<?= $collSort('size') ?>><?= _h('common.size') ?><span class="sort-icon"></span></th>
							<th class="col-downloads"<?= $collSort('downloads') ?>><?= _h('common.downloads') ?><span class="sort-icon"></span></th>
							<th class="col-actions"><?= _h('common.actions') ?></th>
						</tr>
					</thead>
					<tbody id="adminCollectionsBody"><tr><td colspan="<?= 5 + ($pCollDelete ? 1 : 0) + ($pSeeOwner ? 1 : 0) ?>" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
				</table>
				<div class="pagination" id="adminCollectionsPagination"></div>
			</div>
		</div>
	<?php endif; ?>
