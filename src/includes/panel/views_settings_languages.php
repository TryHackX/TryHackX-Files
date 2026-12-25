<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="settings-section">
		<div class="section-head" style="margin-bottom: 10px;">
			<h2 style="margin:0;"><i class="fa-solid fa-language"></i> <?= _h('panel.lang.tab') ?></h2>
			<button type="button" class="btn btn-primary" data-fh-click="openLanguageUpload()">
				<i class="fa-solid fa-upload"></i> <?= _h('panel.lang.add') ?>
			</button>
		</div>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.lang.intro') ?></p>

		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th><?= _h('common.language') ?></th>
						<th><?= _h('panel.lang.th_code') ?></th>
						<th><?= _h('panel.lang.th_coverage') ?></th>
						<th><?= _h('panel.lang.th_enabled') ?></th>
						<th title="<?= _h('panel.lang.th_switcher_hint') ?>"><?= _h('panel.lang.th_switcher') ?></th>
						<th title="<?= _h('panel.lang.th_users_hint') ?>"><?= _h('panel.lang.th_users') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="languagesBody"><tr><td colspan="7" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
		<p style="margin-top:12px;"><small style="color:var(--text-muted)"><?= _h('panel.lang.builtin_note') ?></small></p>
	</div>
