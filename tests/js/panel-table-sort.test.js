'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, readFile, dictionaryOf } = require('./support/page');

const cssSource = readFile('public/assets/css/panel-tables.css');
const plain = value => JSON.parse(JSON.stringify(value));

function load(html = '') {
	const page = createPage({ html, observe: true, globals: { t: key => key } });
	page.run('util.js', 'panel-lists.js', 'panel-table-sort.js');
	return page;
}

test('generic sorter cycles descending, ascending and removed', () => {
	const sorter = load().window.FHPanelLists;
	let state = sorter.nextSorts([], 2, false, true);
	assert.deepEqual(plain(state), [{ column: 2, dir: 'desc' }]);
	state = sorter.nextSorts(state, 2, false, true);
	assert.deepEqual(plain(state), [{ column: 2, dir: 'asc' }]);
	state = sorter.nextSorts(state, 2, false, true);
	assert.deepEqual(plain(state), []);
});

test('shift sorting keeps priorities and removes only the third-clicked column', () => {
	const sorter = load().window.FHPanelLists;
	let state = sorter.nextSorts([{ column: 1, dir: 'desc' }], 3, true, true);
	state = sorter.nextSorts(state, 3, true, true);
	state = sorter.nextSorts(state, 3, true, true);
	assert.deepEqual(plain(state), [{ column: 1, dir: 'desc' }]);
});

test('numeric parser compares storage sizes by bytes', () => {
	const sorter = load().window.FHTableSort;
	assert.equal(sorter.numericValue('1 GiB'), 1024 ** 3);
	assert.equal(sorter.numericValue('50%'), 50);
});

test('responsive tables keep natural column widths and an intact rounded edge', () => {
	assert.doesNotMatch(cssSource, /table-layout:\s*fixed/i);
	const wrapperRule = cssSource.match(/\.table-wrap\s*\{([\s\S]*?)\n\}/);
	assert.ok(wrapperRule);
	assert.doesNotMatch(wrapperRule[1], /scrollbar-gutter|contain:\s*inline-size/i);
});

const TABLE = `<div class="table-wrap"><table><thead><tr><th>Name</th><th>Size</th><th>Kind</th><th>Note</th></tr></thead>
	<tbody><tr><td>b</td><td>1</td><td></td><td></td></tr><tr><td>a</td><td>2</td><td></td><td></td></tr></tbody></table><div class="pagination"></div></div>`;

test('a table with all its rows sorts by a click on a heading, and the heading says so', () => {
	const { $, $$ } = load(TABLE);
	const [name] = $$('th');
	assert.equal(name.getAttribute('aria-sort'), 'none');
	name.click();
	name.click();
	assert.equal(name.getAttribute('aria-sort'), 'ascending');
	assert.deepEqual($$('td').map(cell => cell.textContent).filter(Boolean), ['a', '2', 'b', '1']);
	assert.equal($('.sort-icon').textContent, '▲');
});

test('dates and long numbers sort by their value in every language', () => {
	const at = day => new Date(day + 'T12:00').getTime() / 1000;
	const rows = [[at('2026-02-01'), 999], [at('2025-12-24'), 1234567], [at('2026-01-02'), 12345]];
	for (const lang of ['pl', 'en', 'zh']) {
		const page = createPage({ lang, observe: true, dictionary: dictionaryOf(lang) });
		page.run('bootstrap.js', 'util.js');
		const { formatDate, formatNumber, sortValue } = page.window.FHUtil;
		page.document.body.innerHTML = `<div class="table-wrap"><table><thead><tr><th>Date</th><th>Views</th><th>Kind</th><th>Note</th></tr></thead><tbody>${rows.map(([time, views]) =>
			`<tr><td${sortValue(time)}>${formatDate(time)}</td><td${sortValue(views)}>${formatNumber(views)}</td><td></td><td></td></tr>`).join('')}</tbody></table></div>`;
		page.run('panel-lists.js', 'panel-table-sort.js');
		const order = column => page.$$('tbody tr').map(row => row.children[column].textContent);
		const [date, views] = page.$$('th');
		date.click();
		assert.deepEqual(order(0), rows.map(row => row[0]).sort((a, b) => b - a).map(formatDate), lang);
		views.click();
		assert.deepEqual(order(1), [1234567, 12345, 999].map(formatNumber), lang);
	}
});

test('a table cut into pages offers no sorting: it would touch one page and look like all', () => {
	const { $, $$, observers } = load(TABLE);
	const pager = $('.pagination');
	const drawn = html => { pager.innerHTML = html; observers.forEach(observer => observer.callback([{ target: pager, addedNodes: pager.childNodes }])); };
	drawn('<button>1</button><button>2</button>');
	assert.equal($$('.table-sortable, [aria-sort], .sort-icon').length, 0);
	$('th').click();
	assert.equal($('td').textContent, 'b');
	drawn('<span class="page-info">2</span>');
	$('th').click();
	$('th').click();
	assert.equal($('td').textContent, 'a', 'one page left: all rows are here again');
});

test('a list of up to three columns and tables of a document offer no sorting', () => {
	for (const html of ['<table><thead><tr><th>Check</th><th>State</th></tr></thead><tbody><tr><td>a</td><td>b</td></tr></tbody></table>', `<div class="doc-view">${TABLE}</div>`]) {
		const { $$ } = load(html);
		assert.equal($$('.table-sortable, [aria-sort], .sort-icon, table[style]').length, 0);
	}
});

test('the notification preference matrix is left alone: no sort handles', () => {
	const { window, $ } = load('<table class="notif-prefs"><thead><tr><th>Typ</th><th>Aplikacja</th></tr></thead><tbody><tr><td>a</td><td>b</td></tr></tbody></table>');
	const before = $('table').outerHTML;
	window.FHTableSort.refresh($('table'));
	assert.equal($('table').outerHTML, before);
});
