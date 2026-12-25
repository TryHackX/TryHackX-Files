'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const source = readScript('panel-groups.js');

test('group module exposes a frozen group and user-management API', () => {
	const { window } = loadPanelModule('panel-groups.js', { tab: 'settings', loose: false });
	assert.equal(Object.isFrozen(window.FHPanelGroups), true);
	for (const action of [
		'loadGroups', 'openGroupForm', 'saveGroup', 'deleteGroup', 'openSetUserGroup', 'openManageUser', 'saveManageUser', 'onManageRoleChange'
	]) assert.equal(typeof window.FHPanelGroups[action], 'function', action);
});

test('group templates use declarative event attributes', () => {
	assert.doesNotMatch(source, /(?<!\.)\bon(?:click|submit|change|input|error|load)\s*=/i);
	assert.match(source, /data-fh-click=/);
	assert.match(source, /data-fh-change=/);
});

test('group module reads users through the read-only panel state bridge', () => {
	assert.match(source, /FHPanelState\.getUsers\(\)/);
});

test('group module uses explicit pagination, validation and user refresh bridges', () => {
	assert.match(source, /FHPanelCore\.renderPager/);
	assert.match(source, /FHPanelCore\.resetManageUserPasswordValidation/);
	assert.match(source, /FHPanelUsers\.refreshCurrentPage/);
});

test('moderator role uses the automatic system group instead of a selectable profile', () => {
	assert.match(source, /g\.slug !== 'guest' && g\.slug !== 'moderator'/);
	assert.match(source, /muModeratorGroupNote/);
	assert.match(source, /grpModeratorGroupNote/);
});

test('a group change that removes files is repeated with the consent', async () => {
	const question = { title: 'It removes files', text: 'Accounts: 2', button: 'Save anyway' };
	const { window, byId, confirms, sent, notes, flush } = loadPanelModule('panel-groups.js', {
		tab: 'settings',
		elements: { grpName: 'Paid', grpId: '7', sugUserId: '5', sugGroupSelect: '9' },
		api: Object.fromEntries(['admin_group_save', 'admin_set_user_group', 'admin_group_delete']
			.map(action => [action, [{ success: false, confirm: question }, { success: true }]]))
	});
	byId('grpName').value = 'Paid';
	for (const [action, start, answers] of [
		['admin_group_save', () => window.FHPanelGroups.saveGroup(), 1],
		['admin_set_user_group', () => window.FHPanelGroups.confirmSetUserGroup(), 1],
		['admin_group_delete', () => window.FHPanelGroups.deleteGroup(7, 'Paid'), 2]
	]) {
		confirms.length = 0;
		notes.length = 0;
		start();
		await flush();
		if (answers === 2) { confirms[0][2](); await flush(); }
		const asked = confirms[answers - 1];
		assert.deepEqual([asked[0], asked[1], asked[3].confirmLabel], ['It removes files', 'Accounts: 2', 'Save anyway'], action);
		assert.equal(notes.length, 0, 'nothing is reported before the answer');
		asked[2]();
		await flush();
		assert.deepEqual(sent(action).map(call => call.body.confirmed), [false, true], action);
		assert.equal(notes[0][1], 'success', action);
	}
});
