(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const { formatSize, formatDate } = window.FHUtil;
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);
	const showConfirm = (...args) => window.showConfirm(...args);
	const renderPager = (...args) => window.FHPanelCore.renderPager(...args);
	const refreshUsers = () => window.FHPanelUsers.refreshCurrentPage();
	const resetManageUserPasswordValidation = () =>
		window.FHPanelCore.resetManageUserPasswordValidation();

	const flashMessage = (...args) => window.flashMessage(...args);
	let groupsList = [];

	const BW_MULT = { Kb: 1024, Mb: 1024 * 1024, Gb: 1024 * 1024 * 1024 };
	const BW_LABEL = { Kb: 'KiB/s', Mb: 'MiB/s', Gb: 'GiB/s' };
	function bandwidthToBytes(val, unit) {
		const v = parseFloat(val) || 0;
		if (v <= 0) return 0;
		return Math.round(v * (BW_MULT[unit] || BW_MULT.Mb));
	}
	function bytesToBandwidth(bytes) {
		const b = Number(bytes) || 0;
		if (b === 0) return { val: 0, unit: 'Mb' };
		if (b >= BW_MULT.Gb && b % BW_MULT.Gb === 0) return { val: b / BW_MULT.Gb, unit: 'Gb' };
		if (b >= BW_MULT.Mb && b % BW_MULT.Mb === 0) return { val: b / BW_MULT.Mb, unit: 'Mb' };
		return { val: Math.round(b / BW_MULT.Kb), unit: 'Kb' };
	}
	const MB_MULT = { MB: 1, GB: 1024, TB: 1024 * 1024 };
	const QUOTA_MULT = { GB: 1024 ** 3, TB: 1024 ** 4 };
	function mbToUnit(mb) {
		const v = Number(mb) || 0;
		if (v > 0 && v % MB_MULT.TB === 0) return { val: v / MB_MULT.TB, unit: 'TB' };
		if (v > 0 && v % MB_MULT.GB === 0) return { val: v / MB_MULT.GB, unit: 'GB' };
		return { val: v, unit: 'MB' };
	}

	function unitToMb(val, unit) {
		return Math.round((parseFloat(val) || 0) * (MB_MULT[unit] || 1));
	}
	function bytesToQuotaUnit(bytes) {
		const value = Number(bytes) || 0;
		if (value > 0 && value % QUOTA_MULT.TB === 0) {
			return { val: value / QUOTA_MULT.TB, unit: 'TB' };
		}
		return { val: value > 0 ? value / QUOTA_MULT.GB : 0, unit: 'GB' };
	}
	function quotaUnitToBytes(value, unit) {
		const number = parseFloat(value) || 0;
		return number > 0 ? Math.round(number * (QUOTA_MULT[unit] || QUOTA_MULT.GB)) : 0;
	}

	function bwLabel(bytes) {
		const b = Number(bytes) || 0;
		if (b === 0) return '∞';
		const u = bytesToBandwidth(b);
		return u.val + ' ' + BW_LABEL[u.unit];
	}

	let permCatalog = {
		file: {}, filter: {}, collection: {}, cfilter: {}, myfiles: {}, mfilter: {},
		mycoll: {}, mcfilter: {}, ui: {}, ads: {}, moderation: {}, premium: {}, staffOnly: [], depends: {}
	};
	const PERM_SECTIONS = [
		['file', 'panel.grp.perms_title'], ['filter', 'panel.grp.filters_title'],
		['collection', 'panel.grp.coll_title'], ['cfilter', 'panel.grp.cfilters_title'],
		['myfiles', 'panel.grp.my_title'], ['mfilter', 'panel.grp.mfilters_title'],
		['mycoll', 'panel.grp.mycoll_title'], ['mcfilter', 'panel.grp.mcfilters_title'],
		['ui', 'panel.grp.ui_title'], ['ads', 'panel.grp.ads_title'],
		['moderation', 'panel.grp.moderation_title'], ['premium', 'panel.grp.premium_staff_title']
	];

	function permLabel(p) {
		const section = PERM_SECTIONS.find(([name]) => permCatalog[name] && permCatalog[name][p]);
		return section ? permCatalog[section[0]][p] : p;
	}
	let groupsPage = 1;
	const groupsPerPage = 10;

	async function loadGroups() {
		const tbody = document.getElementById('settingsGroupsBody');
		try {
			const d = await FHApi.get('admin_groups');
			if (d.success) {
				groupsList = d.groups || [];
				if (d.catalog) permCatalog = d.catalog;
				renderSettingsGroups();
				return true;
			}
			if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="empty">${esc(t('panel.grp.load_error'))}</td></tr>`;
		} catch (e) {
			if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="empty">${esc(t('common.connection_error'))}</td></tr>`;
		}
		return false;
	}

	function permSummaryCell(g) {
		const perms = g.permissions || [];
		if (!perms.length) return `<span style="color:var(--text-muted)">${esc(t('panel.grp.perms_none'))}</span>`;
		const labels = perms.map(permLabel);
		return `<span class="badge badge-muted" title="${esc(labels.join('\n'))}">${esc(t('panel.grp.perms_count', { n: perms.length }))}</span>`;
	}

	function renderSettingsGroups() {
		const body = document.getElementById('settingsGroupsBody');
		if (!body) return;
		if (!groupsList.length) {
			body.innerHTML = `<tr><td colspan="7" class="empty">${esc(t('panel.grp.none'))}</td></tr>`;
			document.getElementById('groupsPagination').innerHTML = '';
			return;
		}

		const total = groupsList.length;
		const totalPages = Math.ceil(total / groupsPerPage);
		if (groupsPage > totalPages) groupsPage = Math.max(1, totalPages);
		const pageRows = groupsList.slice((groupsPage - 1) * groupsPerPage, groupsPage * groupsPerPage);

		body.innerHTML = pageRows.map(g => {
			const isModerator = g.slug === 'moderator';
			const maxFile = Number(g.max_file_size_mb) > 0
				? formatSize(g.max_file_size_mb * 1048576)
				: esc(t('panel.grp.system'));
			const maxFiles = Number(g.max_files_per_session) > 0 ? g.max_files_per_session : '∞';
			const isSystem = Number(g.is_system) === 1;
			const badges =
				(isSystem ? `<span class="badge badge-muted">${esc(t('panel.grp.system_badge'))}</span>` : '') +
				(Number(g.is_default) === 1 ? `<span class="badge badge-success">${esc(t('panel.grp.default_badge'))}</span>` : '');
			const locked = isSystem || Number(g.is_default) === 1;
			const delBtn = locked
				? `<span class="action-btn locked" title="${esc(t(isSystem ? 'panel.grp.system_lock_tooltip' : 'api.group_default_locked'))}"><i class="fa-solid fa-lock"></i></span>`
				: `<button class="action-btn del" data-fh-click="deleteGroup(${g.id}, ${jsArg(g.name)})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>`;
			const members = g.slug === 'guest'
				? '—'
				: (isModerator
					? (Number(g.staff_members) || 0)
					: (g.members || 0));
			return `<tr>
				<td class="col-primary"><div class="group-name-cell"><strong>${esc(g.name)}</strong>${badges ? `<div class="group-name-badges">${badges}</div>` : ''}</div></td>
				<td>${maxFile}</td>
				<td>${maxFiles}</td>
				<td>${bwLabel(g.limit_upload)} / ${bwLabel(g.limit_download)}</td>
				<td>${permSummaryCell(g)}</td>
				<td>${members}</td>
				<td class="col-actions"><div class="actions">
					<button class="action-btn" data-fh-click="openGroupForm(${g.id})" title="${esc(t('panel.grp.edit_tooltip'))}"><i class="fa-solid fa-pen"></i></button>
					${delBtn}
				</div></td>
			</tr>`;
		}).join('');

		renderPager(document.getElementById('groupsPagination'), totalPages, total, groupsPage, 'goGroupsPage', t('panel.grp.pager_label'));
	}

	function goGroupsPage(p) { groupsPage = p; renderSettingsGroups(); }

	function renderPermissionInputs(selected) {
		const set = new Set(selected || []);
		const box = (key, label, cls) => `<label class="perm-item ${cls || ''}">
			<input type="checkbox" class="perm-check" value="${esc(key)}" ${set.has(key) ? 'checked' : ''} data-fh-change="onPermToggle()">
			<span>${esc(label)}</span>
		</label>`;

		const fill = (id, map, cls) => {
			const el = document.getElementById(id);
			if (el) el.innerHTML = Object.keys(map || {}).map(k => box(k, map[k], cls)).join('');
		};
		fill('grpPermList', permCatalog.file);
		fill('grpFilterList', permCatalog.filter, 'perm-sub');
		fill('grpCollList', permCatalog.collection);
		fill('grpCFilterList', permCatalog.cfilter, 'perm-sub');
		fill('grpMyList', permCatalog.myfiles);
		fill('grpUiList', permCatalog.ui);
		fill('grpMFilterList', permCatalog.mfilter, 'perm-sub');
		fill('grpMyCollList', permCatalog.mycoll);
		fill('grpMCFilterList', permCatalog.mcfilter, 'perm-sub');
		fill('grpAdsList', permCatalog.ads);
		fill('grpModerationList', permCatalog.moderation);
		fill('grpPremiumStaffList', permCatalog.premium);
		wantedPerms = new Set();
		onPermToggle();
	}

	let wantedPerms = new Set();

	function onPermToggle() {
		const checks = Array.from(document.querySelectorAll('#grpPermsSection .perm-check'));
		const depends = permCatalog.depends || {};
		checks.filter(c => !c.disabled).forEach(c => {
			if (c.checked) wantedPerms.add(c.value);
			else wantedPerms.delete(c.value);
		});
		const on = key => wantedPerms.has(key) && (!depends[key] || on(depends[key]));
		checks.forEach(c => {
			c.disabled = Boolean(depends[c.value]) && !on(depends[c.value]);
			c.checked = !c.disabled && wantedPerms.has(c.value);
			c.closest('.perm-item').classList.toggle('perm-disabled', c.disabled);
		});
		for (const [block, key] of [
			['grpFilterBlock', 'files.advanced_filters'], ['grpCollBlock', 'files.view_all'], ['grpCFilterBlock', 'collections.filters'],
			['grpMFilterBlock', 'myfiles.filters'], ['grpMCFilterBlock', 'myfiles.coll_filters']
		]) document.getElementById(block).style.display = on(key) ? 'block' : 'none';
	}

	function collectPermissions() {
		return Array.from(document.querySelectorAll('#grpPermsSection .perm-check'))
			.filter(c => c.checked && !c.disabled)
			.map(c => c.value);
	}

	function openGroupForm(id) {
		const g = id ? groupsList.find(x => Number(x.id) === Number(id)) : null;
		const isGuest = !!(g && g.slug === 'guest');
		const isModerator = !!(g && g.slug === 'moderator');
		document.getElementById('grpFormTitle').textContent = g ? g.name : t('panel.grp.new');
		document.getElementById('grpId').value = g ? g.id : '';
		document.getElementById('grpName').value = g ? g.name : '';
		const maxFile = mbToUnit(g ? g.max_file_size_mb : 0);
		document.getElementById('grpMaxFileSize').value = maxFile.val || '';
		document.getElementById('grpMaxFileUnit').value = maxFile.unit;
		document.getElementById('grpMaxFiles').value = g ? (g.max_files_per_session || '') : '';
		const quota = mbToUnit(g ? g.storage_quota_mb : 0);
		document.getElementById('grpStorageQuota').value = quota.val || '';
		document.getElementById('grpQuotaUnit').value = quota.unit;
		const transferQuota = bytesToQuotaUnit(g ? g.transfer_quota_bytes : 0);
		document.getElementById('grpTransferQuota').value = transferQuota.val || '';
		document.getElementById('grpTransferQuotaUnit').value = transferQuota.unit;
		document.getElementById('grpTransferPeriod').value =
			(g && ['day', 'week', 'month', 'year'].includes(g.transfer_quota_period))
				? g.transfer_quota_period : 'week';
		document.getElementById('grpConcDl').value = g ? (g.concurrent_downloads || '') : '';
		document.getElementById('grpConnPerFile').value = g ? (g.concurrent_connections_per_file || '') : '';
		const retention = g ? parseInt(g.auto_delete_days) || 0 : 0;
		document.getElementById('grpAutoDeleteNever').checked = retention < 0;
		document.getElementById('grpAutoDelete').value = retention > 0 ? retention : '';
		onGroupRetentionToggle();
		const up = bytesToBandwidth(g ? g.limit_upload : 0);
		const down = bytesToBandwidth(g ? g.limit_download : 0);
		document.getElementById('grpUpLimit').value = up.val || '';
		document.getElementById('grpUpUnit').value = up.unit;
		document.getElementById('grpDownLimit').value = down.val || '';
		document.getElementById('grpDownUnit').value = down.unit;
		const defBox = document.getElementById('grpIsDefault');
		defBox.checked = !!(g && Number(g.is_default) === 1);
		defBox.disabled = isGuest || isModerator || !!(g && Number(g.is_default) === 1);
		defBox.closest('.form-group').style.display = (isGuest || isModerator) ? 'none' : '';
		document.getElementById('grpLimitsSection').style.display = '';
		document.getElementById('grpModeratorGroupNote').style.display = isModerator ? 'block' : 'none';

		document.getElementById('grpPermsSection').style.display = isGuest ? 'none' : '';
		document.getElementById('grpGuestPermNote').style.display = isGuest ? 'block' : 'none';
		if (!isGuest) renderPermissionInputs(g ? g.permissions : []);

		const msg = document.getElementById('groupsMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		showModal('groupsModal');
	}

	function onGroupRetentionToggle() {
		const never = document.getElementById('grpAutoDeleteNever').checked;
		const days = document.getElementById('grpAutoDelete');
		days.disabled = never;
		if (never) days.value = '';
	}

	function saveGroup() {
		return window.FHUi.singleFlight('panel-group-save', saveGroupNow);
	}

	async function saveGroupNow(confirmed = false) {
		const name = document.getElementById('grpName').value.trim();
		if (!name) { flashMessage('groupsMessage', t('panel.grp.need_name'), 'error'); return; }
		const body = {
			id: document.getElementById('grpId').value || '',
			name,
			max_file_size_mb: unitToMb(document.getElementById('grpMaxFileSize').value, document.getElementById('grpMaxFileUnit').value),
			max_files_per_session: parseInt(document.getElementById('grpMaxFiles').value) || 0,
			storage_quota_mb: unitToMb(document.getElementById('grpStorageQuota').value, document.getElementById('grpQuotaUnit').value),
			transfer_quota_bytes: quotaUnitToBytes(document.getElementById('grpTransferQuota').value, document.getElementById('grpTransferQuotaUnit').value),
			transfer_quota_period: document.getElementById('grpTransferPeriod').value,
			concurrent_downloads: parseInt(document.getElementById('grpConcDl').value) || 0,
			concurrent_connections_per_file: parseInt(document.getElementById('grpConnPerFile').value) || 0,
			limit_upload: bandwidthToBytes(document.getElementById('grpUpLimit').value, document.getElementById('grpUpUnit').value),
			limit_download: bandwidthToBytes(document.getElementById('grpDownLimit').value, document.getElementById('grpDownUnit').value),
			is_default: document.getElementById('grpIsDefault').checked,
			auto_delete_days: document.getElementById('grpAutoDeleteNever').checked
				? -1
				: (parseInt(document.getElementById('grpAutoDelete').value) || 0),
			permissions: collectPermissions(),
			confirmed
		};
		try {
			const d = await FHApi.post('admin_group_save', body);
			if (d.confirm) {
				showConfirm(d.confirm.title, d.confirm.text, () => saveGroupNow(true), { confirmLabel: d.confirm.button });
			} else if (d.success) {
				showNotification(t('panel.grp.saved'), 'success');
				closeModal('groupsModal');
				await loadGroups();
				refreshUsers();
			} else {
				flashMessage('groupsMessage', d.error || t('panel.grp.save_error'), 'error');
			}
		} catch (e) {
			flashMessage('groupsMessage', t('common.connection_error'), 'error');
		}
	}

	function deleteGroup(id, name) {
		const remove = async (confirmed = false) => {
			try {
				const d = await FHApi.post('admin_group_delete', { id, confirmed });
				if (d.confirm) {
					showConfirm(d.confirm.title, d.confirm.text, () => remove(true), { confirmLabel: d.confirm.button });
				} else if (d.success) {
					showNotification(t('panel.grp.deleted'), 'success');
					await loadGroups();
					refreshUsers();
				} else {
					showNotification(d.error || t('panel.grp.del_error'), 'error');
				}
			} catch (e) {
				showNotification(t('common.connection_error'), 'error');
			}
		};
		showConfirm(t('panel.grp.del_title'), t('panel.grp.del_confirm', { name: name }), () => remove());
	}

	async function openSetUserGroup(userId, username, currentGroupId) {
		if (!groupsList.length && !await loadGroups()) {
			showNotification(t('common.connection_error'), 'error');
			return;
		}
		document.getElementById('sugUserId').value = userId;
		document.getElementById('sugUserName').textContent = username;
		const msg = document.getElementById('setUserGroupMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		const sel = document.getElementById('sugGroupSelect');
		sel.innerHTML = `<option value="0">${esc(t('panel.grp.default_option'))}</option>` +
			groupsList.filter(g => g.slug !== 'guest' && g.slug !== 'moderator')
				.map(g => `<option value="${g.id}">${esc(g.name)}${Number(g.is_default) === 1 ? esc(t('panel.grp.default_suffix')) : ''}</option>`).join('');
		const u = window.FHPanelState.getUsers()
			.find(x => Number(x.id) === Number(userId));
		const until = Number(u && u.group_expires_at) || 0;
		const over = until > 0 && until * 1000 <= Date.now();
		sugGroup = over ? 0 : Number(currentGroupId) || 0;
		sugPaidUntil = over ? 0 : until;
		sel.value = String(sugGroup);
		document.getElementById('sugForever').checked = false;
		sugPreviewRole = u ? (u.role || 'user') : 'user';
		renderGroupPreview();
		showModal('setUserGroupModal');
	}

	let sugPreviewRole = 'user';
	let sugGroup = 0;
	let sugPaidUntil = 0;

	function renderPaidTime(groupId) {
		const note = document.getElementById('sugPaidNote');
		const same = groupId === sugGroup;
		note.hidden = !sugPaidUntil;
		note.className = 'alert ' + (same ? 'alert-info' : 'alert-warning');
		document.getElementById('sugPaidText').textContent = sugPaidUntil
			? t(same ? 'panel.grp.paid_until' : 'panel.grp.paid_lost', { date: formatDate(sugPaidUntil) }) : '';
		document.getElementById('sugForeverRow').hidden = !sugPaidUntil || !same;
	}

	function renderGroupPreview() {
		const body = document.getElementById('sugPreviewBody');
		if (!body) return;
		const sel = document.getElementById('sugGroupSelect');
		const id = parseInt(sel.value) || 0;
		renderPaidTime(id);
		const g = id ? groupsList.find(x => Number(x.id) === id) : groupsList.find(x => Number(x.is_default) === 1);

		if (sugPreviewRole === 'admin') {
			body.innerHTML = `<p class="perm-preview-note">${esc(t('panel.grp.preview_admin'))}</p>`;
			return;
		}
		if (!g) { body.innerHTML = `<p class="perm-preview-note">${esc(t('panel.grp.preview_none'))}</p>`; return; }

		const staffOnly = permCatalog.staffOnly || [];
		const effective = (g.permissions || []).filter(p => staffOnly.indexOf(p) < 0);

		const limitRows = [
			[t('panel.grp.th_max_file'), Number(g.max_file_size_mb) > 0
				? formatSize(g.max_file_size_mb * 1048576) : t('panel.grp.system')],
			[t('panel.grp.th_files_session'), Number(g.max_files_per_session) > 0 ? g.max_files_per_session : '∞'],
			[t('panel.grp.quota'), Number(g.storage_quota_mb) > 0
				? formatSize(g.storage_quota_mb * 1048576) : '∞'],
			[t('panel.grp.th_updown'), bwLabel(g.limit_upload) + ' / ' + bwLabel(g.limit_download)]
		];
		const limitsHtml = `<dl class="perm-preview-grid">${limitRows.map(([k, v]) =>
			`<dt>${esc(k)}</dt><dd>${esc(String(v))}</dd>`).join('')}</dl>`;

		const list = (perms) => `<ul class="perm-preview-list">${perms.map(p =>
			`<li><i class="fa-solid fa-check"></i> ${esc(permLabel(p))}</li>`).join('')}</ul>`;

		const permsHtml = PERM_SECTIONS.map(([name, title]) => {
			const granted = effective.filter(p => permCatalog[name] && permCatalog[name][p]);
			return granted.length ? `<h5>${esc(t(title))}</h5>${list(granted)}` : '';
		}).join('') || `<p class="perm-preview-note">${esc(t('panel.grp.preview_none'))}</p>`;

		body.innerHTML = `<h5>${esc(t('panel.grp.preview_limits'))}</h5>${limitsHtml}${permsHtml}`;
	}

	async function confirmSetUserGroup(confirmed = false) {
		const userId = parseInt(document.getElementById('sugUserId').value);
		const chosen = document.getElementById('sugGroupSelect').value;
		if (chosen === '') {
			flashMessage('setUserGroupMessage', t('panel.grp.pick'), 'error');
			return;
		}
		const groupId = parseInt(chosen) || 0;
		const forever = sugPaidUntil > 0 && groupId === sugGroup && document.getElementById('sugForever').checked;
		if (groupId === sugGroup && !forever) {
			closeModal('setUserGroupModal');
			return;
		}
		try {
			const d = await FHApi.post('admin_set_user_group', { user_id: userId, group_id: groupId, forever, confirmed: confirmed === true });
			if (d.confirm) {
				showConfirm(d.confirm.title, d.confirm.text, () => confirmSetUserGroup(true), { confirmLabel: d.confirm.button });
			} else if (d.success) {
				closeModal('setUserGroupModal');
				showNotification(t('panel.grp.changed'), 'success');
				refreshUsers();
			} else {
				flashMessage('setUserGroupMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) {
			flashMessage('setUserGroupMessage', t('common.connection_error'), 'error');
		}
	}

	let muStorageShown = '';

	async function openManageUser(userId) {
		const u = window.FHPanelState.getUsers()
			.find(x => Number(x.id) === Number(userId));
		if (!u) return;
		document.getElementById('muUserId').value = u.id;
		document.getElementById('muUserName').textContent = u.username;
		const terms = document.getElementById('muTerms');
		terms.hidden = !u.terms_accepted_at;
		terms.textContent = u.terms_accepted_at ? t('panel.mu.terms', { date: window.FHUtil.formatDate(u.terms_accepted_at) }) : '';
		const roleSelect = document.getElementById('muRole');
		roleSelect.value = u.role || 'user';
		roleSelect.disabled = window.FHPanelState.isRootAdmin(u.id);
		onManageRoleChange();
		const mb = Math.round((Number(u.storage_limit) || 0) / (1024 * 1024));
		muStorageShown = mb > 0 ? String(mb) : '';
		document.getElementById('muStorage').value = muStorageShown;
		const email = document.getElementById('muEmail');
		email.value = '';
		email.placeholder = u.email;
		const waiting = document.getElementById('muEmailPending');
		waiting.hidden = !u.pending_email;
		waiting.textContent = u.pending_email ? t('panel.mu.email_pending', { email: u.pending_email }) : '';
		document.getElementById('muPassword').value = '';
		document.getElementById('muPassword2').value = '';
		resetManageUserPasswordValidation();
		const msg = document.getElementById('manageUserMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		showModal('manageUserModal');
	}

	function saveManageUser() {
		return window.FHUi.singleFlight('panel-user-save', saveManageUserNow);
	}

	async function saveManageUserNow() {
		const userId = parseInt(document.getElementById('muUserId').value);
		const role = document.getElementById('muRole').value;
		const storageMb = document.getElementById('muStorage').value;
		const pw = document.getElementById('muPassword').value;
		const pw2 = document.getElementById('muPassword2').value;
		if (pw !== '') {
			const minimum = Number(document.getElementById('muPassword').minLength) || 8;
			if (pw.length < minimum) { flashMessage('manageUserMessage', t('panel.mu.pw_short_configured', { min: minimum }), 'error'); return; }
			if (pw !== pw2) { flashMessage('manageUserMessage', t('panel.mu.pw_mismatch'), 'error'); return; }
		}
		const body = { user_id: userId, role };
		if (storageMb !== muStorageShown) body.storage_limit_mb = parseInt(storageMb) || 0;
		if (pw !== '') body.password = pw;
		const email = document.getElementById('muEmail');
		let said = t('panel.mu.saved');
		try {
			if (email.value.trim() !== '') {
				const moved = await FHApi.post('admin_user_change_email', { user_id: userId, email: email.value.trim() });
				if (!moved.success) {
					flashMessage('manageUserMessage', moved.error || t('panel.mu.save_error'), 'error');
					return;
				}
				said = moved.message;
				email.value = '';
			}
			const d = await FHApi.post('admin_update_user', body);
			if (d.success) {
				closeModal('manageUserModal');
				showNotification(said, 'success');
				refreshUsers();
			} else {
				flashMessage('manageUserMessage', d.error || t('panel.mu.save_error'), 'error');
			}
		} catch (e) {
			flashMessage('manageUserMessage', t('common.connection_error'), 'error');
		}
	}

	function onManageRoleChange() {
		const role = document.getElementById('muRole')?.value || 'user';
		const moderatorNote = document.getElementById('muModeratorGroupNote');
		const adminNote = document.getElementById('muAdminPermissionsNote');
		if (moderatorNote) moderatorNote.style.display = role === 'moderator' ? '' : 'none';
		if (adminNote) adminNote.style.display = role === 'admin' ? '' : 'none';
	}

	window.FHPanelGroups = Object.freeze({
		loadGroups, openGroupForm, saveGroup, deleteGroup,
		goGroupsPage, onPermToggle, onGroupRetentionToggle, openSetUserGroup,
		confirmSetUserGroup, renderGroupPreview, openManageUser, saveManageUser,
		onManageRoleChange
	});
}());
