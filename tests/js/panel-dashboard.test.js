'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile, readScript } = require('./support/page');

const VIEW = readFile('src/includes/panel/views_dashboard.php').replace(/<\?(?:php|=)[\s\S]*?\?>/g, 'Loading')
	+ readFile('src/includes/panel/modals_dashboard.php').replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');

const source = readScript('panel-dashboard.js');
const load = (options = {}) => loadPanelModule('panel-dashboard.js', Object.assign({ tab: 'dashboard', loose: false }, options));
const loadModule = () => load().window.FHPanelDashboard;

test('dashboard module publishes a frozen, explicit action surface', () => {
	const dashboard = loadModule();

	assert.ok(dashboard);
	assert.equal(Object.isFrozen(dashboard), true);
	for (const action of [
		'loadDashboard',
		'loadTopFiles',
		'loadTraffic',
		'loadActiveDownloads',
		'killDownload',
		'killUpload',
		'initActiveDownloadsLive'
	]) {
		assert.equal(typeof dashboard[action], 'function', action);
	}
});

test('dashboard loaders are harmless when their panel markup is absent', async () => {
	const dashboard = loadModule();

	await dashboard.loadTopFiles();
	await dashboard.loadTraffic();
	await dashboard.loadActiveDownloads();
});

test('dashboard actions use delegated data attributes instead of inline handlers', () => {
	assert.match(source, /data-fh-click="killDownload\(/);
	assert.match(source, /data-fh-click="killUpload\(/);
	assert.doesNotMatch(source, /\son(?:click|change|input|submit|load)\s*=/i);
});

test('live transfer tables update only the cells that changed', () => {
	const { diffRows } = loadModule();
	const row = (key, ...cells) => ({ key, cells });
	const before = [row('d1', 'file-a', '1.2.3.4', '10s', '<button>kill</button>'), row('d2', 'file-b', '5.6.7.8', '3s', '<button>kill</button>')];

	const plan = diffRows(before, [
		row('d1', 'file-a', '1.2.3.4', '11s', '<button>kill</button>'),
		row('d3', 'file-c', '9.9.9.9', '1s', '<button>kill</button>')
	]);
	assert.deepEqual(Array.from(plan.remove), ['d2']);
	assert.deepEqual(plan.rows.map(step => [step.key, step.op]), [['d1', 'update'], ['d3', 'add']]);
	assert.deepEqual(Array.from(plan.rows[0].changed), [2], 'the action button cell is left alone');

	assert.deepEqual(
		diffRows(before, before).rows.map(step => step.op),
		['keep', 'keep']
	);
	assert.equal(diffRows(before, [row('d1', 'a', 'b')]).rows[0].op, 'replace');
});

test('an upload row whose progress and running time both changed keeps one kill button', async () => {
	const strings = { 'js.duration_s': ':s s', 'js.duration_ms': ':m min :s s' };
	const upload = (received, now) => ({
		success: true, now, downloads: [],
		uploads: [{ id: 7, filename: 'big.iso', username: 'bob', ip_address: '1.2.3.4', size: 1000, received, started_at: 990 }]
	});
	const { window, byId } = load({
		html: '<table><tbody id="activeUploadsBody"></tbody></table><table><tbody id="activeDownloadsBody"></tbody></table>',
		api: { admin_active_downloads: [upload(100, 1000), upload(400, 1003)] },
		globals: { t: (key, params = {}) => (strings[key] || key).replace(/:([a-z]+)/g, (match, name) => (name in params ? String(params[name]) : match)) }
	});
	await window.FHPanelDashboard.loadActiveDownloads();
	const row = byId('activeUploadsBody').children[0];
	assert.equal(row.cells[4].textContent, '10 s');

	await window.FHPanelDashboard.loadActiveDownloads();
	assert.equal(byId('activeUploadsBody').children[0], row, 'the row node is kept, only its cells change');
	assert.equal(row.cells.length, 6);
	assert.match(row.cells[3].textContent, /40%/);
	assert.equal(row.cells[4].textContent, '13 s', 'the running time is still in its own column');
	assert.equal(row.querySelectorAll('[data-fh-click^="killUpload"]').length, 1, 'exactly one kill button');
	assert.equal(row.cells[5].querySelector('button').getAttribute('data-fh-click'), 'killUpload(7)');
});

test('the transfer tables are polled every few seconds, not every second', () => {
	assert.match(source, /const ACTIVE_POLL_MS = (?:[3-9]\d{3}|\d{5,})/);
	assert.doesNotMatch(source, /\}, 1000\);/);
});

test('top files widget says when the server cut the period to the detailed log', async () => {
	const { window, byId } = load({
		html: VIEW,
		api: { admin_top_files: { success: true, top_files: [], clamped: true, detail_days: 30 } }
	});
	await window.FHPanelDashboard.loadTopFiles();
	assert.equal(byId('topFilesPeriod').textContent, 'panel.top.all panel.top.clamped {"time":"time.days_many {\\"n\\":30}"}');
});

const STATS = { success: true, stats: { total_files: 3, total_size: 10, total_downloads: 4 }, active_downloads: 1 };
const TRAFFIC = { success: true, bucket: 'day', from_date: '2026-12-18', to_date: '2026-12-24', hourly_days: 7, detail_days: 30, series: [{ date: '2026-12-24', upload: 1, download: 2 }] };
const TOP = { success: true, top_files: [{ original_name: 'a.txt', downloads: 4, size: 10 }] };

function dashboard(api, options = {}) {
	const page = load(Object.assign({ html: VIEW, api: Object.assign({ admin_dashboard: STATS, admin_traffic: TRAFFIC, admin_top_files: TOP }, api) }, options));
	page.dashboard = page.window.FHPanelDashboard;
	page.text = id => page.byId(id).textContent;
	return page;
}

test('every part of the dashboard loads on its own and says what is wrong in its place', async () => {
	const page = dashboard({ admin_dashboard: { success: false, error: 'Too many requests' }, admin_traffic: new TypeError('Failed to fetch') });
	await page.dashboard.loadDashboard();
	await page.flush();
	assert.equal(page.text('dashNote'), 'Too many requests');
	assert.equal(page.byId('dashNote').hidden, false);
	assert.equal(page.text('trafficChart'), 'common.connection_error');
	assert.match(page.text('topFiles'), /a\.txt/);
	assert.deepEqual(page.notes, [], 'nothing pops up');
});

test('a part that failed is asked for again in the background until it answers', async () => {
	const page = dashboard({ admin_traffic: [{ success: false, error: 'Too many requests' }, TRAFFIC], admin_dashboard: [STATS, { __status: 304 }, { __status: 304 }] });
	await page.dashboard.loadDashboard();
	await page.flush();
	assert.equal(page.text('trafficChart'), 'Too many requests');
	await page.dashboard.loadDashboard(true);
	await page.flush();
	assert.ok(page.byId('trafficChart').querySelector('svg'));
	const asked = page.sent('admin_traffic').length;
	await page.dashboard.loadDashboard(true);
	await page.flush();
	assert.equal(page.sent('admin_traffic').length, asked, 'nothing changed and nothing is missing');
});

test('a failed refresh keeps the older chart and says so under it', async () => {
	const page = dashboard({ admin_traffic: [TRAFFIC, new TypeError('Failed to fetch')] });
	await page.dashboard.loadTraffic();
	assert.match(page.text('trafficPeriod'), /^2026-12-18 – 2026-12-24 · /);
	await page.dashboard.loadTraffic(true);
	assert.ok(page.byId('trafficChart').querySelector('svg'));
	assert.match(page.text('trafficPeriod'), /panel\.dash\.stale/);
});

test('a slow answer to an older question does not replace a newer one', async () => {
	const page = dashboard({});
	const answers = [];
	page.window.FHApi = Object.assign({}, page.window.FHApi, { get: () => new Promise(resolve => answers.push(resolve)) });
	const slow = page.dashboard.loadTraffic();
	const quick = page.dashboard.loadTraffic();
	answers[1](Object.assign({}, TRAFFIC, { bucket: 'hour' }));
	await quick;
	answers[0](Object.assign({}, TRAFFIC, { bucket: 'month' }));
	await slow;
	assert.match(page.text('trafficPeriod'), /bucket_hour/);
});

test('the live dot goes out after three refreshes without an answer and comes back', async () => {
	const page = dashboard({ admin_active_downloads: [new TypeError('x'), new TypeError('x'), new TypeError('x'), { success: true, downloads: [], uploads: [] }] });
	const dot = page.$('.live-dot');
	const states = [];
	for (let i = 0; i < 4; i += 1) { await page.dashboard.loadActiveDownloads(i > 0); states.push(dot.classList.contains('off')); }
	assert.deepEqual(states, [false, false, true, false]);
	assert.equal(dot.title, 'panel.dash.live');
});

test('hours of a chart: the day where it changes, only days on a longer one, and no choice beyond the log', async () => {
	const hours = (count, first) => Array.from({ length: count }, (_, i) => ({ date: new Date(Date.UTC(2026, 11, 24, first + i)).toISOString().slice(0, 16).replace('T', ' '), upload: 1, download: 1 }));
	const labels = page => page.$$('#trafficChart text').filter(node => node.getAttribute('text-anchor') === 'middle').map(node => node.textContent);
	const day = dashboard({ admin_traffic: Object.assign({}, TRAFFIC, { bucket: 'hour', series: hours(24, 14) }) });
	day.byId('trafficChart').clientWidth = 1100;
	await day.dashboard.loadTraffic();
	assert.deepEqual(labels(day).slice(0, 7), ['14:00', '16:00', '18:00', '20:00', '22:00', '12-25', '02:00']);
	const week = dashboard({ admin_traffic: Object.assign({}, TRAFFIC, { bucket: 'hour', series: hours(120, 0) }) });
	week.byId('trafficChart').clientWidth = 1100;
	await week.dashboard.loadTraffic();
	assert.deepEqual(labels(week), ['12-24', '12-25', '12-26', '12-27', '12-28']);

	const today = day.window.FHUtil.serverDate(Math.floor(Date.now() / 1000), 'UTC');
	const before = days => new Date(Date.parse(today) - days * 86400000).toISOString().slice(0, 10);
	for (const [from, to, allowed] of [[before(4), today, true], [before(6), today, true], [before(7), today, false], [before(40), before(39), false], [today, before(3), true], ['', '', true]]) {
		day.byId('trFrom').value = from;
		day.byId('trTo').value = to;
		day.byId('trBucket').value = 'hour';
		day.dashboard.onTrafficRangeChange();
		assert.equal(day.byId('trBucket').value, allowed ? 'hour' : '', from + ' ' + to);
	}
});

test('swapped dates come back in the order the server used', async () => {
	const page = dashboard({ admin_traffic: Object.assign({}, TRAFFIC, { from_date: '2026-12-01', to_date: '2026-12-20', clamped: true }) });
	page.byId('trFrom').value = '2026-12-20';
	page.byId('trTo').value = '2026-12-01';
	page.byId('trBucket').value = '';
	page.dashboard.applyTrafficRange();
	await page.flush();
	page.dashboard.openTrafficRange();
	assert.deepEqual([page.byId('trFrom').value, page.byId('trTo').value], ['2026-12-01', '2026-12-20']);
	assert.match(page.text('trafficPeriod'), /panel\.dash\.hours_hint/);
});

test('the state of the service shows what is down, links only where there is something to do, and asks again every minute', async () => {
	const check = (name, state, link = '?tab=settings') => ({ name, state, link, text: `<b>${name}</b> ${state}` });
	const answers = [
		{ success: true, checks: [check('Mail', 'down'), check('Space', 'warn'), check('Files', 'ok'), check('Hooks', 'warn', '')] },
		{ success: true, checks: [check('Mail', 'ok')] }
	];
	const page = dashboard({ admin_health: answers });
	page.dashboard.initHealth();
	await page.flush();
	const rows = () => page.$$('#healthBody tr').map(row => [row.querySelector('.badge').className, row.querySelectorAll('a').length]);
	assert.deepEqual(rows(), [['badge badge-danger', 1], ['badge badge-info', 1], ['badge badge-success', 0], ['badge badge-info', 0]]);
	assert.equal(page.$$('#healthBody b').length, 0, 'texts of the server stay text');
	page.document.visibilityState = 'visible';
	await page.timers.advance(60000);
	await page.flush();
	assert.deepEqual(rows(), [['badge badge-success', 0]]);
	page.document.visibilityState = 'hidden';
	await page.timers.advance(180000);
	assert.equal(page.sent('admin_health').length, 2, 'a page nobody looks at asks nothing');
});
