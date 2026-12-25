'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile, readScript } = require('./support/page');

const source = readScript('panel-users.js');
const formsCss = readFile('public/assets/css/panel-forms.css');
const load = (options = {}) => loadPanelModule('panel-users.js', Object.assign({ tab: 'users', loose: false }, options));

test('user module exposes a frozen administration API', () => {
	const users = load().window.FHPanelUsers;

	assert.ok(users);
	assert.equal(Object.isFrozen(users), true);
	for (const action of [
		'loadUsers', 'sortUsers', 'userAction', 'executeUserAction', 'openBanModal', 'executeAdvancedBan', 'showCreateUserModal', 'createUser', 'refreshCurrentPage'
	]) assert.equal(typeof users[action], 'function', action);
});

test('user state snapshots cannot mutate module state', () => {
	const users = load().window.FHPanelUsers;
	users.getUsers().push({ id: 1 });
	assert.equal(users.getUsers().length, 0);
});

test('user loader is a no-op outside the users tab', async () => {
	const { window, calls } = load();
	await window.FHPanelUsers.loadUsers();
	assert.deepEqual(calls, []);
});

test('the search box narrows the list on the server, debounced, and takes ?search= from the URL', async () => {
	const page = load({
		html: '<input id="userSearch"><table><tbody id="usersBody"></tbody></table>',
		href: 'https://files.example/panel.php?tab=users&search=198.51.100.7',
		api: { admin_users: { success: true, users: [], total: 0 } }
	});
	const { window, calls, byId, type, timers } = page;

	await window.FHPanelUsers.initUsersTab();
	assert.equal(byId('userSearch').value, '198.51.100.7', 'the Tracking view\'s "find user" link fills the box');
	assert.equal(calls[0].params.search, '198.51.100.7');

	for (const text of ['j', 'ja', 'jan']) type('userSearch', text);
	assert.equal(calls.length, 1, 'nothing is requested per keystroke');
	await timers.advance(1000);
	assert.equal(calls.length, 2, 'one request once typing pauses');
	assert.equal(calls[1].params.search, 'jan');
	assert.equal(calls[1].params.page, '1');
});

test('nobody found: the row says so and its button empties the search box', async () => {
	const { window, byId, sent } = load({
		html: '<input id="userSearch"><table><tbody id="usersBody"></tbody></table>', href: 'https://files.example/panel.php?tab=users&search=nobody',
		api: { admin_users: { success: true, users: [], total: 0 } }
	});
	await window.FHPanelUsers.initUsersTab();
	assert.match(byId('usersBody').textContent, /panel\.users\.no_match/);
	assert.equal(byId('usersBody').querySelector('button').getAttribute('data-fh-click'), 'showAllUsers()');
	await window.FHPanelUsers.showAllUsers();
	assert.equal(sent('admin_users')[1].params.search, undefined);
	assert.match(byId('usersBody').textContent, /panel\.users\.none/);
});

test('a refused user list shows the server\'s reason instead of "Loading…"', async () => {
	const { window, byId } = load({
		html: '<table><tbody id="usersBody"><tr><td>common.loading</td></tr></tbody></table>',
		api: { admin_users: { __status: 429, success: false, error: 'Too many requests, wait a minute' } }
	});
	await window.FHPanelUsers.refreshCurrentPage(true);
	assert.equal(byId('usersBody').textContent, 'common.loading', 'a background refresh stays quiet');
	await window.FHPanelUsers.loadUsers(1);
	assert.match(byId('usersBody').textContent, /Too many requests, wait a minute/);
});

test('user templates use declarative actions', () => {
	assert.match(source, /data-fh-click="userAction\(/);
	assert.doesNotMatch(source, /\son(?:click|change|input|submit|load)\s*=/i);
});

const banHtml = `<table><tbody id="usersBody"></tbody></table><div id="advancedBanModal"><span id="banTargetUser"></span><input id="banTargetId">
	<input type="checkbox" id="banEmail"><input type="checkbox" id="banName"><input type="checkbox" id="banIP"><span id="banIPLabel"></span>
	<input id="advBanReason"><select id="advBanDuration"><option value="0">0</option><option value="3600">1h</option></select></div>`;
const loadBans = api => loadPanelModule(['panel-moderation.js', 'panel-users.js'], {
	tab: 'users', loose: false, html: banHtml, api: Object.assign({ admin_users: { success: true, users: [], total: 0 } }, api)
});

test('the panel says exactly what was blocked and what was not', async () => {
	const page = loadBans({
		admin_user_action: { success: true, until: 1900000000, applied: [{ type: 'email', value: 'a@example.net' }], skipped: [{ type: 'ip', why: 'unknown' }] }
	});
	const { window, byId, notes } = page;
	window.FHPanelUsers.openBanModal(5, 'spammer', '');
	assert.equal(byId('banIP').disabled, true, 'an unknown address cannot be ticked');
	window.FHPanelUsers.openBanModal(5, 'spammer', '203.0.113.5');
	assert.equal(byId('banIP').disabled, false);
	byId('advBanDuration').value = '3600';
	await window.FHPanelUsers.executeAdvancedBan();
	const [text, type] = notes.at(-1);
	assert.match(text, /banned_until/);
	assert.match(text, /panel\.ua\.banned_with \{"list":"panel\.modal\.type_email a@example\.net"\}/);
	assert.match(text, /panel\.ua\.ip_unknown/);
	assert.equal(type, 'error');
});

test('the list tells a blocked account from one that waits', async () => {
	const account = (id, username, fields) => Object.assign({
		id, username, email: 'x@example.net', role: 'user', files_count: 0, storage_used: 0, created_at: 1700000000,
		is_active: 0, banned_at: null, banned_until: null, awaiting_email: 0
	}, fields);
	const page = loadBans({
		admin_users: {
			success: true, total: 4, rootId: 99, users: [
				account(1, 'works', { is_active: 1 }),
				account(2, 'blocked', { banned_at: 1700000000, banned_until: 1900000000 }),
				account(3, 'unconfirmed', { awaiting_email: 1 }),
				account(4, 'unapproved', {})
			]
		}
	});
	await page.window.FHPanelUsers.loadUsers(1);
	const rows = page.$$('#usersBody tr').map(row => row.innerHTML);
	assert.match(rows[0], /panel\.users\.active/);
	assert.match(rows[1], /panel\.users\.banned.*panel\.users\.banned_until/s);
	assert.match(rows[2], /panel\.users\.waits_email/);
	assert.match(rows[3], /panel\.users\.waits_admin/);
	assert.deepEqual(rows.map(row => row.includes('openBanModal(')), [true, false, true, true], 'an account that waits can be blocked too');
});

test('plan and moderator group badges are separated and wrapped', () => {
	assert.match(source, /class="user-group-badges"/);
	assert.match(formsCss, /\.user-group-badges\s*\{[^}]*flex-direction:\s*row;[^}]*flex-wrap:\s*wrap;[^}]*justify-content:\s*center;[^}]*gap:\s*5px;/s);
});
