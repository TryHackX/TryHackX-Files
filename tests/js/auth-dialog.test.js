'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, templateHtml, readFile, flush } = require('./support/page');

const DIALOG = templateHtml('src/includes/auth_modal.php');
const CONFIG = { registration_enabled: true, recaptcha_enabled: false, input_limits: { username_min: 3, username_max: 32, email_max: 254, password_min: 8, password_max: 72 } };

function open({ href = 'https://files.example/', user = null, api = {}, captcha = null, globals = {} } = {}) {
	const page = createPage({
		href,
		html: DIALOG,
		api: Object.assign({ config: Object.assign({}, CONFIG, captcha ? { recaptcha_enabled: true, recaptcha_register_always: true, recaptcha_on_login: true, login_captcha_required: true } : {}) }, api),
		globals: Object.assign({ t: (key, params) => (params ? key + ' ' + JSON.stringify(params) : key) }, globals)
	});
	page.document.add('div', 'authBootstrap', { dataset: { api: 'https://files.example/api.php', user: user ? JSON.stringify(user) : '' } });
	page.$('#authMessage').scrollIntoView = options => { page.scrolled = options; };
	page.$$('form').forEach(form => form.elements.filter(field => field.name).forEach(field => Object.defineProperty(form, field.name, { value: field })));
	page.run('api.js', 'ui.js');
	if (captcha) {
		const meta = page.document.createElement('meta');
		meta.setAttribute('name', 'captcha');
		meta.setAttribute('content', JSON.stringify({ enabled: true, captcha_provider: captcha, recaptcha_site_key: 'site' }));
		page.document.head.appendChild(meta);
		page.run('captcha.js');
	}
	page.run('auth.js');
	const shown = id => page.byId(id).classList.contains('active') && page.byId('authGuest').style.display !== 'none';
	const fill = (form, values) => Object.entries(values).forEach(([name, value]) => { page.$(`#${form} [name="${name}"]`).value = value; });
	const send = async form => { page.byId(form).requestSubmit(); await flush(); };
	return Object.assign(page, { shown, fill, send, message: () => page.byId('authMessage').textContent });
}

const NEW = { username: 'newcomer', email: 'new@example.test', password: 'Secret1!', password2: 'Secret1!' };

test('the result of signing up is brought into view, and the form does not stay as if nothing happened', async () => {
	const page = open({ api: { user_register: { success: true, activation_required: true, message: 'Look into your mail' } } });
	page.evaluate("showAuthModal(); showAuthTab('register')");
	page.fill('registerForm', NEW);
	await page.send('registerForm');
	assert.match(page.message(), /^Look into your mail/);
	assert.deepEqual(JSON.parse(JSON.stringify(page.scrolled)), { block: 'nearest' });
	assert.equal(page.shown('registerForm'), false);
	assert.equal(page.$('#registerForm [name="username"]').value, '');

	page.$('#authMessage [data-auth-tab="login"]').click();
	assert.equal(page.shown('loginForm'), true);
});

test('the tabs of the dialog say which one is chosen, and the arrow keys move between them', async () => {
	const page = open();
	page.evaluate('showAuthModal()');
	await flush();
	const state = () => page.$$('.auth-tab').map(tab => [tab.getAttribute('aria-selected'), tab.tabIndex]);
	assert.deepEqual(state(), [['true', 0], ['false', -1]]);
	page.press('ArrowRight', page.byId('authTabLogin'));
	assert.deepEqual([state(), page.shown('registerForm'), page.document.activeElement.id], [[['false', -1], ['true', 0]], true, 'authTabRegister']);
	page.press('ArrowRight', page.byId('authTabRegister'));
	assert.equal(page.shown('loginForm'), true, 'round again');
	page.evaluate('showRecoveryForm()');
	assert.deepEqual(state(), [['false', 0], ['false', -1]], 'no tab leads here, but one can still be reached');
	for (const tab of page.$$('.auth-tab')) {
		const panel = page.byId(tab.getAttribute('aria-controls'));
		assert.deepEqual([panel.getAttribute('role'), panel.getAttribute('aria-labelledby')], ['tabpanel', tab.id]);
	}
});

test('a field for a new account points at what is said about it', () => {
	const page = open();
	for (const [field, note] of [['regUsername', 'usernameStatus'], ['regEmail', 'emailStatus'], ['regPassword2', 'regPassMatch']]) {
		assert.equal(page.byId(field).getAttribute('aria-describedby'), note);
		assert.equal(page.byId(note).getAttribute('role'), 'status');
	}
});

test('two different passwords are not sent', async () => {
	const page = open();
	page.evaluate("showAuthModal(); showAuthTab('register')");
	page.fill('registerForm', Object.assign({}, NEW, { password2: 'Secret2!' }));
	await page.send('registerForm');
	assert.equal(page.sent('user_register').length, 0);
	assert.equal(page.message(), 'pwd.match_bad');
	assert.equal(page.document.activeElement.id, 'regPassword2');
});

test('after a refusal the next try carries a new answer of the visible captcha', async () => {
	let solved = 0;
	const sdk = { render: () => 7, getResponse: () => 'answer-' + solved, reset: id => { assert.equal(id, 7); solved += 1; } };
	const page = open({ captcha: 'recaptcha_v2', api: { user_register: { success: false, error: 'taken' }, user_login: { success: false, require_2fa: true } } });
	page.window.grecaptcha = sdk;
	page.evaluate('showAuthModal()');
	await flush();
	page.evaluate("showAuthTab('register')");
	await flush();
	page.fill('registerForm', NEW);
	await page.send('registerForm');
	await page.send('registerForm');
	assert.deepEqual(page.sent('user_register').map(call => call.body.captcha_response), ['answer-0', 'answer-1']);

	page.evaluate("showAuthTab('login')");
	page.fill('loginForm', { username: 'me', password: 'Secret1!' });
	const before = solved;
	await page.send('loginForm');
	assert.equal(page.shown('twofaForm'), true);
	assert.equal(solved, before + 1, 'asking for the code used the answer up as well');
});

test('the invisible captcha is asked for an answer at the moment of sending', async () => {
	let asked = 0;
	const page = open({ captcha: 'recaptcha_v3', api: { user_register: { success: false, error: 'taken' } } });
	page.window.grecaptcha = { ready: fn => fn(), execute: async () => 'fresh-' + (asked += 1) };
	page.evaluate('showAuthModal()');
	await flush();
	page.evaluate("showAuthTab('register')");
	await flush();
	page.fill('registerForm', NEW);
	await page.timers.advance(5 * 60 * 1000);
	const beforeSending = asked;
	await page.send('registerForm');
	assert.equal(page.sent('user_register')[0].body.captcha_response, 'fresh-' + (beforeSending + 1));
});

test('the live check repeats what the server said about a name', async () => {
	for (const [answer, text, state] of [
		[{ available: true }, 'js.name_free', 'status-ok'],
		[{ available: false }, 'js.name_taken', 'status-bad'],
		[{ available: false, error: 'letters and digits only' }, 'letters and digits only', 'status-bad'],
		[{ success: false, error: 'too many requests' }, 'too many requests', 'status-load'],
		[() => { throw new TypeError('Failed to fetch'); }, 'js.check_failed', 'status-load']
	]) {
		const page = open({ api: { check_username: answer, check_email: answer } });
		page.byId('regUsername').minLength = 3;
		page.type('regUsername', 'jan kowalski');
		await page.timers.advance(600);
		await flush();
		assert.equal(page.byId('usernameStatus').textContent, text);
		assert.ok(page.byId('usernameStatus').classList.contains(state), state);
		page.type('regEmail', 'jan@example.test');
		await page.timers.advance(600);
		await flush();
		assert.equal(page.byId('emailStatus').textContent, text.replace('name_', 'email_'));
	}
});

test('a page asks for the settings of the dialog only when it opens, and once', async () => {
	const page = open();
	await flush();
	assert.equal(page.calls.length, 0, 'most visits never open it');
	page.evaluate('showAuthModal()');
	page.evaluate('hideAuthModal(); showAuthModal()');
	await flush();
	assert.equal(page.sent('config').length, 1);
});

test('a link to sign up shows signing in when registration is closed', async () => {
	const closed = open({ href: 'https://files.example/?action=register', api: { config: Object.assign({}, CONFIG, { registration_enabled: false }) } });
	assert.equal(closed.shown('registerForm'), false, 'nothing to fill in while the answer is on its way');
	await flush();
	assert.deepEqual([closed.shown('loginForm'), closed.shown('registerForm'), closed.message()], [true, false, 'js.reg_disabled']);

	const page = open({ href: 'https://files.example/?action=register' });
	await flush();
	assert.equal(page.shown('registerForm'), true);
	assert.ok(!page.window.history.entries[0].includes('action='));
});

test('somebody signed in can use a reset link and ask for one', async () => {
	const user = { id: 5, username: 'owner', is_admin: false };
	const page = open({ user, href: 'https://files.example/?action=reset&token=abc', api: { reset_password_submit: { success: true } } });
	assert.equal(page.shown('resetForm'), true);
	assert.equal(page.byId('authUser').style.display, 'none');
	assert.equal(page.byId('resetToken').value, 'abc');
	assert.ok(!page.window.history.entries[0].includes('token'));
	page.fill('resetForm', { password: 'Secret2!', password_confirm: 'Secret2!' });
	await page.send('resetForm');
	await page.timers.advance(2100);
	assert.equal(page.shown('loginForm'), true, 'the old session is over, so the dialog asks to sign in');

	const gate = open({ user, href: 'https://files.example/?action=recovery' });
	assert.equal(gate.shown('recoveryForm'), true);
	gate.evaluate('hideAuthModal(); showAuthModal()');
	assert.equal(gate.byId('authUser').style.display, 'block', 'opened again it is the account window');
});

test('after signing in the page goes to the tab somebody wanted, and nowhere else', async () => {
	const signIn = async next => {
		const page = open({
			href: 'https://files.example/?action=login&next=' + encodeURIComponent(next),
			api: { user_login: { success: true, user: { id: 5, username: 'owner', is_admin: true } }, user_stats: { success: false } }
		});
		page.fill('loginForm', { username: 'owner', password: 'Secret1!' });
		await page.send('loginForm');
		return page.location.assigned;
	};
	assert.deepEqual(await signIn('tab=moderate&mstab=reports'), ['https://files.example/panel.php?tab=moderate&mstab=reports']);
	for (const next of ['', 'https://evil.example/', '//evil.example', 'tab=https://evil.example', 'tab=../../evil', 'url=evil']) {
		assert.deepEqual(await signIn(next), [], next);
	}
});

test('the pattern of a user name is one that browsers accept', () => {
	for (const file of ['src/includes/auth_modal.php', 'src/includes/panel/modals_users.php']) {
		const pattern = readFile(file).match(/pattern="(\[A-Za-z0-9[^\]]*\])/)[1] + '{3,32}';
		const rule = new RegExp('^(?:' + pattern + ')$', 'v');
		assert.deepEqual(['a_b-c.1', 'jan kowalski'].map(name => rule.test(name)), [true, false], file);
	}
});
