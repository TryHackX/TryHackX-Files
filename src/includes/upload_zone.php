<div class="drop-zone" id="dropZone" role="group" aria-label="<?= _h('home.upload_title') ?>">
	<svg class="drop-zone-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"
		stroke-width="1.5">
		<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
		<polyline points="17 8 12 3 7 8" />
		<line x1="12" y1="3" x2="12" y2="15" />
	</svg>
	<p class="drop-zone-text"><?= _h('home.drop_text') ?> <button type="button" class="drop-zone-browse" id="browseBtn"><?= _h('home.drop_browse') ?></button></p>
	<?php ?>
	<input type="file" id="fileInput" class="visually-hidden" multiple tabindex="-1" aria-hidden="true">
	<?php if (SiteOptions::on('upload_folders')): ?>
		<p class="drop-zone-more">
			<button type="button" class="drop-zone-browse" id="folderBtn"><?= _h('home.drop_folder') ?></button>
			<span><?= _h('home.drop_paste') ?></span>
		</p>
		<input type="file" id="folderInput" class="visually-hidden" webkitdirectory multiple tabindex="-1" aria-hidden="true">
	<?php endif; ?>
</div>
<?php if (($uploadConsent = SitePages::consent('legal.upload')) !== ''): ?>
	<p class="consent-note"><?= $uploadConsent ?></p>
<?php endif; ?>
