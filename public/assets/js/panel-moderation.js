(function () {
	'use strict';

	const panel = window.FHUtil.readConfig('panelBootstrap');
	const permissions = new Set(Array.isArray(panel.perms) ? panel.perms : []);
	const canResolveReports = permissions.has('moderation.reports.resolve');
	const canDeleteReportedFiles = permissions.has('moderation.files.delete');
	const usernameMin = (panel.inputLimits || {}).usernameMin || 3;
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const { formatSize, formatDate, safeHttpUrl, sortValue } = window.FHUtil;
	const attr = window.FHUtil.attr;
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showConfirm = (...args) => window.showConfirm(...args);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);
	const { createList, messageRow, renderPager } = window.FHPanelLists;

	let banSearchTimer = null;
	let pendingUnbanId = null;
	let pendingRejectId = null;

	const flashMessage = (...args) => window.flashMessage(...args);
	function banTypeLabel(type) {
		const key = { ip: 'panel.modal.type_ip', email: 'panel.modal.type_email', username: 'panel.modal.type_username' }[type];
		return key ? t(key) : String(type || '');
	}

	const IPV4 = /^(?:(?:25[0-5]|2[0-4]\d|[01]?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|[01]?\d?\d)$/;

	function isIpv6(value) {
		if (!/^[0-9a-f:.]+$/i.test(value) || value.indexOf(':') < 0) return false;
		try {
			return new URL('http://[' + value + ']/').hostname.length > 2;
		} catch {
			return false;
		}
	}

	function isBannableAddress(value) {
		if (IPV4.test(value)) return true;
		const network = value.match(/^(.+)\/64$/);
		return isIpv6(network ? network[1] : value);
	}

	const banSearch = () => (document.getElementById('ipBansSearch')?.value || '').trim();
	const bansList = createList({
		key: 'bans',
		places: [['ipBansBody', 5]],
		url: page => FHApi.url('admin_ip_bans', { page, search: banSearch() || null }),
		rows: data => data.bans,
		draw(data, page) {
			document.getElementById('ipBansBody').innerHTML = !data.bans.length
				? messageRow(5, t(banSearch() ? 'panel.modal.bans_not_found' : 'panel.modal.no_bans'))
				: data.bans.map(b => {
					const expires = b.expires_at ? formatDate(b.expires_at) : t('panel.modal.permanent');
					return `<tr>
						<td><strong>${esc(b.value)}</strong></td>
						<td><span class="badge badge-info">${esc(banTypeLabel(b.type))}</span></td>
						<td>${esc(b.reason || '-')}</td>
						<td${sortValue(b.expires_at || Number.MAX_SAFE_INTEGER)}>${esc(expires)}</td>
						<td class="col-actions"><button class="action-btn del" data-fh-click="unbanIP(${b.id}, ${jsArg(b.type)}, ${jsArg(b.value)}, ${jsArg(expires)})" title="${esc(t('panel.modal.unban_tooltip'))}"><i class="fa-solid fa-trash"></i></button></td>
					</tr>`;
				}).join('');
			renderPager(document.getElementById('ipBansPagination'), Math.ceil((data.total || 0) / 20), data.total || 0, page, 'loadIPBans', t('panel.modal.bans_pager'));
		}
	});
	const loadIPBans = (page = 1) => bansList.load(page);

	function openIPBans() {
		const box = document.getElementById('ipBansSearch');
		if (box) box.value = '';
		showModal('ipBansModal');
		cancelUnban();
		return loadIPBans(1);
	}

	function scheduleBanSearch() {
		clearTimeout(banSearchTimer);
		banSearchTimer = setTimeout(() => loadIPBans(1), 300);
	}

	function showAddBanForm() {
		['banValueInput', 'banReasonInput'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
		const d = document.getElementById('banDurationInput'); if (d) d.value = '0';
		const typeSel = document.getElementById('banTypeInput'); if (typeSel) typeSel.value = 'ip';
		updateBanInputPlaceholder();
		const msg = document.getElementById('addBanMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		showModal('addBanModal');
	}

	function updateBanInputPlaceholder() {
		const type = document.getElementById('banTypeInput').value;
		const label = document.getElementById('banValueLabel');
		const input = document.getElementById('banValueInput');
		const map = {
			ip: [t('panel.modal.type_ip'), '192.168.1.1 / 2001:db8::1'],
			email: [t('panel.modal.type_email'), 'user@example.com'],
			username: [t('panel.modal.type_username'), t('panel.modal.type_username')]
		};
		const [l, p] = map[type] || map.ip;
		label.textContent = l;
		input.placeholder = p;
		const hint = document.getElementById('banIpv6Hint');
		if (hint) hint.hidden = type !== 'ip';
	}

	function executeAddBan() {
		return window.FHUi.singleFlight('panel-ban-add', executeAddBanNow);
	}

	async function executeAddBanNow() {
		const type = document.getElementById('banTypeInput').value;
		const value = document.getElementById('banValueInput').value.trim();
		const reason = document.getElementById('banReasonInput').value.trim();
		const expiresIn = document.getElementById('banDurationInput').value;

		if (!value) { flashMessage('addBanMessage', t('panel.modal.ban_need_value'), 'error'); return; }
		if (type === 'ip' && !isBannableAddress(value)) {
			flashMessage('addBanMessage', t('panel.modal.ban_bad_ip'), 'error'); return;
		}
		if (type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
			flashMessage('addBanMessage', t('panel.modal.ban_bad_email'), 'error'); return;
		}
		if (type === 'username' && value.length < usernameMin) {
			flashMessage('addBanMessage', t('panel.modal.username_short_configured', { min: usernameMin }), 'error'); return;
		}
		try {
			const d = await FHApi.post('admin_ban_ip', { type, value, reason, expires_in: expiresIn });
			if (d.success) {
				closeModal('addBanModal');
				loadIPBans(1);
				flashMessage('ipBansMessage', t('panel.modal.ban_added'), 'success');
			} else {
				flashMessage('addBanMessage', d.error || t('panel.modal.ban_failed'), 'error');
			}
		} catch (e) {
			flashMessage('addBanMessage', t('common.connection_error'), 'error');
		}
	}

	function unbanIP(id, type, value, expires) {
		pendingUnbanId = id;
		document.getElementById('ipBansContent').style.display = 'none';
		const confirmView = document.getElementById('ipBansConfirmView');
		document.getElementById('unbanConfirmMessage').innerHTML = (type && value)
			? t('panel.modal.unban_msg_detail', { type: esc(banTypeLabel(type)), value: esc(value), expires: esc(expires) })
			: esc(t('panel.modal.unban_msg'));
		confirmView.style.display = 'block';
	}

	function cancelUnban() {
		pendingUnbanId = null;
		const cv = document.getElementById('ipBansConfirmView');
		const content = document.getElementById('ipBansContent');
		if (cv) cv.style.display = 'none';
		if (content) content.style.display = 'block';
	}

	async function confirmUnban() {
		if (!pendingUnbanId) return;
		try {
			const d = await FHApi.post('admin_unban_ip', { id: pendingUnbanId });
			if (d.success) {
				cancelUnban();
				bansList.load();
				flashMessage('ipBansMessage', t('panel.modal.unban_ok'), 'success');
			} else {
				flashMessage('ipBansMessage', d.error || t('panel.modal.unban_failed'), 'error');
				cancelUnban();
			}
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
			cancelUnban();
		}
	}

	let reportsById = new Map();

	const reportsList = createList({
		key: 'reports',
		places: [['reportsBody', 5]],
		url: page => FHApi.url('get_reported_files', { page, state: document.getElementById('reportsState')?.value }),
		rows: data => data.reports,
		draw: data => renderReports(data.reports, data.total)
	});
	const loadReports = (page = 1) => reportsList.load(page);

	function renderReports(list, total) {
		const tbody = document.getElementById('reportsBody');
		reportsById = new Map();
		if (!list || !list.length) {
			tbody.innerHTML = messageRow(5, t(document.getElementById('reportsState')?.value === 'closed' ? 'panel.mod.none_closed' : 'panel.mod.none'));
			document.getElementById('reportsPagination').innerHTML = '';
			return;
		}
		const safeList = list.filter(r => {
			const id = Number(r && r.id);
			if (!Number.isSafeInteger(id) || id <= 0) return false;
			reportsById.set(id, r);
			return true;
		});
		tbody.innerHTML = safeList.map(r => {
			const id = Number(r.id);
			const open = r.status === 'open';
			const fileUrl = r.file_id ? window.FHUtil.shareUrl('file', r.file_id) : '';
			const name = esc(r.original_name || r.file_id || '—');
			const action = (kind, icon, label, extra = '') =>
				`<button class="action-btn${extra}" data-report-action="${kind}" data-report-id="${id}" title="${attr(t(label))}"><i class="fa-solid ${icon}"></i></button>`;
			return `<tr>
			<td class="col-primary"><div class="file-cell">
				<div class="file-icon"><i class="fa-solid ${fileUrl ? 'fa-file-lines' : 'fa-file-circle-xmark'}"></i></div>
				<div class="file-info">
					<strong>${fileUrl ? `<a href="${attr(fileUrl)}" target="_blank" rel="noopener noreferrer" class="file-link">${name}</a>` : name}</strong>
					<small${fileUrl ? ' class="row-id"' : ''}>${esc(fileUrl ? r.file_id : t('panel.mod.d_file_gone'))}</small>
				</div>
			</div></td>
			<td>${esc(r.report_title)}${open ? '' : `<br><span class="badge badge-info">${esc(t('panel.mod.st_' + r.status))}</span>`}</td>
			<td>${r.reporter_email ? `<div>${esc(r.reporter_name)}</div><small>${esc(r.reporter_email)}</small>` : `<small>${esc(t('panel.mod.reporter_forgotten'))}</small>`}</td>
			<td class="col-date"${sortValue(open ? r.created_at : r.resolved_at)}>${formatDate(open ? r.created_at : r.resolved_at)}${open ? '' : `<br><small>${esc(r.resolved_name || '—')}</small>`}</td>
			<td class="col-actions"><div class="actions">
				${action('details', 'fa-circle-info', 'panel.mod.details_tooltip')}
				${fileUrl ? `<a href="${attr(fileUrl)}" target="_blank" rel="noopener noreferrer" class="action-btn" title="${attr(t('panel.mod.view_file'))}"><i class="fa-solid fa-eye"></i></a>` : ''}
				${open && fileUrl && canResolveReports ? action('reject', 'fa-shield-halved', 'panel.mod.reject_tooltip') : ''}
				${open && fileUrl && canDeleteReportedFiles ? action('delete', 'fa-trash', 'panel.mod.delete_tooltip', ' del') : ''}
				${open && !fileUrl && canResolveReports ? action('close', 'fa-check', 'panel.mod.close_tooltip') : ''}
			</div></td>
		</tr>`;
		}).join('');
		tbody.querySelectorAll('[data-report-action][data-report-id]').forEach(button => {
			button.addEventListener('click', () => {
				const id = Number(button.dataset.reportId);
				const report = reportsById.get(id);
				if (!report) return;
				if (button.dataset.reportAction === 'details') showReportDetails(id);
				if (button.dataset.reportAction === 'reject') showRejectReport(report);
				if (button.dataset.reportAction === 'delete') askDeleteReported(report);
				if (button.dataset.reportAction === 'close') askCloseReport(report);
			});
		});
		renderPager(document.getElementById('reportsPagination'), Math.ceil(total / 20), total, reportsList.page(), 'loadReports', t('panel.mod.pager_label'));
	}

	let reportDetailsCurrent = null;

	function detailCell(label, value, opts = {}) {
		if (value === null || value === undefined || value === '') return '';
		const body = opts.raw ? value : esc(value);
		const sub = opts.sub ? `<span class="detail-sub">${esc(opts.sub)}</span>` : '';
		return `<div class="detail-group${opts.wide ? ' detail-wide' : ''}">
			<span class="detail-label">${esc(label)}</span>
			<span class="detail-value${opts.highlight ? ' highlight' : ''}">${body}</span>${sub}
		</div>`;
	}

	async function showReportDetails(id) {
		try {
			const d = await FHApi.get('get_report_details', { id });
			if (!d.success || !d.report) { showNotification(t('panel.mod.details_error'), 'error'); return; }
			const rep = d.report;
			reportDetailsCurrent = rep;

			const fileGone = !rep.file_id;
			const open = rep.status === 'open';
			const fileUrl = fileGone ? '' : window.FHUtil.shareUrl('file', rep.file_id);
			const show = (id, on) => { const button = document.getElementById(id); if (button) button.hidden = !on; };
			show('reportDetailsReject', open && !fileGone);
			show('reportDetailsDelete', open && !fileGone);
			show('reportDetailsClose', open && fileGone);
			const idLabel = document.getElementById('reportDetailsId');
			if (idLabel) idLabel.textContent = '#' + rep.id;
			const openBtn = document.getElementById('reportDetailsOpen');
			if (openBtn) {
				openBtn.href = fileUrl;
				openBtn.style.display = fileGone ? 'none' : '';
			}

			const meta = [
				fileGone ? t('panel.mod.d_file_gone') : formatSize(rep.size),
				rep.mime_type || '',
				rep.file_uploaded_at ? t('panel.mod.d_uploaded', { date: formatDate(rep.file_uploaded_at) }) : ''
			].filter(Boolean).map(x => `<span>${esc(x)}</span>`).join('');
			const reportLink = safeHttpUrl(rep.report_link);
			const emailHref = `mailto:${encodeURIComponent(String(rep.reporter_email || ''))}`;

			document.getElementById('reportDetailsContent').innerHTML = `
				<div class="report-subject${fileGone ? ' is-gone' : ''}">
					<div class="report-subject-icon"><i class="fa-solid ${fileGone ? 'fa-file-circle-xmark' : 'fa-file-lines'}"></i></div>
					<div class="report-subject-body">
						<strong>${esc(rep.original_name || t('panel.mod.d_file_gone'))}</strong>
						${fileGone ? '' : `<code>${esc(rep.file_id)}</code>`}
						<div class="report-subject-meta">${meta}</div>
					</div>
				</div>

				<div class="report-claim">
					<span class="detail-label">${esc(t('panel.mod.d_reason'))}</span>
					<p>${esc(rep.report_title)}</p>
					${reportLink ? `<a href="${attr(reportLink)}" target="_blank" rel="noopener noreferrer" class="detail-link"><i class="fa-solid fa-link"></i> ${esc(rep.report_link)}</a>` : ''}
				</div>

				${open ? '' : `<div class="report-section">
					<h4><i class="fa-solid fa-gavel"></i> ${esc(t('panel.mod.d_decision'))}</h4>
					<div class="report-details-grid">
						${detailCell(t('panel.mod.d_decision'), t('panel.mod.st_' + rep.status))}
						${detailCell(t('panel.mod.d_decided_by'), rep.resolved_name)}
						${detailCell(t('common.date'), formatDate(rep.resolved_at))}
						${detailCell(t('panel.mod.d_note'), rep.resolution_note, { wide: true })}
					</div>
				</div>`}

				${rep.additional_info ? `<div class="report-block">
					<span class="detail-label">${esc(t('panel.mod.d_info'))}</span>
					<pre>${esc(rep.additional_info)}</pre>
				</div>` : ''}

				<div class="report-section">
					<h4><i class="fa-solid fa-user-shield"></i> ${esc(t('panel.mod.d_reported_by'))}</h4>
					<div class="report-details-grid">
						${rep.reporter_email ? '' : detailCell(t('common.name'), t('panel.mod.reporter_forgotten'), { wide: true })}
						${detailCell(t('common.name'), rep.reporter_name)}
						${rep.reporter_email ? detailCell(t('auth.email'), `<a href="${attr(emailHref)}" class="detail-link">${esc(rep.reporter_email)}</a>`, { raw: true }) : ''}
						${detailCell(t('panel.mod.d_reporter_info'), rep.reporter_entity)}
						${detailCell(t('panel.mod.d_org'), rep.reporter_org)}
					</div>
				</div>

				<div class="report-section">
					<h4><i class="fa-solid fa-fingerprint"></i> ${esc(t('panel.mod.d_technical'))}</h4>
					<div class="report-details-grid">
						${detailCell(t('panel.mod.d_ip'), rep.ip_address)}
						${detailCell(t('common.date'), formatDate(rep.created_at))}
					</div>
				</div>`;
			showModal('reportDetailsModal');
		} catch (e) {
			showNotification(t('panel.mod.details_error'), 'error');
		}
	}

	function rejectFromDetails() {
		closeModal('reportDetailsModal');
		showRejectReport(reportDetailsCurrent);
	}

	function deleteFromDetails() {
		closeModal('reportDetailsModal');
		askDeleteReported(reportDetailsCurrent);
	}

	function closeFromDetails() {
		closeModal('reportDetailsModal');
		askCloseReport(reportDetailsCurrent);
	}

	function askCloseReport(report) {
		showConfirm(t('panel.modal.close_report'), t('panel.modal.close_report_q'),
			() => window.FHUi.singleFlight('panel-report-close', () => closeReport(report)),
			{ names: aboutReport(report), icon: 'fa-check', danger: false, confirmLabel: t('panel.modal.close_report_btn') });
	}

	async function closeReport(report) {
		try {
			const d = await FHApi.post('close_report', { report_id: report.id });
			if (!d.success) showNotification(d.error || t('common.error'), 'error');
			reportsList.load();
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
		}
	}

	const aboutReport = report => [report.original_name || report.file_id, report.report_title].filter(Boolean).map(String);

	function showRejectReport(report) {
		pendingRejectId = report.id;
		document.getElementById('rejectReason').value = '';
		document.getElementById('rejectReportNames').replaceChildren(...aboutReport(report).map(line => window.FHUi.node('li', '', line)));
		showModal('rejectReportModal');
	}

	function confirmRejectReport() {
		return window.FHUi.singleFlight('panel-report-reject', confirmRejectReportNow);
	}

	async function confirmRejectReportNow() {
		const reason = document.getElementById('rejectReason').value;
		if (!reason) { showNotification(t('panel.mod.need_reason'), 'error'); return; }
		try {
			const d = await FHApi.post('reject_report', { report_id: pendingRejectId, reason });
			if (d.success) { closeModal('rejectReportModal'); reportsList.load(); }
			else showNotification(d.error || t('panel.mod.reject_error'), 'error');
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
		}
	}

	let reportToDelete = null;

	async function askDeleteReported(report) {
		reportToDelete = report;
		const [block, copies, row] = ['Block', 'Copies', 'CopiesRow'].map(name => document.getElementById('deleteReported' + name));
		document.getElementById('deleteReportedNames').replaceChildren(...aboutReport(report).map(line => window.FHUi.node('li', '', line)));
		block.checked = false;
		copies.checked = false;
		row.hidden = true;
		showModal('deleteReportedModal');
		try {
			const d = report.copies === undefined ? await FHApi.get('get_report_details', { id: report.id }) : { success: true, report };
			if (reportToDelete !== report || !d.success || !(d.report.copies > 0)) return;
			document.getElementById('deleteReportedCopiesLabel').textContent = t('panel.blocked.copies_too', { n: d.report.copies });
			row.hidden = false;
		} catch (e) {
			row.hidden = true;
		}
	}

	const confirmDeleteReported = () => window.FHUi.singleFlight('panel-report-delete', () => deleteReported(reportToDelete));

	async function deleteReported(report) {
		const body = { file_id: report.file_id, report_id: report.id };
		if (document.getElementById('deleteReportedBlock').checked) body.block = true;
		if (document.getElementById('deleteReportedCopies').checked) body.copies = true;
		try {
			const d = await FHApi.post('delete_reported_file', body);
			if (d.success) {
				closeModal('deleteReportedModal');
				const parts = [t('panel.mod.deleted_answered', { n: d.answered })];
				if (d.copies) parts.push(t('panel.blocked.copies_deleted', { n: d.copies }));
				if (body.block) parts.push(t(d.blocked ? 'panel.blocked.done' : 'panel.blocked.unknown'));
				showNotification(parts.join(' '), body.block && !d.blocked ? 'error' : 'success');
			} else showNotification(d.error || t('panel.mod.delete_error'), 'error');
			reportsList.load();
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
		}
	}

	let blockedSearchTimer = null;
	const blockedSearch = () => (document.getElementById('blockedSearch')?.value || '').trim();
	const blockedList = createList({
		key: 'blocked',
		places: [['blockedBody', 6]],
		url: page => FHApi.url('admin_blocked_files', { page, search: blockedSearch() || null }),
		rows: data => data.rows,
		draw(data, page) {
			const small = text => (text ? `<br><small style="color:var(--text-muted)">${esc(text)}</small>` : '');
			document.getElementById('blockedBody').innerHTML = !data.rows.length
				? messageRow(6, t(blockedSearch() ? 'panel.files.no_match' : 'panel.blocked.none'))
				: data.rows.map(row => `<tr>
					<td class="col-primary"><div class="file-cell">
						<div class="file-icon"><i class="fa-solid fa-ban"></i></div>
						<div class="file-info"><strong title="${esc(row.name)}">${esc(row.name)}</strong><small title="${esc(row.sum)}">SHA-256 ${esc(row.sum.slice(0, 16))}…</small></div>
					</div></td>
					<td>${formatSize(row.size)}</td>
					<td class="col-date"${sortValue(row.blockedAt)}>${formatDate(row.blockedAt)}${small(row.blockedBy)}</td>
					<td class="col-text"${sortValue(row.attempts)}>${row.attempts}${small([row.lastAt ? formatDate(row.lastAt) : '', row.lastBy, row.lastIp].filter(Boolean).join(', '))}</td>
					<td>${row.copies}</td>
					<td class="col-actions"><div class="actions">
						${row.copies ? `<button class="action-btn del" data-fh-click="deleteBlockedCopies(${jsArg(row.sum)}, ${jsArg(row.name)}, ${row.copies})" title="${esc(t('panel.blocked.delete_copies'))}"><i class="fa-solid fa-trash"></i></button>` : ''}
						<button class="action-btn" data-fh-click="unblockFile(${jsArg(row.sum)}, ${jsArg(row.name)})" title="${esc(t('panel.blocked.unblock'))}"><i class="fa-solid fa-lock-open"></i></button>
					</div></td>
				</tr>`).join('');
			renderPager(document.getElementById('blockedPagination'), Math.ceil(data.total / 20), data.total, page, 'loadBlockedFiles');
		}
	});
	const loadBlockedFiles = (page = 1) => blockedList.load(page);

	function scheduleBlockedSearch() {
		clearTimeout(blockedSearchTimer);
		blockedSearchTimer = setTimeout(() => loadBlockedFiles(1), 300);
	}

	async function changeBlocked(action, sum, done) {
		try {
			const d = await FHApi.post(action, { sum });
			showNotification(d.success ? done(d) : d.error || t('common.error'), d.success ? 'success' : 'error');
		} catch (e) {
			showNotification(t('common.connection_error'), 'error');
		}
		blockedList.load();
	}

	const unblockFile = (sum, name) => showConfirm(t('panel.blocked.unblock'), t('panel.blocked.unblock_q', { name }),
		() => changeBlocked('admin_unblock_file', sum, () => t('panel.blocked.unblocked')), { icon: 'fa-lock-open', danger: false, confirmLabel: t('panel.blocked.unblock') });
	const deleteBlockedCopies = (sum, name, n) => showConfirm(t('panel.blocked.delete_copies'), t('panel.blocked.delete_copies_q', { name, n }),
		() => changeBlocked('admin_delete_blocked_copies', sum, d => t('panel.blocked.copies_deleted', { n: d.deleted })), { icon: 'fa-trash', confirmLabel: t('common.delete') });

	const auditList = createList({
		key: 'audit',
		places: [['auditBody', 5]],
		url: page => FHApi.url('admin_audit_log', { page }),
		draw(data, page) {
			document.getElementById('auditBody').innerHTML = !data.entries.length
				? messageRow(5, t('panel.audit.none'))
				: data.entries.map(e => `<tr>
					<td${sortValue(e.created_at)}>${formatDate(e.created_at)}</td>
					<td>${esc(e.username || '—')}</td>
					<td><span class="badge badge-info">${esc(e.action)}</span></td>
					<td>${esc(e.details || '')}</td>
					<td><code style="font-size:0.75rem">${esc(e.ip_address || '-')}</code></td>
				</tr>`).join('');
			renderPager(document.getElementById('auditPagination'), Math.ceil((data.total || 0) / 30), data.total || 0, page, 'loadAuditLog', t('panel.files.pager_events'));
		}
	});
	const loadAuditLog = (page = 1) => auditList.load(page);
	const refreshReports = reportsList.refresh;
	const refreshAuditLog = auditList.refresh;

	window.FHPanelModeration = Object.freeze({
		openIPBans, loadIPBans, scheduleBanSearch, banTypeLabel,
		showAddBanForm, updateBanInputPlaceholder, executeAddBan,
		unbanIP, cancelUnban, confirmUnban, loadReports, showReportDetails,
		confirmRejectReport, rejectFromDetails, deleteFromDetails, confirmDeleteReported, closeFromDetails, loadAuditLog,
		loadBlockedFiles, scheduleBlockedSearch, unblockFile, deleteBlockedCopies,
		refreshReports, refreshAuditLog, refreshBlockedFiles: blockedList.refresh
	});
}());
