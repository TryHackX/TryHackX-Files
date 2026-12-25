'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const { createPage, readFile, readScript, dictionaryOf } = require('./support/page');

function load(options) {
	const page = createPage(options);
	page.run('util.js');
	return page;
}
const loadUtil = () => load().window.FHUtil;

test('safeHttpUrl accepts HTTP(S) and ordinary relative application paths', () => {
	const { safeHttpUrl } = loadUtil();
	assert.equal(safeHttpUrl('https://cdn.example.test/banner.png'), 'https://cdn.example.test/banner.png');
	assert.equal(safeHttpUrl('/collection.php?id=abc'), '/collection.php?id=abc');
	assert.equal(safeHttpUrl('panel.php?tab=files'), 'panel.php?tab=files');
	assert.equal(safeHttpUrl('../download.php'), '../download.php');
});

test('safeHttpUrl rejects executable, protocol-relative and ambiguous URLs', () => {
	const { safeHttpUrl } = loadUtil();
	for (const unsafe of [
		'javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'vbscript:msgbox(1)', '//evil.example/path', '\\\\evil.example\\path',
		'https://safe.example/\njavascript:alert(1)'
	]) assert.equal(safeHttpUrl(unsafe), '', unsafe);
});

test('a broken image is removed whether it failed before the script or after it', () => {
	const { window, $ } = load({ html: '<img id="failed" src="/api/thumb?id=a"><img id="loading" src="/api/thumb?id=b"><img id="shown" src="/api/thumb?id=c">' });
	const picture = (id, state) => { const image = $('#' + id); Object.assign(image, state); window.FHUtil.removeBrokenImage(image); return image; };

	picture('failed', { complete: true, naturalWidth: 0 });
	assert.equal($('#failed'), null);

	const loading = picture('loading', { complete: false, naturalWidth: 0 });
	assert.equal($('#loading'), loading);
	loading.dispatchEvent({ type: 'error' });
	assert.equal($('#loading'), null);

	const shown = picture('shown', { complete: true, naturalWidth: 400 });
	assert.equal($('#shown'), shown);
});

test('the pages that show thumbnails load the shared helper first', () => {
	for (const [page, script] of [['collection.php', 'collection.js'], ['download.php', 'download.js'], ['index.php', 'upload-results.js']]) {
		const html = readFile('public/' + page);
		assert.ok(html.indexOf('/assets/js/util.js') > 0 && html.indexOf('/assets/js/util.js') < html.indexOf('/assets/js/' + script), page);
		assert.match(readScript(script), /FHUtil\.removeBrokenImage/, script);
	}
});

test('date fields show a timestamp in the server time zone, not in UTC', () => {
	const { serverDate } = loadUtil();
	const warsawMidnight = Date.UTC(2026, 9, 19, 22, 0, 0) / 1000;
	assert.equal(serverDate(warsawMidnight, 'Europe/Warsaw'), '2026-10-20');
	assert.equal(serverDate(warsawMidnight, 'UTC'), '2026-10-19');
	const newYorkEndOfDay = Date.UTC(2026, 9, 21, 3, 59, 59) / 1000;
	assert.equal(serverDate(newYorkEndOfDay, 'America/New_York'), '2026-10-20');
	assert.equal(serverDate(0, 'Europe/Warsaw'), '');
	assert.equal(serverDate(warsawMidnight, 'Not/A_Zone'), '2026-10-19', 'an unknown zone falls back to UTC');
});

test('the ad and promo forms read their dates through the server-zone helper', () => {
	for (const name of ['panel-ads.js', 'panel-plans.js']) {
		assert.doesNotMatch(readScript(name), /toISOString\(\)\.slice\(0, 10\)/, name);
		assert.match(readScript(name), /FHUtil\.serverDate\(/, name);
	}
	assert.match(readFile('public/panel.php'), /'timeZone' => date_default_timezone_get\(\)/);
});

test('copyText() says "copied" only when the text really reached the clipboard', async () => {
	const { window } = load();
	assert.equal(await window.FHUtil.copyText('link'), true);
	assert.deepEqual(window.navigator.clipboard.written, ['link']);

	const refused = load({ globals: { navigator: { clipboard: { writeText: () => Promise.reject(new Error('denied')) } } } });
	const copied = [];
	refused.document.execCommand = command => { copied.push([command, refused.document.querySelector('textarea').value]); return true; };
	assert.equal(await refused.window.FHUtil.copyText('link'), true, 'the older way still works');
	assert.deepEqual(copied, [['copy', 'link']]);
	assert.equal(refused.document.querySelector('textarea'), null, 'and leaves nothing behind');

	refused.document.execCommand = () => false;
	assert.equal(await refused.window.FHUtil.copyText('link'), false);
	const plain = load({ globals: { navigator: {} } });
	assert.equal(await plain.window.FHUtil.copyText('link'), false);
});

test('durations are written for people, in the page language', () => {
	const page = createPage({ dictionary: dictionaryOf('en') });
	page.run('bootstrap.js', 'util.js');
	const { window } = page;
	assert.deepEqual([0, 45, 59.4, 59.6, 700, 3599, 3900, 7200].map(window.FHUtil.formatDuration), ['0 s', '45 s', '59 s', '1 min', '12 min', '1 h', '1 h 5 min', '2 h']);
	window.I18N = dictionaryOf('zh');
	assert.equal(window.FHUtil.formatDuration(3900), '1 小时 5 分钟');
});

test('days and sizes are written as the server writes them, whatever the browser is set to', () => {
	const { sizes, days } = JSON.parse(readFile('tests/php/fixtures/written-formats.json'));
	for (const language of ['pl', 'en', 'es', 'zh']) {
		const page = createPage({ lang: language, dictionary: dictionaryOf(language) });
		page.run('bootstrap.js', 'util.js');
		const { formatSize, formatDay, formatDate } = page.window.FHUtil;
		for (const [bytes, texts] of sizes) if (texts[language]) assert.equal(formatSize(bytes), texts[language]);
		for (const [day, texts] of days) {
			const at = new Date(day.replace(' ', 'T') + ':05').getTime() / 1000;
			assert.equal(formatDay(at), texts[language]);
			assert.equal(formatDate(at), texts[language] + ', 12:00');
		}
		assert.deepEqual([formatDay(0), formatDate(null), formatSize(undefined)], ['-', '-', '0 B']);
		const { formatServerDay } = page.window.FHUtil;
		const noon = new Date('2026-12-25T12:00').getTime() / 1000;
		assert.deepEqual([formatServerDay('2026-12-25'), formatServerDay('2026-12-25 14:00'), formatServerDay('')], [formatDay(noon), formatDay(noon) + ', 14:00', '']);
		assert.match(formatServerDay('2026-12'), /2026$/);
	}
});

test('long numbers are grouped as in the page language and sort by their value', () => {
	const { window } = load();
	const { formatNumber, sortValue } = window.FHUtil;
	window.LANG = 'en';
	assert.deepEqual([formatNumber(1234567), formatNumber(null), sortValue(1234567), sortValue(undefined)], ['1,234,567', '0', ' data-sort-value="1234567"', ' data-sort-value="0"']);
	window.LANG = 'pl';
	assert.match(formatNumber(1234567), /^1\s234\s567$/);
});

test('no script writes a date or a number in the format of the browser', () => {
	for (const file of fs.readdirSync(path.resolve(__dirname, '../../public/assets/js')).filter(name => name.endsWith('.js'))) {
		assert.doesNotMatch(readScript(file), /toLocale(?:Date|Time)?String\((?:\)|\[\]|undefined)/, file);
		assert.doesNotMatch(readScript(file), /formatDate\([^()]*\)\.split/, file);
	}
});

test('money: typed amounts, shown amounts and the currency list', () => {
	const { window, document } = load({ html: '<select id="currency"></select>' });
	window.LANG = 'en';
	const { parseAmount, formatMoney, fillCurrencies } = window.FHUtil;
	for (const [typed, minor] of [['19', 1900], ['19,99', 1999], ['19.9', 1990], [' 1 000 ', 100000], ['0.29', 29], ['1.15', 115], ['', 0], [null, 0]]) assert.equal(parseAmount(typed), minor, String(typed));
	for (const wrong of ['1.234', 'abc', '-1', '1,2,3', '1e3', '٣']) assert.ok(Number.isNaN(parseAmount(wrong)), wrong);
	assert.equal(formatMoney(123456, 'PLN'), '1,234.56 PLN');
	assert.equal(formatMoney(null, ''), '0.00 ');
	const select = document.getElementById('currency');
	fillCurrencies(select, 'EUR', ['PLN', 'EUR']);
	assert.deepEqual([select.options.map(option => option.value), select.value], [['PLN', 'EUR'], 'EUR']);
	fillCurrencies(select, 'HUF', ['PLN']);
	assert.deepEqual([select.options.map(option => option.value), select.value], [['PLN', 'HUF'], 'HUF']);
	fillCurrencies(null, 'PLN', []);
});

test('the address of a file is what the server put before its number, or the short one', () => {
	const plain = load();
	assert.deepEqual([plain.window.FHUtil.shareUrl('file', 'a b'), plain.window.FHUtil.shareUrl('collection', 'c1')], ['/f/a%20b', '/c/c1']);
	const page = load({ html: '<meta name="share-links" content="{&quot;file&quot;:&quot;https://x.example/download.php?id=&quot;,&quot;collection&quot;:&quot;https://x.example/c/&quot;}">' });
	assert.deepEqual([page.window.FHUtil.shareUrl('file', 'f1'), page.window.FHUtil.shareUrl('collection', 'c1')], ['https://x.example/download.php?id=f1', 'https://x.example/c/c1']);
});

test('no script writes the address of a file by itself', () => {
	for (const name of fs.readdirSync(path.resolve(__dirname, '../../public/assets/js')).filter(file => file.endsWith('.js'))) {
		assert.doesNotMatch(readScript(name), /(?:download|collection)\.php\?id=/, name);
	}
});

test('the data of a page is read in one way, and damaged data is no data', () => {
	const { window, document } = load({ html: '<div id="good"></div><div id="bad"></div><div id="none"></div>' });
	document.getElementById('good').dataset.config = '{"tab":"files"}';
	document.getElementById('bad').dataset.config = '{"tab":';
	const { readConfig } = window.FHUtil;
	assert.equal(readConfig('good').tab, 'files');
	['bad', 'none', 'missing'].forEach(id => assert.deepEqual(Object.keys(readConfig(id)), [], id));
});
