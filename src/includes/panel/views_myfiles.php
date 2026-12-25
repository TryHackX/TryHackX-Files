<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$limitState = StorageEnforcer::enforce(
		(int) $currentUser['id'],
		time() - (int) Database::getSetting('cron_last_attempt', 0) > 7200
	);
	if ($limitState['deleted'] > 0) {
		$userStats = Database::getUserStats((int) $currentUser['id']);
	}
	$limitStatus = StorageEnforcer::status((int) $currentUser['id']);
	if ($limitState['deleted'] > 0): ?>
		<div class="limit-warning" id="limitRemoved">
			<div class="limit-warning-icon"><i class="fa-solid fa-trash"></i></div>
			<div><?= _h('panel.my.over_limit_removed', [
				'n' => $limitState['deleted'],
				'size' => formatSize($limitState['freed']),
			]) ?></div>
		</div>
	<?php endif;
	if ($limitStatus['over']):
		?>
		<div class="limit-warning">
			<div class="limit-warning-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
			<div>
				<strong><?= _h('panel.my.over_limit_title') ?></strong>
				<ul>
					<?php if ($limitStatus['overBy'] > 0): ?>
						<li><?= __('panel.my.over_quota', [
							'used' => formatSize($limitStatus['used']),
							'quota' => formatSize($limitStatus['quota']),
							'over' => formatSize($limitStatus['overBy']),
						]) ?></li>
					<?php endif; ?>
					<?php if ($limitStatus['oversize']): ?>
						<li><?= __('panel.my.over_filesize', [
							'n' => count($limitStatus['oversize']),
							'max' => formatSize($limitStatus['maxFile']),
						]) ?></li>
					<?php endif; ?>
				</ul>
				<p>
					<?php if (!StorageEnforcer::enabled()): ?>
						<?= _h('panel.my.over_limit_off') ?>
					<?php elseif ($limitStatus['deadline']): ?>
						<?= __('panel.my.over_limit_deadline', ['date' => Clock::date($limitStatus['deadline'])]) ?>
					<?php else: ?>
						<?= _h('panel.my.over_limit_soon') ?>
					<?php endif; ?>
				</p>
			</div>
		</div>
	<?php endif; ?>

	<div class="stats">
		<div class="stat"><strong id="myTotalFiles"><?= (int) $userStats['files_count'] ?></strong><p><?= _h('panel.my.total_files') ?></p></div>
		<div class="stat"><strong id="myTotalSize"><?= formatSize((int) $userStats['total_size']) ?></strong><p><?= _h('panel.my.total_size') ?></p></div>
		<div class="stat"><strong id="myTotalDownloads"><?= (int) $userStats['total_downloads'] ?></strong><p><?= _h('panel.my.total_downloads') ?></p></div>
	</div>

	<?php
	$quotaBytes = (int) $limitStatus['quota'];
	$usedBytes = (int) $limitStatus['used'];
	if ($quotaBytes > 0):
		$pct = min(100, ($usedBytes / $quotaBytes) * 100);
		$level = $pct >= 100 ? 'is-full' : ($pct >= 85 ? 'is-high' : ($pct >= 60 ? 'is-warm' : ''));
		?>
		<div class="quota-bar <?= $level ?>">
			<div class="quota-bar-head">
				<span class="quota-bar-label"><i class="fa-solid fa-hard-drive"></i> <?= _h('panel.my.quota_title') ?></span>
				<span class="quota-bar-value">
					<strong><?= formatSize($usedBytes) ?></strong>
					<span class="quota-bar-of">/ <?= formatSize($quotaBytes) ?></span>
					<span class="quota-bar-pct"><?= number_format($pct, $pct < 10 ? 1 : 0, ',', ' ') ?>%</span>
				</span>
			</div>
			<div class="quota-bar-track" role="progressbar" aria-valuenow="<?= (int) round($pct) ?>"
				aria-valuemin="0" aria-valuemax="100"
				aria-label="<?= _h('panel.my.quota_title') ?>">
				<i style="width: <?= number_format($pct, 2, '.', '') ?>%"></i>
			</div>
			<small class="quota-bar-foot">
				<?php if ($usedBytes >= $quotaBytes): ?>
					<?= _h('panel.my.quota_full') ?>
				<?php else: ?>
					<?= __('panel.my.quota_left', ['left' => formatSize($quotaBytes - $usedBytes)]) ?>
				<?php endif; ?>
			</small>
		</div>
	<?php endif; ?>

	<?php
	$pMyFilters = Permissions::has('myfiles.filters') || Permissions::has('myfiles.coll_filters');
	$pMyColl = Permissions::has('myfiles.collections');
	$pMyCollCreate = $pMyColl && Permissions::has('myfiles.coll_create');
	$pMyCollDelete = $pMyColl && Permissions::has('myfiles.coll_delete');
	?>
	<div class="filters">
		<input type="text" class="search" id="mySearch" placeholder="<?= _h('panel.my.search_ph') ?>" aria-label="<?= _h('panel.my.search_ph') ?>">
		<button class="btn" data-fh-click="loadMyFiles()"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
		<?php ?>
		<?php if ($pMyFilters): ?>
			<button type="button" class="btn" id="myFiltersBtn" data-fh-click="openMyFiltersModal()">
				<i class="fa-solid fa-filter"></i> <?= _h('panel.flt.button') ?>
				<span class="filter-count" id="myFilterCount" style="display:none;">0</span>
			</button>
			<button type="button" class="btn btn-clear-filters" id="myClearFiltersBtn" data-fh-click="clearAllMyFilters()"
				title="<?= _h('panel.flt.clear_all') ?>" style="display:none;">
				<i class="fa-solid fa-xmark"></i>
			</button>
		<?php endif; ?>
		<?php ?>
		<?php ?>
		<div class="selection-bar">
		<?= $selectionButton('pickAllMyFiles', '', 'fa-list-check', 'panel.pick.all') ?>
		<?= $pMyCollCreate ? $selectionButton('createCollectionBtn', 'btn-primary', 'fa-box-archive', 'panel.my.create_collection', 'openCreateCollection()') : '' ?>
		<?php ?>
		<?= $selectionButton('myFilesOptionsBtn', '', 'fa-gear', 'panel.bo.button', 'openBulkOptions(true)') ?>
		<?= $selectionButton('deleteMyFilesBtn', 'btn-danger', 'fa-trash', 'panel.files.delete_selected', 'bulkDeleteMyFiles()') ?>
		</div>
	</div>

	<?php if ($pMyFilters): ?>
		<div class="active-filters" id="myActiveFilters" style="display:none;"></div>
	<?php endif; ?>

	<?php ?>
	<div id="myFilesBlock">
	<div class="table-wrap">
		<table class="my-files-table">
			<thead>
				<tr>
					<?php ?>
					<th class="col-check col-select"><input type="checkbox" id="myFilesSelectAll" title="<?= _h('panel.files.select_all') ?>"></th>
					<th class="col-primary" data-sort="name" data-fh-click="sortMyFiles('name', event)"><?= _h('panel.dash.files') ?><span class="sort-icon"></span></th>
					<th data-sort="size" data-fh-click="sortMyFiles('size', event)"><?= _h('common.size') ?><span class="sort-icon"></span></th>
					<th class="col-date" data-sort="uploadedAt" data-fh-click="sortMyFiles('uploadedAt', event)"><?= _h('common.date') ?><span class="sort-icon"></span></th>
					<th class="col-downloads" data-sort="downloads" data-fh-click="sortMyFiles('downloads', event)"><?= _h('common.downloads') ?><span class="sort-icon"></span></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="myFilesBody"><tr><td colspan="6" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="myFilesPagination"></div>
	</div>
	</div>

	<div id="myCollectionsBlock"<?= $pMyColl ? '' : ' style="display:none;"' ?>>
	<div class="section-head" style="margin-top:28px;">
		<h2 style="margin:0;"><i class="fa-solid fa-box-archive"></i> <?= _h('panel.coll.title') ?></h2>
		<?php ?>
		<div class="section-head-actions">
			<button class="btn" data-fh-click="loadCollections()"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
			<?php if ($pMyCollDelete): ?>
				<div class="selection-bar">
					<?= $selectionButton('pickAllMyCollections', '', 'fa-list-check', 'panel.pick.all') ?>
					<?= $selectionButton('deleteMyCollectionsBtn', 'btn-danger', 'fa-trash', 'panel.files.delete_selected', 'bulkDeleteMyCollections()') ?>
				</div>
			<?php endif; ?>
		</div>
	</div>
	<div class="table-wrap">
		<table class="collections-table">
			<thead>
				<tr>
					<?php if ($pMyCollDelete): ?>
						<th class="col-check col-select"><input type="checkbox" id="myCollectionsSelectAll" title="<?= _h('panel.files.select_all') ?>"></th>
					<?php endif; ?>
					<th class="col-primary" data-sort="name" data-fh-click="sortMyCollections('name', event)"><?= _h('panel.coll.th_name') ?><span class="sort-icon"></span></th>
					<th data-sort="fileCount" data-fh-click="sortMyCollections('fileCount', event)"><?= _h('panel.coll.th_files') ?><span class="sort-icon"></span></th>
					<th data-sort="totalSize" data-fh-click="sortMyCollections('totalSize', event)"><?= _h('common.size') ?><span class="sort-icon"></span></th>
					<th class="col-downloads" data-sort="downloads" data-fh-click="sortMyCollections('downloads', event)"><?= _h('common.downloads') ?><span class="sort-icon"></span></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="collectionsBody"><tr><td colspan="<?= $pMyCollDelete ? 6 : 5 ?>" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="collectionsPagination"></div>
	</div>
	</div>

	<div class="section-head" style="margin-top:28px;">
		<h2 style="margin:0;"><i class="fa-solid fa-key"></i> <?= _h('panel.apikey.title') ?></h2>
		<button class="btn btn-primary" data-fh-click="openCreateApiKey()"><i class="fa-solid fa-plus"></i> <?= _h('panel.apikey.new') ?></button>
	</div>
	<p style="color:var(--text-muted); margin:-6px 0 12px;">
		<?= __('panel.apikey.intro') ?>
	</p>
	<div class="table-wrap">
		<table>
			<thead>
				<tr>
					<th class="col-primary"><?= _h('panel.apikey.th_label') ?></th>
					<th><?= _h('panel.apikey.th_key') ?></th>
					<th class="col-date"><?= _h('panel.apikey.th_created') ?></th>
					<th class="col-date"><?= _h('panel.apikey.th_last_used') ?></th>
					<th><?= _h('panel.apikey.th_rights') ?></th>
					<th class="col-date"><?= _h('panel.apikey.th_until') ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="apiKeysBody"><tr><td colspan="7" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
	</div>

	<div class="section-head" style="margin-top:28px;">
		<h2 style="margin:0;"><i class="fa-solid fa-bell"></i> <?= _h('panel.wh.title') ?></h2>
		<button class="btn btn-primary" data-fh-click="openCreateWebhook()"><i class="fa-solid fa-plus"></i> <?= _h('panel.wh.new') ?></button>
	</div>
	<p style="color:var(--text-muted); margin:-6px 0 12px;">
		<?= __('panel.wh.intro') ?>
	</p>
	<div class="table-wrap">
		<table>
			<thead>
				<tr>
					<th class="col-primary">URL</th>
					<th class="col-text"><?= _h('panel.wh.th_events') ?></th>
					<th class="col-date"><?= _h('panel.wh.th_last') ?></th>
					<th><?= _h('panel.wh.th_status') ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="webhooksBody"><tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
	</div>
