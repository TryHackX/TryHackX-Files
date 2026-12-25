'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule } = require('./support/page');

const HTML = '<table><tbody id="settingsHistoryBody"></tbody></table><div id="settingsHistoryPagination"></div>';
const save = (id, extra = {}) => Object.assign({
	id, at: 1766618400, who: 'boss', where: 'E-mail', undoes: 0, undo: ['Server: old <b>'],
	changes: [{ label: 'Server', before: 'old <b>', after: 'new' }, { label: 'Password' }]
}, extra);
const load = (rows, api = {}) => loadPanelModule('panel-settings-history.js', {
	tab: 'settings', loose: false, html: HTML, api: Object.assign({ admin_settings_history: { success: true, total: rows.length, rows } }, api)
});

test('each save says who changed what, and a password only that it changed', async () => {
	const page = load([save(7), save(6, { undo: [], undoes: 1766610000 })]);
	await page.window.FHPanelSettingsHistory.loadSettingsHistory();
	const [first, second] = page.$$('#settingsHistoryBody tr');
	assert.match(first.textContent, /boss[\s\S]*E-mail[\s\S]*Server: old <b>\s+new[\s\S]*Password: panel\.hist\.changed/);
	assert.equal(page.$$('#settingsHistoryBody b').length, 0, 'values stay text');
	assert.deepEqual([first, second].map(row => row.querySelectorAll('button').length), [1, 0], 'nothing left to take back, no button');
	assert.match(second.textContent, /panel\.hist\.undoes/);

	const empty = load([]);
	await empty.window.FHPanelSettingsHistory.loadSettingsHistory();
	assert.match(empty.byId('settingsHistoryBody').textContent, /panel\.hist\.none/);
});

test('undo names the values that come back and asks again when files would go', async () => {
	const answers = [
		{ success: false, error: 'files go', confirm: { title: 'Files', text: '3 files go', button: 'Save anyway' } },
		{ success: true, message: 'The former settings are back.' }
	];
	const page = load([save(7)], { admin_settings_undo: answers });
	await page.window.FHPanelSettingsHistory.loadSettingsHistory();
	page.window.FHPanelSettingsHistory.undoSettings(7);
	assert.deepEqual(page.confirms[0][3].names, ['Server: old <b>']);
	assert.equal(page.sent('admin_settings_undo').length, 0);
	await page.confirms[0][2]();
	await page.flush();
	assert.deepEqual(page.confirms[1].slice(0, 2), ['Files', '3 files go']);
	await page.confirms[1][2]();
	await page.flush();
	assert.deepEqual(page.sent('admin_settings_undo').map(call => call.body), [{ id: 7, impact_confirmed: false }, { id: 7, impact_confirmed: true }]);
	assert.deepEqual(page.notes.at(-1), ['The former settings are back.', 'success']);
});

test('a refused undo says why and reads the list again', async () => {
	const page = load([save(7)], { admin_settings_undo: { success: false, error: 'There is nothing to undo' } });
	await page.window.FHPanelSettingsHistory.loadSettingsHistory();
	page.window.FHPanelSettingsHistory.undoSettings(7);
	await page.confirms[0][2]();
	await page.flush();
	assert.deepEqual(page.notes.at(-1), ['There is nothing to undo', 'error']);
	assert.equal(page.sent('admin_settings_history').length, 2);
});
