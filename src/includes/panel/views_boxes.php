<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="section-head">
		<p class="field-help"><?= _h('panel.boxes.intro') ?></p>
		<button type="button" class="btn btn-primary" data-fh-click="openBox()"><i class="fa-solid fa-plus"></i> <?= _h('panel.boxes.add') ?></button>
	</div>
	<div class="table-wrap">
		<table class="files-table">
			<thead>
				<tr>
					<th class="col-primary"><?= _h('panel.boxes.th_box') ?></th>
					<th class="col-date"><?= _h('panel.boxes.th_until') ?></th>
					<th><?= _h('panel.boxes.th_space') ?></th>
					<th><?= _h('panel.dash.files') ?></th>
					<th class="col-actions"><?= _h('common.actions') ?></th>
				</tr>
			</thead>
			<tbody id="boxesBody"><tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
		</table>
	</div>
