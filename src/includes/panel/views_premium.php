<?php

if (!defined('APP_ROOT')) {
	exit;
}
$premiumBase = ($tab === 'moderate') ? '?tab=moderate&mstab=premium' : '?tab=premium';
?>
	<?php
	$premiumStaffHost = $tab === 'moderate';
	$pTab = $_GET['ptab'] ?? ($premiumStaffHost ? 'overview' : 'mine');
	$adminTabs = ['overview' => 'panel.prem.tab_overview', 'payments' => 'panel.prem.tab_payments', 'subs' => 'panel.prem.tab_subs'];
	$userTabs = ['mine' => 'panel.prem.tab_mine', 'history' => 'panel.prem.tab_history'];
	$tabsForMe = [];
	if ($premiumStaffHost) {
		if (Permissions::has('premium.metrics')) $tabsForMe['overview'] = $adminTabs['overview'];
		if (Permissions::has('premium.payments')) $tabsForMe['payments'] = $adminTabs['payments'];
		if (Permissions::has('premium.subscribers')) $tabsForMe['subs'] = $adminTabs['subs'];
	}
	$tabsForMe += $userTabs;
	if (!isset($tabsForMe[$pTab])) {
		$pTab = array_key_first($tabsForMe);
	}
	?>
	<nav class="sub-tabs" aria-label="<?= _h('premium.nav') ?>">
		<?php foreach ($tabsForMe as $key => $label): ?>
			<a href="<?= $premiumBase ?>&ptab=<?= $key ?>" class="sub-tab<?= $pTab === $key ? ' active" aria-current="page' : '' ?>"><?= _h($label) ?></a>
		<?php endforeach; ?>
	</nav>

	<?php if ($pTab === 'overview' && Permissions::has('premium.metrics')): ?>
		<div class="filters" style="margin-bottom:16px;">
			<span class="detail-label"><?= _h('panel.prem.range') ?></span>
			<div class="scope-picker" id="premRange">
				<?php foreach ([7 => '7D', 30 => '30D', 90 => '90D', 365 => '1Y'] as $d => $label): ?>
					<button type="button" class="scope-btn <?= $d === 30 ? 'active' : '' ?>" data-days="<?= $d ?>" data-fh-click="setPremiumRange(<?= $d ?>)"><?= $label ?></button>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="stats">
			<div class="stat"><strong id="premRevenue">—</strong><p><?= _h('panel.prem.stat_revenue') ?></p></div>
			<div class="stat"><strong id="premOrders">—</strong><p><?= _h('panel.prem.stat_orders') ?></p></div>
			<div class="stat"><strong id="premBuyers">—</strong><p><?= _h('panel.prem.stat_buyers') ?></p></div>
			<div class="stat"><strong id="premActive">—</strong><p><?= _h('panel.prem.stat_active') ?></p></div>
		</div>

		<div class="section-head">
			<h2 style="margin:0;"><i class="fa-solid fa-chart-line"></i> <?= _h('panel.prem.chart_title') ?></h2>
			<span style="color:var(--text-muted); font-size:0.85rem;" id="premChartMeta"></span>
		</div>
		<div id="premChart" class="prem-chart"></div>

		<?php ?>
		<div class="stats" style="margin-top:18px;">
			<div class="stat"><strong id="premPending">—</strong><p><?= _h('panel.prem.stat_pending') ?></p></div>
			<div class="stat"><strong id="premCanceled">—</strong><p><?= _h('panel.prem.stat_canceled') ?></p></div>
			<div class="stat"><strong id="premAvg">—</strong><p><?= _h('panel.prem.stat_avg') ?></p></div>
			<div class="stat"><strong id="premConv">—</strong><p><?= _h('panel.prem.stat_conv') ?></p></div>
		</div>

		<div class="section-head" style="margin-top:28px;">
			<h2 style="margin:0;"><i class="fa-solid fa-tags"></i> <?= _h('panel.prem.plans_title') ?></h2>
			<?php if ($isAdmin): ?>
				<a href="?tab=settings&stab=premium" class="btn btn-sm"><i class="fa-solid fa-gear"></i> <?= _h('panel.prem.manage_plans') ?></a>
			<?php endif; ?>
		</div>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th><?= _h('panel.prem.th_plan') ?></th>
						<th><?= _h('panel.prem.th_amount') ?></th>
						<th><?= _h('panel.prem.th_duration') ?></th>
						<th><?= _h('panel.users.th_status') ?></th>
					</tr>
				</thead>
				<tbody id="premPlansBody"><tr><td colspan="4" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>

	<?php elseif ($pTab === 'payments' && Permissions::has('premium.payments')): ?>
		<div class="filters">
			<input type="text" class="search" id="premSearch" aria-label="<?= _h('panel.prem.search_ph') ?>" value="<?= htmlspecialchars(mb_substr((string) ($_GET['order'] ?? ''), 0, 64), ENT_QUOTES) ?>" placeholder="<?= _h('panel.prem.search_ph') ?>">
			<select class="input" id="premStatus" aria-label="<?= _h('panel.users.th_status') ?>" style="max-width:200px;" data-fh-change="loadPremiumPayments(1)">
				<option value=""><?= _h('panel.prem.status_any') ?></option>
				<option value="COMPLETED"><?= _h('panel.prem.status_completed') ?></option>
				<option value="STUCK"><?= _h('panel.prem.status_stuck') ?></option>
				<option value="PENDING"><?= _h('panel.prem.status_pending') ?></option>
				<option value="PROCESSING"><?= _h('panel.prem.status_processing') ?></option>
				<option value="CANCELED"><?= _h('panel.prem.status_canceled') ?></option>
				<option value="REFUNDING"><?= _h('panel.prem.status_refunding') ?></option>
				<option value="REFUNDED"><?= _h('panel.prem.status_refunded') ?></option>
			</select>
			<select class="input" id="premKind" aria-label="<?= _h('panel.ads.th_kind') ?>" style="max-width:200px;" data-fh-change="loadPremiumPayments(1)">
				<option value=""><?= _h('panel.prem.kind_any') ?></option>
				<option value="purchase"><?= _h('panel.prem.kind_plans') ?></option>
				<option value="ads"><?= _h('panel.prem.kind_ads') ?></option>
				<option value="external_grant"><?= _h('panel.prem.kind_external') ?></option>
				<option value="admin_grant"><?= _h('panel.prem.kind_grant') ?></option>
				<option value="admin_revoke"><?= _h('panel.prem.kind_revoke') ?></option>
			</select>
			<button class="btn" data-fh-click="loadPremiumPayments(1)"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
		</div>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-date"><?= _h('common.date') ?></th>
						<th class="col-primary"><?= _h('panel.users.th_user') ?></th>
						<th><?= _h('panel.prem.th_plan') ?></th>
						<th><?= _h('panel.prem.th_amount') ?></th>
						<th><?= _h('panel.users.th_status') ?></th>
						<th class="col-long"><?= _h('panel.prem.th_order') ?></th>
					</tr>
				</thead>
				<tbody id="premPaymentsBody"><tr><td colspan="6" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
			<div class="pagination" id="premPaymentsPagination"></div>
		</div>

	<?php elseif ($pTab === 'subs' && Permissions::has('premium.subscribers')): ?>
		<p style="color:var(--text-muted); margin:0 0 14px;"><?= _h('panel.prem.subs_intro') ?></p>
		<div class="filters">
			<input type="text" class="search" id="premSubsSearch" aria-label="<?= _h('panel.prem.subs_search_ph') ?>" placeholder="<?= _h('panel.prem.subs_search_ph') ?>">
			<button type="button" class="btn" data-fh-click="loadPremiumSubscribers(1)"><i class="fa-solid fa-arrows-rotate"></i> <?= _h('common.refresh') ?></button>
			<?php if (Permissions::has('premium.bulk_grants')): ?>
				<button type="button" class="btn btn-primary" data-fh-click="openBulkPlanGrant()">
					<i class="fa-solid fa-users-gear"></i> <?= _h('panel.prem.bulk_open') ?>
				</button>
			<?php endif; ?>
		</div>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th><?= _h('panel.users.th_user') ?></th>
						<th><?= _h('panel.grp.group') ?></th>
						<th class="col-date"><?= _h('panel.prem.th_expires') ?></th>
						<th><?= _h('panel.prem.th_purchases') ?></th>
						<th class="col-date"><?= _h('panel.prem.th_last_paid') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="premSubsBody"><tr><td colspan="6" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
			<div class="pagination" id="premSubsPagination"></div>
		</div>

	<?php elseif ($pTab === 'history'): ?>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-date"><?= _h('common.date') ?></th>
						<th class="col-primary"><?= _h('panel.prem.th_plan') ?></th>
						<th><?= _h('panel.prem.th_amount') ?></th>
						<th><?= _h('panel.users.th_status') ?></th>
					</tr>
				</thead>
				<tbody id="premHistoryBody"><tr><td colspan="4" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>

	<?php else: ?>
		<?php ?>
		<div id="myPremiumCard" class="prem-mine">
			<p class="empty"><?= _h('common.loading') ?></p>
		</div>
	<?php endif;
