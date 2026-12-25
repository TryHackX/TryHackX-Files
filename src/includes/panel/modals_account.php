<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="passwordConfirmModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-lock"></i> <span id="pwdConfirmTitle"><?= _h('panel.modal.pw_required') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<p id="pwdConfirmMessage"><?= _h('panel.modal.pw_required_msg') ?></p>
			<form data-fh-submit="submitPasswordConfirm()">
				<div class="form-group">
					<label><?= _h('panel.modal.password') ?></label>
					<input type="password" id="confirmPasswordInput" class="auth-input" required maxlength="1024" autocomplete="current-password">
				</div>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('passwordConfirmModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-primary"><?= _h('panel.modal.confirm') ?></button>
				</div>
			</form>
		</div>
	</div>
</div>

<div class="modal-bg" id="recoveryCodesModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-life-ring"></i> <?= _h('panel.2fa.rc_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="recoveryCodesMessage" class="auth-message"></div>

			<form id="rcConfirmView" novalidate data-fh-submit="submitRecoveryCodes()">
				<p style="color:var(--text-secondary); margin-bottom:14px;"><?= _h('panel.2fa.rc_regen_warn') ?> <?= _h('panel.2fa.access_note') ?></p>
				<div class="form-group">
					<label for="rcPassword"><?= _h('panel.modal.password') ?></label>
					<input type="password" id="rcPassword" maxlength="1024" autocomplete="current-password" placeholder="<?= _h('auth.password') ?>">
				</div>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('recoveryCodesModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-primary"><?= _h('panel.2fa.rc_regenerate') ?></button>
				</div>
			</form>

			<div id="rcListView" data-guard="secret" style="display:none;">
				<p style="color:var(--text-secondary); margin-bottom:12px;"><?= _h('panel.2fa.rc_save_now') ?></p>
				<div class="recovery-codes" id="rcCodes"></div>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="copyRecoveryCodes()"><i class="fa-solid fa-copy"></i> <?= _h('common.copy') ?></button>
					<button type="button" class="btn" data-fh-click="downloadRecoveryCodes()"><i class="fa-solid fa-download"></i> <?= _h('panel.2fa.rc_download') ?></button>
					<button type="button" class="btn btn-primary" data-fh-click="closeModal('recoveryCodesModal'); load2faStatus();"><?= _h('common.close') ?></button>
				</div>
			</div>
		</div>
	</div>
</div>
