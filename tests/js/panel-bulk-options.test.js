'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, templateHtml, readFile, flush } = require('./support/page');

const button = id => `<button class="collect-slide" id="${id}"><span class="collect-slide-label"></span><span class="collect-count">0</span></button>`;
const view = name => readFile(`src/includes/panel/${name}.php`)
	.replace(/<\?=(?:(?!\?>)[\s\S])*?\$selectionButton\('([^']+)'(?:(?!\?>)[\s\S])*\?>/g, (_all, id) => button(id))
	.replace(/<\?(?:php|=)[\s\S]*?(?:\?>|$)/g, '');
const KEEP = '<option value="">no change</option>';
const DIALOG = templateHtml('src/includes/panel/modals_bulk_options.php').replace(/(<select id="bo(?:LimitAction|OneTime|PasswordAction)"[^>]*>)/g, '$1' + KEEP);
const several = n => Array.from({ length: n }, (_, i) => ({ id: 'f' + (i + 1), name: `f${i + 1}.txt`, size: 10, downloads: 0, uploadedAt: 1000, mime: 'text/plain' }));
const changed = call => ({ success: true, changed: call.body.ids, refused: [] });
const COLLECTIONS = { success: true, collections: [{ id: 'k1', name: 'Holiday', fileCount: 3, files: [] }] };

async function openPanel(api = {}, { tab = 'myfiles', count = 7, config = {} } = {}) {
	const files = several(count);
	const page = loadPanelModule(['panel-files.js', 'panel-bulk-options.js', 'panel.js'], {
		tab, loose: false, config, html: view({ files: 'views_files', myfiles: 'views_myfiles' }[tab]) + DIALOG,
		api: Object.assign({
			user_files: { success: true, files }, list: { success: true, files, total: count }, user_collections: COLLECTIONS,
			admin_collections: { success: true, collections: [], total: 0 }, user_set_files_options: changed
		}, api)
	});
	page.toasts = [];
	page.window.FHUi.toast = (text, options) => page.toasts.push([text, options && options.type]);
	await page.flush();
	page.actions = page.window.FHPanelActions;
	page.openFor = async (own = tab === 'myfiles') => {
		page.$(own ? '#myFilesSelectAll' : '#selectAllFiles').click();
		await page.actions.openBulkOptions(own);
		await flush();
	};
	page.options = () => page.sent('user_set_files_options').map(call => call.body.options);
	page.message = () => page.byId('bulkOptionsMessage').textContent;
	return page;
}

test('the dialog says how many files and which, and sends only what was filled in', async () => {
	const page = await openPanel();
	await page.openFor();
	assert.match(page.byId('boIntro').textContent, /"n":7/);
	assert.deepEqual(page.$$('#boNames li').map(item => item.textContent), ['f1.txt', 'f2.txt', 'f3.txt', 'f4.txt', 'f5.txt', 'panel.pick.more_names {"n":2}']);

	page.type('boExpiry', '0');
	page.type('boOneTime', 'off');
	await page.actions.saveBulkOptions();
	await page.flush();
	const [call] = page.sent('user_set_files_options');
	assert.deepEqual(call.body, { ids: ['f1', 'f2', 'f3', 'f4', 'f5', 'f6', 'f7'], options: { expiry_days: 0, one_time: false } });
	assert.deepEqual(page.toasts, [['panel.bo.done {"n":7}', 'success']]);
	assert.equal(page.byId('bulkOptionsModal').classList.contains('show'), false);
});

test('every field has its own meaning', async () => {
	const page = await openPanel();
	await page.openFor();
	page.type('boMaxDl', '5');
	page.type('boLimitAction', 'delete');
	page.type('boOneTime', 'on');
	page.type('boPasswordAction', 'clear');
	page.type('boCollection', 'k1');
	await page.actions.saveBulkOptions();
	assert.deepEqual(page.options(), [{ max_downloads: 5, on_limit_action: 'delete', one_time: true, clear_password: true, collection_id: 'k1' }]);
});

test('without any change, or with a bad password, nothing goes', async () => {
	const page = await openPanel();
	await page.openFor();
	assert.equal(page.byId('boPasswordFields').hidden, true);
	const refused = async reason => {
		await page.actions.saveBulkOptions();
		assert.equal(page.message(), reason);
		assert.equal(page.byId('bulkOptionsModal').classList.contains('show'), true);
	};
	await refused('panel.bo.nothing');
	page.type('boPasswordAction', 'set');
	assert.equal(page.byId('boPasswordFields').hidden, false);
	await refused('panel.fo.pw_short');
	page.type('boPassword', 'long enough');
	await refused('panel.fo.pw_mismatch');
	assert.deepEqual(page.options(), []);
	page.type('boPassword2', 'long enough');
	await page.actions.saveBulkOptions();
	assert.deepEqual(page.options(), [{ password: 'long enough' }]);
});

test('the dialog opens empty again, and what was refused is named', async () => {
	const page = await openPanel({ user_set_files_options: { success: true, changed: ['f1'], refused: ['f2', 'f3', 'f4', 'f5', 'f6', 'f7'].map(id => ({ id, error: 'Too few' })) } });
	await page.openFor();
	page.type('boMaxDl', '1');
	page.type('boPasswordAction', 'set');
	page.type('boPassword', 'long enough');
	page.type('boPassword2', 'long enough');
	await page.actions.saveBulkOptions();
	await page.flush();
	assert.match(page.toasts[0][0], /^panel\.pick\.partly_done \{"n":1,"total":7\} f2\.txt.*Too few$/);
	await page.openFor();
	assert.deepEqual(['boMaxDl', 'boPasswordAction', 'boPassword'].map(id => page.byId(id).value), ['', '', '']);
	assert.equal(page.byId('boPasswordFields').hidden, true);
});

test('adding to a collection is offered only with a collection and the right to add', async () => {
	const without = await openPanel({ user_collections: { success: true, collections: [] } });
	await without.openFor();
	assert.equal(without.byId('boCollectionRow').hidden, true);
	const page = await openPanel({}, { config: { isAdmin: false } });
	await page.openFor();
	assert.equal(page.byId('boCollectionRow').hidden, true);
});

test('the list of all files has the same dialog', async () => {
	const page = await openPanel({}, { tab: 'files' });
	await page.openFor();
	page.type('boExpiry', '3');
	await page.actions.saveBulkOptions();
	await page.flush();
	assert.deepEqual(page.sent('user_set_files_options')[0].body.options, { expiry_days: 3 });
	assert.equal(page.byId('bulkOptionsBtn').classList.contains('is-shown'), false);
});
