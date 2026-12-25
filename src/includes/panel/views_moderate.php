<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php $modBadges = ['ads' => $canAdsPanel ? AdReview::pendingCount() : 0]; ?>
	<nav class="sub-tabs" aria-label="<?= _h('panel.nav.moderate') ?>">
		<?php foreach ($modTabs as $key => [$offered, $icon, $label]): ?>
			<?php if ($offered): ?>
				<a href="?tab=moderate&mstab=<?= $key ?>" class="sub-tab<?= $modTab === $key ? ' active" aria-current="page' : '' ?>">
					<i class="fa-solid <?= $icon ?>" aria-hidden="true"></i> <?= _h($label) ?><?= !empty($modBadges[$key]) ? ' <span class="tab-badge">' . (int) $modBadges[$key] . '</span>' : '' ?>
				</a>
			<?php endif; ?>
		<?php endforeach; ?>
	</nav>

<?php if ($modTab === 'ads' && $canAdsPanel): ?>
	<?php require __DIR__ . '/views_ads.php'; ?>
<?php elseif ($modTab === 'premium' && $canPremiumPanel): ?>
	<?php require __DIR__ . '/views_premium.php'; ?>
<?php elseif ($modTab === 'blocked' && $canBlockFiles): ?>
	<div class="filters">
		<h2><?= _h('panel.blocked.title') ?></h2>
		<input type="text" class="search" id="blockedSearch" placeholder="<?= _h('panel.blocked.search') ?>" aria-label="<?= _h('panel.blocked.search') ?>" data-fh-input="scheduleBlockedSearch()">
		<button class="btn" data-fh-click="loadBlockedFiles()"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
	</div>
	<p class="field-help"><?= _h('panel.blocked.intro') ?></p>
	<div class="table-wrap">
		<table class="files-table">
			<thead>
				<tr>
					<th class="col-primary"><?= _h('panel.dash.files') ?></th>
					<th><?= _h('common.size') ?></th>
					<th class="col-date"><?= _h('panel.blocked.th_blocked') ?></th>
					<th class="col-text"><?= _h('panel.blocked.th_attempts') ?></th>
					<th><?= _h('panel.blocked.th_copies') ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="blockedBody"><tr><td colspan="6" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="blockedPagination"></div>
	</div>
<?php elseif ($modTab === 'trash' && $isAdmin): ?>
	<?php require __DIR__ . '/views_trash.php'; ?>
<?php elseif ($modTab === 'reports' && $canReports): ?>
	<div class="filters">
		<h2><?= _h('panel.mod.title') ?></h2>
		<select class="input" id="reportsState" aria-label="<?= _h('panel.users.th_status') ?>" style="max-width:200px;" data-fh-change="loadReports()">
			<option value="open"><?= _h('panel.mod.state_open') ?></option>
			<option value="closed"><?= _h('panel.mod.state_closed') ?></option>
		</select>
		<button class="btn" data-fh-click="loadReports()"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
	</div>

	<div class="table-wrap">
		<table class="reports-table">
			<thead>
				<tr>
					<th class="col-primary"><?= _h('panel.mod.th_file') ?></th>
					<th class="col-text"><?= _h('panel.mod.th_reason') ?></th>
					<th class="col-email"><?= _h('panel.mod.th_reporter') ?></th>
					<th class="col-date"><?= _h('common.date') ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="reportsBody"><tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="reportsPagination"></div>
	</div>

<?php elseif ($modTab === 'tracking' && $canTraffic): ?>
	<?php
	$trafficDay = Database::getTrafficStats('day');
	$trafficMonth = Database::getTrafficStats('month');
	$trafficYear = Database::getTrafficStats('year');

	$threshold = isset($_GET['threshold']) ? (float) $_GET['threshold'] : 0;
	$detailDays = TrafficRepository::detailDays();
	$period = max(1, min(24 * $detailDays, (int) ($_GET['period'] ?? 24)));
	$thresholdUnit = (string) ($_GET['unit'] ?? 'GB');
	if (!in_array($thresholdUnit, ['MB', 'GB', 'TB'], true)) {
		$thresholdUnit = 'GB';
	}
	$unitMult = ['MB' => 1024 * 1024, 'GB' => 1024 * 1024 * 1024, 'TB' => 1024 * 1024 * 1024 * 1024];
	$unitLabel = ['MB' => 'MiB', 'GB' => 'GiB', 'TB' => 'TiB'][$thresholdUnit];

	if ($threshold > 0) {
		$bytes = (int) round($threshold * $unitMult[$thresholdUnit]);
		$trackingIPs = Database::getSuspiciousIPs($bytes, $period);
		$thrLabel = rtrim(rtrim(number_format($threshold, 2, '.', ''), '0'), '.') . ' ' . $unitLabel;
		$listTitle = __('panel.track.suspicious', ['n' => $thrLabel, 'h' => $period]);
		$allIPs = count($trackingIPs) < TrafficRepository::SUSPICIOUS_LIMIT ? count($trackingIPs) : Database::countSuspiciousIPs($bytes, $period);
	} else {
		$trackingIPs = Database::getTopTrafficIPs($period, 50);
		$listTitle = __('panel.track.top', ['h' => $period]);
		$allIPs = count($trackingIPs);
	}
	?>
	<div class="stats">
		<div class="stat"><strong><?= formatSize($trafficDay) ?></strong><p><?= _h('panel.track.today') ?></p></div>
		<div class="stat"><strong><?= formatSize($trafficMonth) ?></strong><p><?= _h('panel.track.month') ?></p></div>
		<div class="stat"><strong><?= formatSize($trafficYear) ?></strong><p><?= _h('panel.track.year') ?></p></div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-magnifying-glass"></i> <?= _h('panel.track.monitor') ?></h2>
		<form method="GET" class="filters" style="margin-bottom: 0;">
			<?php ?>
			<input type="hidden" name="tab" value="moderate">
			<input type="hidden" name="mstab" value="tracking">
			<?php ?>
			<div class="track-filter">
				<label for="trackThreshold"><?= _h('panel.track.threshold') ?></label>
				<input type="number" id="trackThreshold" name="threshold" placeholder="<?= _h('panel.track.threshold_ph') ?>" value="<?= $threshold ? rtrim(rtrim(number_format($threshold, 2, '.', ''), '0'), '.') : '' ?>" min="0" step="0.1" class="search">
				<select name="unit" class="input" aria-label="<?= _h('panel.track.unit') ?>">
					<option value="MB" <?= $thresholdUnit === 'MB' ? 'selected' : '' ?>>MiB</option>
					<option value="GB" <?= $thresholdUnit === 'GB' ? 'selected' : '' ?>>GiB</option>
					<option value="TB" <?= $thresholdUnit === 'TB' ? 'selected' : '' ?>>TiB</option>
				</select>
				<label for="trackPeriod"><?= _h('panel.track.hours') ?></label>
				<input type="number" id="trackPeriod" name="period" value="<?= $period ?>" min="1" max="<?= 24 * $detailDays ?>" class="search">
				<button type="submit" class="btn btn-primary"><?= _h('panel.track.check') ?></button>
			</div>
			<?php if ($threshold > 0 || $period !== 24): ?>
				<a href="?tab=moderate&mstab=tracking" class="btn btn-danger"><?= _h('panel.track.clear') ?></a>
			<?php endif; ?>
		</form>
		<p class="field-help"><?= _h('panel.track.detail_hint', ['time' => Lang::days($detailDays)]) ?></p>
	</div>

	<div class="settings-section">
		<h2><?= htmlspecialchars($listTitle) ?></h2>
		<?php if ($allIPs > count($trackingIPs)): ?>
			<p class="field-help"><?= _h('panel.track.shown', ['shown' => count($trackingIPs), 'all' => $allIPs]) ?></p>
		<?php endif; ?>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-primary"><?= _h('panel.track.th_ip') ?></th>
						<th><?= _h('panel.track.th_traffic') ?></th>
						<th><?= _h('panel.track.th_requests') ?></th>
						<?php if ($isAdmin): ?><th class="col-actions"><?= _h('common.actions') ?></th><?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php if (empty($trackingIPs)): ?>
						<tr><td colspan="<?= $isAdmin ? 4 : 3 ?>" class="empty"><?= _h('panel.track.none') ?></td></tr>
					<?php else: ?>
						<?php foreach ($trackingIPs as $row): ?>
							<tr>
								<td>
									<div class="file-cell">
										<div class="file-icon" style="font-size: 1rem; background: var(--bg-secondary); width: 32px; height: 32px;"><i class="fa-solid fa-globe"></i></div>
										<div class="file-info"><strong><?= htmlspecialchars($row['ip_address']) ?></strong></div>
									</div>
								</td>
								<td style="font-weight: 500; color: var(--accent-text);"><?= formatSize($row['total_traffic']) ?></td>
								<td><?= (int) $row['request_count'] ?></td>
								<?php if ($isAdmin): ?><td class="col-actions"><a href="?tab=users&search=<?= urlencode($row['ip_address']) ?>" class="action-btn" title="<?= _h('panel.track.lookup') ?>"><i class="fa-solid fa-user"></i></a></td><?php endif; ?>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
	</div>

<?php elseif ($modTab === 'audit' && $canAudit): ?>
	<?php $auditRetention = (int) Database::getSetting('audit_retention_days', 30); ?>
	<div class="filters">
		<h2><i class="fa-solid fa-scroll"></i> <?= _h('panel.audit.title') ?></h2>
		<button class="btn" data-fh-click="loadAuditLog(1)"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
	</div>
	<?php if ($auditRetention > 0): ?>
		<p style="color: var(--text-muted); font-size: 0.85rem; margin: -4px 0 12px;">
			<i class="fa-solid fa-clock-rotate-left"></i> <?= _h('panel.audit.retention_note', ['time' => Lang::days((int) $auditRetention)]) ?>
		</p>
	<?php endif; ?>
	<div class="table-wrap">
		<table>
			<thead>
				<tr>
					<th class="col-date"><?= _h('panel.audit.th_when') ?></th>
					<th><?= _h('panel.audit.th_user') ?></th>
					<th class="col-primary"><?= _h('panel.audit.th_action') ?></th>
					<th class="col-text"><?= _h('panel.audit.th_details') ?></th>
					<th class="col-long">IP</th>
				</tr>
			</thead>
			<tbody id="auditBody"><tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
		<div class="pagination" id="auditPagination"></div>
	</div>
<?php endif; ?>
