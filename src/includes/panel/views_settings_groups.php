<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="settings-section">
		<div class="section-head" style="margin-bottom: 10px;">
			<h2 style="margin:0;"><i class="fa-solid fa-users"></i> <?= _h('panel.users.groups') ?></h2>
			<button type="button" class="btn btn-primary" data-fh-click="openGroupForm()">
				<i class="fa-solid fa-plus"></i> <?= _h('panel.grp.add') ?>
			</button>
		</div>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.set.groups_intro') ?></p>

		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th class="col-primary"><?= _h('common.name') ?></th>
						<th><?= _h('panel.grp.th_max_file') ?></th>
						<th><?= _h('panel.grp.th_files_session') ?></th>
						<th><?= _h('panel.grp.th_updown') ?></th>
						<th><?= _h('panel.grp.th_perms') ?></th>
						<th><?= _h('panel.grp.th_members') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="settingsGroupsBody"><tr><td colspan="7" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
			<div class="pagination" id="groupsPagination"></div>
		</div>
		<p style="margin-top:12px;"><small style="color:var(--text-muted)"><?= _h('panel.grp.guest_note') ?></small></p>
	</div>
