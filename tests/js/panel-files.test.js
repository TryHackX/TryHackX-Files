'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const SCRIPTS = ['panel-file-tools.js', 'panel-filters.js', 'panel-files.js', 'panel-myfiles.js', 'panel-collections.js', 'panel-file-options.js'];
const load = (options = {}) => loadPanelModule('panel-files.js', options);

test('file list loaders are harmless outside their tabs', async () => {
	const { files, calls } = load({ loose: false });
	await files.loadFiles();
	await files.loadMyFiles();
	await files.loadCollections();
	assert.deepEqual(calls, []);
});

test('the tab of own files works without the scripts of all files', async () => {
	const page = loadPanelModule('panel-myfiles.js', { tab: 'myfiles', isAdmin: false, perms: ['myfiles.collections', 'myfiles.coll_add'], api: {
		user_files: { success: true, files: someFiles(3) }, user_collections: { success: true, collections: [{ id: 'c1', name: 'Holiday', fileCount: 1, totalSize: 1 }] },
		add_file_to_collection: { success: true, name: 'Holiday' }, user_set_file_options: { success: true }
	} });
	assert.equal(page.window.FHPanelFiles, undefined);
	page.files.initMyFilesTab();
	await page.flush();
	await page.files.openAddToCollection('f0', 'file0.txt', false);
	page.files.pickAddToCollection('c1');
	await page.files.submitAddToCollection();
	page.files.openFileOptions('f1');
	page.type('foExpiry', '7');
	await page.files.saveFileOptions();
	await page.flush();
	assert.deepEqual([page.sent('add_file_to_collection').length, page.sent('user_set_file_options')[0].body.expiry_days, page.sent('user_files').length], [1, 7, 2]);
	assert.deepEqual(page.errors, []);
});

test('file templates use declarative actions', () => {
	const source = SCRIPTS.map(readScript).join('\n');
	assert.match(source, /`downloadFile\('/);
	assert.doesNotMatch(source, /\son(?:click|change|input|submit|load|keydown)\s*=/i);
});

const someFiles = n => Array.from({ length: n }, (_, i) => ({
	id: 'f' + i, name: 'file' + i + '.txt', size: 10, downloads: 0, uploadedAt: 1000 + i, mime: 'text/plain'
}));

test('the silent refresh of "My files" keeps the page being read; an explicit load starts at page 1', async () => {
	const { files, byId } = load({ tab: 'myfiles', api: { user_files: { success: true, files: someFiles(70) } } });
	const current = () => byId('myFilesPagination').querySelector('.active').getAttribute('data-fh-click');
	await files.loadMyFiles();
	files.goMyPage(3);
	assert.equal(current(), 'goMyPage(3)');

	await files.refreshMy(true);
	assert.equal(current(), 'goMyPage(3)', 'a download elsewhere does not throw the reader back');

	await files.loadMyFiles();
	assert.equal(current(), 'goMyPage(1)');
});

test('a refused list says why instead of "Loading…" forever; a silent poll stays quiet', async () => {
	const { files, byId } = load({ tab: 'myfiles', api: { user_files: { __status: 503, success: false, error: 'Maintenance in progress' } } });
	const body = byId('myFilesBody');
	body.innerHTML = '<tr><td colspan="6" class="empty">common.loading</td></tr>';
	await files.refreshMy(true);
	assert.equal(body.textContent, 'common.loading', 'a background poll does not replace the table');
	await files.loadMyFiles();
	assert.match(body.textContent, /Maintenance in progress/);
	assert.doesNotMatch(body.textContent, /common\.loading/);
});

test('shared panel surface publishes the inline modal message helper', () => {
	assert.match(readScript('panel.js'), /showNotification, flashMessage, toggleTheme/);
});

test('people picked in the filters are kept with their names', async () => {
	const page = load({ api: { file_facets: { success: true, facets: { users: [{ id: 12, name: 'ania', count: 3 }, { id: 0, name: null, count: 1 }], ips: [], extensions: [] }, allowed: [] } } });
	const { files } = page;
	await files.openFiltersModal();
	page.byId('fltUserList').querySelectorAll('button').forEach(chip => files.toggleChip('fltUserList', chip));
	files.applyFilters();
	assert.deepEqual(JSON.parse(page.window.sessionStorage.getItem('fh.fileFilters')), { users: [12, 0], user_names: { 0: '', 12: 'ania' } });
});

const now = Math.floor(Date.now() / 1000);
const shared = extra => Object.assign({ id: 'f1', name: 'a.txt', size: 1, downloads: 0, uploadedAt: 1000, mime: 'text/plain', expiresAt: 0, maxDownloads: 0, onLimitAction: 'keep' }, extra);

test('the badges tell a working link from a closed one, on every list', async () => {
	const things = [
		shared({ id: 'f1', expiresAt: now + 90000 }), shared({ id: 'f2', expiresAt: now - 90000 }),
		shared({ id: 'f3', maxDownloads: 5, downloads: 3 }), shared({ id: 'f4', maxDownloads: 5, downloads: 5 }), shared({ id: 'f5' })
	];
	const { files, byId } = load({ tab: 'myfiles', api: {
		user_files: { success: true, files: things }, list: { success: true, files: things, total: 5 },
		user_collections: { success: true, collections: things.map(thing => Object.assign({ fileCount: 1, totalSize: 1 }, thing)) }
	} });
	for (const [action, body] of [['loadMyFiles', 'myFilesBody'], ['loadFiles', 'filesBody'], ['loadCollections', 'collectionsBody']]) {
		await files[action]();
		const seen = Object.fromEntries(byId(body).querySelectorAll('tr').map(row => [
			row.querySelector('small').textContent,
			row.querySelectorAll('.file-badge').map(badge => [badge.classList.contains('used'), badge.textContent.trim()])
		]));
		assert.deepEqual(seen, {
			f1: [[false, '']], f2: [[true, 'panel.my.badge_expired']], f3: [[false, '3/5']], f4: [[true, '5/5']], f5: []
		}, action);
	}
});

for (const [kind, prefix, list, open, save, action, listAction] of [
	['file', 'fo', 'loadMyFiles', 'openFileOptions', 'saveFileOptions', 'user_set_file_options', 'user_files'],
	['collection', 'cs', 'loadCollections', 'openCollectionSettings', 'saveCollectionSettings', 'user_update_collection', 'user_collections']
]) {
	const start = async thing => {
		const page = load({ tab: 'myfiles', api: {
			[listAction]: { success: true, files: [thing], collections: [Object.assign({ fileCount: 1, totalSize: 1 }, thing)] },
			[action]: { success: true }, user_collection_files: { success: true, files: [] }
		} });
		const { files } = page;
		await files[list]();
		files[open]('f1');
		await page.flush();
		return Object.assign(page, { files, field: name => page.byId(prefix + name), body: () => page.sent(action).at(-1)?.body });
	};
	const sharing = body => Object.fromEntries(Object.entries(body).filter(([key]) => ['expiry_days', 'max_downloads', 'one_time', 'on_limit_action', 'rearm'].includes(key)));

	test(`the ${kind} dialog sends only what was changed`, async () => {
		const page = await start(shared({ expiresAt: now + 2 * 86400 + 3600, maxDownloads: 9, downloads: 2, onLimitAction: 'delete', oneTime: true }));
		assert.equal(page.field('Expiry').value, '3');
		assert.equal(page.field('Closed').style.display, 'none');
		page.type(prefix + 'Password', 'Tajne-haslo-1');
		page.type(prefix + 'Password2', 'Tajne-haslo-1');
		await page.files[save]();
		assert.equal(page.body().password, 'Tajne-haslo-1');
		assert.deepEqual(sharing(page.body()), {}, 'the end of the link does not move and a used link stays used');

		page.type(prefix + 'Expiry', '10');
		page.type(prefix + 'MaxDl', '');
		page.field('OneTime').checked = false;
		await page.files[save]();
		assert.deepEqual(sharing(page.body()), { expiry_days: 10, max_downloads: 0, one_time: false });
	});

	test(`the ${kind} dialog says why a link is closed and opens it only on request`, async () => {
		const page = await start(shared({ expiresAt: now - 86400, oneTime: true, consumed: true, maxDownloads: 2, downloads: 2 }));
		const box = page.field('Closed');
		assert.notEqual(box.style.display, 'none');
		assert.deepEqual(box.querySelectorAll('p').map(line => line.textContent.split(' ')[0]), ['panel.fo.closed_expired', 'panel.fo.closed_used', 'panel.fo.closed_limit']);
		assert.deepEqual(box.querySelectorAll('button').map(button => button.getAttribute('data-fh-click')), [`extendLink('${prefix}')`, `rearmLink('${prefix}')`]);
		assert.equal(page.field('Expiry').value, '');

		page.files.extendLink(prefix);
		await page.files[save]();
		assert.deepEqual(sharing(page.body()), { expiry_days: 7 });

		await page.files.rearmLink(prefix);
		assert.deepEqual(sharing(page.body()), { rearm: true });
		assert.equal(page.body()[kind === 'file' ? 'file_id' : 'id'], 'f1');
	});
}
