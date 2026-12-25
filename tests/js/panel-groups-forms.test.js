'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile } = require('./support/page');

const HTML = (readFile('src/includes/panel/modals_groups.php') + readFile('src/includes/panel/modals_users.php')).replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
const DEPENDS = {
	'files.search_all': 'files.view_all', 'files.advanced_filters': 'files.view_all', 'filter.date': 'files.advanced_filters',
	'premium.grants': 'premium.subscribers', 'premium.bulk_grants': 'premium.grants', 'myfiles.coll_filters': 'myfiles.collections', 'mcfilter.date': 'myfiles.coll_filters'
};
const names = keys => Object.fromEntries(keys.map(key => [key, 'label ' + key]));
const CATALOG = {
	file: names(['files.view_all', 'files.search_all', 'files.advanced_filters']), filter: names(['filter.date']), collection: {}, cfilter: {}, myfiles: names(['myfiles.filters']), mfilter: {},
	mycoll: names(['myfiles.collections', 'myfiles.coll_filters']), mcfilter: names(['mcfilter.date']), ui: {}, ads: names(['ads.exempt']), moderation: {},
	premium: names(['premium.subscribers', 'premium.grants', 'premium.bulk_grants']), staffOnly: ['premium.subscribers', 'premium.grants', 'premium.bulk_grants'], depends: DEPENDS
};
const group = (id, name, more = {}) => Object.assign({ id, name, slug: null, is_system: 0, is_default: 0, permissions: [], limit_upload: 0, limit_download: 0 }, more);
const GROUPS = { success: true, catalog: CATALOG, groups: [
	group(1, 'User', { slug: 'user', is_system: 1, is_default: 1 }), group(5, 'Premium', { permissions: ['ads.exempt', 'premium.grants'], limit_download: 10 * 1024 * 1024 }), group(6, 'Pro')
] };
const DAY = 86400;
const now = () => Math.floor(Date.now() / 1000);

function open(api = {}, user = {}) {
	const page = loadPanelModule('panel-groups.js', { html: HTML, tab: 'users', api: Object.assign({ admin_groups: GROUPS, admin_set_user_group: { success: true }, admin_update_user: { success: true } }, api) });
	page.window.FHPanelState = { getUsers: () => [Object.assign({ id: 9, username: 'ania', role: 'user', group_id: 5, group_expires_at: now() + 30 * DAY, storage_limit: 0 }, user)], isRootAdmin: () => false };
	page.window.FHPanelUsers = { refreshCurrentPage() {} };
	page.groups = page.window.FHPanelGroups;
	page.pick = value => { page.byId('sugGroupSelect').value = value; page.groups.renderGroupPreview(); };
	return page;
}

test('the group window saved without a change sends nothing, so paid time stays', async () => {
	const page = open();
	await page.groups.openSetUserGroup(9, 'ania', 5);
	assert.equal(page.byId('sugGroupSelect').value, '5');
	assert.match(page.byId('sugPaidText').textContent, /^panel\.grp\.paid_until/);
	await page.groups.confirmSetUserGroup();
	assert.deepEqual(page.sent('admin_set_user_group'), []);
	assert.deepEqual(page.closed, ['setUserGroupModal']);
});

test('another group warns about the paid time, and only the box ends it in the same group', async () => {
	const page = open();
	await page.groups.openSetUserGroup(9, 'ania', 5);
	page.pick('6');
	assert.match(page.byId('sugPaidText').textContent, /^panel\.grp\.paid_lost/);
	assert.equal(page.byId('sugForeverRow').hidden, true);
	page.pick('5');
	assert.equal(page.byId('sugForeverRow').hidden, false);
	page.byId('sugForever').checked = true;
	await page.groups.confirmSetUserGroup();
	page.pick('6');
	await page.groups.confirmSetUserGroup();
	assert.deepEqual(page.sent('admin_set_user_group').map(call => [call.body.group_id, call.body.forever]), [[5, true], [6, false]]);
});

test('time that has run out counts as no group, and an account without a term has no note', async () => {
	const over = open({}, { group_expires_at: now() - 5 });
	await over.groups.openSetUserGroup(9, 'ania', 5);
	assert.equal(over.byId('sugGroupSelect').value, '0');
	assert.equal(over.byId('sugPaidNote').hidden, true);
	over.pick('5');
	await over.groups.confirmSetUserGroup();
	assert.equal(over.sent('admin_set_user_group')[0].body.group_id, 5);
	const endless = open({}, { group_expires_at: null });
	await endless.groups.openSetUserGroup(9, 'ania', 5);
	assert.equal(endless.byId('sugPaidNote').hidden, true);
});

test('without the list of groups the window does not open and nothing can be saved', async () => {
	const page = open({ admin_groups: [new TypeError('Failed to fetch'), { success: false }, GROUPS] });
	await page.groups.openSetUserGroup(9, 'ania', 5);
	await page.groups.openSetUserGroup(9, 'ania', 5);
	assert.deepEqual(page.opened, []);
	assert.deepEqual(page.notes, [['common.connection_error', 'error'], ['common.connection_error', 'error']]);
	page.byId('sugGroupSelect').value = '';
	await page.groups.confirmSetUserGroup();
	assert.deepEqual(page.sent('admin_set_user_group'), []);
	await page.groups.openSetUserGroup(9, 'ania', 5);
	assert.deepEqual(page.opened, ['setUserGroupModal']);
});

test('the preview names every kind of permission and leaves out those of the staff', async () => {
	const page = open();
	await page.groups.openSetUserGroup(9, 'ania', 5);
	const text = page.byId('sugPreviewBody').textContent;
	assert.match(text, /panel\.grp\.ads_title/);
	assert.match(text, /label ads\.exempt/);
	assert.doesNotMatch(text, /premium\.grants/);
	assert.match(text, /10 MiB\/s/, 'the unit is mebibytes, not megabits');
	page.pick('6');
	assert.match(page.byId('sugPreviewBody').textContent, /panel\.grp\.preview_none/);
});

test('every permission is locked without its parent and comes back with it', async () => {
	const page = open();
	await page.groups.loadGroups();
	page.groups.openGroupForm(5);
	const box = key => page.$$('#grpPermsSection .perm-check').find(input => input.value === key);
	const set = (key, on) => { box(key).checked = on; page.groups.onPermToggle(); };
	for (const [child, parent] of Object.entries(DEPENDS)) {
		set(parent, false);
		assert.equal(box(child).disabled, true, child);
		assert.equal(box(child).checked, false, child);
	}
	for (const key of ['files.view_all', 'files.search_all', 'files.advanced_filters', 'filter.date']) set(key, true);
	assert.equal(page.byId('grpFilterBlock').style.display, 'block');
	set('files.view_all', false);
	assert.deepEqual(['files.search_all', 'files.advanced_filters', 'filter.date'].map(key => box(key).checked), [false, false, false]);
	assert.equal(page.byId('grpFilterBlock').style.display, 'none');
	set('files.view_all', true);
	assert.deepEqual(['files.search_all', 'files.advanced_filters', 'filter.date'].map(key => box(key).checked), [true, true, true]);
});

test('the account window tells when its owner accepted the rules, or says nothing', async () => {
	const old = open();
	await old.groups.openManageUser(9);
	assert.equal(old.byId('muTerms').hidden, true);
	const page = open({}, { terms_accepted_at: now() });
	await page.groups.openManageUser(9);
	assert.equal(page.byId('muTerms').hidden, false);
	assert.match(page.byId('muTerms').textContent, /^panel\.mu\.terms \{"date":"20\d\d-/);
});

test('an emptied storage limit is sent as none, an untouched one is not sent', async () => {
	const page = open({}, { storage_limit: 1000 * 1024 * 1024 });
	await page.groups.openManageUser(9);
	assert.equal(page.byId('muStorage').value, '1000');
	await page.groups.saveManageUser();
	page.byId('muStorage').value = '';
	await page.groups.saveManageUser();
	page.byId('muStorage').value = '50';
	await page.groups.saveManageUser();
	assert.deepEqual(page.sent('admin_update_user').map(call => call.body.storage_limit_mb), [undefined, 0, 50]);
	assert.deepEqual([page.closed, page.notes.length], [['manageUserModal', 'manageUserModal', 'manageUserModal'], 3], 'closed at once each time, no clock is left for the next one');
});

test('a new address is asked for before anything else is saved, and a refusal keeps the window open', async () => {
	const answers = [{ success: false, error: 'This address is taken' }, { success: true, message: 'The link went to new@example.net' }];
	const page = open({ admin_user_change_email: answers }, { email: 'old@example.test', pending_email: 'waiting@example.net' });
	await page.groups.openManageUser(9);
	assert.equal(page.byId('muEmail').placeholder, 'old@example.test');
	assert.match(page.byId('muEmailPending').textContent, /waiting@example\.net/);
	page.byId('muEmail').value = ' new@example.net ';
	await page.groups.saveManageUser();
	assert.deepEqual([page.sent('admin_update_user').length, page.closed.length], [0, 0]);
	assert.deepEqual(page.notes.at(-1), ['This address is taken', 'error']);
	await page.groups.saveManageUser();
	assert.deepEqual(page.sent('admin_user_change_email').map(call => call.body), [{ user_id: 9, email: 'new@example.net' }, { user_id: 9, email: 'new@example.net' }]);
	assert.equal(page.sent('admin_update_user').length, 1);
	assert.deepEqual(page.notes.at(-1), ['The link went to new@example.net', 'success']);

	const plain = open({}, { email: 'old@example.test' });
	await plain.groups.openManageUser(9);
	assert.equal(plain.byId('muEmailPending').hidden, true);
	await plain.groups.saveManageUser();
	assert.equal(plain.sent('admin_user_change_email').length, 0, 'an empty field changes nothing');
});
