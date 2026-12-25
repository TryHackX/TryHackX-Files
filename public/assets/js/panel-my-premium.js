(function () {
	'use strict';

	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const apiUrl = PANEL.apiUrl || '';
	const appUrl = PANEL.appUrl || '';
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const formatSize = window.FHUtil.formatSize;
	const { formatDate, sortValue } = window.FHUtil;
	const { formatMoney } = window.FHUtil;
	const { createList, messageRow } = window.FHPanelLists;

	function paymentKindBadge(kind, actor) {
		if (kind === 'admin_grant') {
			return `<span class="badge badge-info" title="${esc(actor ? t('panel.prem.by_admin', { name: actor }) : '')}">`
				+ `<i class="fa-solid fa-gift"></i> ${esc(t('panel.prem.kind_grant'))}</span>`;
		}
		if (kind === 'admin_revoke') {
			return `<span class="badge badge-muted" title="${esc(actor ? t('panel.prem.by_admin', { name: actor }) : '')}">`
				+ `<i class="fa-solid fa-ban"></i> ${esc(t('panel.prem.kind_revoke'))}</span>`;
		}
		const labels = {
			external_grant: ['fa-plug', 'panel.prem.kind_external'],
			ad_purchase: ['fa-rectangle-ad', 'panel.prem.kind_ad'],
			ad_addon: ['fa-rectangle-ad', 'panel.prem.kind_ad_addon']
		};
		if (!labels[kind]) return '';
		return `<span class="badge badge-muted"><i class="fa-solid ${labels[kind][0]}"></i> ${esc(t(labels[kind][1]))}</span>`;
	}

	function paymentStatusBadge(status, held = false) {
		if (held) return `<span class="badge badge-danger">${esc(t('panel.prem.status_stuck'))}</span>`;
		const map = {
			PROCESSING: ['badge-info', 'panel.prem.status_processing'],
			COMPLETED: ['badge-success', 'panel.prem.status_completed'],
			PENDING: ['badge-info', 'panel.prem.status_pending'],
			NEW: ['badge-info', 'panel.prem.status_pending'],
			CANCELED: ['badge-muted', 'panel.prem.status_canceled'],
			REFUNDING: ['badge-info', 'panel.prem.status_refunding'],
			REFUNDED: ['badge-danger', 'panel.prem.status_refunded']
		};
		const [cls, key] = map[status] || ['badge-muted', ''];
		return `<span class="badge ${cls}">${esc(key ? t(key) : status)}</span>`;
	}

	const myPlan = createList({
		key: 'myplan',
		places: [['myPremiumCard'], ['premHistoryBody', 4]],
		url: () => FHApi.url('my_premium'),
		draw: renderMyPremium
	});
	const loadMyPremium = () => myPlan.load();

	function renderMyPremium(d) {
		const card = document.getElementById('myPremiumCard');
		const history = document.getElementById('premHistoryBody');

		if (history) {
			const list = d.payments || [];
			const receipt = p => d.invoicesEnabled && p.extOrderId
				&& ['COMPLETED', 'REFUNDED'].includes(p.status) && p.amountMinor > 0
				? ` <a class="action-btn" href="${apiUrl}?action=invoice&order=${encodeURIComponent(p.extOrderId)}" target="_blank" title="${esc(t('panel.prem.invoice_btn'))}"><i class="fa-solid fa-file-invoice"></i></a>`
				: '';
			history.innerHTML = list.length
				? list.map(p => `<tr>
					<td${sortValue(p.createdAt)}>${formatDate(p.createdAt)}</td>
					<td>${esc(p.planName || '—')} ${paymentKindBadge(p.kind, p.actorName)}${p.adName
						? `<br><small style="color:var(--text-muted)">${esc(p.adName)}</small>` : ''}</td>
					<td class="money">${esc(formatMoney(p.amountMinor, p.currency))}</td>
					<td>${paymentStatusBadge(p.status, p.held)}${receipt(p)}</td>
				</tr>`).join('')
				: messageRow(4, t('panel.prem.no_history'));
		}

		if (!card) return;

		const g = d.group;
		const exp = Number(d.expiresAt) || 0;
		const now = Math.floor(Date.now() / 1000);
		const used = Number(d.usage.used) || 0;
		const quota = Number(d.usage.quota) || 0;
		const pct = quota > 0 ? Math.min(100, (used / quota) * 100) : 0;
		const transfer = d.usage.transfer || {};
		const transferLimit = Number(transfer.limit) || 0;
		const transferUsed = Number(transfer.used) || 0;
		const transferReserved = Number(transfer.reserved) || 0;
		const transferPct = transferLimit > 0
			? Math.min(100, ((transferUsed + transferReserved) / transferLimit) * 100) : 0;

		const planName = d.plan ? d.plan.name : t('premium.auto_name_free');
		const badge = d.plan
			? `<span class="badge badge-success">${esc(t('panel.prem.on_plan'))}</span>`
			: `<span class="badge badge-muted">${esc(t('panel.prem.no_plan'))}</span>`;

		const rows = [];
		if (g) {
			rows.push([t('panel.grp.quota'), quota > 0 ? formatSize(quota) : t('premium.limit_unlimited')]);
			rows.push([t('panel.grp.max_file_size'), g.maxFileMb > 0 ? formatSize(g.maxFileMb * 1048576) : t('panel.prem.system_default')]);
			rows.push([t('panel.grp.files_session'), g.filesPerSession > 0 ? g.filesPerSession : '∞']);
			rows.push([t('panel.grp.concurrent'), g.concurrent > 0 ? g.concurrent : '∞']);
			rows.push([t('premium.limit_transfer'), g.transferLimit > 0
				? `${formatSize(g.transferLimit)} / ${t('premium.transfer_period_' + g.transferPeriod)}`
				: t('premium.limit_unlimited')]);
			rows.push([t('premium.limit_retention'), g.retentionDays > 0
				? t('panel.prem.retention_after', { time: FHUtil.days(g.retentionDays) }) : t('panel.prem.retention_never')]);
		}

		card.innerHTML = `
			<div class="prem-mine-head">
				<div>
					<h2>${esc(planName)} ${badge}</h2>
					${exp
						? `<p class="prem-mine-exp">${esc(exp > now
							? t('panel.prem.active_until', { date: formatDate(exp), n: Math.ceil((exp - now) / 86400) })
							: t('panel.prem.lapsed'))}</p>`
						: (d.plan ? `<p class="prem-mine-exp">${esc(t('panel.prem.no_expiry'))}</p>` : '')}
				</div>
				${d.enabled ? `<a class="btn btn-primary" href="${appUrl}/premium">
					<i class="fa-solid fa-gem"></i> ${esc(d.plan ? t('panel.prem.extend') : t('panel.prem.get'))}
				</a>` : ''}
			</div>

			${quota > 0 ? `<div class="quota-bar ${pct >= 100 ? 'is-full' : (pct >= 85 ? 'is-high' : (pct >= 60 ? 'is-warm' : ''))}" style="margin:0 0 18px;">
				<div class="quota-bar-head">
					<span class="quota-bar-label"><i class="fa-solid fa-hard-drive"></i> ${esc(t('panel.my.quota_title'))}</span>
					<span class="quota-bar-value"><strong>${formatSize(used)}</strong>
						<span class="quota-bar-of">/ ${formatSize(quota)}</span>
						<span class="quota-bar-pct">${pct < 10 ? pct.toFixed(1) : Math.round(pct)}%</span></span>
				</div>
				<div class="quota-bar-track"><i style="width:${pct.toFixed(2)}%"></i></div>
			</div>` : ''}

			${transferLimit > 0 ? `<div class="quota-bar ${transferPct >= 100 ? 'is-full' : (transferPct >= 85 ? 'is-high' : (transferPct >= 60 ? 'is-warm' : ''))}" style="margin:0 0 18px;">
				<div class="quota-bar-head">
					<span class="quota-bar-label"><i class="fa-solid fa-gauge-high"></i> ${esc(t('premium.limit_transfer'))}</span>
					<span class="quota-bar-value"><strong>${formatSize(transferUsed)}</strong>
						<span class="quota-bar-of">/ ${formatSize(transferLimit)}</span>
						<span class="quota-bar-pct">${transferPct < 10 ? transferPct.toFixed(1) : Math.round(transferPct)}%</span></span>
				</div>
				<div class="quota-bar-track"><i style="width:${transferPct.toFixed(2)}%"></i></div>
				<small>${esc(t('panel.prem.transfer_resets', { date: formatDate(Number(transfer.resets_at) || 0) }))}</small>
			</div>` : ''}

			<div class="table-wrap"><table><tbody>
				${rows.map(([k, v]) => `<tr><td style="color:var(--text-secondary);">${esc(k)}</td><td><strong>${esc(String(v))}</strong></td></tr>`).join('')}
			</tbody></table></div>`;
	}

	window.FHPanelMyPremium = Object.freeze({
		loadMyPremium, paymentStatusBadge, paymentKindBadge
	});
}());
