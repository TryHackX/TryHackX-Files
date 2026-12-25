(function () {
	'use strict';

	const BATCH = 200;
	const NAMES_SHOWN = 5;
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const byId = id => document.getElementById(id);

	function clampPage(page, total, perPage) {
		return Math.max(1, Math.min(page, Math.ceil(total / perPage) || 1));
	}

	const FOCUS_MARKS = ['data-fh-click', 'data-pick', 'href'];

	function keepFocus(holder, draw) {
		const active = document.activeElement;
		const mark = active && holder.contains(active) && FOCUS_MARKS.find(name => active.hasAttribute(name));
		const value = mark && active.getAttribute(mark);
		draw();
		if (!mark || holder.contains(document.activeElement)) return;
		const again = Array.from(holder.querySelectorAll(active.tagName)).find(element => element.getAttribute(mark) === value);
		if (again) again.focus({ preventScroll: true });
	}

	function messageRow(columns, text, action = null) {
		const button = action
			? ` <button type="button" class="btn btn-sm" data-fh-click="${action.click}">${esc(t(action.label))}</button>`
			: '';
		return columns
			? `<tr><td colspan="${columns}" class="empty">${esc(text)}${button}</td></tr>`
			: `<p class="empty">${esc(text)}${button}</p>`;
	}

	function showFailure(holder, columns, text, retry) {
		const working = holder.contains(document.activeElement);
		const cell = document.createElement(columns ? 'td' : 'p');
		cell.className = 'empty';
		cell.setAttribute('role', 'alert');
		const button = window.FHUi.node('button', 'btn btn-sm', t('common.retry'));
		button.type = 'button';
		button.addEventListener('click', () => { button.disabled = true; retry(); });
		cell.append(document.createTextNode(text + ' '), button);
		if (columns) {
			cell.colSpan = columns;
			const row = document.createElement('tr');
			row.appendChild(cell);
			holder.replaceChildren(row);
		} else {
			holder.replaceChildren(cell);
		}
		if (working) button.focus({ preventScroll: true });
	}

	function createList({ key, places, url, draw, perPage = 20, rows = null, total = data => data.total || 0 }) {
		const spots = places.map(([id, columns = 0]) => ({ id, columns }));
		const here = () => spots.filter(spot => byId(spot.id));
		const width = spot => (typeof spot.columns === 'function' ? spot.columns() : spot.columns);
		let page = 1;
		let newest = 0;
		let loading = false;
		let last = null;

		function fail(text) {
			last = null;
			here().forEach(spot => showFailure(byId(spot.id), width(spot), text, () => load(page)));
		}

		function show(data) {
			last = data;
			const first = byId(here()[0].id);
			keepFocus(first.closest('.table-wrap') || first, () => draw(data, page));
		}

		async function run(wanted, silent) {
			if (!here().length || (silent && loading)) return false;
			const mine = ++newest;
			const core = window.FHPanelCore;
			page = Math.max(1, Number.parseInt(wanted, 10) || 1);
			loading = !silent;
			if (!silent) here().filter(width).forEach(spot => core.showSkeleton(spot.id));
			let reply = null;
			let refusal = '';
			try {
				reply = await core.fetchLive(url(page), key, silent);
				if (!reply.notModified && !(reply.data && reply.data.success)) {
					refusal = (reply.data && reply.data.error) || t('common.error');
				}
			} catch (_error) {
				refusal = t('common.connection_error');
			} finally {
				if (!silent) here().filter(width).forEach(spot => core.finishSkeleton(spot.id));
			}
			if (mine !== newest) return false;
			loading = false;
			if (refusal) {
				if (!silent) fail(refusal);
				return false;
			}
			if (reply.notModified) return true;
			if (rows && !rows(reply.data).length && page > clampPage(page, total(reply.data), perPage)) {
				return run(clampPage(page, total(reply.data), perPage), silent);
			}
			try {
				show(reply.data);
			} catch (error) {
				console.error('A list could not be drawn:', error);
				fail(t('common.error'));
				return false;
			}
			return true;
		}

		const load = (wanted = page) => run(wanted, false);
		const refresh = () => run(page, true);
		const redraw = () => { if (last) show(last); };
		return Object.freeze({ load, refresh, redraw, page: () => page });
	}

	function renderPager(holder, totalPages, total, page, action, label = null, note = '') {
		if (!holder) return;
		const text = label === null ? t('panel.files.pager_label') : label;
		const count = `<span class="page-info">${esc(text.indexOf(':n') >= 0 ? text.split(':n').join(String(total)) : total + ' ' + text)}</span>`
			+ (note ? `<span class="page-info page-note">${esc(note)}</span>` : '');
		if (totalPages <= 1) { holder.innerHTML = count; return; }
		const button = (target, shown, extra = '') => `<button type="button" ${extra} data-fh-click="${action}(${target})">${shown}</button>`;
		const step = (target, arrow, name, off) => button(target, arrow, `aria-label="${esc(t(name))}"${off ? ' disabled' : ''}`);
		let html = step(page - 1, '←', 'collection.previous_page', page <= 1);
		for (let i = 1; i <= totalPages; i++) {
			if (i === 1 || i === totalPages || (i >= page - 2 && i <= page + 2)) {
				html += button(i, i, i === page ? 'class="active" aria-current="page"' : '');
			} else if (i === page - 3 || i === page + 3) {
				html += '<span class="page-info">...</span>';
			}
		}
		holder.innerHTML = html + step(page + 1, '→', 'collection.next_page', page >= totalPages) + count;
	}

	function nextSorts(current, column, additive, multiAllowed) {
		const next = current.map(sort => ({ ...sort }));
		const index = next.findIndex(sort => sort.column === column);
		const existing = index >= 0 ? next[index] : null;
		if (additive && multiAllowed) {
			if (!existing) next.push({ column, dir: 'desc' });
			else if (existing.dir === 'desc') existing.dir = 'asc';
			else next.splice(index, 1);
			return next;
		}
		if (!existing) return [{ column, dir: 'desc' }];
		return existing.dir === 'desc' ? [{ column, dir: 'asc' }] : [];
	}

	function markSort(heading, sorts, column) {
		const index = sorts.findIndex(sort => sort.column === column);
		heading.classList.toggle('sorted', index >= 0);
		heading.setAttribute('aria-sort', index < 0 ? 'none' : (sorts[index].dir === 'asc' ? 'ascending' : 'descending'));
		const icon = heading.querySelector('.sort-icon');
		if (!icon) return;
		icon.innerHTML = index < 0 ? '' : (sorts[index].dir === 'asc' ? '▲' : '▼') + (sorts.length > 1 ? `<sup>${index + 1}</sup>` : '');
	}

	function createSorts({ action, column, multi, changed }) {
		let sorts = column ? [{ column, dir: 'desc' }] : [];
		const mark = () => document.querySelectorAll(`th[data-fh-click^="${action}("]`)
			.forEach(heading => markSort(heading, sorts, heading.dataset.sort));
		return Object.freeze({
			list: () => sorts,
			mark,
			toggle(name, event) {
				sorts = nextSorts(sorts, name, Boolean(event && event.shiftKey), multi());
				mark();
				changed();
			}
		});
	}

	function sortRows(rows, sorts) {
		const collator = new Intl.Collator(window.LANG || undefined, { numeric: true, sensitivity: 'base' });
		const order = (left, right) => (typeof left === 'number' && typeof right === 'number'
			? left - right
			: collator.compare(String(left), String(right)));
		return rows.sort((a, b) => {
			for (const sort of sorts) {
				const difference = order(a[sort.column] ?? '', b[sort.column] ?? '');
				if (difference) return sort.dir === 'asc' ? difference : -difference;
			}
			return 0;
		});
	}

	function slideButton(id, show, count) {
		const button = byId(id);
		if (!button) return;
		const pill = button.querySelector('.collect-count');
		if (pill && count !== undefined) pill.textContent = count;
		button.classList.toggle('is-shown', !!show);
		button.tabIndex = show ? 0 : -1;
		button.setAttribute('aria-hidden', show ? 'false' : 'true');
	}

	let working = null;
	function createPicks({ body, head, buttons, more, everything }) {
		const chosen = new Map();
		let shown = [];
		let matching = 0;
		let query = '';
		let bound = false;
		let busy = false;

		function sync() {
			const holder = byId(body);
			if (!holder) return;
			const ticked = shown.filter(row => chosen.has(row.id)).length;
			const box = byId(head);
			if (box) {
				box.checked = shown.length > 0 && ticked === shown.length;
				box.indeterminate = ticked > 0 && ticked < shown.length;
			}
			holder.querySelectorAll('[data-pick]').forEach(pick => { pick.checked = chosen.has(pick.dataset.pick); });
			buttons.forEach(([id, needed]) => slideButton(id, chosen.size >= needed, chosen.size));
			const clears = chosen.size > ticked;
			const offers = !clears && ticked > 0 && ticked === shown.length && matching > shown.length;
			slideButton(more, clears || offers, clears ? chosen.size : matching);
			const label = byId(more)?.querySelector('.collect-slide-label');
			if (label && (clears || offers)) window.FHLang.setText(label, window.FHLang.msg(clears ? 'panel.pick.none' : 'panel.pick.all'));
		}

		function put(row, on) {
			if (on) chosen.set(row.id, row.name); else chosen.delete(row.id);
			if (!on || working === picks) return;
			if (working) working.drop(working.ids());
			working = picks;
		}

		async function pickMore() {
			if (chosen.size > shown.filter(row => chosen.has(row.id)).length) {
				chosen.clear();
			} else {
				busy = true;
				try {
					(await everything()).forEach(row => put(row, true));
				} catch (error) {
					window.showNotification(error.refusal || t('common.connection_error'), 'error');
				}
				busy = false;
			}
			sync();
		}

		function bind(holder) {
			bound = true;
			holder.addEventListener('change', event => {
				const id = event.target.dataset && event.target.dataset.pick;
				const row = id && shown.find(item => item.id === id);
				if (!row) return;
				put(row, event.target.checked);
				sync();
			});
			byId(head)?.addEventListener('change', event => {
				shown.forEach(row => put(row, event.target.checked));
				sync();
			});
			byId(more)?.addEventListener('click', () => { if (!busy) pickMore(); });
		}

		const picks = Object.freeze({
			has: id => chosen.has(id),
			ids: () => Array.from(chosen.keys()),
			names: () => Array.from(chosen.values()),
			size: () => chosen.size,
			drop(ids) {
				ids.forEach(id => chosen.delete(id));
				sync();
			},
			show(rows, all) {
				const holder = byId(body);
				if (!holder) return;
				if (!bound) bind(holder);
				shown = rows;
				if (Array.isArray(all)) {
					const left = new Set(all.map(row => row.id));
					chosen.forEach((_name, id) => { if (!left.has(id)) chosen.delete(id); });
					matching = all.length;
				} else {
					if (all.query !== query) {
						const left = new Set(rows.map(row => row.id));
						chosen.forEach((_name, id) => { if (!left.has(id)) chosen.delete(id); });
					}
					query = all.query;
					matching = all.total;
				}
				sync();
			}
		});
		return picks;
	}

	async function everyRow(action, params) {
		const answer = await window.FHApi.get(action, Object.assign({ ids: 1 }, params));
		if (!answer.success) throw Object.assign(new Error('refused'), { refusal: answer.error });
		return answer.rows;
	}

	function someNames(names) {
		const few = names.slice(0, NAMES_SHOWN).join(', ');
		return names.length > NAMES_SHOWN ? few + ' ' + t('panel.pick.more_names', { n: names.length - NAMES_SHOWN }) : few;
	}

	async function sendRows({ ids, names, action, done, button, after, result = 'deleted', undo = null, extra = {}, words = {} }) {
		const label = byId(button)?.querySelector('.collect-slide-label');
		const before = label ? label.textContent : '';
		const nameOf = new Map(ids.map((id, index) => [id, names[index]]));
		const left = ids.slice();
		const gone = [];
		const refused = [];
		let later = 0;
		let problem = '';
		while (left.length && !problem) {
			if (label && ids.length > BATCH) label.textContent = t(words.progress || 'panel.pick.progress', { n: ids.length - left.length, total: ids.length });
			let answer = null;
			try {
				answer = await window.FHApi.post(action, Object.assign({ ids: left.slice(0, BATCH) }, extra));
			} catch (_error) {
				problem = t('common.connection_error');
				break;
			}
			const settled = answer.success ? answer[result].concat(answer.refused.map(item => item.id)) : [];
			if (!settled.length) {
				problem = answer.error || t('common.error');
				break;
			}
			gone.push(...answer[result]);
			refused.push(...answer.refused);
			later += answer.later || 0;
			const over = new Set(settled);
			left.splice(0, left.length, ...left.filter(id => !over.has(id)));
		}
		if (label) label.textContent = before;
		if (!problem && !refused.length) {
			const back = undo && { label: t('panel.pick.undo'), run: () => restoreRows(Object.assign({ ids: gone, names: gone.map(id => nameOf.get(id)) }, undo)) };
			if (back) window.FHUi.toast(done(gone.length, later), { type: 'success', action: back });
			else window.showNotification(done(gone.length, later), 'success');
		} else {
			const parts = [t(words.partly || 'panel.pick.partly', { n: gone.length, total: ids.length })];
			if (refused.length) parts.push(someNames(refused.map(item => nameOf.get(item.id))) + ': ' + refused[0].error);
			if (problem) parts.push(problem);
			window.showNotification(parts.join(' '), 'error');
		}
		after(gone.concat(refused.map(item => item.id)));
	}

	const sendOnce = options => window.FHUi.singleFlight('rows-' + options.action, () => sendRows(options), byId(options.button));

	function confirmDeletion(options) {
		const { names, title, question } = options;
		window.showConfirm(title, question, () => sendOnce(options), {
			names: names.slice(0, NAMES_SHOWN), more: Math.max(0, names.length - NAMES_SHOWN), icon: 'fa-trash', confirmLabel: t('common.delete')
		});
	}

	const restoredText = (n, later) => [
		n > later ? t('panel.pick.restored', { n: n - later }) : '',
		later ? t('panel.pick.restored_later', { n: later }) : ''
	].filter(Boolean).join(' ');
	const restoreRows = options => sendOnce(Object.assign({ result: 'restored', done: restoredText, words: { partly: 'panel.pick.partly_done' } }, options));

	function fate() {
		let days = 0;
		try {
			days = JSON.parse(byId('panelBootstrap')?.dataset.config || '{}').trashDays || 0;
		} catch (_error) {
			days = 0;
		}
		return days ? t('panel.pick.fate_trash', { n: days }) : t('panel.pick.fate_never');
	}

	window.FHPanelLists = Object.freeze({
		clampPage, createList, messageRow, showFailure, renderPager,
		nextSorts, markSort, createSorts, sortRows, slideButton, createPicks, everyRow, confirmDeletion, restoreRows, sendRows: sendOnce, fate
	});
}());
