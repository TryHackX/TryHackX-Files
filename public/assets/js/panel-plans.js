(function () {
	'use strict';

	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const jsArg = window.FHUtil.jsArg;
	const safeHttpUrl = window.FHUtil.safeHttpUrl;
	const { formatDay, sortValue } = window.FHUtil;
	const { formatMoney, parseAmount, fillCurrencies } = window.FHUtil;
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showConfirm = (...args) => window.showConfirm(...args);
	const showNotification = (...args) => window.showNotification(...args);
	const flashMessage = (...args) => window.flashMessage(...args);
	const { createList, messageRow } = window.FHPanelLists;

	let plans = [];
	let planGroups = [];
	let checkout = { ready: false, test: false, currency: 'PLN', currencies: ['PLN'] };

	const planTable = createList({
		key: 'plans',
		places: [['plansBody', 7]],
		url: () => FHApi.url('admin_plans'),
		draw(d) {
			plans = d.plans || [];
			planGroups = d.groups || [];
			checkout = Object.assign(checkout, d.checkout || {});
			const testNote = document.getElementById('premTestMode');
			if (testNote) testNote.hidden = !checkout.test;
			renderPlans();
		}
	});
	const loadPlans = () => planTable.load();

	async function savePremiumSettings() {
		const val = (id) => document.getElementById(id)?.value || '';
		const on = (id) => document.getElementById(id)?.checked ? '1' : '0';
		try {
			const d = await FHApi.post('admin_premium_settings', {
				premium_enabled: on('premEnabled'),
				premium_title: val('premTitle'),
				premium_intro: val('premIntro'),
				premium_footer: val('premFooter'),
				premium_show_header: on('premShowHeader'),
				premium_show_home: on('premShowHome'),
				premium_show_panel: on('premShowPanel'),
				invoice_enabled: on('premInvoiceEnabled'),
				invoice_seller: val('premInvoiceSeller'),
				invoice_prefix: val('premInvoicePrefix').trim(),
				invoice_footer: val('premInvoiceFooter'),
				invoice_buyer_years: val('premInvoiceBuyerYears')
			});
			if (d.success) {
				const years = document.getElementById('premInvoiceBuyerYears');
				if (years && d.settings) years.value = d.settings.invoice_buyer_years;
				window.FHPanelSettings.markSaved('premiumSettings');
				showNotification(t('panel.ctl.saved') + (d.notes || ''), 'success');
			} else flashMessage('premiumMessage', d.error || t('common.error'), 'error');
		} catch (e) { flashMessage('premiumMessage', t('common.connection_error'), 'error'); }
	}

	function regeneratePremiumToken() {
		const opts = { danger: false, icon: 'fa-key', confirmLabel: t('panel.prem.api_generate') };
		showConfirm(t('panel.prem.api_title'), t('panel.prem.api_regen_warn'), async () => {
			try {
				const d = await FHApi.post('admin_premium_token', {});
				if (!d.success) { flashMessage('premiumMessage', d.error || t('common.error'), 'error'); return; }
				const box = document.getElementById('premTokenBox');
				box.style.display = '';
				box.innerHTML = `<strong>${esc(t('panel.prem.api_token_once'))}</strong>
					<div class="prem-token-row">
						<code id="premTokenValue">${esc(d.token)}</code>
						<button type="button" class="btn btn-sm" data-fh-click="copyPremiumToken(event)">
							<i class="fa-solid fa-copy"></i> ${esc(t('common.copy'))}
						</button>
					</div>`;
				const label = document.getElementById('premTokenBtnLabel');
				if (label) label.textContent = t('panel.prem.api_regenerate');
				box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			} catch (e) { flashMessage('premiumMessage', t('common.connection_error'), 'error'); }
		}, opts);
	}

	function copyPremiumToken(ev) {
		const el = document.getElementById('premTokenValue');
		if (!el) return;
		const anchor = ev ? ev.target.closest('button') : null;
		window.FHUtil.copyText(el.textContent).then(
			copied => (copied ? showNotification(t('common.copied'), 'copy', anchor) : showNotification(t('panel.coll.copy_failed'), 'error'))
		);
	}

	let paymentPlugins = [];

	const pluginCards = createList({
		key: 'plugins',
		places: [['pluginGrid']],
		url: () => FHApi.url('admin_payment_plugins'),
		draw(data) {
			paymentPlugins = data.plugins || [];
			document.getElementById('pluginGrid').innerHTML = paymentPlugins.map(p => {
				const filled = p.fields.filter(field => field.saved).length;
				const total = p.fields.length;
				const state = (total && filled === total)
					? `<span class="plugin-state ok"><i class="fa-solid fa-circle-check"></i> ${esc(t('panel.plug.ready'))}</span>`
					: `<span class="plugin-state">${esc(t('panel.plug.todo', { n: total - filled }))}</span>`;
				return `<button type="button" class="plugin-card" data-fh-click="openPlugin(${jsArg(p.id)})">
					<span class="plugin-card-top">
						<i class="fa-solid ${esc(p.icon)}"></i>
						<span class="plugin-flags">
							${p.active ? `<span class="plugin-flag"><i class="fa-solid fa-check"></i> ${esc(t('panel.plug.active'))}</span>` : ''}
							${p.active && p.testMode ? `<span class="plugin-flag is-warning"><i class="fa-solid fa-flask"></i> ${esc(t('panel.plug.env_sandbox'))}</span>` : ''}
							${p.serverSide ? `<span class="plugin-flag" title="${esc(t('panel.plug.server_side_hint'))}">${esc(t('panel.plug.server_side'))}</span>` : ''}
						</span>
					</span>
					<span class="plugin-name">${esc(p.name)}</span>
					<span class="plugin-methods">${esc(p.methods)}</span>
					${state}
				</button>`;
			}).join('');
		}
	});
	const loadPaymentPlugins = () => pluginCards.load();

	let currentPlugin = null;
	function openPlugin(id) {
		const p = paymentPlugins.find(x => x.id === id);
		if (!p) return;
		currentPlugin = p;

		document.getElementById('pluginName').textContent = p.name;
		document.getElementById('pluginIcon').className = `fa-solid ${p.icon}`;
		document.getElementById('pluginNotes').innerHTML =
			window.FHPanelDocs.renderMarkdown(p.notes || '');

		const docs = document.getElementById('pluginDocs');
		const docsUrl = safeHttpUrl(p.docs);
		docs.style.display = docsUrl ? '' : 'none';
		if (docsUrl) docs.href = docsUrl;
		else docs.removeAttribute('href');

		const fieldHolder = document.getElementById('pluginFields');
		fieldHolder.innerHTML = p.fields.map(pluginField).join('');
		window.FHPanelCore.bindLabels(fieldHolder);
		const testButton = document.getElementById('pluginTestBtn');
		if (testButton) testButton.style.display = p.testable ? '' : 'none';

		const msg = document.getElementById('pluginMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		window.FHUi.addEyes(document.getElementById('pluginModal'));
		showModal('pluginModal');
	}

	function pluginField(field) {
		const attrs = `class="plugin-field" data-field="${esc(field.key)}"`;
		if (field.type === 'select') {
			return `<div class="form-group"><label>${esc(field.label)}</label>
				<select ${attrs}>${field.options.map(option => `<option value="${esc(option)}"${option === field.value ? ' selected' : ''}>${esc(
					field.key === 'environment' ? t('panel.plug.env_' + option) : option
				)}</option>`).join('')}</select></div>`;
		}
		if (field.type === 'secret') {
			return `<div class="form-group"><label>${esc(field.label)}</label>
				<div class="plugin-secret">
					<input type="password" ${attrs} value="" autocomplete="new-password" placeholder="${field.saved ? '••••••••' : ''}">
					${field.saved ? `<button type="button" class="btn btn-sm" data-fh-click="clearPluginSecret(${jsArg(field.key)})">
						<i class="fa-solid fa-trash"></i> ${esc(t('panel.plug.secret_clear'))}</button>` : ''}
				</div>
				${field.saved ? `<small>${esc(t('panel.plug.secret_saved'))}</small>` : ''}</div>`;
		}
		return `<div class="form-group"><label>${esc(field.label)}</label>
			<input type="text" ${attrs} value="${esc(field.value)}" autocomplete="off"></div>`;
	}

	function clearPluginSecret(key) {
		if (!currentPlugin) return;
		const field = currentPlugin.fields.find(item => item.key === key);
		showConfirm(t('panel.plug.secret_clear'), t('panel.plug.secret_clear_q', { name: field ? field.label : key }), async () => {
			try {
				const d = await FHApi.post('admin_payment_plugin_save', { id: currentPlugin.id, values: {}, clear: [key] });
				if (!d.success) { flashMessage('pluginMessage', d.error || t('common.error'), 'error'); return; }
				const id = currentPlugin.id;
				await loadPaymentPlugins();
				openPlugin(id);
			} catch (e) { flashMessage('pluginMessage', t('common.connection_error'), 'error'); }
		}, { danger: true, icon: 'fa-trash', confirmLabel: t('panel.plug.secret_clear') });
	}

	async function savePlugin(apply) {
		if (!currentPlugin) return;
		const values = {};
		document.querySelectorAll('#pluginFields .plugin-field').forEach(inp => {
			values[inp.dataset.field] = inp.value;
		});
		try {
			const d = await FHApi.post('admin_payment_plugin_save', { id: currentPlugin.id, values });
			if (!d.success) { flashMessage('pluginMessage', d.error || t('common.error'), 'error'); return; }
			closeModal('pluginModal');
			await loadPaymentPlugins();
			if (apply && d.checkout) {
				openPlanForm();
				document.getElementById('planCheckoutType').value = d.checkout.checkout_type;
				document.getElementById('planCheckoutUrl').value = d.checkout.checkout_url || '';
				document.getElementById('planCheckoutHtml').value = d.checkout.checkout_html || '';
				onPlanCheckoutTypeChange();
			} else {
				showNotification(t('panel.ctl.saved'), 'success');
			}
		} catch (e) { flashMessage('pluginMessage', t('common.connection_error'), 'error'); }
	}

	async function testPaymentPlugin() {
		if (!currentPlugin) return;
		const button = document.getElementById('pluginTestBtn');
		if (button) button.disabled = true;
		try {
			const d = await FHApi.post('admin_payment_plugin_test', { id: currentPlugin.id });
			flashMessage(
				'pluginMessage',
				(d && (d.message || d.error)) || t('panel.plug.test_failed'),
				d && d.success ? 'success' : 'error'
			);
		} catch (e) {
			flashMessage('pluginMessage', t('common.connection_error'), 'error');
		} finally {
			if (button) button.disabled = false;
		}
	}

	function renderPlans() {
		const body = document.getElementById('plansBody');
		if (!body) return;
		if (!plans.length) {
			body.innerHTML = `<tr><td colspan="7" class="empty">${esc(t('panel.prem.none'))}</td></tr>`;
			return;
		}
		body.innerHTML = plans.map(p => {
			const group = p.group_name
				? `<span class="owner-name">${esc(p.group_name)}</span>`
				: `<span class="badge badge-danger">${esc(t('panel.prem.no_group'))}</span>`;
			const duration = Number(p.duration_days) > 0
				? FHUtil.days(p.duration_days)
				: t('panel.prem.forever');
			const kind = p.kind && p.kind !== 'paid'
				? ` <span class="badge badge-muted">${esc(t('panel.prem.badge_' + p.kind))}</span>`
				: '';
			const system = Number(p.is_system)
				? ` <span class="badge badge-muted" title="${esc(t('panel.prem.system_hint'))}"><i class="fa-solid fa-lock"></i> ${esc(t('panel.prem.system'))}</span>`
				: '';
			const del = Number(p.is_system)
				? ''
				: `<button class="action-btn del" data-fh-click="askDeletePlan(${p.id}, ${jsArg(p.name)})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>`;
			return `<tr>
				<td><strong>${esc(p.name)}</strong>${kind}${system}${Number(p.highlighted) ? ` <span class="badge badge-success">${esc(t('panel.prem.highlighted'))}</span>` : ''}</td>
				<td>${group}</td>
				<td>${esc(p.price || '—')} <small style="color:var(--text-muted)">${esc(p.period || '')}</small>${p.checkout_type === 'builtin' && (p.kind || 'paid') === 'paid'
					? `<br><small style="color:var(--text-muted)">${esc(t('panel.prem.charges', { amount: formatMoney(p.amount_minor, p.currency) }))}</small>` : ''}</td>
				<td>${esc(duration)}</td>
				<td>${esc(['builtin', 'link', 'html', 'none'].includes(p.checkout_type) ? t('panel.prem.checkout_' + p.checkout_type) : p.checkout_type)}</td>
				<td><label class="lang-toggle"><input type="checkbox" ${Number(p.enabled) ? 'checked' : ''}
					data-fh-change="togglePlanEnabled(${p.id}, this.checked)"><span></span></label></td>
				<td class="col-actions"><div class="actions">
					<button class="action-btn" data-fh-click="openPlanForm(${p.id})" title="${esc(t('common.edit'))}"><i class="fa-solid fa-pen"></i></button>
					${del}
				</div></td>
			</tr>`;
		}).join('');
	}

	function openPlanForm(id = null) {
		const p = id ? plans.find(x => Number(x.id) === Number(id)) : null;
		document.getElementById('planModalTitle').textContent = t(p ? 'panel.prem.edit' : 'panel.prem.add');
		const set = (elId, v) => { const el = document.getElementById(elId); if (el) el.value = v === null || v === undefined ? '' : v; };

		fillPlanGroups(p ? (p.kind || 'paid') : 'paid', p ? (p.group_id || '') : '');

		set('planId', p ? p.id : '');
		set('planName', p ? p.name : '');
		set('planPrice', p ? p.price : '');
		set('planPeriod', p ? p.period : '');
		set('planAmount', p && Number(p.amount_minor) ? (Number(p.amount_minor) / 100).toFixed(2) : '');
		fillCurrencies(document.getElementById('planCurrency'), (p && p.currency) || checkout.currency, checkout.currencies);
		set('planDuration', p ? p.duration_days : '');
		set('planBadge', p ? p.badge : '');
		set('planDescFormat', p ? p.description_format : 'markdown');
		set('planDescription', p ? p.description : '');
		set('planFeatures', p ? p.features : '');
		set('planCheckoutType', p ? p.checkout_type : 'link');
		set('planCheckoutUrl', p ? p.checkout_url : '');
		set('planCheckoutHtml', p ? p.checkout_html : '');
		set('planButtonLabel', p ? p.button_label : '');
		set('planSortOrder', p ? p.sort_order : 0);
		set('planKind', p ? (p.kind || 'paid') : 'paid');
		document.getElementById('planHighlighted').checked = p ? !!Number(p.highlighted) : false;
		document.getElementById('planEnabled').checked = p ? !!Number(p.enabled) : false;
		document.getElementById('planShowLimits').checked = p ? !!Number(p.show_limits) : false;
		const selectedLimitFields = new Set(
			String(p ? (p.limit_fields || '') : 'quota,file,files,concurrent,retention,transfer')
				.split(',').filter(Boolean)
		);
		document.querySelectorAll('.plan-limit-field').forEach(box => {
			box.checked = selectedLimitFields.has(box.value);
		});
		document.getElementById('planAutoContent').checked = p ? !!Number(p.auto_content) : true;

		showPlanFields();
		onPlanAmountInput();
		const msg = document.getElementById('planMessage');
		if (msg) { msg.textContent = ''; msg.className = 'auth-message'; }
		showModal('planModal');
	}

	function fillPlanGroups(kind, selected) {
		const usable = planGroups.filter(g => kind !== 'paid' || g.sellable || String(g.id) === String(selected));
		document.getElementById('planGroup').innerHTML =
			`<option value="">${esc(t('panel.prem.no_group'))}</option>` +
			usable.map(g => `<option value="${g.id}">${esc(g.name)}</option>`).join('');
		document.getElementById('planGroup').value = selected === null || selected === undefined ? '' : String(selected);
	}

	function onPlanAmountInput() {
		const hint = document.getElementById('planAmountPreview');
		if (!hint) return;
		const minor = parseAmount(document.getElementById('planAmount').value);
		const currency = document.getElementById('planCurrency').value;
		if (Number.isNaN(minor)) hint.textContent = t('panel.prem.amount_bad');
		else hint.textContent = minor > 0 ? t('panel.prem.charges', { amount: formatMoney(minor, currency) }) : '';
		const warning = document.getElementById('planCurrencyWarning');
		if (warning) {
			const builtin = document.getElementById('planCheckoutType').value === 'builtin';
			warning.hidden = !(builtin && checkout.ready && currency !== checkout.currency);
			warning.textContent = t('panel.prem.currency_mismatch', { currency: checkout.currency });
		}
	}

	function onPlanKindChange() {
		const kind = document.getElementById('planKind').value;
		if (kind !== 'paid') document.getElementById('planShowLimits').checked = true;
		fillPlanGroups(kind, document.getElementById('planGroup').value);
		showPlanFields();
	}

	function showPlanFields() {
		const kind = document.getElementById('planKind').value;
		const paid = kind === 'paid';
		document.querySelectorAll('#planModal [data-plan-sale]').forEach(el => {
			el.style.display = paid ? '' : 'none';
		});
		const hint = document.getElementById('planKindHint');
		if (hint) hint.textContent = t('panel.prem.kind_hint_' + kind);
		onPlanLimitsToggle();
		if (paid) onPlanCheckoutTypeChange();

		const autoRow = document.getElementById('planAutoRow');
		const autoBox = document.getElementById('planAutoContent');
		if (autoRow) autoRow.style.display = paid ? 'none' : '';
		const auto = !paid && autoBox && autoBox.checked;
		document.querySelectorAll('#planModal [data-plan-auto]').forEach(el => {
			el.style.display = auto ? 'none' : '';
		});
		const note = document.getElementById('planAutoNote');
		if (note) note.style.display = auto ? '' : 'none';
	}

	function onPlanLimitsToggle() {
		const row = document.getElementById('planLimitFields');
		if (row) row.style.display = document.getElementById('planShowLimits').checked ? '' : 'none';
	}

	function onPlanCheckoutTypeChange() {
		const type = document.getElementById('planCheckoutType').value;
		document.getElementById('planCheckoutUrlRow').style.display = type === 'link' ? '' : 'none';
		document.getElementById('planCheckoutHtmlRow').style.display = type === 'html' ? '' : 'none';
		const hint = document.getElementById('planBuiltinHint');
		if (hint) hint.style.display = type === 'builtin' ? '' : 'none';
		onPlanAmountInput();
	}

	function savePlan() {
		return window.FHUi.singleFlight('panel-plan-save', savePlanNow);
	}

	async function savePlanNow() {
		const val = (id) => document.getElementById(id).value;
		const amount = parseAmount(val('planAmount'));
		if (Number.isNaN(amount)) {
			flashMessage('planMessage', t('panel.prem.amount_bad'), 'error');
			document.getElementById('planAmount').focus();
			return;
		}
		const body = {
			id: parseInt(val('planId')) || 0,
			name: val('planName').trim(),
			kind: val('planKind'),
			show_limits: document.getElementById('planShowLimits').checked,
			limit_fields: Array.from(document.querySelectorAll('.plan-limit-field:checked'))
				.map(box => box.value),
			auto_content: document.getElementById('planAutoContent').checked,
			group_id: parseInt(val('planGroup')) || 0,
			price: val('planPrice').trim(),
			period: val('planPeriod').trim(),
			amount_minor: amount,
			currency: val('planCurrency'),
			duration_days: parseInt(val('planDuration')) || 0,
			description: val('planDescription'),
			description_format: val('planDescFormat'),
			features: val('planFeatures'),
			badge: val('planBadge').trim(),
			checkout_type: val('planCheckoutType'),
			checkout_url: val('planCheckoutUrl').trim(),
			checkout_html: val('planCheckoutHtml'),
			button_label: val('planButtonLabel').trim(),
			highlighted: document.getElementById('planHighlighted').checked,
			enabled: document.getElementById('planEnabled').checked,
			sort_order: parseInt(val('planSortOrder')) || 0
		};
		try {
			const d = await FHApi.post('admin_plan_save', body);
			if (d.success) {
				closeModal('planModal');
				showNotification(t('panel.ctl.saved'), 'success');
				loadPlans();
			} else {
				flashMessage('planMessage', d.error || t('common.error'), 'error');
			}
		} catch (e) { flashMessage('planMessage', t('common.connection_error'), 'error'); }
	}

	async function togglePlanEnabled(id, enabled) {
		const p = plans.find(x => Number(x.id) === Number(id));
		if (!p) return;
		try {
			const d = await FHApi.post('admin_plan_save', Object.assign({}, p, { id, enabled }));
			if (!d.success) showNotification(d.error || t('common.error'), 'error');
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
		loadPlans();
	}

	function askDeletePlan(id, name) {
		showConfirm(t('panel.prem.del_title'), t('panel.prem.del_confirm', { name }), async () => {
			try {
				const d = await FHApi.post('admin_plan_delete', { id });
				if (d.success) showNotification(d.message || t('panel.prem.deleted'), d.result === 'disabled' ? 'info' : 'success');
				else showNotification(d.error || t('common.error'), 'error');
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
			loadPlans();
		});
	}

	let promoCodes = [];

	const promoTable = createList({
		key: 'promos',
		places: [['promoBody', 7]],
		url: () => FHApi.url('admin_promo_codes'),
		draw(d) {
			promoCodes = d.codes || [];
			document.getElementById('promoBody').innerHTML = !promoCodes.length ? messageRow(7, t('panel.promo.none')) : promoCodes.map(c => `<tr>
				<td><code>${esc(c.code)}</code></td>
				<td>${c.scope === 'plan'
					? `<span class="badge badge-info">${esc(c.planName || t('panel.promo.scope_deleted'))}</span>`
					: `<span class="badge badge-muted">${esc(t('panel.promo.scope_all'))}</span>`}</td>
				<td>−${c.percentOff}%</td>
				<td>${c.usedCount}${c.maxUses ? ' / ' + c.maxUses : ''}${c.reservedCount
					? `<br><small style="color:var(--text-muted)">${esc(t('panel.promo.reserved', { n: c.reservedCount }))}</small>` : ''}</td>
				<td${sortValue(c.expiresAt || Number.MAX_SAFE_INTEGER)}>${c.expiresAt ? formatDay(c.expiresAt) : '∞'}</td>
				<td>${c.enabled
					? `<span class="badge badge-success">${esc(t('panel.users.active'))}</span>`
					: `<span class="badge badge-muted">${esc(t('panel.users.inactive'))}</span>`}</td>
				<td class="col-actions"><div class="actions">
					<button class="action-btn" data-fh-click="openPromoForm(${c.id})" title="${esc(t('common.edit'))}"><i class="fa-solid fa-pen"></i></button>
					<button class="action-btn del" data-fh-click="askDeletePromo(${c.id})" title="${esc(t('common.delete'))}"><i class="fa-solid fa-trash"></i></button>
				</div></td>
			</tr>`).join('');
		}
	});
	const loadPromoCodes = () => promoTable.load();

	async function openPromoForm(id = null) {
		if (!plans.length) await loadPlans();
		const c = id ? promoCodes.find(x => x.id === id) : null;
		document.getElementById('promoFormTitle').textContent = t(c ? 'panel.promo.form_edit' : 'panel.promo.form_title');
		document.getElementById('promoFormMessage').className = 'auth-message';
		document.getElementById('promoFormId').value = c ? c.id : '';
		document.getElementById('promoFormCode').value = c ? c.code : '';
		document.getElementById('promoFormScope').value = c && c.scope === 'plan' ? 'plan' : 'all';
		const planSelect = document.getElementById('promoFormPlan');
		planSelect.innerHTML = `<option value="">${esc(t('panel.promo.plan_required'))}</option>` +
			plans.filter(p => (p.kind || 'paid') === 'paid')
				.map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('');
		planSelect.value = c && c.planId ? String(c.planId) : '';
		document.getElementById('promoFormPercent').value = c ? c.percentOff : 10;
		document.getElementById('promoFormMaxUses').value = c ? c.maxUses : 0;
		document.getElementById('promoFormExpires').value = c && c.expiresAt
			? window.FHUtil.serverDate(c.expiresAt, PANEL.timeZone) : '';
		document.getElementById('promoFormEnabled').checked = c ? !!c.enabled : true;
		onPromoScopeChange();
		openModal('promoFormModal');
	}

	function onPromoScopeChange() {
		const scoped = document.getElementById('promoFormScope')?.value === 'plan';
		const planGroup = document.getElementById('promoFormPlanGroup');
		if (planGroup) planGroup.style.display = scoped ? '' : 'none';
	}

	function savePromoForm() {
		return window.FHUi.singleFlight('panel-promo-save', savePromoFormNow);
	}

	async function savePromoFormNow() {
		const percent = Number(document.getElementById('promoFormPercent').value);
		if (!Number.isInteger(percent) || percent < 1 || percent > 90) {
			flashMessage('promoFormMessage', t('panel.promo.err_percent'), 'error');
			document.getElementById('promoFormPercent').focus();
			return;
		}
		try {
			const scope = document.getElementById('promoFormScope').value;
			const d = await FHApi.post('admin_promo_code_save', {
				id: parseInt(document.getElementById('promoFormId').value, 10) || 0,
				code: document.getElementById('promoFormCode').value.trim(),
				scope,
				plan_id: scope === 'plan'
					? (parseInt(document.getElementById('promoFormPlan').value, 10) || 0)
					: 0,
				percent_off: percent,
				max_uses: parseInt(document.getElementById('promoFormMaxUses').value, 10) || 0,
				expires_at: document.getElementById('promoFormExpires').value,
				enabled: document.getElementById('promoFormEnabled').checked
			});
			if (!d.success) { flashMessage('promoFormMessage', d.error || t('common.error'), 'error'); return; }
			closeModal('promoFormModal');
			showNotification(t('panel.ctl.saved'), 'success');
			loadPromoCodes();
		} catch (e) { flashMessage('promoFormMessage', t('common.connection_error'), 'error'); }
	}

	function askDeletePromo(id) {
		const c = promoCodes.find(x => x.id === id);
		showConfirm(t('panel.promo.delete_title'), t('panel.promo.delete_q', { code: c ? c.code : '#' + id }), async () => {
			try {
				const d = await FHApi.post('admin_promo_code_delete', { id: id });
				if (!d.success) { showNotification(d.error || t('common.error'), 'error'); return; }
				showNotification(t('panel.ctl.saved'), 'success');
				loadPromoCodes();
			} catch (e) { showNotification(t('common.connection_error'), 'error'); }
		});
	}

	window.FHPanelPlans = Object.freeze({
		loadPlans, loadPaymentPlugins, loadPromoCodes, openPlanForm, savePlan, askDeletePlan,
		togglePlanEnabled, onPlanCheckoutTypeChange, onPlanKindChange, showPlanFields, onPlanLimitsToggle,
		onPlanAmountInput, openPromoForm, onPromoScopeChange, savePromoForm, askDeletePromo,
		savePremiumSettings, regeneratePremiumToken, copyPremiumToken, openPlugin, savePlugin,
		clearPluginSecret, testPaymentPlugin
	});
}());
