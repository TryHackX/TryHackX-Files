<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="adFormModal" data-guard="form">
	<div class="modal modal-md">
		<div class="modal-header">
			<h3><i class="fa-solid fa-rectangle-ad"></i> <span id="adFormTitle"><?= _h('panel.ads.form_title') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveAdForm()">
			<div id="adFormMessage" class="auth-message"></div>
			<input type="hidden" id="adFormId">
			<p id="adFormOwnedNote" style="display:none; color:var(--text-muted); margin:0 0 12px;">
				<i class="fa-solid fa-lock"></i> <?= _h('panel.ads.form_owned_note') ?>
			</p>
			<div class="form-group">
				<label><?= _h('panel.ads.form_name') ?></label>
				<input type="text" id="adFormName" maxlength="120">
				<small><?= _h('panel.ads.form_name_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.th_type') ?></label>
				<div class="radio-row">
					<label class="form-check"><input type="radio" name="adFormType" value="image" checked data-fh-change="adFormTypeChanged()"><span><?= _h('panel.ads.type_image') ?></span></label>
					<?php if ($isAdmin): ?>
						<label class="form-check"><input type="radio" name="adFormType" value="html" data-fh-change="adFormTypeChanged()"><span><?= _h('panel.ads.type_html') ?></span></label>
						<label class="form-check"><input type="radio" name="adFormType" value="adsense" data-fh-change="adFormTypeChanged()"><span>AdSense</span></label>
					<?php endif; ?>
				</div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.th_zone') ?></label>
				<select id="adFormZone" class="input"></select>
			</div>

			<div id="adFormImageFields">
				<div class="form-group">
					<label><?= _h('panel.ads.form_upload') ?></label>
					<?= $adUploader('adForm') ?>
					<div id="adFormPreview" class="ad-form-preview"></div>
				</div>
				<div class="form-group">
					<label><?= _h('panel.ads.form_image_url') ?></label>
					<input type="url" id="adFormImageUrl" maxlength="500" placeholder="https://...">
					<small><?= _h('panel.ads.form_image_url_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.ads.form_target') ?></label>
					<input type="url" id="adFormTargetUrl" maxlength="500" placeholder="https://...">
				</div>
				<div class="form-group">
					<label><?= _h('panel.ads.form_alt') ?></label>
					<input type="text" id="adFormAlt" maxlength="200">
				</div>
			</div>

			<div id="adFormHtmlFields" style="display:none;">
				<div class="form-group">
					<label><?= _h('panel.ads.form_html') ?></label>
					<textarea id="adFormHtml" rows="5" class="auth-input" spellcheck="false"></textarea>
					<small style="color:var(--warning);"><i class="fa-solid fa-triangle-exclamation"></i> <?= _h('panel.ads.form_html_warn') ?></small>
				</div>
			</div>

			<div id="adFormAdsenseFields" style="display:none;">
				<div class="form-group">
					<label><?= _h('panel.ads.form_adsense_slot') ?></label>
					<input type="text" id="adFormAdsenseSlot" maxlength="20" placeholder="1234567890">
					<small><?= _h('panel.ads.form_adsense_hint') ?></small>
				</div>
			</div>

			<div class="flt-size-row">
				<div class="form-group">
					<label><?= _h('panel.ads.th_weight') ?></label>
					<input type="number" id="adFormWeight" min="1" max="100" value="1">
				</div>
				<div class="form-group">
					<label><?= _h('panel.users.th_status') ?></label>
					<select id="adFormStatus" class="input">
						<option value="active"><?= _h('panel.ads.status_active') ?></option>
						<option value="paused"><?= _h('panel.ads.status_paused') ?></option>
					</select>
				</div>
			</div>
			<div class="flt-size-row">
				<div class="form-group">
					<label><?= _h('panel.ads.form_starts') ?></label>
					<input type="date" id="adFormStarts">
				</div>
				<div class="form-group">
					<label><?= _h('panel.ads.form_ends') ?></label>
					<input type="date" id="adFormEnds">
				</div>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('adFormModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="packageFormModal" data-guard="form">
	<div class="modal modal-md">
		<div class="modal-header">
			<h3><i class="fa-solid fa-tags"></i> <span id="packageFormTitle"><?= _h('panel.ads.package_form_title') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="savePackageForm()">
			<div id="packageFormMessage" class="auth-message"></div>
			<input type="hidden" id="packageFormId">
			<div class="form-group">
				<label><?= _h('common.name') ?></label>
				<input type="text" id="packageFormName" maxlength="120">
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.package_desc') ?></label>
				<textarea id="packageFormDesc" rows="2" class="auth-input"></textarea>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.th_kind') ?></label>
				<div class="radio-row">
					<label class="form-check"><input type="radio" name="packageFormKind" value="placement" checked data-fh-change="packageKindChanged()"><span><?= _h('panel.ads.kind_placement') ?></span></label>
					<label class="form-check"><input type="radio" name="packageFormKind" value="boost" data-fh-change="packageKindChanged()"><span><?= _h('panel.ads.kind_boost') ?></span></label>
				</div>
				<small id="packageFormKindHint"><?= _h('panel.ads.kind_placement_hint') ?></small>
			</div>
			<div class="form-group" id="packageFormZoneRow">
				<label><?= _h('panel.ads.th_zone') ?></label>
				<select id="packageFormZone" class="input"></select>
			</div>
			<div class="flt-size-row" id="packageFormPriorityRow">
				<div class="form-group">
					<label><?= _h('panel.ads.package_priority') ?></label>
					<input type="number" id="packageFormPriority" min="1" max="100" value="10">
					<small><?= _h('panel.ads.package_priority_hint') ?></small>
				</div>
				<div class="form-group" id="packageFormBonusCol" style="display:none;">
					<label><?= _h('panel.ads.package_bonus') ?></label>
					<input type="number" id="packageFormBonus" min="1" max="500" value="20">
					<small><?= _h('panel.ads.package_bonus_hint') ?></small>
				</div>
			</div>
			<?php ?>
			<div class="form-group" id="packageFormAddonsRow">
				<label><?= _h('panel.ads.package_addons') ?></label>
				<small><?= _h('panel.ads.package_addons_hint') ?></small>
				<div id="packageFormAddons" class="myad-addons"></div>
			</div>
			<div class="flt-size-row">
				<div class="form-group">
					<label><?= _h('panel.ads.package_days') ?></label>
					<input type="number" id="packageFormDays" min="1" value="30">
				</div>
				<div class="form-group">
					<label><?= _h('panel.ads.package_price') ?></label>
					<div class="flt-size-pair">
						<input type="text" inputmode="decimal" id="packageFormPrice" maxlength="12" placeholder="<?= _h('panel.ads.price_ph') ?>">
						<select id="packageFormCurrency" class="input" aria-label="<?= _h('panel.prem.currency') ?>"></select>
					</div>
				</div>
			</div>
			<div class="flt-size-row">
				<div class="form-group">
					<label><?= _h('panel.ads.package_sort') ?></label>
					<input type="number" id="packageFormSort" value="0">
				</div>
				<div class="form-group">
					<label class="form-check" style="margin-top:26px;">
						<input type="checkbox" id="packageFormEnabled" checked><span><?= _h('panel.lang.th_enabled') ?></span>
					</label>
				</div>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('packageFormModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="adRejectModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-circle-xmark"></i> <?= _h('panel.ads.reject_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="confirmAdReject()">
			<input type="hidden" id="adRejectId">
			<p><?= __('panel.ads.reject_q', ['name' => $slot('adRejectName')]) ?></p>
			<div class="form-group">
				<label><?= _h('panel.ads.reject_reason') ?></label>
				<textarea id="adRejectReason" rows="3" class="auth-input" maxlength="255"></textarea>
			</div>
			<?php ?>
			<div class="form-group" id="adRejectRefundRow" style="display:none;">
				<label class="form-check">
					<input type="checkbox" id="adRejectRefund"><span id="adRejectRefundLabel"></span>
				</label>
			</div>
			<p><small style="color:var(--text-muted)"><?= _h('panel.ads.reject_refund_note') ?></small></p>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('adRejectModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-danger"><?= _h('panel.ads.reject_confirm') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="adPauseModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-circle-pause"></i> <?= _h('panel.ads.pause_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="confirmAdPause()">
			<input type="hidden" id="adPauseId">
			<p><?= __('panel.ads.pause_q', ['name' => $slot('adPauseName')]) ?></p>
			<div class="form-group">
				<label><?= _h('panel.ads.reject_reason') ?></label>
				<textarea id="adPauseReason" rows="3" class="auth-input" maxlength="255"></textarea>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('adPauseModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.ads.pause') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="zoneAssignModal">
	<div class="modal">
		<div class="modal-header zone-assign-header">
			<div class="zone-assign-heading">
				<h3><i class="fa-solid fa-arrows-to-dot"></i> <?= _h('panel.ads.assign_title') ?></h3>
				<span id="zoneAssignLabel" class="zone-assign-label"></span>
			</div>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<input type="hidden" id="zoneAssignZone">
			<p style="color:var(--text-secondary); margin: 0 0 12px;"><?= _h('panel.ads.assign_intro') ?></p>
			<div id="zoneAssignList" class="zone-assign-list"></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('zoneAssignModal')"><?= _h('common.close') ?></button>
				<button type="button" class="btn btn-primary" data-fh-click="closeModal('zoneAssignModal'); openAdForm(null, document.getElementById('zoneAssignZone').value)">
					<i class="fa-solid fa-plus"></i> <?= _h('panel.ads.assign_new') ?>
				</button>
			</div>
		</div>
	</div>
</div>
