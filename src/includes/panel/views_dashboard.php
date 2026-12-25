<?php

if (!defined('APP_ROOT')) {
	exit;
}
$adminWarnings = AdminWarnings::all(Database::getInstance());
?>
	<?php if ($adminWarnings !== []): ?>
		<div class="limit-warning" id="adminWarnings">
			<div class="limit-warning-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
			<div>
				<strong><?= _h('panel.warn.title') ?></strong>
				<ul>
					<?php foreach ($adminWarnings as $warning): ?>
						<li>
							<?= htmlspecialchars($warning['text']) ?>
							<a href="?tab=settings&amp;stab=<?= $warning['section'] ?>"><?= _h('panel.warn.details') ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
	<?php endif; ?>
	<div class="settings-section">
		<h2><i class="fa-solid fa-heart-pulse"></i> <?= _h('panel.health.title') ?></h2>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th><?= _h('panel.health.th_part') ?></th>
						<th><?= _h('panel.users.th_status') ?></th>
						<th class="col-text"><?= _h('panel.health.th_what') ?></th>
					</tr>
				</thead>
				<tbody id="healthBody"><tr><td colspan="3" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
	</div>

	<div class="stats">
		<div class="stat"><strong id="dashFiles">—</strong><p><?= _h('panel.dash.files') ?></p></div>
		<div class="stat"><strong id="dashStorage">—</strong><p><?= _h('panel.dash.storage') ?></p></div>
		<div class="stat"><strong id="dashDownloads">—</strong><p><?= _h('panel.dash.downloads') ?></p></div>
		<div class="stat"><strong id="dashActive">—</strong><p><?= _h('panel.dash.active') ?></p></div>
	</div>

	<p class="alert alert-warning" id="dashNote" role="status" hidden></p>

	<div class="dash-grid">
		<div class="settings-section">
			<div class="widget-head">
				<h2><i class="fa-solid fa-chart-line"></i> <?= _h('panel.dash.traffic') ?></h2>
				<div class="range-picker" id="trafficRanges">
					<?php foreach (['24h' => '24h', '7d' => '7D', '30d' => '30D', '90d' => '90D', '1y' => '1Y'] as $key => $label): ?>
						<button type="button" class="range-btn<?= $key === '7d' ? ' active' : '' ?>" data-range="<?= $key ?>"
							data-fh-click="setTrafficRange('<?= $key ?>')"><?= $label ?></button>
					<?php endforeach; ?>
					<button type="button" class="range-btn" data-range="custom" data-fh-click="openTrafficRange()" title="<?= _h('panel.dash.range_custom') ?>">
						<i class="fa-solid fa-calendar-days"></i>
					</button>
				</div>
			</div>
			<p class="widget-period" id="trafficPeriod"></p>
			<div id="trafficChart" class="chart-holder"><?= _h('common.loading') ?></div>
			<div class="chart-legend">
				<span><i style="background:var(--accent)"></i> <?= _h('panel.dash.series_upload') ?></span>
				<span><i style="background:var(--success)"></i> <?= _h('panel.dash.series_download') ?></span>
			</div>
		</div>
		<div class="settings-section">
			<div class="widget-head">
				<h2><i class="fa-solid fa-trophy"></i> <?= _h('panel.dash.top_files') ?></h2>
				<button type="button" class="btn-icon widget-gear" data-fh-click="openTopFilesSettings()" title="<?= _h('panel.top.settings') ?>">
					<i class="fa-solid fa-gear"></i>
				</button>
			</div>
			<p class="widget-period" id="topFilesPeriod"></p>
			<div id="topFiles" class="top-files"><?= _h('common.loading') ?></div>
		</div>
	</div>

	<div class="settings-section" style="margin-top:20px;">
		<h2><i class="fa-solid fa-bolt"></i> <?= _h('panel.dash.active_title') ?> <span class="live-dot" title="<?= _h('panel.dash.live') ?>"></span></h2>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-primary"><?= _h('panel.dash.files') ?></th>
						<th class="col-long">IP</th>
						<th><?= _h('common.size') ?></th>
						<th><?= _h('panel.dash.duration') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="activeDownloadsBody"><tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
		<p style="margin-top:8px;"><small style="color:var(--text-muted)"><?= _h('panel.dash.kill_note') ?></small></p>
	</div>

	<?php ?>
	<div class="settings-section" style="margin-top:20px;">
		<h2><i class="fa-solid fa-cloud-arrow-up"></i> <?= _h('panel.dash.uploads_title') ?> <span class="live-dot" title="<?= _h('panel.dash.live') ?>"></span></h2>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-primary"><?= _h('panel.dash.files') ?></th>
						<th><?= _h('panel.users.th_user') ?></th>
						<th class="col-long">IP</th>
						<th><?= _h('panel.dash.progress') ?></th>
						<th><?= _h('panel.dash.duration') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="activeUploadsBody"><tr><td colspan="6" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
		<p style="margin-top:8px;"><small style="color:var(--text-muted)"><?= _h('panel.dash.uploads_note') ?></small></p>
	</div>

