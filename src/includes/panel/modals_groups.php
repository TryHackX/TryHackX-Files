<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="groupsModal" data-guard="form">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-users"></i> <span id="grpFormTitle"><?= _h('panel.grp.title') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveGroup()">
			<div id="groupsMessage" class="auth-message"></div>

			<div>
				<input type="hidden" id="grpId">
				<div class="form-group">
					<label><?= _h('panel.grp.name') ?></label>
					<input type="text" id="grpName" maxlength="50" required placeholder="<?= _h('panel.grp.name_ph') ?>">
				</div>
				<p class="prem-csp-note" id="grpModeratorGroupNote" style="display:none;">
					<i class="fa-solid fa-user-shield"></i> <?= _h('panel.grp.moderator_group_note') ?>
				</p>
				<div id="grpLimitsSection">
				<div class="form-row">
					<div class="form-group">
						<label><?= _h('panel.grp.transfer_quota') ?></label>
						<div class="field-row">
							<input type="number" id="grpTransferQuota" min="0" step="0.1" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
							<select id="grpTransferQuotaUnit" aria-label="<?= _h('common.unit_of', ['field' => __('panel.grp.transfer_quota')]) ?>" class="input" style="width:80px;">
								<option value="GB">GiB</option>
								<option value="TB">TiB</option>
							</select>
						</div>
						<small><?= _h('panel.grp.transfer_quota_hint') ?></small>
					</div>
					<div class="form-group">
						<label><?= _h('panel.grp.transfer_period') ?></label>
						<select id="grpTransferPeriod" class="input">
							<option value="day"><?= _h('panel.grp.period_day') ?></option>
							<option value="week"><?= _h('panel.grp.period_week') ?></option>
							<option value="month"><?= _h('panel.grp.period_month') ?></option>
							<option value="year"><?= _h('panel.grp.period_year') ?></option>
						</select>
					</div>
				</div>
				<div class="form-row">
					<div class="form-group">
						<label><?= _h('panel.grp.max_file_size') ?></label>
						<div class="field-row">
							<input type="number" id="grpMaxFileSize" min="0" step="0.1" placeholder="<?= _h('panel.grp.max_file_size_ph') ?>">
							<select id="grpMaxFileUnit" aria-label="<?= _h('common.unit_of', ['field' => __('panel.grp.max_file_size')]) ?>" class="input" style="width:80px;">
								<option value="MB">MiB</option>
								<option value="GB">GiB</option>
								<option value="TB">TiB</option>
							</select>
						</div>
						<small><?= _h('panel.grp.max_file_size_hint') ?></small>
					</div>
					<div class="form-group">
						<label><?= _h('panel.grp.files_session') ?></label>
						<input type="number" id="grpMaxFiles" min="0" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
					</div>
				</div>
				<div class="form-row">
					<div class="form-group">
						<label><?= _h('panel.grp.quota') ?></label>
						<div class="field-row">
							<input type="number" id="grpStorageQuota" min="0" step="0.1" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
							<select id="grpQuotaUnit" aria-label="<?= _h('common.unit_of', ['field' => __('panel.grp.quota')]) ?>" class="input" style="width:80px;">
								<option value="MB">MiB</option>
								<option value="GB">GiB</option>
								<option value="TB">TiB</option>
							</select>
						</div>
					</div>
					<div class="form-group">
						<label><?= _h('panel.grp.concurrent') ?></label>
						<input type="number" id="grpConcDl" min="0" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
					</div>
				</div>
				<div class="form-row">
					<div class="form-group">
						<label><?= _h('panel.grp.up_limit') ?></label>
						<div class="field-row">
							<input type="number" id="grpUpLimit" min="0" step="0.1" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
							<select id="grpUpUnit" aria-label="<?= _h('common.unit_of', ['field' => __('panel.grp.up_limit')]) ?>" class="input" style="width:96px;">
								<option value="Kb">KiB/s</option>
								<option value="Mb" selected>MiB/s</option>
								<option value="Gb">GiB/s</option>
							</select>
						</div>
					</div>
					<div class="form-group">
						<label><?= _h('panel.grp.down_limit') ?></label>
						<div class="field-row">
							<input type="number" id="grpDownLimit" min="0" step="0.1" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
							<select id="grpDownUnit" aria-label="<?= _h('common.unit_of', ['field' => __('panel.grp.down_limit')]) ?>" class="input" style="width:96px;">
								<option value="Kb">KiB/s</option>
								<option value="Mb" selected>MiB/s</option>
								<option value="Gb">GiB/s</option>
							</select>
						</div>
					</div>
				</div>
				<div class="form-row">
					<div class="form-group">
						<label><?= _h('panel.grp.conn_per_file') ?></label>
						<input type="number" id="grpConnPerFile" min="0" placeholder="<?= _h('panel.grp.unlimited_ph') ?>">
					</div>
					<?php ?>
					<div class="form-group">
						<label><?= _h('panel.grp.autodelete') ?></label>
						<input type="number" id="grpAutoDelete" min="0" placeholder="<?= _h('panel.grp.autodelete_ph') ?>">
						<label class="form-check" style="margin-top:8px;">
							<input type="checkbox" id="grpAutoDeleteNever" data-fh-change="onGroupRetentionToggle()">
							<span><?= _h('panel.grp.autodelete_never') ?></span>
						</label>
						<small><?= _h('panel.grp.autodelete_hint') ?></small>
					</div>
				</div>
				<div class="form-group">
					<label class="form-check">
						<input type="checkbox" id="grpIsDefault">
						<span><?= _h('panel.grp.is_default') ?></span>
					</label>
				</div>
				</div>

				<div id="grpPermsSection">
					<hr style="border-color: var(--border); margin: 22px 0 18px;">
					<h4 style="margin: 0 0 6px;"><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.grp.perms_title') ?></h4>
					<p style="color: var(--text-muted); font-size: 0.86rem; margin: 0 0 14px;"><?= _h('panel.grp.perms_hint') ?></p>
					<div class="perm-grid" id="grpPermList"></div>

					<div id="grpFilterBlock" style="display:none;">
						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-filter"></i> <?= _h('panel.grp.filters_title') ?></h4>
						<div class="perm-grid perm-grid-sub" id="grpFilterList"></div>
					</div>

					<div id="grpCollBlock" style="display:none;">
						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-box-archive"></i> <?= _h('panel.grp.coll_title') ?></h4>
						<div class="perm-grid" id="grpCollList"></div>
						<div id="grpCFilterBlock" style="display:none;">
							<h4 style="margin: 16px 0 10px;"><i class="fa-solid fa-filter"></i> <?= _h('panel.grp.cfilters_title') ?></h4>
							<div class="perm-grid perm-grid-sub" id="grpCFilterList"></div>
						</div>
					</div>

					<div>
						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-folder-open"></i> <?= _h('panel.grp.my_title') ?></h4>
						<p style="color: var(--text-muted); font-size: 0.86rem; margin: 0 0 12px;"><?= _h('panel.grp.my_hint') ?></p>
						<div class="perm-grid" id="grpMyList"></div>
						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-arrow-down-wide-short"></i> <?= _h('panel.grp.ui_title') ?></h4>
						<div class="perm-grid" id="grpUiList"></div>
						<div id="grpMFilterBlock" style="display:none;">
							<h4 style="margin: 16px 0 10px;"><i class="fa-solid fa-filter"></i> <?= _h('panel.grp.mfilters_title') ?></h4>
							<div class="perm-grid perm-grid-sub" id="grpMFilterList"></div>
						</div>

						<?php ?>
						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-box-archive"></i> <?= _h('panel.grp.mycoll_title') ?></h4>
						<div class="perm-grid" id="grpMyCollList"></div>
						<div id="grpMCFilterBlock" style="display:none;">
							<h4 style="margin: 16px 0 10px;"><i class="fa-solid fa-filter"></i> <?= _h('panel.grp.mcfilters_title') ?></h4>
							<div class="perm-grid perm-grid-sub" id="grpMCFilterList"></div>
						</div>

						<?php ?>
						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-rectangle-ad"></i> <?= _h('panel.grp.ads_title') ?></h4>
						<p style="color: var(--text-muted); font-size: 0.86rem; margin: 0 0 12px;"><?= _h('panel.grp.ads_hint') ?></p>
						<div class="perm-grid" id="grpAdsList"></div>

						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.grp.moderation_title') ?></h4>
						<p style="color: var(--text-muted); font-size: 0.86rem; margin: 0 0 12px;"><?= _h('panel.grp.staff_hint') ?></p>
						<div class="perm-grid" id="grpModerationList"></div>

						<h4 style="margin: 20px 0 10px;"><i class="fa-solid fa-money-check-dollar"></i> <?= _h('panel.grp.premium_staff_title') ?></h4>
						<p style="color: var(--text-muted); font-size: 0.86rem; margin: 0 0 12px;"><?= _h('panel.grp.staff_hint') ?></p>
						<div class="perm-grid" id="grpPremiumStaffList"></div>
					</div>
				</div>
				<p id="grpGuestPermNote" style="display:none; color: var(--text-muted); font-size: 0.88rem; margin-top: 18px;">
					<i class="fa-solid fa-circle-info"></i> <?= _h('panel.grp.guest_perms_note') ?>
				</p>

				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('groupsModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-primary"><?= _h('panel.grp.save') ?></button>
				</div>
			</div>
		</form>
	</div>
</div>
