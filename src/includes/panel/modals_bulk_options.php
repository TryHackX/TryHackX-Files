<?php

if (!defined('APP_ROOT')) {
	exit;
}
$keep = '<option value="">' . _h('panel.bo.keep') . '</option>';
?>
<div class="modal-bg" id="bulkOptionsModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-gear"></i> <?= _h('panel.bo.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveBulkOptions()">
			<div id="bulkOptionsMessage" class="auth-message"></div>
			<p id="boIntro"></p>
			<ul class="confirm-names" id="boNames"></ul>
			<p class="field-help"><?= _h('panel.bo.hint') ?></p>
			<div class="form-row">
				<div class="form-group">
					<label for="boExpiry"><?= _h('panel.fo.expiry') ?></label>
					<input type="number" id="boExpiry" min="0" max="36500" placeholder="<?= _h('panel.bo.keep') ?>">
					<small><?= _h('panel.bo.expiry_hint') ?></small>
				</div>
				<div class="form-group">
					<label for="boMaxDl"><?= _h('panel.fo.max_dl') ?></label>
					<input type="number" id="boMaxDl" min="0" placeholder="<?= _h('panel.bo.keep') ?>">
					<small><?= _h('panel.bo.max_hint') ?></small>
				</div>
			</div>
			<div class="form-group">
				<label for="boLimitAction"><?= _h('panel.fo.on_limit') ?></label>
				<select id="boLimitAction" class="input">
					<?= $keep ?>
					<option value="keep"><?= _h('panel.fo.on_limit_keep') ?></option>
					<option value="delete"><?= _h('panel.fo.on_limit_delete') ?></option>
				</select>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label for="boOneTime"><?= _h('panel.bo.onetime') ?></label>
					<select id="boOneTime" class="input">
						<?= $keep ?>
						<option value="on"><?= _h('panel.bo.on') ?></option>
						<option value="off"><?= _h('panel.bo.off') ?></option>
					</select>
				</div>
				<div class="form-group">
					<label for="boPasswordAction"><?= _h('panel.fo.password') ?></label>
					<select id="boPasswordAction" class="input">
						<?= $keep ?>
						<option value="set"><?= _h('panel.bo.pw_set') ?></option>
						<option value="clear"><?= _h('panel.bo.pw_clear') ?></option>
					</select>
				</div>
			</div>
			<div class="form-group" id="boPasswordFields" hidden>
				<input type="password" id="boPassword" placeholder="<?= _h('panel.bo.pw_new') ?>" aria-label="<?= _h('panel.bo.pw_new') ?>" minlength="8" maxlength="1024" autocomplete="new-password">
				<?= passwordChecklist('bo') ?>
				<input type="password" id="boPassword2" placeholder="<?= _h('pwd.repeat') ?>" aria-label="<?= _h('pwd.repeat') ?>" maxlength="1024" style="margin-top:8px;" autocomplete="new-password">
				<div class="field-status" id="boPassMatch"></div>
			</div>
			<div class="form-group" id="boCollectionRow">
				<label for="boCollection"><?= _h('panel.atc.title') ?></label>
				<select id="boCollection" class="input"><option value=""><?= _h('panel.bo.collection_none') ?></option></select>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('bulkOptionsModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>
