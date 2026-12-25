<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="sitePageModal" data-guard="form">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-file-pen"></i> <span id="sitePageTitle"></span></h3>
			<button class="btn-icon modal-close" type="button" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveSitePage()">
			<div class="site-page-bar">
				<div class="form-group">
					<label for="sitePageLanguage"><?= _h('common.language') ?></label>
					<select id="sitePageLanguage" class="input" data-fh-change="pickSitePageLanguage()"></select>
				</div>
				<button type="button" class="btn" data-fh-click="fillSitePage()"><i class="fa-solid fa-wand-magic-sparkles"></i> <?= _h('panel.pages.template') ?></button>
				<button type="button" class="btn" id="sitePagePreviewBtn" aria-pressed="false" data-fh-click="previewSitePage()"><i class="fa-solid fa-eye"></i> <?= _h('panel.pages.preview') ?></button>
			</div>
			<div class="form-group">
				<label for="sitePageBody"><?= _h('panel.pages.text') ?></label>
				<textarea id="sitePageBody" rows="16" maxlength="<?= SitePages::LONGEST ?>" spellcheck="true"></textarea>
				<div id="sitePagePreview" class="doc-view site-page-preview" tabindex="0" role="region" aria-label="<?= _h('panel.pages.preview') ?>" hidden></div>
				<small><?= _h('panel.pages.text_hint') ?></small>
			</div>
			<p class="field-warning" id="sitePageGaps" role="status" hidden></p>
			<details class="site-page-values">
				<summary><?= _h('panel.pages.values') ?></summary>
				<p><small><?= _h('panel.pages.values_hint') ?></small></p>
				<dl id="sitePageValues"></dl>
			</details>
			<div id="sitePageMessage" class="auth-message"></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="leaveModal(this)"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary" id="sitePageSave"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>
