<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="confirmModal">
	<div class="modal modal-sm">
		<div class="modal-header">
			<h3><i class="fa-solid fa-circle-question" id="confirmIcon"></i> <span id="confirmTitle"><?= _h('panel.modal.confirm') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<p id="confirmMessage"><?= _h('panel.modal.are_you_sure') ?></p>
			<ul id="confirmNames" class="confirm-names" hidden></ul>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('confirmModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-danger" id="confirmBtn" data-fh-click="confirmAction()"><?= _h('panel.modal.confirm') ?></button>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="cmdPalette" aria-label="<?= _h('panel.cmd.aria') ?>">
	<div class="cmd-palette">
		<input type="text" id="cmdInput" class="cmd-input" role="combobox" aria-expanded="true" aria-controls="cmdResults" aria-autocomplete="list" placeholder="<?= _h('panel.cmd.placeholder') ?>" aria-label="<?= _h('panel.cmd.placeholder') ?>" autocomplete="off" spellcheck="false">
		<ul class="cmd-results" id="cmdResults" role="listbox" aria-label="<?= _h('panel.cmd.aria') ?>"></ul>
		<div class="cmd-hint"><kbd>↑</kbd><kbd>↓</kbd> <?= _h('panel.cmd.nav') ?> · <kbd>↵</kbd> <?= _h('panel.cmd.select') ?> · <kbd>esc</kbd> <?= _h('panel.cmd.close') ?></div>
	</div>
</div>

<div class="modal-bg" id="shortcutsModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-keyboard"></i> <?= _h('panel.sc.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<table class="shortcuts-table">
				<tr><td><kbd>Ctrl</kbd> / <kbd>⌘</kbd> + <kbd>K</kbd></td><td><?= _h('panel.sc.palette') ?></td></tr>
				<tr><td><kbd>/</kbd></td><td><?= _h('panel.sc.search') ?></td></tr>
				<?php if ($isAdmin): ?>
				<tr><td><kbd>g</kbd> <?= _h('panel.sc.then') ?> <kbd>d</kbd></td><td><?= _h('panel.nav.dashboard') ?></td></tr>
				<?php endif; ?>
				<?php if ($canBrowseAll): ?>
				<tr><td><kbd>g</kbd> <?= _h('panel.sc.then') ?> <kbd>f</kbd></td><td><?= _h('panel.nav.files') ?></td></tr>
				<?php endif; ?>
				<?php if ($isAdmin): ?>
				<tr><td><kbd>g</kbd> <?= _h('panel.sc.then') ?> <kbd>u</kbd></td><td><?= _h('panel.nav.users') ?></td></tr>
				<?php endif; ?>
				<?php if ($canModerationPanel): ?>
				<tr><td><kbd>g</kbd> <?= _h('panel.sc.then') ?> <kbd>m</kbd></td><td><?= _h('panel.nav.moderate') ?></td></tr>
				<?php endif; ?>
				<?php if ($isAdmin): ?>
				<tr><td><kbd>g</kbd> <?= _h('panel.sc.then') ?> <kbd>s</kbd></td><td><?= _h('panel.nav.settings') ?></td></tr>
				<?php endif; ?>
				<?php if ($canAudit): ?>
				<tr><td><kbd>g</kbd> <?= _h('panel.sc.then') ?> <kbd>a</kbd></td><td><?= _h('panel.nav.audit') ?></td></tr>
				<?php endif; ?>
				<tr><td><kbd>?</kbd></td><td><?= _h('panel.sc.help') ?></td></tr>
				<tr><td><kbd>Esc</kbd></td><td><?= _h('panel.sc.close') ?></td></tr>
			</table>
		</div>
	</div>
</div>
