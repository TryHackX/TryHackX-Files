(function () {
	'use strict';

	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const apiUrl = PANEL.apiUrl || '';
	const panelPermissions = new Set(Array.isArray(PANEL.perms) ? PANEL.perms : []);
	const canPremiumRefund = panelPermissions.has('premium.refunds');
	const canPremiumGrant = Boolean(PANEL.isAdmin || panelPermissions.has('premium.grants'));
	const perPage = 20;
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const { formatDate, sortValue } = window.FHUtil;
	const { formatMoney } = window.FHUtil;
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showConfirm = (...args) => window.showConfirm(...args);
	const showNotification = (...args) => window.showNotification(...args);
	const flashMessage = (...args) => window.flashMessage(...args);
	const { createList, messageRow, renderPager } = window.FHPanelLists;
	const refreshUsers = () => window.FHPanelCore.refreshUsers();
	const value = id => document.getElementById(id)?.value || '';
	const { paymentKindBadge, paymentStatusBadge } = window.FHPanelMyPremium;

	let grantUserName = '';
	let grantUserId = null;

	async function openPlanGrant(userId, username) {
		if (!grantable.length) {
			try {
				const d = await FHApi.get('admin_plans');
				if (d.success) grantable = d.grantable || [];
			} catch (e) { }
		}
		if (!grantable.length) {
			showNotification(t('panel.prem.no_plans'), 'error');
			return;
		}
		grantUserId = userId;
		grantUserName = username;
		document.getElementById('pgUserName').textContent = username;
		document.getElementById('pgRevoke').hidden = !heldPlan(userId);
		const msg = document.getElementById('planGrantMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		document.getElementById('pgPlan').innerHTML = `<option value="">${esc(t('panel.prem.grant_choose'))}</option>`
			+ grantable.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('');
		document.getElementById('pgDays').value = '';
		document.getElementById('pgNotify').checked = true;
		onGrantPlanChange();
		showModal('planGrantModal');
	}

	function onGrantPlanChange() {
		const hint = document.getElementById('pgDaysHint');
		const box = document.getElementById('pgDays');
		if (!hint || !box) return;
		const planId = parseInt(document.getElementById('pgPlan').value) || 0;
		const plan = grantable.find(p => Number(p.id) === planId);
		const planDays = plan ? Number(plan.duration_days) || 0 : 0;
		box.placeholder = planDays > 0 ? String(planDays) : (plan ? '0' : '');
		hint.textContent = !plan ? '' : planDays > 0
			? t('panel.prem.grant_days_hint', { time: FHUtil.days(planDays) })
			: t('panel.prem.grant_days_hint_forever');
	}

	function grantPlan() {
		return window.FHUi.singleFlight('panel-plan-grant', grantPlanNow);
	}

	async function grantPlanNow() {
		const planId = parseInt(document.getElementById('pgPlan').value) || 0;
		if (!planId) { flashMessage('planGrantMessage', t('panel.prem.grant_pick'), 'error'); return; }
		const raw = document.getElementById('pgDays').value.trim();
		const body = { user_id: grantUserId, plan_id: planId, notify: document.getElementById('pgNotify').checked };
		if (raw !== '') body.duration_days = parseInt(raw) || 0;
		try {
			const d = await FHApi.post('admin_plan_grant', body);
			if (d.success) {
				closeModal('planGrantModal');
				showNotification(d.expires_at
					? t('panel.prem.granted_until', { date: formatDate(d.expires_at) })
					: t('panel.prem.granted'), 'success');
				refreshUsers();
				if (document.getElementById('premSubsBody')) loadPremiumSubscribers();
				if (document.getElementById('premPaymentsBody')) loadPremiumPayments(1);
			} else {
				flashMessage('planGrantMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) { flashMessage('planGrantMessage', t('common.connection_error'), 'error'); }
	}

	function heldPlan(userId) {
		const row = subscribersShown.concat(window.FHPanelState?.getUsers() || []).find(user => Number(user.id) === Number(userId));
		return row && row.group_name ? { name: row.group_name, until: Number(row.group_expires_at) || 0 } : null;
	}

	function revokePlan() {
		const plan = heldPlan(grantUserId);
		if (!plan) return;
		const until = plan.until ? t('panel.prem.active_until', { date: formatDate(plan.until), n: Math.max(0, Math.ceil((plan.until - Date.now() / 1000) / 86400)) }) : t('panel.prem.no_expiry');
		showConfirm(t('panel.prem.grant_revoke'), t('panel.prem.revoke_q', { name: grantUserName }),
			() => window.FHUi.singleFlight('panel-plan-revoke', revokePlanNow),
			{ icon: 'fa-gem', confirmLabel: t('panel.prem.grant_revoke'), names: [plan.name, until] });
	}

	async function revokePlanNow() {
		try {
			const d = await FHApi.post('admin_plan_grant', {
				user_id: grantUserId, revoke: true,
				notify: document.getElementById('pgNotify').checked
			});
			if (d.success) {
				closeModal('planGrantModal');
				showNotification(t('panel.prem.revoked'), 'success');
				refreshUsers();
				if (document.getElementById('premSubsBody')) loadPremiumSubscribers();
				if (document.getElementById('premPaymentsBody')) loadPremiumPayments(1);
			} else {
				flashMessage('planGrantMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) { flashMessage('planGrantMessage', t('common.connection_error'), 'error'); }
	}

	let premiumDays = 30;
	let grantable = [];
	let bulkGroups = [];
	let bulkPreviewNonce = '';

	function setPremiumRange(days) {
		premiumDays = days;
		document.querySelectorAll('#premRange .scope-btn').forEach(b => {
			window.FHUi.press(b, Number(b.dataset.days) === days);
		});
		loadPremiumOverview();
	}

	const overview = createList({
		key: 'premoverview',
		places: [['premChart'], ['premPlansBody', 4]],
		url: () => FHApi.url('premium_overview', { days: premiumDays }),
		draw(d) {
			renderPremiumStats(d.stats);
			renderPremiumChart(d.series);
			renderPremiumPlans(d.plans || []);
		}
	});
	const loadPremiumOverview = () => overview.load();

	function renderPremiumStats(s) {
		const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
		const rev = s.revenue || [];
		set('premRevenue', rev.length ? rev.map(r => formatMoney(r.minor, r.currency)).join(' · ') : formatMoney(0, ''));
		set('premOrders', s.orders || 0);
		set('premBuyers', s.buyers || 0);
		set('premActive', s.active || 0);
		set('premPending', s.pending || 0);
		set('premCanceled', s.canceled || 0);

		const main = rev[0];
		set('premAvg', main && main.orders ? formatMoney(Math.round(main.minor / main.orders), main.currency) : '—');

		const started = (s.orders || 0) + (s.pending || 0) + (s.canceled || 0);
		set('premConv', started ? Math.round(((s.orders || 0) / started) * 100) + '%' : '—');
	}

	function renderPremiumPlans(plans) {
		const body = document.getElementById('premPlansBody');
		if (!body) return;
		if (!plans.length) {
			body.innerHTML = `<tr><td colspan="4" class="empty">${esc(t('panel.prem.no_plans'))}</td></tr>`;
			return;
		}
		body.innerHTML = plans.map(p => `<tr>
			<td><strong>${esc(p.name)}</strong></td>
			<td class="money">${p.amountMinor ? esc(formatMoney(p.amountMinor, p.currency)) : '—'}</td>
			<td>${p.durationDays ? esc(FHUtil.days(p.durationDays)) : esc(t('panel.prem.forever'))}</td>
			<td>${p.enabled
				? `<span class="badge badge-success">${esc(t('panel.users.active'))}</span>`
				: `<span class="badge badge-muted">${esc(t('panel.users.inactive'))}</span>`}</td>
		</tr>`).join('');
	}

	function renderPremiumChart(series) {
		const holder = document.getElementById('premChart');
		if (!holder || !series) return;
		const days = series.days || [];
		const meta = document.getElementById('premChartMeta');
		if (meta) meta.textContent = t('panel.prem.chart_meta', { currency: series.currency || '' });
		if (!days.length) { window.FHPanelChart.clear(holder, t('panel.dash.no_data')); return; }
		window.FHPanelChart.draw(holder, {
			name: t('panel.prem.chart_title'),
			points: days.map(window.FHUtil.formatServerDay),
			marks: fits => window.FHPanelChart.some(days.map(day => day.slice(5)), fits),
			format: value => formatMoney(Math.round(value * 100), series.currency || ''),
			series: [{ name: t('panel.prem.stat_revenue'), values: series.revenue || [] }]
		});
	}

	function paymentRow(p, invoices) {
		const byAdmin = p.kind === 'admin_grant' || p.kind === 'admin_revoke';
		const button = (action, icon, key) => `<button class="action-btn" data-fh-click="${action}(${jsArg(p.ext_order_id)})" title="${esc(t(key))}">`
			+ `<i class="fa-solid ${icon}"></i></button>`;
		const actions = [
			canPremiumRefund && p.stuck ? button('retryPremiumOrder', 'fa-arrows-rotate', 'panel.prem.retry_btn') : '',
			canPremiumRefund && p.refundable ? button('askPremiumRefund', 'fa-rotate-left', 'panel.prem.refund_btn') : '',
			invoices && ['COMPLETED', 'REFUNDED'].includes(p.status) && Number(p.amount_minor) > 0
				? `<a class="action-btn" href="${apiUrl}?action=invoice&order=${encodeURIComponent(p.ext_order_id)}" target="_blank" rel="noopener noreferrer" title="${esc(t('panel.prem.invoice_btn'))}"><i class="fa-solid fa-file-invoice"></i></a>`
				: ''
		].join('');
		return `<tr>
			<td${sortValue(p.created_at)}>${formatDate(p.created_at)}</td>
			<td>${p.username
				? `<strong>${esc(p.username)}</strong><br><small style="color:var(--text-muted)">${esc(p.email || '')}</small>`
				: `<span class="badge badge-muted">${esc(t('panel.coll.owner_deleted'))}</span>`}</td>
			<td>${esc(p.plan_name || '—')} ${paymentKindBadge(p.kind, p.actor_name)}${p.ad_name
				? `<br><small style="color:var(--text-muted)">${esc(p.ad_name)}</small>` : ''}</td>
			<td class="money">${esc(formatMoney(p.amount_minor, p.currency))}${Number(p.is_test)
				? `<br><span class="badge badge-muted">${esc(t('panel.prem.test_order'))}</span>` : ''}</td>
			<td>${paymentStatusBadge(p.status, p.stuck)}${p.stuck_text
				? `<br><small class="premium-stuck-reason">${esc(p.stuck_text)}</small>` : ''}</td>
			<td>${byAdmin
				? `<span style="color:var(--text-muted); font-size:0.8rem;">${esc(p.actor_name ? t('panel.prem.by_admin', { name: p.actor_name }) : '—')}</span>`
				: `<div class="premium-order-cell"><code>${esc(p.provider_order_id || p.ext_order_id)}</code><span class="premium-order-actions">${actions}</span></div>`}</td>
		</tr>`;
	}

	let paymentsShown = [];
	const payments = createList({
		key: 'payments',
		places: [['premPaymentsBody', 6]],
		url: page => FHApi.url('premium_payments', {
			page, per_page: perPage, status: value('premStatus'), kind: value('premKind'), search: value('premSearch')
		}),
		rows: d => d.payments,
		draw(d, page) {
			paymentsShown = d.payments;
			document.getElementById('premPaymentsBody').innerHTML = d.payments.length
				? d.payments.map(p => paymentRow(p, d.invoicesEnabled)).join('')
				: messageRow(6, t(value('premStatus') || value('premKind') || value('premSearch').trim() ? 'panel.prem.no_match' : 'panel.prem.no_payments'));
			renderPager(document.getElementById('premPaymentsPagination'),
				Math.ceil((d.total || 0) / perPage), d.total || 0, page, 'loadPremiumPayments', t('panel.prem.pager_label'));
		}
	});
	const loadPremiumPayments = page => payments.load(page);

	async function askPremiumRefund(extOrderId) {
		let preview;
		try {
			preview = await FHApi.get('premium_refund_preview', { ext_order_id: extOrderId });
		} catch (e) { showNotification(t('common.connection_error'), 'error'); return; }
		if (!preview || !preview.success) {
			showNotification((preview && preview.error) || t('common.error'), 'error');
			return;
		}
		const question = t('panel.prem.refund_q', { amount: preview.amount, provider: preview.provider }) + ' ' + preview.effect;
		const paid = paymentsShown.find(p => p.ext_order_id === extOrderId) || {};
		const buyer = [paid.username || t('panel.coll.owner_deleted'), paid.email].filter(Boolean).join(', ');
		showConfirm(t('panel.prem.refund_btn'), question, async () => {
			try {
				const d = await FHApi.post('admin_premium_refund', { ext_order_id: extOrderId });
				if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
				const key = d.unanswered ? 'refund_unanswered' : (d.pending ? 'refund_pending' : 'refund_ok');
				showNotification(t('panel.ads.' + key), d.unanswered ? 'info' : 'success');
				loadPremiumPayments();
				loadPremiumSubscribers();
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
		}, { icon: 'fa-rotate-left', confirmLabel: t('panel.prem.refund_btn'), names: [buyer, [paid.plan_name, paid.ad_name].filter(Boolean).join(': ')].filter(Boolean) });
	}

	async function retryPremiumOrder(extOrderId) {
		try {
			const d = await FHApi.post('admin_premium_retry', { ext_order_id: extOrderId });
			showNotification(d.message || d.error || t('common.error'), d.success ? 'success' : 'error');
			loadPremiumPayments();
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	let subscribersShown = [];
	const subscribers = createList({
		key: 'subscribers',
		places: [['premSubsBody', 6]],
		url: page => FHApi.url('premium_subscribers', { page, search: value('premSubsSearch').trim() || null }),
		rows: d => d.subscribers,
		draw(d, page) {
			const body = document.getElementById('premSubsBody');
			const list = d.subscribers;
			subscribersShown = list;
			grantable = Array.isArray(d.plans) ? d.plans : grantable;
			bulkGroups = Array.isArray(d.groups) ? d.groups : bulkGroups;
			renderPager(document.getElementById('premSubsPagination'),
				Math.ceil((d.total || 0) / perPage), d.total || 0, page, 'loadPremiumSubscribers', t('panel.prem.subs_pager'));
			if (!list.length) {
				body.innerHTML = messageRow(6, t(value('premSubsSearch').trim() ? 'panel.prem.no_match' : 'panel.prem.no_subs'));
				return;
			}
			const now = Math.floor(Date.now() / 1000);
			body.innerHTML = list.map(u => {
				const exp = Number(u.group_expires_at) || 0;
				const expCell = exp
					? (exp < now
						? `<span class="badge badge-danger">${esc(t('panel.prem.expired'))}</span>`
						: `${formatDate(exp)} <small style="color:var(--text-muted)">(${esc(t('panel.prem.days_left', { n: Math.ceil((exp - now) / 86400) }))})</small>`)
					: `<span class="badge badge-muted">${esc(t('panel.prem.no_expiry'))}</span>`;
				const safeName = jsArg(u.username);
				return `<tr>
					<td><strong>${esc(u.username)}</strong><br><small style="color:var(--text-muted)">${esc(u.email || '')}</small></td>
					<td><span class="badge badge-info">${esc(u.group_name || '—')}</span></td>
					<td${sortValue(exp || Number.MAX_SAFE_INTEGER)}>${expCell}</td>
					<td>${Number(u.purchases) || 0}</td>
					<td${sortValue(u.last_paid)}>${u.last_paid ? formatDate(u.last_paid) : '—'}</td>
					<td class="col-actions"><div class="actions">${canPremiumGrant
						? `<button class="action-btn" data-fh-click="openPlanGrant(${u.id}, ${safeName})" title="${esc(t('panel.prem.grant_title'))}"><i class="fa-solid fa-gem"></i></button>`
						: ''}</div></td>
				</tr>`;
			}).join('');
		}
	});
	const loadPremiumSubscribers = page => subscribers.load(page);

	async function openBulkPlanGrant() {
		if (!grantable.length || !bulkGroups.length) await loadPremiumSubscribers();
		if (!grantable.length) {
			showNotification(t('panel.prem.no_plans'), 'error');
			return;
		}
		bulkPreviewNonce = '';
		document.getElementById('bulkPlanMessage').className = 'auth-message';
		document.getElementById('bulkPreview').hidden = true;
		document.getElementById('bulkExecuteBtn').hidden = true;
		const planOptions = grantable.map(plan => `<option value="${plan.id}" data-days="${Number(plan.duration_days) || 0}">${esc(plan.name)}</option>`).join('');
		document.getElementById('bulkTargetPlan').innerHTML = planOptions;
		document.getElementById('bulkBoughtPlan').innerHTML = `<option value="0">${esc(t('panel.prem.bulk_any_plan'))}</option>${planOptions}`;
		document.getElementById('bulkGroup').innerHTML = bulkGroups.map(group => `<option value="${group.id}">${esc(group.name)}</option>`).join('');
		const now = Math.floor(Date.now() / 1000);
		const iso = ts => window.FHUtil.serverDate(ts, PANEL.timeZone);
		const today = now;
		const monthAgo = now - 30 * 86400;
		document.getElementById('bulkFrom').value = iso(monthAgo);
		document.getElementById('bulkTo').value = iso(today);
		updateBulkSourceFields();
		showModal('bulkPlanModal');
	}

	function updateBulkSourceFields() {
		const source = document.getElementById('bulkSource')?.value || 'active_subscribers';
		document.getElementById('bulkGroupWrap').hidden = source !== 'group';
		document.getElementById('bulkBuyerFields').hidden = source !== 'buyers';
		bulkPreviewNonce = '';
		document.getElementById('bulkPreview').hidden = true;
		document.getElementById('bulkExecuteBtn').hidden = true;
	}

	async function previewBulkPlanGrant() {
		const source = document.getElementById('bulkSource').value;
		const body = {
			source,
			group_id: Number(document.getElementById('bulkGroup').value) || 0,
			purchased_plan_id: Number(document.getElementById('bulkBoughtPlan').value) || 0,
			from: document.getElementById('bulkFrom').value,
			to: document.getElementById('bulkTo').value,
			plan_id: Number(document.getElementById('bulkTargetPlan').value) || 0,
			duration_days: Number(document.getElementById('bulkDays').value) || 0,
			include_others: document.getElementById('bulkOthers').checked,
			notify: document.getElementById('bulkNotify').checked
		};
		try {
			const d = await FHApi.post('premium_bulk_preview', body);
			if (!d.success) { flashMessage('bulkPlanMessage', d.error || t('common.error'), 'error'); return; }
			bulkPreviewNonce = d.nonce;
			const preview = document.getElementById('bulkPreview');
			preview.textContent = t('panel.prem.bulk_preview_result', { n: d.count, plan: d.plan, time: FHUtil.days(d.days) })
				+ (d.others ? ' ' + t(body.include_others ? 'panel.prem.bulk_others_lose' : 'panel.prem.bulk_others_skipped', { n: d.others }) : '');
			preview.hidden = false;
			document.getElementById('bulkExecuteBtn').hidden = d.count < 1;
		} catch (_error) { flashMessage('bulkPlanMessage', t('common.connection_error'), 'error'); }
	}

	async function executeBulkPlanGrant() {
		if (!bulkPreviewNonce) return;
		const nonce = bulkPreviewNonce;
		bulkPreviewNonce = '';
		document.getElementById('bulkExecuteBtn').disabled = true;
		try {
			const d = await FHApi.post('premium_bulk_execute', { nonce });
			if (!d.success) { bulkFailed(d.error || t('common.error')); return; }
			closeModal('bulkPlanModal');
			showNotification(t('panel.prem.bulk_done', { n: d.granted, failed: d.failed }), d.failed ? 'info' : 'success');
			loadPremiumSubscribers();
		} catch (_error) { bulkFailed(t('common.connection_error')); }
		finally { document.getElementById('bulkExecuteBtn').disabled = false; }
	}

	function bulkFailed(reason) {
		updateBulkSourceFields();
		flashMessage('bulkPlanMessage', reason + ' ' + t('panel.prem.bulk_again'), 'error', 0);
	}

	let premiumSearchTimer = null;
	function schedulePremiumSearch() {
		clearTimeout(premiumSearchTimer);
		premiumSearchTimer = setTimeout(() => loadPremiumPayments(1), 350);
	}

	let subscriberSearchTimer = null;
	function scheduleSubscriberSearch() {
		clearTimeout(subscriberSearchTimer);
		subscriberSearchTimer = setTimeout(() => loadPremiumSubscribers(1), 350);
	}

	window.FHPanelPremium = Object.freeze({
		setPremiumRange, loadPremiumPayments, loadPremiumSubscribers, loadPremiumOverview, openBulkPlanGrant,
		updateBulkSourceFields, previewBulkPlanGrant, executeBulkPlanGrant, onGrantPlanChange,
		askPremiumRefund, retryPremiumOrder, openPlanGrant, grantPlan, revokePlan, schedulePremiumSearch,
		scheduleSubscriberSearch
	});
}());
