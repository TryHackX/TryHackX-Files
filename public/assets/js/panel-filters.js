(function () {
	'use strict';

	const UNITS = { MB: 1, GB: 1024, TB: 1024 * 1024 };
	const UNIT_NAMES = { MB: 'MiB', GB: 'GiB', TB: 'TiB' };
	const SHARING_STATES = ['public', 'password', 'onetime', 'burned', 'expiring', 'expired', 'capped'];
	const CHOICES_SHOWN = 15;
	const { esc, jsArg } = window.FHUtil;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const given = value => value !== undefined && value !== null && value !== '';
	const span = (min, max, low = '0', high = '∞') => (given(min) ? min : low) + ' – ' + (given(max) ? max : high);

	const nameOf = (id, name) => name || t(Number(id) ? 'panel.coll.owner_deleted' : 'panel.coll.owner_guest');
	const states = (values, words) => values.map(value => ({ value, label: t(words + value) }));
	const LISTS = {
		extensions: ['ExtList', facets => (facets.extensions || []).map(one => ({ value: one.ext, label: '.' + one.ext, count: one.count }))],
		users: ['UserList', facets => (facets.users || []).map(one => ({ value: one.id, label: nameOf(one.id, one.name), count: one.count }))],
		ips: ['IpList', facets => (facets.ips || []).map(one => ({ value: one.ip, label: one.ip, count: one.count }))],
		sharing: ['SharingList', () => states(SHARING_STATES, 'panel.flt.share_')],
		in_collection: ['CollList', () => states(['in', 'out'], 'panel.mflt.coll_')]
	};
	const HALVES = {
		files: {
			letter: '',
			boxes: { date_from: 'DateFrom', date_to: 'DateTo', dl_min: 'DlMin', dl_max: 'DlMax', mime: 'Mime', inactive_days: 'Inactive' },
			check: ['dead', 'Dead'],
			lists: ['extensions', 'users', 'ips', 'sharing', 'in_collection']
		},
		collections: {
			letter: 'C',
			boxes: { files_min: 'FilesMin', files_max: 'FilesMax', date_from: 'DateFrom', date_to: 'DateTo', dl_min: 'DlMin', dl_max: 'DlMax' },
			check: ['empty', 'Empty'],
			lists: ['users', 'sharing']
		}
	};
	const OFF_FOR_EMPTY = ['CFilesMin', 'CFilesMax', 'CSizeMin', 'CSizeMax'];
	const TOGETHER = {
		date: ['date_from', 'date_to'],
		size: ['size_min', 'size_max', 'size_min_unit', 'size_max_unit'],
		downloads: ['dl_min', 'dl_max'],
		files: ['files_min', 'files_max'],
		users: ['users', 'user_names']
	};

	const choices = {};

	function drawChoices(holder) {
		const element = byId(holder);
		const { items, selected } = choices[holder] || {};
		if (!element || !items) return;
		const query = (byId(holder + 'Search')?.value || '').trim().toLowerCase();
		const picked = item => selected.includes(String(item.value));
		const matches = items.filter(item => !query || String(item.label).toLowerCase().includes(query));
		const chosen = matches.filter(picked);
		const shown = chosen.concat(matches.filter(item => !picked(item)).slice(0, Math.max(0, CHOICES_SHOWN - chosen.length)));
		if (!shown.length) {
			element.innerHTML = `<span class="chip-empty">${items.length ? esc(t('panel.flt.no_match')) : '—'}</span>`;
			return;
		}
		const hidden = matches.length - shown.length;
		element.innerHTML = shown.map(item =>
			`<button type="button" class="chip ${picked(item) ? 'active' : ''}" aria-pressed="${picked(item)}" data-value="${esc(item.value)}"
				data-fh-click="toggleChip(${jsArg(holder)}, this)">${esc(item.label)}${item.count !== undefined ? ` <span class="chip-count">${item.count}</span>` : ''}</button>`
		).join('') + (hidden > 0 ? `<span class="chip-more">${esc(t('panel.flt.more_hidden', { n: hidden }))}</span>` : '');
	}

	function toggleChip(holder, button) {
		const { selected } = choices[holder] || {};
		if (!selected) return;
		const at = selected.indexOf(button.dataset.value);
		if (at >= 0) selected.splice(at, 1);
		else selected.push(button.dataset.value);
		window.FHUi.press(button, !button.classList.contains('active'));
	}

	const filterChips = drawChoices;

	function readSize(id) {
		const typed = Number.parseFloat(byId(id)?.value ?? '');
		const unit = byId(id + 'Unit')?.value || 'MB';
		return { mb: Number.isFinite(typed) ? typed * (UNITS[unit] || 1) : undefined, unit };
	}

	const inUnit = (mb, unit) => String(Number.parseFloat((Number.parseFloat(mb) / (UNITS[unit] || 1)).toFixed(4)));

	function writeSize(id, mb, unit = 'MB') {
		if (byId(id + 'Unit')) byId(id + 'Unit').value = unit || 'MB';
		if (byId(id)) byId(id).value = given(mb) ? inUnit(mb, unit) : '';
	}

	function readHalf(prefix, name, facets) {
		const half = HALVES[name];
		const at = prefix + half.letter;
		const read = {};
		if (byId(at + half.check[1])?.checked) read[half.check[0]] = 1;
		Object.entries(half.boxes).forEach(([key, part]) => {
			const value = (byId(at + part)?.value || '').trim();
			if (value !== '' && !(read.empty && TOGETHER.files.includes(key))) read[key] = value;
		});
		[['size_min', 'SizeMin'], ['size_max', 'SizeMax']].forEach(([key, part]) => {
			const { mb, unit } = readSize(at + part);
			if (mb === undefined || read.empty) return;
			read[key] = mb;
			read[key + '_unit'] = unit;
		});
		half.lists.forEach(key => {
			const chosen = (choices[at + LISTS[key][0]]?.selected || []).slice();
			if (key === 'in_collection') {
				if (chosen.length === 1) read.in_collection = chosen[0] === 'in' ? 1 : 0;
			} else if (chosen.length && key === 'users') {
				read.users = chosen.map(Number);
				read.user_names = Object.fromEntries(read.users.map(id => [id, (facets.users || []).find(one => Number(one.id) === id)?.name || '']));
			} else if (chosen.length) {
				read[key] = chosen;
			}
		});
		return read;
	}

	function writeHalf(prefix, name, values, facets) {
		const half = HALVES[name];
		const at = prefix + half.letter;
		Object.entries(half.boxes).forEach(([key, part]) => { if (byId(at + part)) byId(at + part).value = values[key] ?? ''; });
		writeSize(at + 'SizeMin', values.size_min, values.size_min_unit);
		writeSize(at + 'SizeMax', values.size_max, values.size_max_unit);
		if (byId(at + half.check[1])) byId(at + half.check[1]).checked = Boolean(values[half.check[0]]);
		half.lists.forEach(key => {
			const holder = at + LISTS[key][0];
			const membership = given(values.in_collection) ? [Number(values.in_collection) ? 'in' : 'out'] : [];
			choices[holder] = { items: LISTS[key][1](facets), selected: (key === 'in_collection' ? membership : values[key] || []).map(String) };
			if (byId(holder + 'Search')) byId(holder + 'Search').value = '';
			drawChoices(holder);
		});
	}

	function sizeChip(values) {
		const shown = (mb, unit) => (given(mb) ? inUnit(mb, unit) + ' ' + (UNIT_NAMES[unit] || 'MiB') : '');
		return span(shown(values.size_min, values.size_min_unit), shown(values.size_max, values.size_max_unit));
	}

	function ownersChip(values, facets) {
		return values.users.map(id => {
			const known = (facets.users || []).find(one => Number(one.id) === Number(id));
			if (known) return nameOf(id, known.name);
			return id in (values.user_names || {}) ? nameOf(id, values.user_names[id]) : '#' + id;
		}).join(', ');
	}

	const sharingChip = values => values.sharing.map(state => t('panel.flt.share_' + state)).join(', ');

	function fileChips(f, facets) {
		const chips = [];
		const add = (key, label, text) => chips.push({ key, text: label + ': ' + text });
		if (given(f.date_from) || given(f.date_to)) add('date', t('panel.flt.date'), span(f.date_from, f.date_to, '…', '…'));
		if (given(f.size_min) || given(f.size_max)) add('size', t('panel.flt.size'), sizeChip(f));
		if (given(f.dl_min) || given(f.dl_max)) add('downloads', t('panel.flt.downloads'), span(f.dl_min, f.dl_max));
		if ((f.extensions || []).length) add('extensions', t('panel.flt.extensions'), f.extensions.join(', '));
		if (f.mime) add('mime', t('panel.flt.mime'), f.mime);
		if ((f.users || []).length) add('users', t('panel.flt.user'), ownersChip(f, facets));
		if ((f.ips || []).length) add('ips', 'IP', f.ips.join(', '));
		if ((f.sharing || []).length) add('sharing', t('panel.flt.sharing'), sharingChip(f));
		if (given(f.in_collection)) chips.push({ key: 'in_collection', text: t('panel.mflt.coll_' + (Number(f.in_collection) ? 'in' : 'out')) });
		if (f.inactive_days) chips.push({ key: 'inactive_days', text: t('panel.flt.inactive_chip', { n: f.inactive_days }) });
		if (f.dead) chips.push({ key: 'dead', text: t('panel.flt.dead') });
		return chips;
	}

	function collectionChips(c, facets) {
		const chips = [];
		const add = (key, label, text) => chips.push({ key, text: label + ': ' + text });
		if (c.empty) chips.push({ key: 'empty', text: t('panel.flt.c_empty_only') });
		if (given(c.files_min) || given(c.files_max)) add('cfiles', t('panel.flt.c_files'), span(c.files_min, c.files_max));
		if (given(c.size_min) || given(c.size_max)) add('csize', t('panel.flt.c_size'), sizeChip(c));
		if (given(c.date_from) || given(c.date_to)) add('cdate', t('panel.flt.date'), span(c.date_from, c.date_to, '…', '…'));
		if (given(c.dl_min) || given(c.dl_max)) add('cdownloads', t('panel.flt.downloads'), span(c.dl_min, c.dl_max));
		if ((c.users || []).length) add('cusers', t('panel.flt.user'), ownersChip(c, facets));
		if ((c.sharing || []).length) add('csharing', t('panel.flt.sharing'), sharingChip(c));
		return chips;
	}

	function collectionMatches(c, f) {
		const at = (day, time) => Math.floor(new Date(day + time).getTime() / 1000);
		const within = (value, min, max) => !(given(min) && value < Number(min)) && !(given(max) && value > Number(max));
		if (f.empty && Number(c.fileCount) !== 0) return false;
		if (given(f.date_from) && c.createdAt < at(f.date_from, 'T00:00:00')) return false;
		if (given(f.date_to) && c.createdAt > at(f.date_to, 'T23:59:59')) return false;
		if (!within(c.totalSize / 1048576, f.size_min, f.size_max)
			|| !within(c.downloads, f.dl_min, f.dl_max)
			|| !within(c.fileCount, f.files_min, f.files_max)) return false;
		if (!(f.sharing || []).length) return true;
		const now = Math.floor(Date.now() / 1000);
		const has = {
			password: c.hasPassword,
			onetime: c.oneTime,
			burned: c.oneTime && c.consumed,
			expiring: c.expiresAt > now,
			expired: c.expiresAt > 0 && c.expiresAt <= now,
			capped: c.maxDownloads > 0,
			public: !c.hasPassword && !c.oneTime && !c.expiresAt && !c.maxDownloads
		};
		return f.sharing.some(state => has[state]);
	}

	function createFilterPanel({ modal, prefix, hint, stored, indicator, base, offers, facets, describe, layout, left = null, reload }) {
		let values = { files: {}, collections: {} };
		let known = { files: {}, collections: {} };
		let allowed = [];
		let scope = 'all';
		const asked = new Set();
		const scopeButtons = () => document.querySelectorAll(`#${prefix}ScopeRow .scope-btn`);

		function keep() {
			try {
				Object.keys(HALVES).forEach(half => {
					if (Object.keys(values[half]).length) sessionStorage.setItem(stored[half], JSON.stringify(values[half]));
					else sessionStorage.removeItem(stored[half]);
				});
				sessionStorage.setItem(stored.scope, scope);
			} catch (_error) { return; }
		}

		function showScope() {
			scopeButtons().forEach(button => window.FHUi.press(button, button.dataset.scope === scope));
			layout(scope);
		}

		function showIndicators() {
			const chips = describe(scope, {
				files: () => fileChips(values.files, known.files),
				collections: () => collectionChips(values.collections, known.collections),
				scope: () => [{ key: '_scope', text: t('panel.flt.scope') + ': ' + t('panel.mflt.scope_' + scope) }]
			});
			const shown = chips.length ? '' : 'none';
			if (byId(indicator.count)) byId(indicator.count).textContent = chips.length;
			[indicator.count, indicator.clear, indicator.bar].map(byId).filter(Boolean).forEach(element => { element.style.display = shown; });
			if (byId(indicator.bar)) {
				byId(indicator.bar).innerHTML = chips.map(chip =>
					`<span class="filter-chip">${esc(chip.text)}<button type="button" data-fh-click="${indicator.action}(${jsArg(chip.key)})" title="${esc(t('panel.flt.remove'))}"><i class="fa-solid fa-xmark"></i></button></span>`
				).join('');
			}
		}

		function showSections() {
			const sections = Array.from(document.querySelectorAll(`#${modal} .flt-section`));
			const open = sections.filter(section => section.dataset.scope.split(' ').includes(scope) && allowed.includes(section.dataset.perm));
			sections.forEach(section => {
				section.style.display = open.includes(section) ? '' : 'none';
				section.classList.toggle('is-last', section === open.at(-1));
			});
		}

		function changed() {
			keep();
			showIndicators();
			reload();
		}

		function setScope(next, apply = true) {
			const moved = scope !== next;
			scope = next;
			showScope();
			showSections();
			if (byId(prefix + 'ScopeHint')) byId(prefix + 'ScopeHint').textContent = hint(scope);
			if (!apply || !moved) return;
			if (left) left();
			changed();
		}

		function restore() {
			try {
				const read = key => JSON.parse(sessionStorage.getItem(key) || '{}') || {};
				values = { files: read(stored.files), collections: read(stored.collections) };
				scope = sessionStorage.getItem(stored.scope) || 'all';
			} catch (_error) {
				values = { files: {}, collections: {} };
			}
			if (!['all', 'files', 'collections'].includes(scope) || !offers(scope)) scope = base();
			showScope();
			showIndicators();
		}

		async function ask({ action, when = () => true, take }) {
			if (asked.has(action) || !when()) return;
			try {
				const answer = await window.FHApi.get(action);
				if (!answer || !answer.success) return;
				known = Object.assign({}, known, take(answer));
				allowed = allowed.concat(answer.allowed || []);
				asked.add(action);
			} catch (_error) { return; }
		}

		function toggleEmpty() {
			const on = Boolean(byId(prefix + 'CEmpty')?.checked);
			OFF_FOR_EMPTY.map(part => byId(prefix + part)).filter(Boolean).forEach(box => {
				box.disabled = on;
				if (on) box.value = '';
			});
		}

		async function open() {
			for (const source of facets) await ask(source);
			showIndicators();
			scopeButtons().forEach(button => { button.style.display = offers(button.dataset.scope) ? '' : 'none'; });
			setScope(offers(scope) ? scope : base(), false);
			Object.keys(HALVES).forEach(half => writeHalf(prefix, half, values[half], known[half]));
			toggleEmpty();
			window.showModal(modal);
		}

		function apply() {
			Object.keys(HALVES).filter(half => scope === 'all' || scope === half).forEach(half => { values[half] = readHalf(prefix, half, known[half]); });
			window.closeModal(modal);
			changed();
		}

		function remove(key) {
			if (key === '_scope') {
				setScope(base());
				return;
			}
			const ofCollection = key === 'empty' || /^c[a-z]/.test(key);
			const name = ofCollection && key !== 'empty' ? key.slice(1) : key;
			(TOGETHER[name] || [name]).forEach(part => { delete values[ofCollection ? 'collections' : 'files'][part]; });
			changed();
		}

		function clear(fromModal = false) {
			values = { files: {}, collections: {} };
			setScope(base(), false);
			if (fromModal) window.closeModal(modal);
			changed();
		}

		return { apply, clear, open, remove, restore, setScope, toggleEmpty, scope: () => scope, values: half => values[half] };
	}

	window.FHPanelFilters = Object.freeze({ collectionMatches, createFilterPanel, filterChips, toggleChip });
}());
