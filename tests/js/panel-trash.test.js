'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule } = require('./support/page');

const button = id => `<button class="collect-slide" id="${id}"><span class="collect-slide-label"></span><span class="collect-count">0</span></button>`;
const HTML = '<h3 id="trashCount">9</h3><h3 id="trashSize">9</h3><input id="trashSearch"><table><thead><tr><th><input type="checkbox" id="trashSelectAll"></th></tr></thead><tbody id="trashBody"></tbody></table><div id="trashPagination"></div>'
	+ ['pickAllTrash', 'restoreTrashBtn', 'purgeTrashBtn'].map(button).join('');
const DAY = 86400;
const row = (id, extra = {}) => Object.assign({ id, name: id + '.txt', size: 1024, deletedAt: 100 * DAY, until: 114 * DAY, waiting: false }, extra);
const everybody = { modTab: 'trash' };

async function open(api, { tab = 'trash', config = {} } = {}) {
	const page = loadPanelModule('panel-trash.js', { tab, config, html: HTML, api, loose: false });
	page.trash = page.window.FHPanelTrash;
	await page.trash.initTrash();
	await page.flush();
	page.cells = () => page.$$('#trashBody tr').map(line => line.querySelectorAll('td').slice(1, -1).map(cell => cell.textContent.trim().replace(/\s+/g, ' ')));
	return page;
}

test('somebody sees their own files, with the day they go', async () => {
	const page = await open({ trash: { success: true, total: 2, bytes: 2048, rows: [row('a'), row('b', { waiting: true })] } });
	assert.equal(page.cells()[0][0], 'a.txta');
	assert.equal(page.cells()[0].length, 4);
	assert.match(page.cells()[1][3], /panel\.trash\.waiting$/);
	assert.deepEqual(page.$$('#trashBody tr').map(line => line.querySelectorAll('button').length), [2, 1], 'what is already coming back has nothing to restore');
	assert.deepEqual([page.byId('trashCount').textContent, page.byId('trashSize').textContent], ['2', '2 KiB']);
});

test('the staff also sees whose file it was, why it went and what went wrong', async () => {
	const page = await open({
		admin_trash: { success: true, total: 3, bytes: 1, rows: [
			row('a', { owner: 'ann', ownerState: 'ok', why: 'Deleted by the staff', by: 'root', problem: null }),
			row('b', { owner: null, ownerState: 'guest', why: 'After a report', by: null, problem: 'Damaged' }),
			row('c', { owner: null, ownerState: 'deleted', why: 'x', by: null, problem: null })
		] }
	}, { tab: 'moderate', config: everybody });
	assert.deepEqual(page.cells().map(cells => cells[1]), ['ann', 'panel.coll.owner_guest', 'panel.coll.owner_deleted']);
	assert.match(page.cells()[0][3], /Deleted by the staff \(root\)$/);
	assert.match(page.cells()[1][3], /After a report$/);
	assert.match(page.cells()[1][4], /Damaged$/);
});

test('restoring needs no question, large files are announced', async () => {
	const rows = [row('a'), row('b')];
	const page = await open({
		trash: () => ({ success: true, total: rows.length, bytes: 1, rows: rows.slice() }),
		trash_restore: call => { rows.length = 0; return { success: true, restored: call.body.ids, refused: [], later: 1 }; }
	});
	page.tick('a', 'b');
	await page.trash.bulkRestoreTrash();
	await page.flush();
	assert.deepEqual(page.sent('trash_restore').map(call => call.body.ids), [['a', 'b']]);
	assert.deepEqual(page.notes, [['panel.pick.restored {"n":1} panel.pick.restored_later {"n":1}', 'success']]);
	assert.match(page.byId('trashBody').textContent, /panel\.trash\.empty/);
	assert.equal(page.confirms.length, 0);
});

test('a refusal says which file and why', async () => {
	const page = await open({
		trash: { success: true, total: 1, bytes: 1, rows: [row('a')] },
		trash_restore: { success: true, restored: [], refused: [{ id: 'a', error: 'No space' }], later: 0 }
	});
	await page.trash.restoreTrash('a', 'a.txt');
	await page.flush();
	assert.deepEqual(page.notes, [['panel.pick.partly_done {"n":0,"total":1} a.txt: No space', 'error']]);
});

test('removing for good asks first and goes to the list of whoever looks', async () => {
	for (const [tab, config, source] of [['trash', {}, 'trash'], ['moderate', everybody, 'admin_trash']]) {
		const page = await open({
			[source]: { success: true, total: 1, bytes: 1, rows: [row('a', { ownerState: 'guest' })] },
			[source + '_purge']: call => ({ success: true, deleted: call.body.ids, refused: [] })
		}, { tab, config });
		page.trash.purgeTrash('a', 'a.txt');
		assert.equal(page.sent(source + '_purge').length, 0);
		assert.equal(page.confirms[0][1], 'panel.trash.purge_q {"name":"a.txt"}');
		await page.confirms[0][2]();
		await page.flush();
		assert.deepEqual(page.sent(source + '_purge').map(call => call.body.ids), [['a']]);
		assert.deepEqual(page.notes, [['panel.trash.purged {"n":1}', 'success']]);
	}
});

test('the staff may refuse a deleted file for good; an account has no such button', async () => {
	const rows = { success: true, total: 1, bytes: 1, rows: [row('a', { ownerState: 'guest' })] };
	const page = await open({ admin_trash: rows, admin_trash_block: [{ success: true, blocked: ['a'], refused: [] }, { success: true, blocked: [], refused: [{ id: 'a', error: 'Unreadable' }] }] }, { tab: 'moderate', config: everybody });
	assert.equal(page.$$('#trashBody .fa-ban').length, 1);
	for (let i = 0; i < 2; i += 1) {
		page.trash.blockTrash('a', 'a.txt');
		await page.confirms[i][2]();
	}
	assert.deepEqual(page.sent('admin_trash_block').map(call => call.body.ids), [['a'], ['a']]);
	assert.deepEqual(page.notes, [['panel.blocked.done', 'success'], ['Unreadable', 'error']]);
	const own = await open({ trash: rows });
	assert.equal(own.$$('#trashBody .fa-ban').length, 0);
});

test('searching asks the server and leaves the totals alone', async () => {
	const page = await open({ trash: call => (call.params.search ? { success: true, total: 0, bytes: 0, rows: [] } : { success: true, total: 1, bytes: 1024, rows: [row('a')] }) });
	page.type('trashSearch', 'report');
	await page.timers.advance(400);
	assert.equal(page.sent('trash').at(-1).params.search, 'report');
	assert.match(page.byId('trashBody').textContent, /panel\.files\.no_match/);
	assert.equal(page.byId('trashCount').textContent, '1');
});
