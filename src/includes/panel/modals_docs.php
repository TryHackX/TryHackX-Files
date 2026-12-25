<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="docModal">
	<div class="modal modal-doc">
		<div class="modal-header">
			<h3><i class="fa-solid fa-book"></i> <span id="docModalTitle"></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div class="doc-view" id="docModalBody"><?= _h('common.loading') ?></div>
		</div>
	</div>
</div>
