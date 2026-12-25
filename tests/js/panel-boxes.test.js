'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, templateHtml } = require('./support/page');

const MIB = 1024 * 1024;
const DAY = 86400;
const now = () => Math.floor(Date.now() / 1000);
const boxOf = (id, extra = {}) => Object.assign({
	id, name: 'Photos <b>', note: 'All of them', url: `https://files.example/d/${id}`, open: true, until: now() + 5 * DAY - 60, files: 3, maxFiles: 20,
	bytes: 25 * MIB, maxBytes: 100 * MIB, hasPassword: true, collection: 'https://files.example/c/k1'
}, extra);
const CONFIRM = '<div class="modal-bg" id="confirmModal"><i id="confirmIcon"></i><h3 id="confirmTitle"></h3><p id="confirmMessage"></p><ul id="confirmNames" hidden></ul><button id="confirmBtn"></button></div>';

async function openBoxes(boxes, api = {}) {
	const page = loadPanelModule(['panel-boxes.js', 'panel.js'], {
		tab: 'boxes', loose: false, html: templateHtml('src/includes/panel/views_boxes.php') + templateHtml('src/includes/panel/modals_boxes.php') + CONFIRM,
		api: Object.assign({ drop_boxes: () => ({ success: true, boxes }), drop_box_save: call => ({ success: true, box: boxOf('new', { name: call.body.title }) }), drop_boxes_delete: call => ({ success: true, deleted: call.body.ids, refused: [] }) }, api)
	});
	page.byId('boxModal').dataset.limits = '{"days":90,"megabytes":2048}';
	page.toasts = [];
	page.window.FHUi.toast = (text, options) => page.toasts.push([text, options && options.type]);
	await page.flush();
	page.actions = page.window.FHPanelActions;
	page.fields = () => Object.fromEntries(['boxName', 'boxNote', 'boxDays', 'boxMegabytes', 'boxFiles'].map(id => [id, page.byId(id).value]));
	page.save = async () => { await page.actions.saveBox(); await page.flush(); };
	page.body = () => page.sent('drop_box_save').at(-1).body;
	return page;
}

test('the list shows each box with its state, its room and its link, as text', async () => {
	const page = await openBoxes([boxOf('one'), boxOf('two', { open: false, hasPassword: false, collection: '', bytes: 0 })]);
	const [one, two] = page.$$('#boxesBody tr');
	assert.match(one.textContent, /Photos <b>.*panel\.boxes\.open.*panel\.boxes\.locked/s);
	assert.equal(one.querySelector('.box-meter').getAttribute('aria-label'), '25%');
	assert.match(two.textContent, /panel\.boxes\.closed/);
	assert.deepEqual([one, two].map(row => row.querySelectorAll('.actions a').length), [2, 1], 'no link to a collection that is gone');
	const none = await openBoxes([]);
	assert.match(none.byId('boxesBody').textContent, /panel\.boxes\.none/);
});

test('a new box starts with sensible limits, and its link is on the clipboard at once', async () => {
	const page = await openBoxes([]);
	page.actions.openBox();
	assert.deepEqual(page.fields(), { boxName: '', boxNote: '', boxDays: '14', boxMegabytes: '500', boxFiles: '50' });
	page.type('boxName', ' Wedding ');
	page.type('boxPassword', 'long enough');
	await page.save();
	assert.equal(page.sent('drop_box_save').length, 0, 'the two passwords differ');
	page.type('boxPassword2', 'long enough');
	await page.save();
	assert.deepEqual(page.body(), { title: 'Wedding', note: '', days: '14', megabytes: '500', files: '50', password: 'long enough' });
	assert.deepEqual(page.window.navigator.clipboard.written, ['https://files.example/d/new']);
	assert.deepEqual(page.toasts, [['panel.boxes.made', 'copy']]);
	assert.equal(page.byId('boxModal').classList.contains('show'), false);
});

test('changing a box sends only what was changed, so its end does not move by itself', async () => {
	const page = await openBoxes([boxOf('one')]);
	page.actions.openBox('one');
	assert.deepEqual(page.fields(), { boxName: 'Photos <b>', boxNote: 'All of them', boxDays: '5', boxMegabytes: '100', boxFiles: '20' });
	assert.equal(page.byId('boxClearRow').hidden, false);
	assert.equal(page.byId('boxPassword').placeholder, 'panel.cc.pw_keep');
	assert.equal(page.byId('boxMessage').classList.contains('show'), false);
	page.type('boxMegabytes', '200');
	page.byId('boxClear').checked = true;
	await page.save();
	assert.deepEqual(page.body(), { title: 'Photos <b>', note: 'All of them', id: 'one', megabytes: '200', clear_password: true });
	page.actions.openBox();
	assert.equal(page.byId('boxClearRow').hidden, true);
	assert.equal(page.byId('boxPassword').placeholder, 'panel.cc.pw_none');
	assert.equal(page.byId('boxClear').checked, false);
});

test('a refusal stays in the dialog', async () => {
	const page = await openBoxes([], { drop_box_save: { __status: 422, success: false, error: 'Give a title' } });
	page.actions.openBox();
	await page.save();
	assert.equal(page.byId('boxMessage').textContent, 'Give a title');
	assert.equal(page.byId('boxModal').classList.contains('show'), true);
});

test('deleting asks first and says what stays', async () => {
	const page = await openBoxes([boxOf('one')]);
	page.actions.deleteBox('one');
	assert.match(page.byId('confirmMessage').textContent, /panel\.boxes\.delete_q/);
	assert.equal(page.sent('drop_boxes_delete').length, 0);
	page.actions.confirmAction();
	await page.flush();
	assert.deepEqual(page.sent('drop_boxes_delete')[0].body, { ids: ['one'] });
	await page.actions.copyBox('one', { currentTarget: null });
	assert.deepEqual(page.window.navigator.clipboard.written, ['https://files.example/d/one']);
});
