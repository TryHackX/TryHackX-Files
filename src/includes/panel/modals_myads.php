<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="myAdFormModal" data-guard="form">
	<div class="modal modal-md">
		<div class="modal-header">
			<h3><i class="fa-solid fa-rectangle-ad"></i> <span id="myAdFormTitle"><?= _h('panel.myads.form_title') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveMyAdForm()">
			<div id="myAdFormMessage" class="auth-message"></div>
			<input type="hidden" id="myAdFormId">
			<input type="hidden" id="myAdFormPackage">
			<p id="myAdFormPackageInfo" style="color:var(--text-secondary); margin: 0 0 14px;"></p>
			<div class="form-group">
				<label><?= _h('panel.ads.form_name') ?></label>
				<input type="text" id="myAdFormName" maxlength="120">
				<small><?= _h('panel.ads.form_name_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.form_upload') ?></label>
				<?php ?>
				<?= $adUploader('myAdForm') ?>
				<div id="myAdFormPreview" class="ad-form-preview"></div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.form_target') ?></label>
				<input type="url" id="myAdFormTargetUrl" maxlength="500" placeholder="https://...">
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.form_alt') ?></label>
				<input type="text" id="myAdFormAlt" maxlength="200">
			</div>

			<?php ?>
			<div class="form-group" id="myAdFormAddonsBox" style="display:none;">
				<label><i class="fa-solid fa-location-dot"></i> <?= _h('panel.myads.addons_title') ?></label>
				<small><?= _h('panel.myads.addons_hint') ?></small>
				<div id="myAdFormAddons" class="myad-addons"></div>
				<div class="myad-total" id="myAdFormTotal"></div>
			</div>

			<p><small style="color:var(--text-muted)"><?= _h('panel.myads.form_review_note') ?></small></p>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('myAdFormModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><span id="myAdFormSubmitLabel"><?= _h('panel.myads.form_submit') ?></span></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="myAdRenewModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-rotate-right"></i> <?= _h('panel.myads.renew_title') ?> <span id="myAdRenewName" style="color:var(--accent-text)"></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<input type="hidden" id="myAdRenewAdId">
			<p style="color:var(--text-secondary); margin: 0 0 12px;"><?= _h('panel.myads.renew_intro') ?></p>
			<div id="myAdRenewList" class="myad-addons"></div>
			<small id="myAdRenewNote" style="color:var(--text-muted)"></small>
			<div class="myad-total" id="myAdRenewTotal"></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('myAdRenewModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-primary" data-fh-click="confirmMyAdRenew(this)"><i class="fa-solid fa-credit-card"></i> <?= _h('panel.myads.renew_confirm') ?></button>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="myAdBoostModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-bolt"></i> <?= _h('panel.myads.boost_title') ?> <span id="myAdBoostName" style="color:var(--accent-text)"></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<input type="hidden" id="myAdBoostAdId">
			<p style="color:var(--text-secondary); margin: 0 0 12px;"><?= _h('panel.myads.boost_intro') ?></p>
			<p id="myAdBoostWarning" class="field-warning" hidden></p>
			<div id="myAdBoostList" class="zone-assign-list"></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('myAdBoostModal')"><?= _h('common.close') ?></button>
			</div>
		</div>
	</div>
</div>
