<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="planGrantModal" data-guard="form">
	<div class="modal modal-sm">
		<div class="modal-header">
			<h3><i class="fa-solid fa-gem"></i> <?= _h('panel.prem.grant_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="grantPlan()">
			<div id="planGrantMessage" class="auth-message"></div>
			<p style="color:var(--text-secondary); margin-bottom:14px;">
				<?= _h('panel.prem.grant_intro') ?> <strong id="pgUserName">—</strong>
			</p>
			<div class="form-group">
				<label><?= _h('panel.prem.grant_plan') ?></label>
				<select id="pgPlan" class="input" data-fh-change="onGrantPlanChange()"></select>
			</div>

			<?php ?>
			<div class="form-group">
				<label><?= _h('panel.prem.grant_days') ?></label>
				<input type="number" id="pgDays" min="0" max="3650" placeholder="">
				<small id="pgDaysHint"></small>
			</div>

			<div class="form-group">
				<label class="form-check">
					<input type="checkbox" id="pgNotify" checked>
					<span><?= _h('panel.prem.grant_notify') ?></span>
				</label>
				<small><?= _h('panel.prem.grant_notify_hint') ?></small>
			</div>

			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('planGrantModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-danger" id="pgRevoke" data-fh-click="revokePlan()"><?= _h('panel.prem.grant_revoke') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.prem.grant_btn') ?></button>
			</div>
		</form>
	</div>
</div>

<?php if (Permissions::has('premium.bulk_grants')): ?>
<div class="modal-bg" id="bulkPlanModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-users-gear"></i> <?= _h('panel.prem.bulk_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="previewBulkPlanGrant()">
			<div id="bulkPlanMessage" class="auth-message"></div>
			<p class="bulk-plan-warning"><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.prem.bulk_intro') ?></p>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.prem.bulk_source') ?></label>
					<select id="bulkSource" class="input" data-fh-change="updateBulkSourceFields()">
						<option value="active_subscribers"><?= _h('panel.prem.bulk_active') ?></option>
						<option value="group"><?= _h('panel.prem.bulk_group') ?></option>
						<option value="buyers"><?= _h('panel.prem.bulk_buyers') ?></option>
					</select>
				</div>
				<div class="form-group" id="bulkGroupWrap" hidden>
					<label><?= _h('panel.grp.group') ?></label>
					<select id="bulkGroup" class="input" data-fh-change="updateBulkSourceFields()"></select>
				</div>
			</div>
			<div id="bulkBuyerFields" hidden>
				<div class="form-row">
					<div class="form-group"><label><?= _h('panel.prem.bulk_bought_plan') ?></label><select id="bulkBoughtPlan" class="input" data-fh-change="updateBulkSourceFields()"></select></div>
					<div class="form-group"><label><?= _h('panel.prem.bulk_from') ?></label><input type="date" id="bulkFrom" data-fh-change="updateBulkSourceFields()"></div>
					<div class="form-group"><label><?= _h('panel.prem.bulk_to') ?></label><input type="date" id="bulkTo" data-fh-change="updateBulkSourceFields()"></div>
				</div>
			</div>
			<div class="form-row">
				<div class="form-group"><label><?= _h('panel.prem.bulk_target_plan') ?></label><select id="bulkTargetPlan" class="input" data-fh-change="updateBulkSourceFields()"></select></div>
				<div class="form-group"><label><?= _h('panel.prem.grant_days') ?></label><input type="number" id="bulkDays" min="1" max="3650" value="30" data-fh-input="updateBulkSourceFields()"></div>
			</div>
			<label class="form-check bulk-check"><input type="checkbox" id="bulkOthers" data-fh-change="updateBulkSourceFields()"><span><?= _h('panel.prem.bulk_others') ?></span></label>
			<label class="form-check bulk-check"><input type="checkbox" id="bulkNotify" data-fh-change="updateBulkSourceFields()" checked><span><?= _h('panel.prem.grant_notify') ?></span></label>
			<div id="bulkPreview" class="bulk-plan-preview" hidden></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('bulkPlanModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn"><i class="fa-solid fa-magnifying-glass"></i> <?= _h('panel.prem.bulk_preview') ?></button>
				<button type="button" class="btn btn-primary" id="bulkExecuteBtn" data-fh-click="executeBulkPlanGrant()" hidden><i class="fa-solid fa-gift"></i> <?= _h('panel.prem.bulk_execute') ?></button>
			</div>
		</form>
	</div>
</div>
<?php endif; ?>
