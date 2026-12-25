'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const source = readScript('panel-settings.js');
const load = (options = {}) => loadPanelModule('panel-settings.js', Object.assign({ tab: 'settings', loose: false, config: { host: 'files.example.test' } }, options));

test('settings module exposes a frozen settings and self-service API', () => {
	const settings = load().window.FHPanelSettings;

	assert.ok(settings);
	assert.equal(Object.isFrozen(settings), true);
	for (const action of [
		'toggleEmailFields', 'toggleRecaptchaFields', 'toggleCaptchaProviderFields', 'confirmCleanup', 'previewCleanup', 'initPanelValidation',
		'loadUserStats', 'submitPasswordConfirm', 'changeUserPassword', 'changeUserEmail', 'confirmDeleteAllFiles', 'confirmDeleteAccount'
	]) assert.equal(typeof settings[action], 'function', action);
});

test('settings initializers are harmless outside their server-rendered tabs', () => {
	const settings = load().window.FHPanelSettings;
	for (const action of ['toggleEmailFields', 'toggleRecaptchaFields', 'toggleCaptchaProviderFields', 'initPanelValidation', 'loadUserStats']) settings[action]();
});

test('the captcha selector reveals exactly one provider block', () => {
	const { window, $$ } = load({
		html: `<select id="captchaProvider"><option value="recaptcha_v2">a</option><option value="turnstile" selected>b</option></select>
			${['turnstile', 'recaptcha_v3', 'recaptcha_v2', 'hcaptcha'].map(name => `<div data-captcha-provider="${name}" style="display:none"></div>`).join('')}`
	});
	window.FHPanelSettings.toggleCaptchaProviderFields();
	assert.deepEqual($$('[data-captcha-provider]').map(block => block.style.display), ['block', 'none', 'none', 'none']);
});

test('the mail method decides which fields are shown and never touches the sender', () => {
	const { window, byId } = load({
		html: `<select id="emailMethod"><option value="local">a</option><option value="smtp">b</option><option value="php">c</option></select>
			<input id="emailFrom" name="email_from" value="post@other-domain.example"><div id="phpMailGuardField"></div><div id="smtpFields"><input id="smtpUser" value="">
			<select id="smtpEncryption"><option value="tls">TLS</option><option value="">None</option></select><small id="smtpPlainNote" hidden></small></div>`
	});
	const shown = method => {
		byId('emailMethod').value = method;
		window.FHPanelSettings.toggleEmailFields();
		return ['smtpFields', 'phpMailGuardField'].map(id => byId(id).style.display);
	};
	assert.deepEqual([shown('local'), shown('smtp'), shown('php')], [['none', 'none'], ['block', 'none'], ['none', 'block']]);
	assert.equal(byId('emailFrom').value, 'post@other-domain.example');

	const warned = (encryption, user) => {
		byId('smtpEncryption').value = encryption;
		byId('smtpUser').value = user;
		window.FHPanelSettings.toggleEmailFields();
		return !byId('smtpPlainNote').hidden;
	};
	assert.deepEqual([warned('', 'me'), warned('', ' '), warned('tls', 'me')], [true, false, false]);
});

test('each signed-in device can be signed out alone, except the one in use', async () => {
	const device = (id, name, extra = {}) => Object.assign({ id, name, agent: '<i>agent</i>', ip: '203.0.113.9', seen: 1766618400, until: 0, current: false }, extra);
	const page = load({
		tab: 'user',
		html: `<div id="rememberDevices"></div><div id="passwordConfirmModal"><h3 id="pwdConfirmTitle"></h3><p id="pwdConfirmMessage"></p><input id="confirmPasswordInput"></div>`,
		api: {
			user_remember_devices: { success: true, devices: [device(3, 'Firefox, Windows', { current: true }), device(4, '<b>Chrome</b>, Android', { until: 1769210400 })] },
			user_device_sign_out: [{ success: false, error: 'Wrong password' }, { success: true }]
		}
	});
	page.window.FHPanelSettings.loadUserStats();
	await page.flush();
	const rows = page.$$('.remember-device');
	assert.deepEqual(rows.map(row => [row.classList.contains('is-current'), row.querySelectorAll('button').length]), [[true, 0], [false, 1]]);
	assert.match(rows[1].textContent, /<b>Chrome<\/b>, Android[\s\S]*203\.0\.113\.9[\s\S]*panel\.acct\.device_until/);
	assert.equal(page.$$('#rememberDevices b, #rememberDevices i:not([class])').length, 0, 'what a browser says about itself stays text');

	const out = async () => {
		page.window.FHPanelSettings.signDeviceOut(4, 'Chrome, Android', null);
		page.byId('confirmPasswordInput').value = 'secret';
		page.window.FHPanelSettings.submitPasswordConfirm();
		await page.flush();
	};
	await out();
	assert.deepEqual(page.notes.at(-1).slice(0, 2), ['Wrong password', 'error']);
	await out();
	assert.deepEqual(page.sent('user_device_sign_out').map(call => call.body), [{ id: '4', password: 'secret' }, { id: '4', password: 'secret' }]);
	assert.match(page.notes.at(-1)[0], /panel\.acct\.device_outed/);
	assert.equal(page.sent('user_remember_devices').length, 3, 'the list is read again');
});

test('settings module contains no inline event attributes', () => {
	assert.doesNotMatch(source, /\son(?:click|change|input|submit|load|keydown)\s*=/i);
});

const settingsForm = (fields, group = 'storage', action = 'save_settings') => `<form id="settingsForm" data-settings-form>
	<input type="hidden" name="action" value="${action}"><input type="hidden" name="setting_group" value="${group}">${fields}
	<button type="submit" id="save">Save</button><span id="note" data-unsaved hidden></span></form>`;
const days = '<input type="number" name="auto_delete_days" id="days" value="30" min="0" max="36500" required>';
const loadForm = (html, options = {}) => {
	const page = loadPanelModule(['reauth.js', 'panel-settings.js'], Object.assign({ tab: 'settings', loose: false, html, config: { recentAuthLeft: 600, panelAuthLeft: 1800 } }, options));
	const form = page.byId('settingsForm');
	return Object.assign(page, { form, save: async () => { form.requestSubmit(page.byId('save')); await page.flush(); } });
};

test('a storage change that removes files is sent only after a yes', async () => {
	const question = { title: 'It removes files', text: 'Files: 3 (1 GiB)', button: 'Save anyway' };
	const { form, save, confirms, sent, flush } = loadForm(settingsForm(days), { api: { admin_storage_impact: { success: true, confirm: question } } });
	await save();
	assert.equal(sent('admin_storage_impact')[0].body.auto_delete_days, '30');
	assert.equal(form.submitted, undefined);
	assert.deepEqual([confirms[0][0], confirms[0][1], confirms[0][3].confirmLabel], ['It removes files', 'Files: 3 (1 GiB)', 'Save anyway']);
	confirms[0][2]();
	await flush();
	assert.equal(form.submitted, true);
	assert.equal(form.querySelector('[name="impact_confirmed"]').value, '1');
});

test('a harmless storage change and a lost connection send the form without the consent', async () => {
	for (const answer of [{ success: true, confirm: null }, () => { throw new TypeError('Failed to fetch'); }]) {
		const { form, save, confirms } = loadForm(settingsForm(days), { api: { admin_storage_impact: answer } });
		await save();
		assert.equal(form.submitted, true);
		assert.equal(form.querySelector('[name="impact_confirmed"]'), null);
		assert.equal(confirms.length, 0);
	}
});

test('the other settings tabs are not asked about files', async () => {
	const { form, save, calls } = loadForm(settingsForm(days, 'security'));
	await save();
	assert.equal(form.submitted, true);
	assert.equal(calls.length, 0);
});

test('a form filled in for longer than the password counts asks for it and then goes on', async () => {
	const { form, save, byId, sent, timers, flush } = loadForm(settingsForm(days, 'security'), { api: { user_reauth: { success: true } } });
	await timers.advance(11 * 60 * 1000);
	byId('days').value = '55';
	await save();
	assert.equal(form.submitted, undefined);
	byId('reauthModalPassword').value = 'Secret1!';
	byId('reauthModalForm').requestSubmit();
	await flush();
	assert.equal(sent('user_reauth').length, 1);
	assert.equal(form.submitted, true);
	assert.equal(byId('days').value, '55', 'nothing typed is lost');

	form.submitted = undefined;
	await save();
	assert.equal(form.submitted, true, 'the confirmed password counts for the next save');
	assert.equal(byId('reauthModal'), null);
});

test('giving up the password keeps the form and its note', async () => {
	const { form, save, type, byId, press, timers, flush } = loadForm(settingsForm(days, 'security'));
	await timers.advance(11 * 60 * 1000);
	type('days', '55');
	await save();
	press('Escape', byId('reauthModal'));
	await flush();
	assert.equal(form.submitted, undefined);
	assert.equal(byId('days').value, '55');
	assert.equal(byId('note').hidden, false);
});

test('the notice periods only need the panel to be open', async () => {
	const { form, save, byId, timers } = loadForm(settingsForm(days, '', 'save_notification_timing'));
	await timers.advance(11 * 60 * 1000);
	await save();
	assert.equal(form.submitted, true);
	form.submitted = undefined;
	await timers.advance(20 * 60 * 1000);
	await save();
	assert.equal(form.submitted, undefined);
	assert.ok(byId('reauthModal'));
});

test('a wrong number that can be seen stops the form, a hidden one is left to the server', async () => {
	const { form, save, byId } = loadForm(settingsForm(days + '<div id="closed" style="display:none"><input type="number" id="port" name="smtp_port" min="1" value=""  required></div>', 'email'));
	assert.equal(form.noValidate, true);
	byId('days').value = '';
	await save();
	assert.equal(form.submitted, undefined);
	assert.equal(byId('days').complained, true);
	byId('days').value = '0';
	await save();
	assert.equal(form.submitted, true);
	assert.equal(byId('port').complained, undefined);
});

test('a zero that switches a protection off is asked about once', async () => {
	const gate = value => `<input type="number" name="panel_reauth_minutes" id="days" value="${value}" min="0" max="480">`;
	const { form, save, byId, confirms, flush } = loadForm(settingsForm(gate(30), 'security'));
	byId('days').value = '0';
	await save();
	assert.equal(form.submitted, undefined);
	assert.deepEqual([confirms[0][0], confirms[0][1]], ['panel.set.zero_title', 'panel.set.zero_gate']);
	confirms[0][2]();
	await flush();
	assert.equal(form.submitted, true);

	for (const [stored, typed] of [[0, '0'], [30, '5'], [30, '']]) {
		const other = loadForm(settingsForm(gate(stored), 'security'));
		other.byId('days').value = typed;
		await other.save();
		assert.deepEqual([other.confirms.length, other.form.submitted], [0, true], `${stored} -> "${typed}"`);
	}
});

test('leaving with unsaved changes is asked about, after saving it is not', async () => {
	const html = settingsForm(days, 'security') + '<div id="adsSettings"><input id="adsGraceDays" value="14"><span id="adsNote" data-unsaved hidden></span></div>';
	const { window, save, type, byId } = loadForm(html);
	const leave = () => {
		const event = { type: 'beforeunload', preventDefault() { this.stopped = true; } };
		window.dispatchEvent(event);
		return Boolean(event.stopped || event.defaultPrevented);
	};
	assert.equal(leave(), false, 'nothing was changed');
	type('days', '31');
	assert.deepEqual([leave(), byId('note').hidden, byId('adsNote').hidden], [true, false, true]);
	await save();
	assert.deepEqual([leave(), byId('note').hidden], [false, true]);
	type('adsGraceDays', '15');
	assert.deepEqual([leave(), byId('adsNote').hidden], [true, false]);
	window.FHPanelSettings.markSaved('adsSettings');
	assert.deepEqual([leave(), byId('adsNote').hidden], [false, true]);
});

test('deleting all files or the account says so when the connection drops', async () => {
	const offline = () => { throw new TypeError('Failed to fetch'); };
	const { window, byId, notes, flush } = load({
		tab: 'account',
		html: '<h3 id="pwdConfirmTitle"></h3><p id="pwdConfirmMessage"></p><input type="password" id="confirmPasswordInput"><b id="uStatFiles">-</b>',
		api: { user_delete_files: offline, user_delete_account: offline, user_stats: offline }
	});
	for (const action of ['confirmDeleteAllFiles', 'confirmDeleteAccount']) {
		notes.length = 0;
		window.FHPanelSettings[action]({});
		byId('confirmPasswordInput').value = 'correct horse';
		window.FHPanelSettings.submitPasswordConfirm();
		await flush();
		assert.deepEqual(notes, [['common.connection_error', 'error']], action);
	}
	window.FHPanelSettings.loadUserStats();
	await flush();
	assert.equal(byId('uStatFiles').textContent, '-');
});
