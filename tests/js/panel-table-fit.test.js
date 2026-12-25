'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, readFile } = require('./support/page');

const row = (name, more = '') => `<tr><td><input type="checkbox"></td><td>${name}</td><td>2 KiB</td><td>—</td><td><div class="actions"><button>x</button></div>${more}</td></tr>`;
const TABLE = `<div class="table-wrap"><table id="list"><thead><tr><th class="col-select"><input type="checkbox"></th>
	<th class="col-primary" data-sort="name">File<span class="sort-icon">▲</span></th><th>Size</th><th>Note</th><th class="col-actions">Actions</th></tr></thead>
	<tbody>${row('a.txt')}${row('b.txt')}<tr><td colspan="5" class="empty">nothing</td></tr></tbody></table></div>`;

function load(natural, room, html = TABLE) {
	const page = createPage({ html, observe: true });
	const box = page.$('.table-wrap');
	const table = page.$('table');
	page.size = { natural, room };
	const width = () => (table.classList.contains('as-cards') ? page.size.room : Math.max(page.size.room, page.size.natural));
	Object.defineProperty(box, 'clientWidth', { get: () => page.size.room });
	Object.defineProperty(box, 'scrollWidth', { get: width });
	Object.defineProperty(table, 'offsetWidth', { get: width });
	page.run('panel-table-fit.js');
	page.resize = (to, wide = page.size.natural) => { page.size = { natural: wide, room: to }; page.window.FHTableFit.refresh(); return table.classList.contains('as-cards'); };
	return Object.assign(page, { box, table, cards: () => table.classList.contains('as-cards') });
}

test('a list wider than its box is shown as cards, one that fits stays a table', () => {
	assert.equal(load(900, 348).cards(), true);
	assert.equal(load(900, 900).cards(), false);
	assert.equal(load(900, 899).cards(), true, 'one pixel too many is too many');
	assert.equal(load(900, 0).cards(), false, 'a list nobody sees is not measured');
});

test('a card names its values, knows its title, and hides what is empty', () => {
	const { $$ } = load(900, 348);
	const cells = $$('tbody tr')[0].children;
	assert.deepEqual(cells.map(cell => cell.dataset.label), ['', 'File', 'Size', 'Note', 'Actions']);
	assert.deepEqual(cells.map(cell => cell.classList.contains('card-title')), [false, true, false, false, false]);
	assert.deepEqual(cells.map(cell => cell.hasAttribute('data-blank')), [false, false, false, true, false]);
	assert.ok(cells[4].classList.contains('col-actions') && cells[0].classList.contains('col-select'), 'the kind of the column comes from its heading');
	assert.equal($$('td.empty')[0].dataset.label, undefined, 'a sentence across the list is no value');
});

test('a switch in a list is called after its column and its row', () => {
	const { $$ } = load(900, 900, `<div class="table-wrap"><table><thead><tr><th>Type</th><th>In the app</th><th>By e-mail</th></tr></thead><tbody>
		<tr><td><strong>File downloaded</strong><small>Somebody took it</small></td><td><input type="checkbox"></td><td><input type="checkbox" aria-label="own name"></td></tr></tbody></table></div>`);
	assert.deepEqual($$('input').map(box => box.getAttribute('aria-label')), ['In the app: File downloaded', 'own name']);
});

test('a table outside of a list, such as the hidden one of a chart, is left alone', () => {
	const page = load(900, 348);
	const holder = page.document.createElement('div');
	page.document.body.append(holder);
	holder.innerHTML = '<table id="values"><thead><tr><th>Day</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>';
	page.window.FHTableFit.refresh(page.byId('values'));
	assert.deepEqual(page.errors, []);
	assert.equal(page.$('#values td').dataset.label, undefined);
});

test('without a column marked as the main one the first is the title', () => {
	const { $$ } = load(900, 348, TABLE.replace(' class="col-primary"', ''));
	assert.ok($$('tbody tr')[0].children[1].classList.contains('card-title'));
});

test('another page of the same list keeps the look; a wider box or another language decides again', () => {
	const page = load(900, 700);
	assert.equal(page.resize(700, 500), true, 'shorter names on this page change nothing');
	assert.equal(page.resize(950, 900), false);
	assert.equal(page.resize(899, 900), true);
	page.size.natural = 600;
	page.document.dispatchEvent({ type: 'fh:languagechange' });
	assert.equal(page.cards(), false);
});

test('to a screen reader cards are still a table', () => {
	const page = load(900, 348);
	const role = selector => page.$(selector).getAttribute('role');
	assert.deepEqual(['table', 'tbody', 'tbody tr', 'th', 'td'].map(role), ['table', 'rowgroup', 'row', 'columnheader', 'cell']);
	page.resize(950);
	assert.deepEqual(['table', 'tbody', 'tbody tr', 'th', 'td'].map(role), [null, null, null, null, null]);
});

test('rows drawn later are named too', () => {
	const page = load(900, 348);
	const body = page.$('tbody');
	body.innerHTML = row('c.txt');
	page.observers.forEach(observer => observer.callback([{ target: body, addedNodes: body.childNodes }]));
	assert.deepEqual(page.$$('td').map(cell => cell.dataset.label), ['', 'File', 'Size', 'Note', 'Actions']);
});

test('the list of shortcuts is left alone, a table of a document is not', () => {
	const inside = more => `<div class="table-wrap"><table ${more}><thead><tr><th>a</th></tr></thead><tbody><tr><td>b</td></tr></tbody></table></div>`;
	const shortcuts = load(900, 300, inside('class="shortcuts-table"'));
	assert.deepEqual([shortcuts.cards(), shortcuts.$('td').dataset.label], [false, undefined]);
	assert.equal(load(900, 300, `<div class="doc-view">${inside('')}</div>`).cards(), true);
});

test('no list has a width of its own any more, and an empty one shows its sentence, not its headings', () => {
	const css = readFile('public/assets/css/panel-tables.css');
	assert.doesNotMatch(css, /\n(?:table|\.[a-z-]*-table)[a-z.-]*\s*\{[^}]*min-width/);
	assert.match(css, /\.as-cards:has\(> tbody > tr:only-child > td\[colspan\]\) > thead\s*\{\s*display:\s*none;/);
});
