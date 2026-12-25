<?php

if (!defined('APP_ROOT')) {
	exit;
}
$boxLimits = ['days' => SiteOptions::number('drop_box_days'), 'megabytes' => SiteOptions::number('drop_box_mb')];
?>
<div class="modal-bg" id="boxModal" data-guard="form" data-limits="<?= htmlspecialchars((string) json_encode($boxLimits), ENT_QUOTES, 'UTF-8') ?>">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-inbox"></i> <span id="boxTitle"></span></h3>
			<button class="btn-icon modal-close" type="button" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveBox()">
			<div id="boxMessage" class="auth-message"></div>
			<div class="form-group">
				<label for="boxName"><?= _h('panel.boxes.name') ?></label>
				<input type="text" id="boxName" maxlength="120" placeholder="<?= _h('panel.boxes.name_ph') ?>">
			</div>
			<div class="form-group">
				<label for="boxNote"><?= _h('panel.boxes.note') ?></label>
				<textarea id="boxNote" rows="3" maxlength="1000"></textarea>
				<small><?= _h('panel.boxes.note_hint') ?></small>
			</div>
			<div class="form-row">
				<div class="form-group">
					<label for="boxDays"><?= _h('panel.boxes.days') ?></label>
					<input type="number" id="boxDays" min="1" max="<?= $boxLimits['days'] ?>">
					<small><?= _h('panel.boxes.days_hint', ['n' => $boxLimits['days']]) ?></small>
				</div>
				<div class="form-group">
					<label for="boxMegabytes"><?= _h('panel.boxes.megabytes') ?></label>
					<input type="number" id="boxMegabytes" min="1" max="<?= $boxLimits['megabytes'] ?>">
					<small><?= _h('panel.boxes.up_to', ['n' => $boxLimits['megabytes']]) ?></small>
				</div>
				<div class="form-group">
					<label for="boxFiles"><?= _h('panel.boxes.max_files') ?></label>
					<input type="number" id="boxFiles" min="1" max="<?= DropBoxes::MAX_FILES ?>">
					<small><?= _h('panel.boxes.up_to', ['n' => DropBoxes::MAX_FILES]) ?></small>
				</div>
			</div>
			<div class="form-group">
				<label for="boxPassword"><?= _h('panel.boxes.password') ?></label>
				<input type="password" id="boxPassword" minlength="8" maxlength="1024" autocomplete="new-password">
				<?= passwordChecklist('box') ?>
				<input type="password" id="boxPassword2" placeholder="<?= _h('pwd.repeat') ?>" aria-label="<?= _h('pwd.repeat') ?>" maxlength="1024" style="margin-top:8px;" autocomplete="new-password">
				<div class="field-status" id="boxPassMatch"></div>
				<label class="form-check" id="boxClearRow" style="margin-top:8px;" hidden>
					<input type="checkbox" id="boxClear"><span><?= _h('panel.fo.clear_pw') ?></span>
				</label>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="leaveModal(this)"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>
