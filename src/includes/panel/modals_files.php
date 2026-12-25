<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="fileOptionsModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-gear"></i> <?= _h('panel.fo.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveFileOptions()">
			<div id="fileOptionsMessage" class="auth-message"></div>
			<div id="foClosed" class="alert alert-warning" style="display:none;"></div>
			<input type="hidden" id="foFileId">
			<div class="form-group">
				<label><?= _h('panel.fo.expiry') ?></label>
				<input type="number" id="foExpiry" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
				<small><?= _h('panel.fo.expiry_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.fo.max_dl') ?></label>
				<input type="number" id="foMaxDl" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
				<small id="foDownloaded"></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.fo.on_limit') ?></label>
				<select id="foLimitAction" class="input">
					<option value="keep"><?= _h('panel.fo.on_limit_keep') ?></option>
					<option value="delete"><?= _h('panel.fo.on_limit_delete') ?></option>
				</select>
				<small><?= _h('panel.fo.on_limit_hint') ?></small>
			</div>
			<div class="form-group">
				<label class="form-check">
					<input type="checkbox" id="foOneTime"><span><i class="fa-solid fa-fire" style="color:#f97316"></i> <?= _h('panel.fo.onetime') ?></span>
				</label>
				<small><?= _h('panel.fo.onetime_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.fo.password') ?></label>
				<input type="password" id="foPassword" placeholder="<?= _h('panel.fo.password_ph') ?>" minlength="8" maxlength="1024"
					autocomplete="new-password">
				<?= passwordChecklist('fo') ?>
				<input type="password" id="foPassword2" placeholder="<?= _h('pwd.repeat') ?>" aria-label="<?= _h('pwd.repeat') ?>" maxlength="1024" style="margin-top:8px;"
					autocomplete="new-password">
				<div class="field-status" id="foPassMatch"></div>
				<small><?= _h(FilePasswords::namesHidden() ? 'pwset.name_hidden' : 'pwset.name_visible') ?></small>
				<label class="form-check" id="foClearPwRow" style="margin-top:8px;">
					<input type="checkbox" id="foClearPw"><span><?= _h('panel.fo.clear_pw') ?></span>
				</label>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('fileOptionsModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="collSettingsModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-gear"></i> <?= _h('panel.cc.edit_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveCollectionSettings()">
			<div id="collSettingsMessage" class="auth-message"></div>
			<div id="csClosed" class="alert alert-warning" style="display:none;"></div>
			<input type="hidden" id="csId">
			<div class="form-group">
				<label><?= _h('panel.cc.name') ?></label>
				<input type="text" id="csName" maxlength="255" placeholder="<?= _h('panel.cc.name_ph') ?>">
			</div>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.fo.expiry') ?></label>
					<input type="number" id="csExpiry" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
					<small><?= _h('panel.cc.expiry_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.fo.max_dl') ?></label>
					<input type="number" id="csMaxDl" min="0" placeholder="<?= _h('panel.fo.expiry_ph') ?>">
					<small id="csDownloaded"></small>
				</div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.fo.on_limit') ?></label>
				<select id="csLimitAction" class="input">
					<option value="keep"><?= _h('panel.cc.on_limit_keep') ?></option>
					<option value="delete"><?= _h('panel.fo.on_limit_coll_delete') ?></option>
				</select>
				<small><?= _h('panel.fo.on_limit_coll_hint') ?></small>
			</div>
			<div class="form-group">
				<label class="form-check">
					<input type="checkbox" id="csOneTime"><span><i class="fa-solid fa-fire" style="color:#f97316"></i> <?= _h('panel.fo.onetime') ?></span>
				</label>
				<small><?= _h('panel.cc.onetime_hint') ?></small>
			</div>
			<div class="form-group" id="csClearPwRow" style="display:none;">
				<label class="form-check">
					<input type="checkbox" id="csClearPw"><span><?= _h('panel.cc.pw_clear') ?></span>
				</label>
			</div>
			<div class="form-group">
				<label><?= _h('panel.cc.password') ?></label>
				<input type="password" id="csPassword" placeholder="<?= _h('panel.cc.pw_keep') ?>" minlength="8" maxlength="1024" autocomplete="new-password">
				<?= passwordChecklist('cs') ?>
				<input type="password" id="csPassword2" placeholder="<?= _h('pwd.repeat') ?>" aria-label="<?= _h('pwd.repeat') ?>" maxlength="1024" style="margin-top:8px;" autocomplete="new-password">
				<div class="field-status" id="csPassMatch"></div>
			</div>
			<?php ?>
			<div class="form-group">
				<label><i class="fa-solid fa-list-ol"></i> <?= _h('panel.cs.files_title') ?></label>
				<small><?= _h('panel.cs.files_hint') ?></small>
				<div id="csFilesList" class="cs-files-list"></div>
				<div id="csOrderStatus" class="visually-hidden" aria-live="polite"></div>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('collSettingsModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="fileDownloadModal">
	<div class="modal modal-sm">
		<div class="modal-header">
			<h3><i class="fa-solid fa-lock"></i> <?= _h('pwprompt.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="submitFileDownloadPassword()">
			<p style="color:var(--text-secondary); margin-bottom:14px;"><?= _h('pwprompt.subtitle') ?></p>
			<div id="fdError" class="auth-message"></div>
			<div class="form-group">
				<input type="password" id="fdPassword" maxlength="1024" placeholder="<?= _h('pwprompt.placeholder') ?>" aria-label="<?= _h('pwprompt.placeholder') ?>" autocomplete="current-password">
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('fileDownloadModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><i class="fa-solid fa-download"></i> <?= _h('pwprompt.submit') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="collZipModal">
	<div class="modal modal-md">
		<div class="modal-header">
			<h3><i class="fa-solid fa-lock"></i> <?= _h('panel.coll.zip_tooltip') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="submitCollectionZipPassword()">
			<p id="czIntro" style="color:var(--text-secondary); margin-bottom:14px;"><?= _h('panel.cc.pw_required_download') ?></p>
			<div id="czError" class="auth-message"></div>
			<div class="form-group" id="czCollectionPasswordWrap">
				<input type="password" id="czPassword" maxlength="1024" placeholder="<?= _h('collection.password_ph') ?>" aria-label="<?= _h('collection.password_ph') ?>" autocomplete="current-password">
			</div>
			<div id="czMemberPasswords" hidden></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('collZipModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn" id="czSkipBtn" data-fh-click="submitCollectionZipPassword(true)" hidden><?= _h('fpw.skip_zip') ?></button>
				<button type="submit" class="btn btn-primary" id="czSubmitBtn"><i class="fa-solid fa-unlock"></i> <?= _h('collection.unlock') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="collLockedModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-lock"></i> <?= _h('panel.cc.locked_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="continueLockedFiles()">
			<p style="color:var(--text-secondary); margin-bottom:14px;"><?= _h('panel.cc.locked_intro') ?></p>
			<div id="clLockedMessage" class="auth-message"></div>
			<div id="clLockedList"></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('collLockedModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn" id="clSkipBtn" data-fh-click="continueLockedFiles(true)" hidden><?= _h('fpw.skip_files') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.cc.continue') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="addToCollectionModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-folder-plus"></i> <?= _h('panel.atc.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="submitAddToCollection()">
			<div id="addToCollectionMessage" class="auth-message"></div>
			<p style="color:var(--text-secondary); margin:0 0 14px;">
				<?= __('panel.atc.intro', ['name' => $slot('atcFileName')]) ?>
			</p>

			<div>
				<input type="search" class="chip-search" id="atcSearch" autocomplete="off"
					placeholder="<?= _h('panel.atc.search_ph') ?>" aria-label="<?= _h('panel.atc.search_ph') ?>" data-fh-input="renderAddToCollectionList()">
				<small id="atcHint" style="display:block; margin:8px 0 6px; color:var(--text-muted);"></small>
				<div class="atc-list" id="atcList"></div>
			</div>

			<div class="form-group" id="atcPasswordRow" style="display:none; margin-top:14px;">
				<label><?= _h('panel.cc.locked_ph') ?></label>
				<input type="password" id="atcPassword" maxlength="1024" autocomplete="off" placeholder="<?= _h('panel.cc.locked_ph') ?>">
				<small><?= _h('panel.atc.password_hint') ?></small>
			</div>

			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('addToCollectionModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary is-inactive" id="atcSubmit">
					<i class="fa-solid fa-check"></i> <?= _h('panel.atc.add') ?>
				</button>
			</div>
		</form>
	</div>
</div>
