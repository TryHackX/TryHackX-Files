'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule } = require('./support/page');

const TABLES = `<div id="filesBlock"><table><tbody id="filesBody"></tbody></table></div>
	<div id="collectionsBlock"><table><tbody id="adminCollectionsBody"></tbody></table><div id="adminCollectionsPagination"></div></div>`;
const MINE = `<input id="mySearch"><div id="myFilesBlock"><table><tbody id="myFilesBody"></tbody></table></div>
	<div id="myActiveFilters"></div><div id="myCollectionsBlock"><table><tbody id="collectionsBody"></tbody></table><div id="collectionsPagination"></div></div>`;
const SETTINGS = `<div class="modal-bg" id="collSettingsModal"><input id="csId"><input id="csName"><div id="csFilesList"></div><div id="csOrderStatus"></div></div>`;
const file = id => ({ id, name: id + '.txt', size: 10, downloads: 0, uploadedAt: 1000, mime: 'text/plain' });
const collection = (id, extra = {}) => Object.assign({ id, name: id, fileCount: 2, totalSize: 2048, downloads: 0, createdAt: 1000, ownerState: 'ok', owner: 'ania' }, extra);
const ok = data => Object.assign({ success: true }, data);

function open(tab, options = {}) {
	const api = Object.assign({
		list: ok({ files: ['f1', 'f2', 'f3'].map(file), total: 3 }), user_files: ok({ files: [file('f1')] }),
		admin_collections: ok({ collections: [], total: 0 }), user_collections: ok({ collections: [collection('c1')] })
	}, options.api);
	const page = loadPanelModule(['file-passwords.js', 'panel-files.js'], Object.assign({ tab, html: (tab === 'files' ? TABLES : MINE) + SETTINGS }, options, { api }));
	page.handlers = id => page.byId(id).querySelectorAll('[data-fh-click]').map(element => element.getAttribute('data-fh-click').split('(')[0]);
	page.start = async () => { page.files[tab === 'files' ? 'initFilesTab' : 'initMyFilesTab'](); await page.flush(); return page; };
	return page;
}

test('"add to collection" stays on the rows after it was used, three files in a row', async () => {
	const page = await open('files', { api: { add_file_to_collection: ok({ name: 'c1' }) } }).start();
	const plus = () => page.handlers('filesBody').filter(name => name === 'openAddToCollection').length;
	for (const id of ['f1', 'f2', 'f3']) {
		assert.equal(plus(), 3);
		await page.files.openAddToCollection(id, id, false);
		page.files.pickAddToCollection('c1');
		await page.files.submitAddToCollection();
		await page.flush();
	}
	assert.equal(page.sent('add_file_to_collection').length, 3);
	await page.files.loadFiles();
	assert.equal(plus(), 3);
});

test('the first collection made here brings "add to collection" with it', async () => {
	const page = await open('files', { api: {
		user_collections: [ok({ collections: [] }), ok({ collections: [collection('new')] })], check_files_protected: ok({ protected: [] }), create_collection_from_all: ok({ id: 'new', url: 'https://files.example/collection.php?id=new' })
	} }).start();
	assert.ok(!page.handlers('filesBody').includes('openAddToCollection'));
	page.tick('f1', 'f2');
	await page.files.openCollectionFromAll();
	await page.files.submitCreateCollection();
	await page.flush();
	assert.ok(page.handlers('filesBody').includes('openAddToCollection'));
});

test('"Edit" opens the new collection even when the list on the page does not show it', async () => {
	const page = await open('files', { api: {
		user_collections: [ok({ collections: [] }), ok({ collections: [collection('new', { name: 'Holiday' })] })], check_files_protected: ok({ protected: [] }),
		create_collection_from_all: ok({ id: 'new', url: 'https://files.example/collection.php?id=new' }), user_collection_files: ok({ files: [] })
	} }).start();
	page.tick('f1', 'f2');
	await page.files.openCollectionFromAll();
	await page.files.submitCreateCollection();
	await page.flush();
	await page.files.editCreatedCollection();
	assert.equal(page.opened.at(-1), 'collSettingsModal');
	assert.equal(page.byId('csName').value, 'Holiday');
	assert.ok(page.closed.includes('createCollectionModal'));
});

test('"Edit" asks for the collections again, so one made a moment ago is among them', async () => {
	const page = await open('files', { api: {
		user_collections: [ok({ collections: [] }), { success: false }, ok({ collections: [collection('new')] })], check_files_protected: ok({ protected: [] }), create_collection_from_all: ok({ id: 'new', url: '' })
	} }).start();
	page.tick('f1', 'f2');
	await page.files.openCollectionFromAll();
	await page.files.submitCreateCollection();
	await page.flush();
	await page.files.editCreatedCollection();
	assert.equal(page.opened.at(-1), 'collSettingsModal');
});

test('when the new collection cannot be found the window with its link stays open', async () => {
	const page = await open('files', { api: { user_collections: { success: false }, check_files_protected: ok({ protected: [] }), create_collection_from_all: ok({ id: 'new', url: '' }) } }).start();
	page.tick('f1', 'f2');
	await page.files.openCollectionFromAll();
	await page.files.submitCreateCollection();
	await page.files.editCreatedCollection();
	assert.ok(!page.closed.includes('createCollectionModal'));
	assert.deepEqual(page.notes.at(-1), ['common.connection_error', 'error']);
});

test('copying the link of a new collection answers beside the button', async () => {
	const page = await open('files', { globals: {} }).start();
	const seen = [];
	page.window.showNotification = (...args) => seen.push(args);
	const holder = page.document.add('div', 'holder');
	holder.innerHTML = '<button id="copyIt"><i></i></button>';
	page.files.copyCollectionResult({ target: holder.querySelector('i'), currentTarget: page.document });
	await page.flush();
	assert.deepEqual([seen[0][1], seen[0][2].id], ['copy', 'copyIt']);
});

test('a helper sees only the buttons and columns that work for them', async () => {
	const rows = async perms => {
		const page = open('files', { isAdmin: false, perms: ['files.view_all', 'collections.view_all', ...perms], api: { admin_collections: ok({ total: 1, collections: [collection('c9', { ownerState: 'hidden', owner: null })] }) } });
		await page.files.loadAdminCollections();
		return { cells: page.byId('adminCollectionsBody').querySelectorAll('td').length, text: page.byId('adminCollectionsBody').textContent, does: page.handlers('adminCollectionsBody') };
	};
	const viewer = await rows([]);
	assert.deepEqual(viewer.does, ['downloadCollection', 'copyCollectionUrl']);
	assert.equal(viewer.cells, 5);
	assert.doesNotMatch(viewer.text, /owner_deleted/);
	const cleaner = await rows(['collections.delete_all', 'files.see_owner']);
	assert.deepEqual(cleaner.does, ['downloadCollection', 'copyCollectionUrl', 'deleteCollection']);
	assert.equal(cleaner.cells, 7);
});

test('own collections have a bin only for those who may delete them', async () => {
	for (const [perms, expected] of [[['myfiles.collections'], false], [['myfiles.collections', 'myfiles.coll_delete'], true]]) {
		const page = await open('myfiles', { isAdmin: false, perms }).start();
		assert.equal(page.handlers('collectionsBody').includes('deleteCollection'), expected);
		assert.equal(page.byId('collectionsBody').querySelectorAll('[data-pick]').length, expected ? 1 : 0);
	}
});

test('without the right to collections their section stays hidden and nothing is asked', async () => {
	const page = await open('myfiles', { isAdmin: false, perms: [] }).start();
	assert.equal(page.byId('myCollectionsBlock').style.display, 'none');
	assert.equal(page.sent('user_collections').length, 0);
	const allowed = await open('myfiles', { isAdmin: false, perms: ['myfiles.collections'] }).start();
	assert.equal(allowed.byId('myCollectionsBlock').style.display, '');
});

const HUNDRED = Array.from({ length: 100 }, (_, i) => ({ id: 'm' + i, name: 'member' + i, size: 1 }));

async function settings(api = {}) {
	const page = await open('files', { api: Object.assign({ admin_collections: ok({ total: 1, collections: [collection('c1')] }), user_collection_files: () => ok({ files: HUNDRED.slice() }), user_collection_reorder: ok({}) }, api) }).start();
	page.files.openCollectionSettings('c1', true);
	await page.flush();
	page.names = () => page.byId('csFilesList').querySelectorAll('.cs-file-name').map(name => name.textContent.split(' ')[0]);
	page.orders = () => page.sent('user_collection_reorder').map(call => call.body.order);
	return page;
}

test('the last of a hundred files goes to the top with one click and one request', async () => {
	const page = await settings();
	page.files.csMoveFile(99, 'first');
	assert.deepEqual(page.names().slice(0, 2), ['member99', 'member0']);
	assert.equal(page.document.activeElement.dataset.move, 'down', '"to the top" is off on the first row, the next working button has the keyboard');
	assert.equal(page.byId('csOrderStatus').textContent, 'panel.cs.moved {"name":"member99","n":1,"total":100}');
	assert.deepEqual(page.orders(), []);
	await page.timers.advance(600);
	assert.equal(page.orders().length, 1);
	assert.equal(page.orders()[0][0], 'm99');
	page.files.csMoveFile(0, 'last');
	assert.equal(page.names().at(-1), 'member99');
});

test('ten quick moves are saved once, and the keyboard stays on the arrow', async () => {
	const page = await settings();
	for (let i = 0; i < 10; i += 1) page.files.csMoveFile(i, 'down');
	assert.equal(page.names()[10], 'member0');
	assert.equal(page.document.activeElement.getAttribute('data-fh-click'), "csMoveFile(10, 'down')");
	await page.timers.advance(600);
	assert.equal(page.orders().length, 1);
	assert.equal(page.orders()[0][10], 'm0');
	page.files.csMoveFile(0, 'up');
	await page.timers.advance(600);
	assert.equal(page.orders().length, 1, 'nothing above the first row');
});

test('a move made while the order is being saved goes out after it, never beside it', async () => {
	const waiting = [];
	const page = await settings({ user_collection_reorder: () => new Promise(resolve => waiting.push(resolve)) });
	page.files.csMoveFile(0, 'down');
	await page.timers.advance(600);
	page.files.csMoveFile(1, 'down');
	page.files.csMoveFile(2, 'down');
	await page.timers.advance(600);
	assert.equal(page.orders().length, 1);
	waiting[0](ok({}));
	await page.flush();
	assert.equal(page.orders().length, 2);
	assert.deepEqual(page.orders()[1].slice(0, 4), ['m1', 'm2', 'm3', 'm0']);
});

test('closing the window saves the order at once, for the collection it was made in', async () => {
	const page = await settings();
	page.files.csMoveFile(1, 'up');
	page.byId('csId').value = 'another';
	page.byId('collSettingsModal').dispatchEvent({ type: 'fh:modal-dismissed' });
	await page.flush();
	const [sent] = page.sent('user_collection_reorder');
	assert.deepEqual([sent.body.collection_id, sent.body.order.slice(0, 2)], ['c1', ['m1', 'm0']]);
	await page.timers.advance(1000);
	assert.equal(page.orders().length, 1);
});

test('a refused order says why and shows the order the server has', async () => {
	const page = await settings({ user_collection_reorder: { success: false, error: 'No such collection' } });
	page.files.csMoveFile(5, 'first');
	await page.timers.advance(600);
	await page.flush();
	assert.deepEqual(page.notes.at(-1), ['No such collection', 'error']);
	assert.equal(page.names()[0], 'member0');
});

test('taking a file out waits for the order, so the server does not refuse a list that is out of date', async () => {
	const page = await settings({ user_collection_remove_file: ok({}) });
	page.files.csMoveFile(0, 'down');
	page.files.csRemoveFile(1);
	page.files.csMoveFile(1, 'last');
	await page.confirms.at(-1)[2]();
	assert.deepEqual(page.calls.filter(call => call.method === 'POST').map(call => call.action), ['user_collection_reorder', 'user_collection_remove_file']);
	assert.ok(!page.names().includes('member0'));
	assert.equal(page.names().length, 99);
});

test('"only empty" works together with the other filters, and every one of them has its chip', async () => {
	const day = new Date('2026-12-20T12:00:00').getTime() / 1000;
	const some = [collection('old', { fileCount: 0, createdAt: day - 40 * 86400 }), collection('fresh', { fileCount: 0, createdAt: day }), collection('full', { fileCount: 3, createdAt: day })];
	const page = await open('myfiles', { seed: { 'fh.myCollFilters': JSON.stringify({ empty: 1, date_from: '2026-12-01' }) }, api: { user_collections: ok({ collections: some }) } }).start();
	assert.deepEqual(page.byId('collectionsBody').querySelectorAll('[data-pick]').map(box => box.dataset.pick), ['fresh']);
	assert.deepEqual(page.byId('myActiveFilters').querySelectorAll('.filter-chip').map(chip => chip.textContent), ['panel.flt.c_empty_only', 'panel.flt.date: 2026-12-01 – …']);
	page.files.removeMyFilter('empty');
	assert.deepEqual(page.byId('collectionsBody').querySelectorAll('[data-pick]').map(box => box.dataset.pick), ['fresh', 'full']);
});

test('a limit of zero is a filter like any other: it narrows the list and has a chip', async () => {
	const page = await open('myfiles', { seed: { 'fh.myFileFilters': JSON.stringify({ size_max: 0, size_max_unit: 'GB' }), 'fh.myCollFilters': JSON.stringify({ size_max: 0, dl_max: '0' }) } }).start();
	assert.deepEqual(page.byId('myActiveFilters').querySelectorAll('.filter-chip').map(chip => chip.textContent), ['panel.flt.size: 0 – 0 GiB', 'panel.flt.c_size: 0 – 0 MiB', 'panel.flt.downloads: 0 – 0']);
	assert.equal(page.byId('collectionsBody').querySelectorAll('[data-pick]').length, 0);
	const all = await open('files', { html: TABLES + SETTINGS + '<div id="activeFilters"></div>', seed: { 'fh.collFilters': '{"size_max":0,"files_min":"0"}' } }).start();
	assert.deepEqual(all.byId('activeFilters').querySelectorAll('.filter-chip').map(chip => chip.textContent), ['panel.flt.c_files: 0 – ∞', 'panel.flt.c_size: 0 – 0 MiB']);
});

test('what is typed or picked in a filter stays text in its chip', async () => {
	const evil = '"><img src=x onerror=evil()>';
	const page = await open('files', { html: TABLES + SETTINGS + '<div id="activeFilters"></div>', seed: { 'fh.fileFilters': JSON.stringify({ mime: evil, ips: [evil], extensions: [evil], users: [7], user_names: { 7: evil } }) } }).start();
	const chips = page.byId('activeFilters').querySelectorAll('.filter-chip');
	assert.equal(chips.length, 4);
	assert.ok(chips.every(chip => chip.textContent.endsWith(evil)));
	assert.equal(page.byId('activeFilters').querySelectorAll('img').length, 0);
});
