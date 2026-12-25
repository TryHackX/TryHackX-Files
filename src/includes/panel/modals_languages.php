<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="languageDuplicateModal" data-guard="form">
	<div class="modal modal-sm">
		<div class="modal-header">
			<h3><i class="fa-solid fa-copy"></i> <?= _h('panel.lang.duplicate') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="submitDuplicateLanguage()">
			<div id="languageDuplicateMessage" class="auth-message"></div>
			<p style="color:var(--text-muted); font-size:0.87rem; margin:0 0 14px;">
				<?= __('panel.lang.duplicate_intro', ['code' => '<strong id="ldSource">—</strong>']) ?>
			</p>
			<?php ?>
			<div class="form-group">
				<label for="ldCode"><?= _h('panel.lang.new_code') ?></label>
				<div class="lang-code-row">
					<span class="lang-code-from" id="ldSourceBadge">—</span>
					<i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
					<input type="text" id="ldCode" class="lang-code-input" maxlength="3" autocomplete="off"
						spellcheck="false" placeholder="<?= _h('panel.lang.code_ph') ?>">
				</div>
				<small><?= _h('panel.lang.code_hint') ?></small>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('languageDuplicateModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.lang.duplicate') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="languageUploadModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-language"></i> <?= _h('panel.lang.add') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="submitLanguageUpload()">
			<div id="languageUploadMessage" class="auth-message"></div>
			<ul class="lang-report" id="langReport" hidden></ul>
			<p style="color:var(--text-muted); font-size:0.87rem; margin:0 0 16px;"><?= _h('panel.lang.upload_intro') ?></p>

			<div class="lang-step">
				<span class="lang-step-num">1</span>
				<div class="lang-step-body">
					<h4><?= _h('panel.lang.step_template') ?></h4>
					<p><?= _h('panel.lang.template_hint') ?></p>
					<button type="button" class="btn" data-fh-click="downloadLanguageTemplate()">
						<i class="fa-solid fa-download"></i> <?= _h('panel.lang.template') ?>
					</button>
				</div>
			</div>

			<div class="lang-step">
				<span class="lang-step-num">2</span>
				<div class="lang-step-body">
					<h4><?= _h('panel.lang.step_code') ?></h4>
					<div class="form-group">
						<input type="text" id="langCode" maxlength="3" aria-label="<?= _h('panel.lang.step_code') ?>" placeholder="<?= _h('panel.lang.code_ph') ?>"
							style="max-width:150px;" autocomplete="off" data-fh-input="onLanguageCodeInput()">
						<div class="lang-code-name" id="langCodeName"></div>
						<small><?= _h('panel.lang.code_hint') ?></small>
					</div>
					<div class="lang-suggestions" id="langSuggestions"></div>
				</div>
			</div>

			<div class="lang-step">
				<span class="lang-step-num">3</span>
				<div class="lang-step-body">
					<h4><?= _h('panel.lang.step_file') ?></h4>
					<div class="form-group">
						<input type="file" id="langFile" aria-label="<?= _h('panel.lang.step_file') ?>" accept=".json,application/json" class="input" data-fh-change="onLanguageFilePicked()">
						<small id="langFileInfo"><?= _h('panel.lang.file_hint') ?></small>
					</div>
					<label class="form-check" id="langKeepRow" hidden>
						<input type="checkbox" id="langKeep" checked>
						<span><?= _h('panel.lang.keep') ?></span>
					</label>
				</div>
			</div>

			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('languageUploadModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.lang.install') ?></button>
			</div>
		</form>
	</div>
</div>

