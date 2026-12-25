(function () {
	'use strict';

	const PANEL = window.FHUtil.readConfig('panelBootstrap');
	const apiUrl = PANEL.apiUrl || '';
	const t = (key, params) => window.t(key, params);
	const esc = window.FHUtil.esc;
	const formatSize = window.FHUtil.formatSize;
	const getIcon = (name, mime) => typeof window.fileIcon === 'function'
		? window.fileIcon(name, mime)
		: '<i class="fa-solid fa-file"></i>';
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showNotification = (message, type = 'success', anchor = null) =>
		window.showNotification(message, type, anchor);
	const fetchLive = (...args) => window.FHPanelCore.fetchLive(...args);
	const TOP_FILES_PREF = 'fh.topFiles';
	let topFilesPref = { period: 'all', from: '', to: '', limit: 5 };

	function loadTopFilesPref() {
		try {
			const raw = localStorage.getItem(TOP_FILES_PREF);
			if (raw) topFilesPref = Object.assign(topFilesPref, JSON.parse(raw));
		} catch (e) { }
	}

	function saveTopFilesPref() {
		try { localStorage.setItem(TOP_FILES_PREF, JSON.stringify(topFilesPref)); } catch (e) { }
	}

	function topFilesPeriodLabel() {
		if (topFilesPref.period === 'custom') {
			const from = topFilesPref.from, to = topFilesPref.to;
			if (from && to) return t('panel.top.range', { from: from, to: to });
			if (from) return t('panel.top.range_from', { from: from });
			if (to) return t('panel.top.range_to', { to: to });
			return t('panel.top.all');
		}
		return t('panel.top.' + topFilesPref.period);
	}

	const parts = { stats: 0, traffic: 0, top: 0 };
	const waiting = { traffic: true, top: true };

	function newest(part) {
		const mine = ++parts[part];
		return () => mine === parts[part];
	}

	const reasonOf = answer => (answer && answer.error) || t('common.connection_error');

	function partFailed(part, holderId, labelId, answer) {
		waiting[part] = true;
		const holder = document.getElementById(holderId);
		const label = document.getElementById(labelId);
		if (holder.dataset.loaded) label.textContent = t('panel.dash.stale', { reason: reasonOf(answer) });
		else window.FHPanelChart.clear(holder, reasonOf(answer));
	}

	function partLoaded(part, holderId) {
		waiting[part] = false;
		document.getElementById(holderId).dataset.loaded = '1';
	}

	async function loadTopFiles(silent = false) {
		const holder = document.getElementById('topFiles');
		if (!holder) return;
		const wanted = newest('top');
		const params = { period: topFilesPref.period, limit: topFilesPref.limit };
		if (topFilesPref.period === 'custom') {
			if (topFilesPref.from) params.from = topFilesPref.from;
			if (topFilesPref.to) params.to = topFilesPref.to;
		}
		let d = null;
		try {
			d = await (silent ? FHApi.poll : FHApi.get)('admin_top_files', params);
		} catch (e) { }
		if (!wanted()) return;
		if (!d || !d.success) {
			partFailed('top', 'topFiles', 'topFilesPeriod', d);
			return;
		}
		partLoaded('top', 'topFiles');
		renderTopFiles(d.top_files || []);
		document.getElementById('topFilesPeriod').textContent = topFilesPeriodLabel()
			+ (d.clamped ? ' ' + t('panel.top.clamped', { time: window.FHUtil.days(d.detail_days) }) : '');
	}

	function openTopFilesSettings() {
		document.getElementById('tfPeriod').value = topFilesPref.period;
		document.getElementById('tfFrom').value = topFilesPref.from || '';
		document.getElementById('tfTo').value = topFilesPref.to || '';
		document.getElementById('tfLimit').value = topFilesPref.limit || 5;
		onTopFilesPeriodChange();
		showModal('topFilesModal');
	}

	function onTopFilesPeriodChange() {
		const custom = document.getElementById('tfPeriod').value === 'custom';
		document.getElementById('tfCustomRange').style.display = custom ? '' : 'none';
	}

	function applyTopFilesSettings() {
		topFilesPref = {
			period: document.getElementById('tfPeriod').value,
			from: document.getElementById('tfFrom').value,
			to: document.getElementById('tfTo').value,
			limit: Math.max(1, Math.min(20, parseInt(document.getElementById('tfLimit').value) || 5))
		};
		saveTopFilesPref();
		closeModal('topFilesModal');
		loadTopFiles();
	}

	const HEALTH_EVERY = 60000;
	const HEALTH_BADGE = { ok: 'success', warn: 'info', down: 'danger' };
	const health = window.FHPanelLists.createList({
		key: 'health',
		places: [['healthBody', 3]],
		url: () => `${apiUrl}?action=admin_health`,
		draw(data) {
			document.getElementById('healthBody').innerHTML = data.checks.map(check => `<tr>
				<td><strong>${esc(check.name)}</strong></td>
				<td><span class="badge badge-${HEALTH_BADGE[check.state]}">${esc(t('panel.health.state_' + check.state))}</span></td>
				<td class="col-text">${esc(check.text)}${check.link && check.state !== 'ok' ? ` <a href="${esc(check.link)}">${esc(t('panel.warn.details'))}</a>` : ''}</td>
			</tr>`).join('');
		}
	});

	function initHealth() {
		health.load();
		setInterval(() => { if (document.visibilityState === 'visible') health.refresh(); }, HEALTH_EVERY);
	}

	async function loadDashboard(silent = false) {
		if (!silent) {
			loadTraffic();
			loadTopFiles();
		}
		const changed = await loadStats(silent);
		if (!silent) return;
		if (changed || waiting.traffic) loadTraffic(true);
		if (changed || waiting.top) loadTopFiles(true);
	}

	async function loadStats(silent) {
		const note = document.getElementById('dashNote');
		let r = null;
		try {
			r = await fetchLive(`${apiUrl}?action=admin_dashboard`, 'dashboard', silent);
		} catch (e) { }
		const ok = Boolean(r && (r.notModified || (r.data && r.data.success)));
		if (note) {
			note.hidden = ok;
			note.textContent = ok ? '' : reasonOf(r && r.data);
		}
		if (!ok || r.notModified) return false;
		const d = r.data;
		const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
		set('dashFiles', d.stats.total_files);
		set('dashStorage', formatSize(d.stats.total_size));
		set('dashDownloads', d.stats.total_downloads);
		set('dashActive', d.active_downloads);
		return true;
	}

	const TRAFFIC_KEY = 'fh.trafficRange';
	let trafficPref = { range: '7d', from: '', to: '', bucket: '' };
	const trafficHours = { span: 7, back: 30 };

	function loadTrafficPref() {
		try {
			const raw = localStorage.getItem(TRAFFIC_KEY);
			if (raw) trafficPref = Object.assign(trafficPref, JSON.parse(raw));
		} catch (e) { }
		markTrafficRange();
	}

	function saveTrafficPref() {
		try { localStorage.setItem(TRAFFIC_KEY, JSON.stringify(trafficPref)); } catch (e) { }
	}

	function markTrafficRange() {
		document.querySelectorAll('#trafficRanges .range-btn').forEach(b => {
			window.FHUi.press(b, b.dataset.range === trafficPref.range);
		});
	}

	function setTrafficRange(range) {
		trafficPref = { range, from: '', to: '', bucket: '' };
		saveTrafficPref();
		markTrafficRange();
		loadTraffic();
	}

	function openTrafficRange() {
		document.getElementById('trFrom').value = trafficPref.from || '';
		document.getElementById('trTo').value = trafficPref.to || '';
		document.getElementById('trBucket').value = trafficPref.bucket || '';
		onTrafficRangeChange();
		showModal('trafficRangeModal');
	}

	function onTrafficRangeChange() {
		const day = value => (/^\d{4}-\d{2}-\d{2}$/.test(value) ? Date.parse(value + 'T00:00:00Z') / 86400000 : null);
		const today = day(window.FHUtil.serverDate(Math.floor(Date.now() / 1000), PANEL.timeZone));
		const dates = ['trFrom', 'trTo'].map(id => day(document.getElementById(id).value));
		const to = dates[1] === null ? today : dates[1];
		const from = dates[0] === null ? to - 6 : dates[0];
		const allowed = Math.abs(to - from) < trafficHours.span && Math.min(from, to) >= today - trafficHours.back;
		const select = document.getElementById('trBucket');
		select.querySelector('option[value="hour"]').disabled = !allowed;
		if (!allowed && select.value === 'hour') select.value = '';
		document.getElementById('trHourHint').textContent = t('panel.dash.hours_hint', { n: trafficHours.span, back: trafficHours.back });
	}

	function applyTrafficRange() {
		trafficPref = {
			range: 'custom',
			from: document.getElementById('trFrom').value,
			to: document.getElementById('trTo').value,
			bucket: document.getElementById('trBucket').value
		};
		saveTrafficPref();
		markTrafficRange();
		closeModal('trafficRangeModal');
		loadTraffic();
	}

	async function loadTraffic(silent = false) {
		const holder = document.getElementById('trafficChart');
		if (!holder) return;
		const params = new URLSearchParams({ range: trafficPref.range });
		if (trafficPref.range === 'custom') {
			params.set('from', trafficPref.from || '');
			params.set('to', trafficPref.to || '');
		}
		if (trafficPref.bucket) params.set('bucket', trafficPref.bucket);
		const wanted = newest('traffic');
		let d = null;
		try {
			d = await (silent ? FHApi.poll : FHApi.get)('admin_traffic', Object.fromEntries(params));
		} catch (e) { }
		if (!wanted()) return;
		if (!d || !d.success) {
			partFailed('traffic', 'trafficChart', 'trafficPeriod', d);
			return;
		}
		partLoaded('traffic', 'trafficChart');
		trafficHours.span = d.hourly_days || trafficHours.span;
		trafficHours.back = d.detail_days || trafficHours.back;
		if (trafficPref.range === 'custom' && d.from_date) {
			if (trafficPref.from) trafficPref.from = d.from_date;
			if (trafficPref.to) trafficPref.to = d.to_date;
			saveTrafficPref();
		}
		const written = window.FHUtil.formatServerDay;
		document.getElementById('trafficPeriod').textContent = `${written(d.from_date)} – ${written(d.to_date)} · ${t('panel.dash.bucket_' + d.bucket)}`
			+ (d.clamped ? '. ' + t('panel.dash.hours_hint', { n: trafficHours.span, back: trafficHours.back }) : '');
		renderTrafficChart(d.series || [], d.bucket);
	}

	function trafficLabels(series, bucket, room) {
		const every = Math.max(1, Math.ceil(series.length / room));
		if (bucket === 'hour' && series.length > 48) {
			return series.map(s => (s.date.endsWith(' 00:00') ? s.date.slice(5, 10) : ''));
		}
		let day = '';
		return series.map((s, i) => {
			if (i % every !== 0) return '';
			if (bucket === 'month') return s.date;
			if (bucket === 'day') return s.date.slice(5);
			const label = s.date.slice(0, 10) === day || day === '' ? s.date.slice(11) : s.date.slice(5, 10);
			day = s.date.slice(0, 10);
			return label;
		});
	}

	function renderTrafficChart(series, bucket = 'day') {
		const holder = document.getElementById('trafficChart');
		if (!holder) return;
		if (!series.length) { window.FHPanelChart.clear(holder, t('panel.dash.no_data')); return; }
		window.FHPanelChart.draw(holder, {
			name: t('panel.dash.traffic'),
			points: series.map(slot => window.FHUtil.formatServerDay(slot.date)),
			marks: fits => trafficLabels(series, bucket, fits),
			format: formatSize,
			series: [
				{ name: t('panel.dash.series_upload'), values: series.map(slot => slot.upload) },
				{ name: t('panel.dash.series_download'), values: series.map(slot => slot.download), color: 'success' }
			]
		});
	}

	function renderTopFiles(list) {
		const holder = document.getElementById('topFiles');
		if (!holder) return;
		if (!list.length) { holder.textContent = t('panel.dash.no_files'); return; }
		const max = Math.max(1, ...list.map(f => Number(f.downloads) || 0));
		holder.innerHTML = list.map(f => {
			const pct = Math.round(((Number(f.downloads) || 0) / max) * 100);
			return `<div class="top-file">
				<div class="top-file-info"><span class="top-file-name" title="${esc(f.original_name)}">${esc(f.original_name)}</span><span class="top-file-meta">${f.downloads} · ${formatSize(f.size)}</span></div>
				<div class="top-file-bar"><i style="width:${pct}%"></i></div>
			</div>`;
		}).join('');
	}

	function formatDuration(sec) {
		sec = Math.max(0, Math.floor(sec));
		const m = Math.floor(sec / 60), s = sec % 60;
		return m > 0 ? t('js.duration_ms', { m, s }) : t('js.duration_s', { s });
	}

	// No ETag here: the time that has passed changes with every answer.
	async function loadActiveDownloads(silent = false) {
		const tbody = document.getElementById('activeDownloadsBody');
		if (!tbody) return;
		let r = null;
		try {
			r = await (silent ? FHApi.poll : FHApi.get)('admin_active_downloads');
		} catch (e) { }
		if (r && r.success) {
			const now = r.now || Math.floor(Date.now() / 1000);
			renderActiveDownloads(r.downloads || [], now);
			renderActiveUploads(r.uploads || [], now);
			showLive(0);
			return;
		}
		showLive(missedRefreshes + 1);
		if (missedRefreshes === 1) {
			[tbody, document.getElementById('activeUploadsBody')].forEach(body => {
				if (body && !body.dataset.syncState) body.querySelector('.empty').textContent = reasonOf(r);
			});
		}
	}

	let missedRefreshes = 0;

	function showLive(missed) {
		missedRefreshes = missed;
		document.querySelectorAll('.live-dot').forEach(dot => {
			dot.classList.toggle('off', missed >= 3);
			dot.title = t(missed >= 3 ? 'panel.dash.not_live' : 'panel.dash.live');
		});
	}

	function diffRows(prev, next) {
		const before = new Map(prev.map(row => [row.key, row]));
		const wanted = new Set(next.map(row => row.key));
		return {
			remove: prev.filter(row => !wanted.has(row.key)).map(row => row.key),
			rows: next.map(row => {
				const old = before.get(row.key);
				if (!old) return { key: row.key, op: 'add', changed: [] };
				if (old.cells.length !== row.cells.length) return { key: row.key, op: 'replace', changed: [] };
				const changed = [];
				row.cells.forEach((cell, index) => { if (old.cells[index] !== cell) changed.push(index); });
				return { key: row.key, op: changed.length ? 'update' : 'keep', changed };
			})
		};
	}

	function syncRows(tbody, rows, emptyHtml, prefix) {
		if (!rows.length) {
			if (tbody.dataset.syncState !== 'empty') tbody.innerHTML = emptyHtml;
			tbody.dataset.syncState = 'empty';
			tbody.liveRows = [];
			return;
		}
		const holder = document.createElement('tbody');
		holder.innerHTML = rows.map(row => row.html).join('');
		const fresh = Array.from(holder.children).map((tr, index) => ({
			key: prefix + rows[index].key,
			tr,
			cells: Array.from(tr.cells).map(cell => cell.outerHTML)
		}));
		const hadRows = tbody.dataset.syncState === 'rows';
		const prev = hadRows ? (tbody.liveRows || []) : [];
		if (!hadRows) tbody.replaceChildren();
		const plan = diffRows(prev, fresh);
		const liveByKey = new Map(prev.map(row => [row.key, row]));
		plan.remove.forEach(key => liveByKey.get(key).tr.remove());
		const live = fresh.map((row, index) => {
			const step = plan.rows[index];
			let entry = row;
			if (step.op !== 'add') {
				entry = liveByKey.get(row.key);
				if (step.op === 'replace') {
					entry.tr.replaceWith(row.tr);
					entry = row;
				} else if (step.op === 'update') {
					const freshCells = Array.from(row.tr.cells);
					step.changed.forEach(cell => entry.tr.cells[cell].replaceWith(freshCells[cell]));
					entry = { key: row.key, tr: entry.tr, cells: row.cells };
				}
			}
			if (step.op === 'add') tbody.appendChild(entry.tr);
			return entry;
		});
		tbody.dataset.syncState = 'rows';
		tbody.liveRows = live;
	}

	function renderActiveDownloads(list, now) {
		const tbody = document.getElementById('activeDownloadsBody');
		if (!tbody) return;
		const empty = `<tr><td colspan="5" class="empty">${esc(t('panel.dash.no_active'))}</td></tr>`;
		syncRows(tbody, list.map(d => {
			const name = esc(d.original_name || d.file_id || '—');
			const dur = formatDuration((now || 0) - (Number(d.started_at) || 0));
			return { key: d.id, html: `<tr>
				<td><div class="file-cell"><div class="file-icon">${getIcon(d.original_name || '', d.mime || '')}</div><div class="file-info"><strong title="${name}">${name}</strong><small class="row-id">${d.file_id}</small></div></div></td>
				<td><code style="font-size:0.75rem">${esc(d.ip_address || '-')}</code></td>
				<td data-sort-value="${Number(d.size) || 0}">${formatSize(d.size)}</td>
				<td data-sort-value="${Math.max(0, (now || 0) - (Number(d.started_at) || 0))}">${dur}</td>
				<td class="col-actions"><div class="actions"><button class="action-btn del" data-fh-click="killDownload(${d.id})" title="${esc(t('panel.dash.kill_tooltip'))}"><i class="fa-solid fa-scissors"></i></button></div></td>
			</tr>` };
		}), empty, 'd');
	}

	function renderActiveUploads(list, now) {
		const tbody = document.getElementById('activeUploadsBody');
		if (!tbody) return;
		const empty = `<tr><td colspan="6" class="empty">${esc(t('panel.dash.no_uploads'))}</td></tr>`;
		syncRows(tbody, list.map(u => {
			const name = esc(u.filename || '—');
			const total = Number(u.size) || 0;
			const got = Number(u.received) || 0;
			const pct = total > 0 ? Math.min(100, Math.round((got / total) * 100)) : null;
			const bar = pct === null
				? `<small>${esc(formatSize(got))}</small>`
				: `<div class="upload-progress" title="${pct}%"><span style="width:${pct}%"></span></div>
				   <small>${esc(formatSize(got))} / ${esc(formatSize(total))} · ${pct}%</small>`;
			return { key: u.id, html: `<tr>
				<td><div class="file-cell"><div class="file-icon">${getIcon(u.filename || '', '')}</div>
					<div class="file-info"><strong title="${name}">${name}</strong></div></div></td>
				<td>${u.username ? `<span class="owner-name">${esc(u.username)}</span>` : `<span class="badge badge-muted">${esc(t('panel.coll.owner_guest'))}</span>`}</td>
				<td><code style="font-size:0.75rem">${esc(u.ip_address || '-')}</code></td>
				<td data-sort-value="${pct === null ? got : pct}">${bar}</td>
				<td data-sort-value="${Math.max(0, (now || 0) - (Number(u.started_at) || 0))}">${formatDuration((now || 0) - (Number(u.started_at) || 0))}</td>
				<td class="col-actions"><div class="actions"><button class="action-btn del" data-fh-click="killUpload(${u.id})" title="${esc(t('panel.dash.kill_upload_tooltip'))}"><i class="fa-solid fa-scissors"></i></button></div></td>
			</tr>` };
		}), empty, 'u');
	}

	async function killDownload(id) {
		try {
			const d = await FHApi.post('admin_kill_download', { id });
			if (d.success) { showNotification(t('panel.dash.killed'), 'success'); loadActiveDownloads(); }
			else showNotification(d.error || t('common.error'), 'error');
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	async function killUpload(id) {
		try {
			const d = await FHApi.post('admin_kill_upload', { id });
			if (d.success) { showNotification(t('panel.dash.upload_killed'), 'success'); loadActiveDownloads(); }
			else showNotification(d.error || t('common.error'), 'error');
		} catch (e) { showNotification(t('common.connection_error'), 'error'); }
	}

	const ACTIVE_POLL_MS = 3000;

	function initActiveDownloadsLive() {
		if (PANEL.tab !== 'dashboard') return;
		loadActiveDownloads();
		setInterval(() => {
			if (document.visibilityState !== 'visible') return;
			if (document.querySelector('.modal-bg.show, .auth-modal.show')) return;
			loadActiveDownloads(true);
		}, ACTIVE_POLL_MS);
	}

	window.FHPanelDashboard = Object.freeze({
		loadTopFilesPref, loadTrafficPref, loadDashboard, loadTopFiles,
		openTopFilesSettings, onTopFilesPeriodChange, applyTopFilesSettings,
		setTrafficRange, openTrafficRange, onTrafficRangeChange, applyTrafficRange, loadTraffic,
		loadActiveDownloads, killDownload, killUpload, initActiveDownloadsLive, initHealth, diffRows, syncRows
	});
}());
