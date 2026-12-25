<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="createCollectionModal" data-guard="form">
	<div class="modal">
		<div class="modal-header" id="ccModalHeader">
			<h3><i class="fa-solid fa-box-archive"></i> <?= _h('panel.cc.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="createCollectionMessage" class="auth-message"></div>
			<form id="ccFormView" novalidate data-fh-submit="submitCreateCollection()">
				<div class="form-group">
					<label><?= _h('panel.cc.name') ?></label>
					<input type="text" id="ccName" maxlength="255" placeholder="<?= _h('panel.cc.name_ph') ?>">
				</div>
				<p style="color:var(--text-muted);font-size:.9rem;"><?= _h('panel.cc.selected') ?> <strong id="ccCount" style="color:var(--text)">0</strong></p>

				<div class="form-row">
					<div class="form-group">
						<label><?= _h('panel.fo.expiry') ?></label>
						<input type="number" id="ccExpiry" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
						<small><?= _h('panel.cc.expiry_hint') ?></small>
					</div>
					<div class="form-group">
						<label><?= _h('panel.fo.max_dl') ?></label>
						<input type="number" id="ccMaxDl" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
					</div>
				</div>
				<div class="form-group">
					<label class="form-check">
						<input type="checkbox" id="ccOneTime"><span><i class="fa-solid fa-fire" style="color:#f97316"></i> <?= _h('panel.fo.onetime') ?></span>
					</label>
					<small><?= _h('panel.cc.onetime_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.cc.password') ?></label>
					<input type="password" id="ccPassword" placeholder="<?= _h('panel.cc.pw_none') ?>" minlength="8" maxlength="1024"
						autocomplete="new-password">
					<?= passwordChecklist('cc') ?>
					<input type="password" id="ccPassword2" placeholder="<?= _h('pwd.repeat') ?>" aria-label="<?= _h('pwd.repeat') ?>" maxlength="1024" style="margin-top:8px;"
						autocomplete="new-password">
					<div class="field-status" id="ccPassMatch"></div>
				</div>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('createCollectionModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-primary"><?= _h('panel.cc.create') ?></button>
				</div>
			</form>
			<div id="ccResultView" class="qr-result" style="display:none;">
				<h3><?= _h('home.collection_created') ?></h3>
				<?php ?>
				<p id="ccResultHint"><?= _h('home.collection_hint_copy') ?></p>
				<div id="ccRejected" class="cc-rejected" style="display:none;">
					<strong><i class="fa-solid fa-triangle-exclamation"></i> <?= _h('panel.cc.rejected_title') ?></strong>
					<p id="ccRejectedNames"></p>
					<small><?= _h('panel.cc.rejected_hint') ?></small>
				</div>
				<div class="qr-holder" id="ccQr"></div>
				<div class="qr-link" id="ccUrl"></div>
				<div class="qr-actions">
					<a href="#" target="_blank" class="btn" id="ccOpenBtn"><i class="fa-solid fa-up-right-from-square"></i> <?= _h('qr.open') ?></a>
					<button type="button" class="btn" data-fh-click="copyCollectionResult(event)"><i class="fa-solid fa-copy"></i> <?= _h('common.copy') ?></button>
					<button type="button" class="btn" id="ccEditBtn" data-fh-click="editCreatedCollection()"><i class="fa-solid fa-gear"></i> <?= _h('qr.edit') ?></button>
					<button type="button" class="btn" data-fh-click="closeModal('createCollectionModal')"><?= _h('common.close') ?></button>
				</div>
			</div>
		</div>
	</div>
</div>
