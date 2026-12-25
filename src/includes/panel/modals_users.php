<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="createUserModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-user-plus"></i> <?= _h('panel.modal.create_user') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" data-fh-submit="createUser()">
			<div id="createUserMessage" class="auth-message"></div>
			<div class="form-group">
				<label><?= _h('panel.modal.username') ?></label>
				<input type="text" id="newUsername" required minlength="<?= InputLimits::usernameMin() ?>" maxlength="<?= InputLimits::usernameMax() ?>" pattern="[A-Za-z0-9_.\-]{<?= InputLimits::usernameMin() ?>,<?= InputLimits::usernameMax() ?>}" title="<?= htmlspecialchars(InputLimits::usernameRule(), ENT_QUOTES) ?>">
			</div>
			<div class="form-group">
				<label><?= _h('panel.users.th_email') ?></label>
				<input type="email" id="newEmail" required maxlength="<?= InputLimits::emailMax() ?>" autocomplete="off">
				<div class="field-status" id="newEmailStatus"></div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.modal.password') ?></label>
				<input type="password" id="newPassword" required minlength="<?= InputLimits::accountPasswordMin() ?>" maxlength="<?= InputLimits::accountPasswordMax() ?>" autocomplete="new-password">
				<?= passwordChecklist('new', InputLimits::accountPasswordMin()) ?>
				<input type="password" id="newPassword2" maxlength="<?= InputLimits::accountPasswordMax() ?>" placeholder="<?= _h('pwd.repeat') ?>" aria-label="<?= _h('pwd.repeat') ?>" style="margin-top:8px;" autocomplete="new-password">
				<div class="field-status" id="newPassMatch"></div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.modal.role') ?></label>
				<select id="newRole">
					<option value="user"><?= _h('panel.users.role_user') ?></option>
					<option value="moderator"><?= _h('panel.users.role_moderator') ?></option>
					<option value="admin"><?= _h('panel.users.role_admin') ?></option>
				</select>
			</div>
			<div class="form-group">
				<label class="form-check">
					<input type="checkbox" id="newAutoActivate" checked>
					<span><?= _h('panel.modal.autoactivate') ?></span>
				</label>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('createUserModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('panel.modal.create_user_btn') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="manageUserModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-pen"></i> <?= _h('panel.mu.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="saveManageUser()">
			<div id="manageUserMessage" class="auth-message"></div>
			<input type="hidden" id="muUserId">
			<p><?= __('panel.mu.user', ['name' => $slot('muUserName')]) ?></p>
			<p class="field-help" id="muTerms" hidden></p>
			<div class="form-group">
				<label><?= _h('panel.mu.role') ?></label>
				<select id="muRole" data-fh-change="onManageRoleChange()">
					<option value="user"><?= _h('panel.users.role_user') ?></option>
					<option value="moderator"><?= _h('panel.users.role_moderator') ?></option>
					<option value="admin"><?= _h('panel.users.role_admin') ?></option>
				</select>
			</div>
			<p class="prem-csp-note" id="muModeratorGroupNote" style="display:none;">
				<i class="fa-solid fa-user-shield"></i> <?= _h('panel.mu.moderator_group_note') ?>
			</p>
			<p class="prem-csp-note" id="muAdminPermissionsNote" style="display:none;">
				<i class="fa-solid fa-shield-halved"></i> <?= _h('panel.mu.staff_profile_admin') ?>
			</p>
			<div class="form-group">
				<label><?= _h('panel.mu.storage') ?></label>
				<input type="number" id="muStorage" min="0" placeholder="<?= _h('panel.mu.storage_ph') ?>">
				<small><?= _h('panel.mu.storage_hint') ?></small>
			</div>
			<div class="form-group">
				<label for="muEmail"><?= _h('panel.mu.email') ?></label>
				<input type="email" id="muEmail" maxlength="<?= InputLimits::HARD_EMAIL_MAX ?>" autocomplete="off">
				<small id="muEmailPending" hidden></small>
				<small><?= _h('panel.mu.email_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.mu.reset_pw') ?></label>
				<input type="password" id="muPassword" placeholder="<?= _h('panel.mu.reset_pw_ph') ?>" minlength="<?= InputLimits::accountPasswordMin() ?>" maxlength="<?= InputLimits::accountPasswordMax() ?>"
					autocomplete="new-password">
				<?= passwordChecklist('mu', InputLimits::accountPasswordMin()) ?>
				<input type="password" id="muPassword2" placeholder="<?= _h('panel.mu.reset_pw2_ph') ?>" aria-label="<?= _h('panel.mu.reset_pw2_ph') ?>" maxlength="<?= InputLimits::accountPasswordMax() ?>" style="margin-top:8px;"
					autocomplete="new-password">
				<div class="field-status" id="muPassMatch"></div>
				<small><?= _h('panel.mu.reset_pw_hint') ?></small>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('manageUserModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="setUserGroupModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-users"></i> <?= _h('panel.grp.set_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="confirmSetUserGroup()">
			<div id="setUserGroupMessage" class="auth-message"></div>
			<input type="hidden" id="sugUserId">
			<p><?= __('panel.mu.user', ['name' => $slot('sugUserName')]) ?></p>
			<div class="form-group">
				<label><?= _h('panel.grp.group') ?></label>
				<select id="sugGroupSelect" data-fh-change="renderGroupPreview()"></select>
				<small><?= _h('panel.grp.plan_group_hint') ?></small>
			</div>
			<div class="alert" id="sugPaidNote" hidden>
				<i class="fa-solid fa-clock"></i> <span id="sugPaidText"></span>
				<label class="form-check" id="sugForeverRow" hidden>
					<input type="checkbox" id="sugForever"><span><?= _h('panel.grp.paid_forever') ?></span>
				</label>
			</div>

			<div class="perm-preview">
				<h4><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.grp.preview_title') ?></h4>
				<div id="sugPreviewBody"></div>
			</div>

			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('setUserGroupModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="userActionModal">
	<div class="modal">
		<div class="modal-header">
			<h3 id="userActionTitle"><?= _h('panel.modal.user_action') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="userActionMessage" class="auth-message"></div>
			<p id="userActionMessageText"></p>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('userActionModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-danger" data-fh-click="executeUserAction()"><?= _h('panel.modal.confirm') ?></button>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="advancedBanModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-ban"></i> <?= _h('panel.modal.ban_user') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="executeAdvancedBan()">
			<p><?= __('panel.modal.ban_opts', ['name' => $slot('banTargetUser')]) ?></p>
			<input type="hidden" id="banTargetId">
			<div class="form-group">
				<label class="form-check"><input type="checkbox" id="banEmail" checked><span><?= _h('panel.modal.ban_email') ?></span></label>
			</div>
			<div class="form-group">
				<label class="form-check"><input type="checkbox" id="banName"><span><?= _h('panel.modal.ban_name') ?></span></label>
			</div>
			<div class="form-group">
				<label class="form-check"><input type="checkbox" id="banIP"><span id="banIPLabel"><?= _h('panel.modal.ban_ip') ?></span></label>
			</div>
			<div class="form-group">
				<label for="advBanReason"><?= _h('panel.modal.reason') ?></label>
				<input type="text" id="advBanReason" maxlength="255" placeholder="<?= _h('panel.modal.reason_ph') ?>" class="auth-input" style="margin-top:5px;">
				<small><?= _h('panel.modal.reason_shown') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.modal.duration') ?></label>
				<select id="advBanDuration" class="auth-input">
					<option value="0"><?= _h('panel.modal.permanent') ?></option>
					<option value="3600"><?= _h('panel.modal.1h') ?></option>
					<option value="86400"><?= _h('panel.modal.24h') ?></option>
					<option value="604800"><?= _h('panel.modal.7d') ?></option>
					<option value="2592000"><?= _h('panel.modal.30d') ?></option>
				</select>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('advancedBanModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-danger"><?= _h('panel.modal.confirm_ban') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="ipBansModal">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-ban"></i> <?= _h('panel.modal.bans_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="ipBansMessage" class="auth-message"></div>
			<div id="ipBansContent">
				<div class="filters">
					<input type="search" class="search" id="ipBansSearch" maxlength="100" placeholder="<?= _h('panel.modal.bans_search_ph') ?>" aria-label="<?= _h('panel.modal.bans_search_ph') ?>" data-fh-input="scheduleBanSearch()">
					<button class="btn btn-primary" data-fh-click="showAddBanForm()"><i class="fa-solid fa-plus"></i> <?= _h('panel.modal.add_ban') ?></button>
				</div>
				<div class="table-wrap">
					<table>
						<thead>
							<tr>
								<th class="col-primary"><?= _h('panel.modal.th_value') ?></th>
								<th><?= _h('panel.modal.th_type') ?></th>
								<th class="col-text"><?= _h('panel.modal.reason') ?></th>
								<th class="col-date"><?= _h('panel.modal.th_expires') ?></th>
								<th class="col-actions"><?= _h('common.actions') ?></th>
							</tr>
						</thead>
						<tbody id="ipBansBody">
							<tr><td colspan="5" class="empty"><?= _h('common.loading') ?></td></tr>
						</tbody>
					</table>
				</div>
				<div class="pagination" id="ipBansPagination"></div>
			</div>
			<div id="ipBansConfirmView" style="display:none; text-align:center; padding: 30px 20px;">
				<div style="font-size: 3rem; margin-bottom: 1rem; color: var(--danger);"><i class="fa-solid fa-trash"></i></div>
				<h3 style="text-align: center; width: 100%; display: block;"><?= _h('panel.modal.remove_ban_q') ?></h3>
				<p id="unbanConfirmMessage" style="color: var(--text-secondary); margin-bottom: 20px;"><?= _h('panel.modal.unban_msg') ?></p>
				<div style="display:flex; gap:10px; justify-content:center;">
					<button class="btn" data-fh-click="cancelUnban()"><?= _h('common.cancel') ?></button>
					<button class="btn btn-danger" data-fh-click="confirmUnban()"><?= _h('panel.modal.unban_yes') ?></button>
				</div>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="addBanModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-ban"></i> <?= _h('panel.modal.add_ban_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="executeAddBan()">
			<div id="addBanMessage" class="auth-message"></div>
			<div class="form-group">
				<label><?= _h('panel.modal.ban_type') ?></label>
				<select id="banTypeInput" class="auth-input" data-fh-change="updateBanInputPlaceholder()">
					<option value="ip"><?= _h('panel.modal.type_ip') ?></option>
					<option value="email"><?= _h('panel.modal.type_email') ?></option>
					<option value="username"><?= _h('panel.modal.type_username') ?></option>
				</select>
			</div>
			<div class="form-group">
				<label id="banValueLabel" for="banValueInput"><?= _h('panel.modal.type_ip') ?></label>
				<input type="text" id="banValueInput" placeholder="192.168.1.1 / 2001:db8::1" aria-describedby="banIpv6Hint">
				<small id="banIpv6Hint"><?= _h('panel.modal.ban_ipv6_hint') ?></small>
			</div>
			<div class="form-group">
				<label for="banReasonInput"><?= _h('panel.modal.reason') ?></label>
				<input type="text" id="banReasonInput" maxlength="255" placeholder="<?= _h('panel.modal.ban_reason_ph') ?>">
				<small><?= _h('panel.modal.reason_shown') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.modal.duration') ?></label>
				<select id="banDurationInput" class="auth-input">
					<option value="0"><?= _h('panel.modal.permanent') ?></option>
					<option value="3600"><?= _h('panel.modal.1h') ?></option>
					<option value="86400"><?= _h('panel.modal.24h') ?></option>
					<option value="604800"><?= _h('panel.modal.7d') ?></option>
					<option value="2592000"><?= _h('panel.modal.30d') ?></option>
				</select>
			</div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('addBanModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-danger"><?= _h('panel.modal.confirm_ban') ?></button>
			</div>
		</form>
	</div>
</div>
