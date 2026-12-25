<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg ad-crop-modal" id="adCropModal">
	<div class="modal modal-md">
		<div class="modal-header">
			<h3><i class="fa-solid fa-crop-simple"></i> <?= _h('panel.ads.crop_title') ?> <span id="adCropModalDims" style="color:var(--accent-text); font-size:0.85em;"></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="adCropCancel()"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="adCropApply()">
			<div class="ad-crop-stage">
				<div class="ad-crop-frame" id="adCropFrame" tabindex="0" role="application" aria-label="<?= _h('panel.ads.crop_frame') ?>">
					<img id="adCropImg" alt="" draggable="false">
					<div class="ad-crop-grid" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
					<div class="ad-crop-hintbar"><i class="fa-solid fa-up-down-left-right"></i> <?= _h('panel.ads.crop_dragbar') ?></div>
				</div>
			</div>
			<div class="ad-cropper-controls">
				<i class="fa-solid fa-magnifying-glass-minus"></i>
				<input type="range" id="adCropZoom" min="100" max="300" value="100" aria-label="<?= _h('panel.ads.crop_zoom') ?>">
				<i class="fa-solid fa-magnifying-glass-plus"></i>
				<button type="button" class="btn btn-sm" data-fh-click="adCropCenter()"><i class="fa-solid fa-rotate-left"></i> <?= _h('panel.ads.crop_reset') ?></button>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="adCropCancel()"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> <?= _h('panel.ads.crop_apply') ?></button>
			</div>
		</form>
	</div>
</div>
