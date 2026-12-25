(function () {
	'use strict';

	const panel = window.FHUtil.readConfig('panelBootstrap');
	const PER_PAGE = 20;
	const everybody = panel.tab === 'moderate';
	const source = everybody ? 'admin_trash' : 'trash';
	const columns = everybody ? 7 : 6;
	const t = (key, params) => window.t(key, params);
	const { esc, jsArg, formatSize, formatDate, sortValue } = window.FHUtil;
	const { createList, createPicks, messageRow, renderPager, everyRow, confirmDeletion, restoreRows } = window.FHPanelLists;
	const place = id => document.getElementById(id);

	let searchTimer = null;
	const search = () => (place('trashSearch')?.value || '').trim();

	const picks = createPicks({
		body: 'trashBody',
		head: 'trashSelectAll',
		more: 'pickAllTrash',
		buttons: [['restoreTrashBtn', 1], ['purgeTrashBtn', 1]],
		everything: () => everyRow(source, { search: search() || null })
	});

	function owner(row) {
		if (row.ownerState === 'ok') return esc(row.owner);
		return `<span style="color:var(--text-muted)">${esc(t(row.ownerState === 'guest' ? 'panel.coll.owner_guest' : 'panel.coll.owner_deleted'))}</span>`;
	}

	function why(row) {
		if (!everybody) return '';
		return `<br><small style="color:var(--text-muted)">${esc(row.why)}${row.by ? ' (' + esc(row.by) + ')' : ''}</small>`;
	}

	function until(row) {
		const note = row.waiting ? t('panel.trash.waiting') : row.problem;
		return formatDate(row.until) + (note ? `<br><small style="color:var(--${row.waiting ? 'text-muted' : 'warning'})">${esc(note)}</small>` : '');
	}

	const list = createList({
		key: 'trash',
		places: [['trashBody', columns]],
		perPage: PER_PAGE,
		url: page => FHApi.url(source, { page, search: search() || null }),
		rows: data => data.rows,
		draw(data, page) {
			const icon = row => (typeof window.fileIcon === 'function' ? window.fileIcon(row.name, '') : '<i class="fa-solid fa-file"></i>');
			place('trashBody').innerHTML = !data.rows.length
				? messageRow(columns, t(search() ? 'panel.files.no_match' : 'panel.trash.empty'))
				: data.rows.map(row => `<tr>
					<td class="col-check col-select"><input type="checkbox" data-pick="${esc(row.id)}" aria-label="${esc(t('panel.pick.row', { name: row.name }))}"></td>
					<td class="col-primary"><div class="file-cell">
						<div class="file-icon">${icon(row)}</div>
						<div class="file-info"><strong title="${esc(row.name)}">${esc(row.name)}</strong><small class="row-id">${esc(row.id)}</small></div>
					</div></td>
					${everybody ? `<td>${owner(row)}</td>` : ''}
					<td>${formatSize(row.size)}</td>
					<td class="col-date"${sortValue(row.deletedAt)}>${formatDate(row.deletedAt)}${why(row)}</td>
					<td class="col-date"${sortValue(row.until)}>${until(row)}</td>
					<td class="col-actions"><div class="actions">
						${row.waiting ? '' : `<button class="action-btn" data-fh-click="restoreTrash(${jsArg(row.id)}, ${jsArg(row.name)})" title="${esc(t('panel.trash.restore'))}"><i class="fa-solid fa-rotate-left"></i></button>`}
						${everybody ? `<button class="action-btn" data-fh-click="blockTrash(${jsArg(row.id)}, ${jsArg(row.name)})" title="${esc(t('panel.blocked.block'))}"><i class="fa-solid fa-ban"></i></button>` : ''}
						<button class="action-btn del" data-fh-click="purgeTrash(${jsArg(row.id)}, ${jsArg(row.name)})" title="${esc(t('panel.trash.purge'))}"><i class="fa-solid fa-trash"></i></button>
					</div></td>
				</tr>`).join('');
			renderPager(place('trashPagination'), Math.ceil(data.total / PER_PAGE), data.total, page, 'loadTrash');
			picks.show(data.rows, { total: data.total, query: search() });
			if (!search()) {
				place('trashCount').textContent = data.total;
				place('trashSize').textContent = formatSize(data.bytes);
			}
		}
	});
	const loadTrash = (page = 1) => list.load(page);

	function settled(ids) {
		picks.drop(ids);
		return list.load();
	}

	const restore = (ids, names, button = '') => restoreRows({ ids, names, action: source + '_restore', button, after: settled });

	const purge = (ids, names, button = '') => confirmDeletion({
		ids,
		names: ids.length > 1 ? names : [],
		title: t('panel.trash.purge'),
		question: ids.length > 1 ? t('panel.trash.purge_many_q', { n: ids.length }) : t('panel.trash.purge_q', { name: names[0] }),
		done: n => t('panel.trash.purged', { n }),
		action: source + '_purge',
		button,
		after: settled
	});

	const blockTrash = (id, name) => window.showConfirm(t('panel.blocked.block'), t('panel.blocked.block_q', { name }), async () => {
		try {
			const answer = await FHApi.post('admin_trash_block', { ids: [id] });
			const refusal = answer.success ? answer.refused.map(item => item.error)[0] : answer.error || t('common.error');
			window.showNotification(refusal || t('panel.blocked.done'), refusal ? 'error' : 'success');
		} catch (_error) {
			window.showNotification(t('common.connection_error'), 'error');
		}
	}, { icon: 'fa-ban', confirmLabel: t('panel.blocked.block') });

	function initTrash() {
		place('trashSearch')?.addEventListener('input', () => {
			clearTimeout(searchTimer);
			searchTimer = setTimeout(() => loadTrash(1), 300);
		});
		return loadTrash();
	}

	window.FHPanelTrash = Object.freeze({
		initTrash, loadTrash, refreshTrash: list.refresh,
		restoreTrash: (id, name) => restore([id], [name]),
		purgeTrash: (id, name) => purge([id], [name]),
		blockTrash,
		bulkRestoreTrash: () => restore(picks.ids(), picks.names(), 'restoreTrashBtn'),
		bulkPurgeTrash: () => purge(picks.ids(), picks.names(), 'purgeTrashBtn')
	});
}());
