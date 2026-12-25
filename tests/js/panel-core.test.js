'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript, inertModule } = require('./support/page');

const load = (options = {}) => loadPanelModule('panel.js', Object.assign({ tab: 'myfiles', isAdmin: false, loose: false }, options));

test('a tab with live data asks for it again every 20 seconds, through the module that draws it', async () => {
	for (const [tab, modTab, module, action, html] of [
		['dashboard', '', 'FHPanelDashboard', 'loadDashboard', ''], ['files', '', 'FHPanelFiles', 'refreshAdmin', '<table><tbody id="filesBody"></tbody></table>'], ['users', '', 'FHPanelUsers', 'refreshCurrentPage', ''],
		['myfiles', '', 'FHPanelMyFiles', 'refreshMy', ''], ['moderate', 'audit', 'FHPanelModeration', 'refreshAuditLog', ''], ['moderate', 'reports', 'FHPanelModeration', 'refreshReports', '']
	]) {
		let asked = 0;
		const page = load({ tab, isAdmin: true, html, config: { modTab }, globals: { [module]: Object.assign(inertModule(module), { [action]: () => { asked += 1; } }) } });
		const first = asked;
		await page.timers.advance(41000);
		assert.equal(asked - first, 2, tab + ' ' + modTab);
		assert.deepEqual(page.errors, []);
	}
});

test('bindLabels() ties label/field pairs together but leaves ambiguous ones alone', () => {
	const { window, document, $$ } = load({
		html: '<div class="form-group"><label>A</label><input type="text" id="named"><label>B</label><input type="password"><label>C</label><input type="radio"><input type="radio"></div>'
	});
	window.FHPanelCore.bindLabels(document);
	const [first, second, third] = $$('label');
	assert.equal(first.htmlFor, 'named');
	assert.match(second.htmlFor, /^fl_\d+$/);
	assert.equal(document.querySelector('input[type="password"]').id, second.htmlFor, 'a missing id is generated');
	assert.equal(third.hasAttribute('for'), false, 'a label before a radio group is not guessed');
});

test('inline messages are shown and announced: errors as alerts, the rest as status', () => {
	const { window, byId } = load({ html: '<div id="box"></div>' });
	const box = byId('box');
	window.flashMessage('box', 'Nope', 'error', 0);
	assert.equal(box.textContent, 'Nope');
	assert.equal(box.className, 'auth-message show error');
	assert.equal(box.getAttribute('role'), 'alert');
	window.flashMessage('box', 'Saved', 'success', 0);
	assert.equal(box.className, 'auth-message show success');
	assert.equal(box.getAttribute('role'), 'status');
	window.flashMessage('box', '');
	assert.equal(box.className, 'auth-message', 'nothing to say takes no room');
});

test('panel modules use the shared message helper (their own copies never showed anything)', () => {
	for (const name of ['panel-account-tools.js', 'panel-ads.js', 'panel-groups.js', 'panel-languages.js', 'panel-moderation.js']) {
		const script = readScript(name);
		assert.doesNotMatch(script, /function flashMessage\(/, name);
		assert.match(script, /const flashMessage = \(\.\.\.args\) => window\.flashMessage\(\.\.\.args\);/, name);
	}
});

test('forms drawn after page load get their labels tied to the fields', () => {
	assert.match(readScript('panel-plans.js'), /window\.FHPanelCore\.bindLabels\(fieldHolder\)/);
});

test('theme toggling in the panel is the shared FHUi implementation', () => {
	const { window } = load();
	window.FHUi = Object.assign({}, window.FHUi, { toggleTheme: () => 'asked' });
	assert.equal(window.FHPanelActions.toggleTheme(), 'asked');
});

test('a list refused for the panel password asks once and then loads', async () => {
	const asked = [];
	const refusal = { __status: 403, success: false, code: 'recent_auth_required' };
	const { window, calls } = load({
		api: { admin_users: [refusal, { success: true, users: [] }, refusal] },
		globals: { FHReauth: { confirm: async options => { asked.push(options.quiet); return asked.length === 1; } } }
	});
	const loaded = await window.FHPanelCore.fetchLive('/api.php?action=admin_users', 'users', true);
	assert.equal(loaded.data.success, true);
	assert.equal(calls[0].headers.get('X-FH-Poll'), '1', 'a background refresh says so');
	assert.equal(calls[1].headers.get('X-FH-Poll'), null, 'the load after the password is an ordinary one');

	const refused = await window.FHPanelCore.fetchLive('/api.php?action=admin_users', 'users', false);
	assert.equal(refused.data.code, 'recent_auth_required');
	assert.deepEqual(asked, [true, false]);
});

test('signing out in the panel leaves it only when the server agreed', async () => {
	const answers = [{ left: false, error: 'refused' }, { left: true, error: '' }];
	const { window, location, notes } = load();
	window.FHApi.signOut = async () => answers.shift();
	await window.FHPanelActions.handleLogout();
	assert.deepEqual(location.assigned, []);
	assert.deepEqual(notes, [['refused', 'error']]);
	await window.FHPanelActions.handleLogout();
	assert.deepEqual(location.assigned, ['https://files.example/']);
});

test('the panel starts for an ordinary account without the scripts of other screens', () => {
	const absent = Object.fromEntries([
		'FHPanelUsers', 'FHPanelGroups', 'FHPanelModeration', 'FHPanelDashboard', 'FHPanelPremium', 'FHPanelPlans', 'FHPanelAds'
	].map(name => [name, undefined]));
	for (const tab of ['user', 'myfiles', 'notifications', 'premium', 'myads']) {
		const page = load({ tab, globals: absent });
		assert.equal(typeof page.window.FHPanelActions.openModal, 'function', tab);
		assert.equal(page.window.FHPanelActions.savePlan, undefined);
	}
});

const PALETTE = '<div class="modal-bg" id="cmdPalette"><input id="cmdInput"><ul id="cmdResults"></ul></div>';
const PAGES = [['?tab=dashboard', 'fa-gauge-high', 'Pulpit'], ['?tab=users', 'fa-users', 'Użytkownicy'], ['?tab=settings', 'fa-gear', 'Ustawienia'], ['?tab=settings&stab=site', 'fa-gear', 'Ustawienia › Własna']];

function palette(options = {}) {
	const page = load(Object.assign({ html: PALETTE, isAdmin: true }, options, { config: Object.assign({ pages: PAGES }, options.config) }));
	page.items = () => page.$$('#cmdResults [role="option"]').map(item => item.textContent.replace(/^panel\.cmd\.goto \{"target":"(.*)"\}$/, '$1'));
	page.type = text => { page.byId('cmdInput').value = text; page.byId('cmdInput').dispatchEvent({ type: 'input' }); };
	page.window.openCmdPalette();
	return page;
}

test('the palette lists the pages the server offered, and what an administrator can do only to one', () => {
	assert.deepEqual(palette().items().slice(0, 6), ['Pulpit', 'Użytkownicy', 'Ustawienia', 'Ustawienia › Własna', 'panel.cmd.add_user', 'panel.cmd.ip_bans']);
	assert.deepEqual(palette({ isAdmin: false, config: { pages: [['?tab=myfiles', 'fa-folder-open', '<b>Mine</b>']] } }).items(), ['<b>Mine</b>', 'panel.cmd.theme', 'panel.cmd.shortcuts', 'panel.cmd.logout']);
});

test('the palette is searched without Polish letters too, and says which command is chosen', () => {
	const page = palette();
	const input = page.byId('cmdInput');
	const chosen = () => [input.getAttribute('aria-activedescendant'), page.$$('#cmdResults [aria-selected="true"]').map(item => item.id).join()];
	page.type('uzytk');
	assert.deepEqual(page.items(), ['Użytkownicy']);
	page.type('wlasna');
	assert.deepEqual(page.items(), ['Ustawienia › Własna']);
	page.type('Ustaw');
	assert.deepEqual(chosen(), ['cmdItem0', 'cmdItem0']);
	page.press('ArrowDown', input);
	assert.deepEqual(chosen(), ['cmdItem1', 'cmdItem1']);
	page.press('ArrowDown', input);
	assert.deepEqual(chosen(), ['cmdItem0', 'cmdItem0'], 'after the last comes the first');
	page.type('nothing like it');
	assert.deepEqual(chosen(), [null, '']);
	assert.match(page.byId('cmdResults').textContent, /panel\.cmd\.empty/);
});

test('g and a letter leads only to a page this session has', () => {
	const go = (pages, letter) => {
		const page = load({ html: PALETTE, config: { pages } });
		page.press('g', page.document.body);
		page.press(letter, page.document.body);
		return page.location.assigned.join();
	};
	assert.equal(go(PAGES, 's'), 'panel.php?tab=settings');
	assert.equal(go(PAGES, 'f'), '');
	assert.equal(go([['?tab=moderate&mstab=audit', '', 'Audit']], 'a'), 'panel.php?tab=moderate&mstab=audit');
});
