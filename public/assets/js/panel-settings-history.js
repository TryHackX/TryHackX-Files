(function () {
	'use strict';

	const { esc, formatDate, sortValue } = window.FHUtil;
	const { createList, messageRow, renderPager } = window.FHPanelLists;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const PER_PAGE = 10;
	let shown = [];

	const drawChange = change => `<div><strong>${esc(change.label)}</strong>: ${'before' in change
		? `${esc(change.before)} <i class="fa-solid fa-arrow-right"></i> ${esc(change.after)}`
		: esc(t('panel.hist.changed'))}</div>`;

	function drawRow(row) {
		const note = row.undoes ? `<br><small>${esc(t('panel.hist.undoes', { when: formatDate(row.undoes) }))}</small>` : '';
		return `<tr>
			<td class="col-date"${sortValue(row.at)}>${formatDate(row.at)}<br><small>${esc(row.who || '—')}</small></td>
			<td>${esc(row.where)}${note}</td>
			<td class="col-text">${row.changes.map(drawChange).join('')}</td>
			<td class="col-actions"><div class="actions">${row.undo.length
				? `<button type="button" class="action-btn" data-fh-click="undoSettings(${row.id})" title="${esc(t('panel.hist.undo'))}"><i class="fa-solid fa-rotate-left"></i></button>`
				: ''}</div></td>
		</tr>`;
	}

	const history = createList({
		key: 'settingshistory',
		places: [['settingsHistoryBody', 4]],
		perPage: PER_PAGE,
		url: page => window.FHApi.url('admin_settings_history', { page }),
		rows: data => data.rows,
		draw(data, page) {
			shown = data.rows;
			byId('settingsHistoryBody').innerHTML = shown.length ? shown.map(drawRow).join('') : messageRow(4, t('panel.hist.none'));
			renderPager(byId('settingsHistoryPagination'), Math.ceil(data.total / PER_PAGE), data.total, page, 'loadSettingsHistory', t('panel.hist.pager'));
		}
	});

	async function send(id, confirmed) {
		try {
			const answer = await window.FHApi.post('admin_settings_undo', { id, impact_confirmed: confirmed });
			if (answer.confirm) {
				window.showConfirm(answer.confirm.title, answer.confirm.text, () => send(id, true), { confirmLabel: answer.confirm.button });
				return;
			}
			if (!answer.success) throw new Error(answer.error || t('common.error'));
			window.showNotification(answer.message, 'success');
			setTimeout(() => window.location.reload(), 1200);
		} catch (error) {
			window.showNotification(error.message, 'error');
			history.load();
		}
	}

	function undoSettings(id) {
		const row = shown.find(entry => entry.id === id);
		if (!row) return;
		window.showConfirm(t('panel.hist.undo_title'), t('panel.hist.undo_text'), () => send(id, false), {
			names: row.undo, danger: false, icon: 'fa-rotate-left', confirmLabel: t('panel.hist.undo')
		});
	}

	window.FHPanelSettingsHistory = Object.freeze({ loadSettingsHistory: page => history.load(page), undoSettings });
}());
