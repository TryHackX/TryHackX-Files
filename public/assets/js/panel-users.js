(function () {
	'use strict';

	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const inputLimits = PANEL.inputLimits || { usernameMin: 3, passwordMin: 8 };
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const formatSize = window.FHUtil.formatSize;
	const formatDate = window.FHUtil.formatDate;
	const roleLabel = (role) => {
		const key = {
			user: 'panel.users.role_user',
			moderator: 'panel.users.role_moderator',
			admin: 'panel.users.role_admin'
		}[role];
		return key ? t(key) : role;
	};
	const { createList, createSorts, messageRow, renderPager } = window.FHPanelLists;
	const perPage = 20;
	const columns = 9;
	const resetCreateUserValidation = () => window.FHPanelCore.resetCreateUserValidation();
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (...args) => window.showNotification(...args);
	const flashMessage = (...args) => window.flashMessage(...args);

	let users = [];
	let totalUsers = 0;
	let rootAdminId = 0;
	let pendingUserAction = null;
	let pendingUserId = null;
	const searchTerm = () => (document.getElementById('userSearch')?.value || '').trim();
	const userSorts = createSorts({
		action: 'sortUsers',
		column: 'created_at',
		multi: () => Boolean(PANEL.isAdmin || (PANEL.perms || []).includes('tables.multi_sort')),
		changed: () => loadUsers(1)
	});
	const usersList = createList({
		key: 'users',
		places: [['usersBody', columns]],
		url(page) {
			const sorts = userSorts.list();
			const first = sorts[0] || { column: 'created_at', dir: 'desc' };
			const params = { page, sort_by: first.column, order: first.dir };
			if (sorts.length > 1) params.sorts = JSON.stringify(sorts.map(sort => ({ key: sort.column, dir: sort.dir })));
			if (searchTerm()) params.search = searchTerm();
			return FHApi.url('admin_users', params);
		},
		rows: data => data.users,
		draw(data) {
			users = data.users;
			totalUsers = data.total || 0;
			rootAdminId = data.rootId || 0;
			renderUsers();
		}
	});
	const loadUsers = (page = 1) => usersList.load(page);
	const sortUsers = userSorts.toggle;

	let userSearchTimer = null;
	function scheduleUserSearch() {
		clearTimeout(userSearchTimer);
		userSearchTimer = setTimeout(() => loadUsers(1), 300);
	}

	function initUsersTab() {
		const box = document.getElementById('userSearch');
		const term = new URLSearchParams(window.location.search).get('search');
		if (box && term) box.value = term;
		box?.addEventListener('input', scheduleUserSearch);
		userSorts.mark();
		return loadUsers(1);
	}

	function showAllUsers() {
		clearTimeout(userSearchTimer);
		const box = document.getElementById('userSearch');
		if (box) box.value = '';
		return loadUsers(1);
	}

	function renderUsers() {
		const tbody = document.getElementById('usersBody');
		renderPager(document.getElementById('userPagination'), Math.ceil(totalUsers / perPage), totalUsers, usersList.page(), 'loadUsers', t('panel.users.pager_label'));
		if (!users.length) {
			tbody.innerHTML = searchTerm()
				? messageRow(columns, t('panel.users.no_match'), { click: 'showAllUsers()', label: 'panel.flt.show_all' })
				: messageRow(columns, t('panel.users.none'));
			return;
		}

		tbody.innerHTML = users.map(u => {
			const role = u.role || 'user';
			const isActive = u.is_active == 1;
			const statusBadge = accountStatusBadge(u);
			const storageText = u.storage_used ? formatSize(u.storage_used) : '0 B';
			const safeName = jsArg(u.username);
			const groupLabel = u.group_name ? esc(u.group_name) : esc(t('panel.users.group_default'));
			const groupCls = u.group_name ? 'badge-info' : 'badge-muted';
			const moderatorGroup = role === 'moderator'
				? `<span class="badge ${u.staff_group_name ? 'badge-info' : 'badge-muted'}"
					title="${esc(t('panel.mu.staff_profile'))}">${esc(u.staff_group_name || t('panel.mu.staff_profile_none'))}</span>`
				: '';
			const isRoot = rootAdminId > 0 && u.id === rootAdminId;
			const delBtn = isRoot
				? `<span class="action-btn locked" title="${esc(t('panel.users.root_lock'))}"><i class="fa-solid fa-shield-halved"></i></span>`
				: `<button class="action-btn del" data-fh-click="userAction(${u.id}, 'delete', ${safeName}, ${Number(u.paid_ads) || 0})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>`;
			return `<tr>
				<td class="col-primary"><strong>${esc(u.username)}</strong></td>
				<td class="col-text col-email" title="${esc(u.email || '-')}">${esc(u.email || '-')}${u.pending_email ? `<br><small>${esc(t('panel.mu.email_pending', { email: u.pending_email }))}</small>` : ''}</td>
				<td><span class="badge badge-info">${esc(roleLabel(role))}</span></td>
				<td><div class="user-group-badges">
					<span class="badge ${groupCls}">${groupLabel}</span>
					${moderatorGroup}
				</div></td>
				<td>${statusBadge}</td>
				<td>${u.files_count || 0}</td>
				<td>${storageText}</td>
				<td class="col-date">${formatDate(u.created_at)}</td>
				<td class="col-actions"><div class="actions">
					<button class="action-btn" data-fh-click="openManageUser(${u.id})" title="${esc(t('panel.users.manage_tooltip'))}"><i class="fa-solid fa-pen"></i></button>
					<button class="action-btn" data-fh-click="openSetUserGroup(${u.id}, ${safeName}, ${u.group_id || 0})" title="${esc(t('panel.users.group_tooltip'))}"><i class="fa-solid fa-users"></i></button>
					<button class="action-btn" data-fh-click="openPlanGrant(${u.id}, ${safeName})" title="${esc(t('panel.prem.grant_title'))}"><i class="fa-solid fa-gem"></i></button>
					${!isActive ? `<button class="action-btn" data-fh-click="userAction(${u.id}, 'activate', ${safeName})" title="${esc(t('panel.users.activate_tooltip'))}"><i class="fa-solid fa-circle-check"></i></button>` : ''}
					${!u.banned_at && !isRoot ? `<button class="action-btn" data-fh-click="openBanModal(${u.id}, ${safeName}, ${jsArg(u.last_ip || '')})" title="${esc(t('panel.users.ban_tooltip'))}"><i class="fa-solid fa-ban"></i></button>` : ''}
					${isActive && !isRoot ? `<button class="action-btn" data-fh-click="userAction(${u.id}, 'deactivate', ${safeName})" title="${esc(t('panel.users.deactivate_tooltip'))}"><i class="fa-solid fa-pause"></i></button>` : ''}
					<button class="action-btn" data-fh-click="userAction(${u.id}, 'clean', ${safeName}, ${u.files_count})" title="${esc(t('panel.users.clean_tooltip'))}"><i class="fa-solid fa-broom"></i></button>
					${delBtn}
				</div></td>
			</tr>`;
		}).join('');
	}

	function accountStatusBadge(u) {
		const [kind, label, hint] = u.is_active == 1 ? ['badge-success', t('panel.users.active'), '']
			: (u.banned_at ? ['badge-danger', t('panel.users.banned'), u.banned_until ? t('panel.users.banned_until', { until: formatDate(u.banned_until) }) : '']
				: ['badge-muted', t(Number(u.awaiting_email) ? 'panel.users.waits_email' : 'panel.users.waits_admin'), '']);
		const badge = `<span class="badge ${kind}">${esc(label)}</span>`;
		return hint ? `<div>${badge}</div><small>${esc(hint)}</small>` : badge;
	}

	function userAction(userId, action, username, extraData = null) {
		pendingUserId = userId;
		pendingUserAction = action;
		const titles = {
			activate: t('panel.ua.activate_title'), deactivate: t('panel.ua.deactivate_title'),
			clean: t('panel.ua.clean_title'), delete: t('panel.ua.delete_title')
		};
		const messages = {
			activate: t('panel.ua.activate_msg', { name: username }),
			deactivate: t('panel.ua.deactivate_msg', { name: username }),
			clean: extraData
				? t('panel.ua.clean_msg', { n: extraData, name: username })
				: t('panel.ua.clean_msg_all', { name: username }),
			delete: t('panel.ua.delete_msg', { name: username }) + (extraData ? ' ' + t('panel.ua.delete_ads', { n: extraData }) : '')
		};
		document.getElementById('userActionTitle').textContent = titles[action] || t('panel.modal.confirm');
		document.getElementById('userActionMessageText').textContent = messages[action] || t('panel.modal.are_you_sure');
		showModal('userActionModal');
	}

	function executeUserAction() {
		return window.FHUi.singleFlight('panel-user-action', executeUserActionNow);
	}

	async function executeUserActionNow() {
		if (!pendingUserId || !pendingUserAction) return;
		try {
			const d = await FHApi.post('admin_user_action', { user_id: pendingUserId, action: pendingUserAction });
			if (d.success) {
				const lifted = d.lifted && d.lifted.length ? t('panel.ua.lifted', { list: banList(d.lifted) }) : '';
				closeModal('userActionModal');
				showNotification([t('panel.ua.ok'), lifted].filter(Boolean).join(' '), 'success');
				usersList.load();
			} else {
				flashMessage('userActionMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) {
			flashMessage('userActionMessage', t('common.connection_error'), 'error');
		}
	}

	function openBanModal(id, username, ip) {
		document.getElementById('banTargetUser').innerText = username;
		document.getElementById('banTargetId').value = id;
		document.getElementById('banIPLabel').innerText = ip ? t('panel.modal.ban_ip_with', { ip: ip }) : t('panel.modal.ban_ip_unknown');
		document.getElementById('banEmail').checked = false;
		document.getElementById('banName').checked = false;
		const banIp = document.getElementById('banIP');
		banIp.checked = false;
		banIp.disabled = !ip;
		document.getElementById('advBanReason').value = '';
		document.getElementById('advBanDuration').value = '0';
		showModal('advancedBanModal');
	}

	function banList(bans) {
		return bans.map(ban => window.FHPanelModeration.banTypeLabel(ban.type) + ' ' + ban.value).join(', ');
	}

	function banResult(d) {
		const skipped = (d.skipped || []).map(item => t({ unknown: 'panel.ua.ip_unknown', own: 'panel.ua.ip_own' }[item.why] || 'panel.ua.ban_not_saved', {
			type: window.FHPanelModeration.banTypeLabel(item.type)
		}));
		return [
			d.until ? t('panel.ua.banned_until', { until: formatDate(d.until) }) : t('panel.ua.banned_for_good'),
			d.applied && d.applied.length ? t('panel.ua.banned_with', { list: banList(d.applied) }) : '',
			...skipped
		].filter(Boolean).join(' ');
	}

	function executeAdvancedBan() {
		return window.FHUi.singleFlight('panel-user-ban', executeAdvancedBanNow);
	}

	async function executeAdvancedBanNow() {
		const userId = document.getElementById('banTargetId').value;
		try {
			const d = await FHApi.post('admin_user_action', {
				user_id: userId, action: 'ban_advanced',
				ban_options: {
					ban_email: document.getElementById('banEmail').checked,
					ban_name: document.getElementById('banName').checked,
					ban_ip: document.getElementById('banIP').checked,
					reason: document.getElementById('advBanReason').value,
					expires_in: document.getElementById('advBanDuration').value
				}
			});
			if (d.success) {
				showNotification(banResult(d), d.skipped && d.skipped.length ? 'error' : 'success');
				closeModal('advancedBanModal');
				usersList.load();
			} else {
				showNotification(d.error || t('common.error'), 'error');
			}
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
		}
	}

	function showCreateUserModal() {
		document.getElementById('newUsername').value = '';
		document.getElementById('newEmail').value = '';
		document.getElementById('newPassword').value = '';
		document.getElementById('newPassword2').value = '';
		document.getElementById('newRole').value = 'user';
		document.getElementById('newAutoActivate').checked = true;
		const msg = document.getElementById('createUserMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		resetCreateUserValidation();
		showModal('createUserModal');
	}

	function createUser() {
		return window.FHUi.singleFlight('panel-user-create', createUserNow);
	}

	async function createUserNow() {
		const username = document.getElementById('newUsername').value.trim();
		const email = document.getElementById('newEmail').value.trim();
		const password = document.getElementById('newPassword').value;
		const password2 = document.getElementById('newPassword2').value;
		const role = document.getElementById('newRole').value;
		const autoActivate = document.getElementById('newAutoActivate').checked;

		if (!username || !email || !password) { flashMessage('createUserMessage', t('panel.modal.all_fields'), 'error'); return; }
		if (username.length < inputLimits.usernameMin) { flashMessage('createUserMessage', t('panel.modal.username_short_configured', { min: inputLimits.usernameMin }), 'error'); return; }
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { flashMessage('createUserMessage', t('panel.modal.email_invalid'), 'error'); return; }
		if (password.length < inputLimits.passwordMin) { flashMessage('createUserMessage', t('panel.mu.pw_short_configured', { min: inputLimits.passwordMin }), 'error'); return; }
		if (password !== password2) { flashMessage('createUserMessage', t('panel.mu.pw_mismatch'), 'error'); return; }
		try {
			const d = await FHApi.post('admin_create_user', { username, email, password, role, auto_activate: autoActivate });
			if (d.success) {
				closeModal('createUserModal');
				showNotification(t('panel.modal.user_created'), 'success');
				usersList.load();
			} else {
				flashMessage('createUserMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) {
			flashMessage('createUserMessage', t('common.connection_error'), 'error');
		}
	}

	function getUsers() {
		return users.slice();
	}

	function isRootAdmin(userId) {
		return rootAdminId > 0 && Number(userId) === Number(rootAdminId);
	}

	function refreshCurrentPage(silent = false) {
		return silent ? usersList.refresh() : usersList.load();
	}

	window.FHPanelUsers = Object.freeze({
		loadUsers, showAllUsers, sortUsers, userAction, executeUserAction,
		openBanModal, executeAdvancedBan, showCreateUserModal, createUser,
		getUsers, isRootAdmin, refreshCurrentPage, initUsersTab
	});
}());
