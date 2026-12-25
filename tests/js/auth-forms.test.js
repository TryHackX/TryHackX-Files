'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const { createMiniDocument } = require('./support/mini-dom');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/auth.js'), 'utf8');

const settled = () => new Promise(resolve => setImmediate(resolve));

function loadAuth({ config = {}, answers = {} } = {}) {
	const document = createMiniDocument();
	const modal = document.add('div', 'authModal');
	modal.className = 'auth-modal show';
	for (const [tag, id] of [
		['div', 'authMessage'], ['div', 'authGuest'], ['div', 'authUser'],
		['button', 'loginBtn'], ['button', 'registerBtn'], ['button', 'recoveryBtn'], ['button', 'resetBtn'],
		['div', 'recaptchaContainer'], ['div', 'authCaptchaWidget'],
		['div', 'recaptchaRegisterContainer'], ['div', 'authCaptchaRegisterWidget'],
		['form', 'loginForm'], ['form', 'registerForm'], ['form', 'recoveryForm'], ['form', 'resetForm'], ['form', 'twofaForm']
	]) {
		document.add(tag, id);
	}
	document.getElementById('recaptchaContainer').style.display = 'none';
	document.getElementById('recaptchaRegisterContainer').style.display = 'none';
	const calls = [], widgets = [], timers = [];
	const window = {
		location: { pathname: '/', search: '', href: 'https://files.example/', reload() {} },
		history: { replaceState() {} }
	};
	window.window = window;
	const context = {
		window, document, console: { log() {}, error() {}, warn() {} }, URL, URLSearchParams, Promise, JSON,
		t: (key, params) => (params ? key + ' ' + JSON.stringify(params) : key),
		FHApi: {
			get: async action => {
				calls.push(['get', action]);
				return { success: true, recaptcha_enabled: true, recaptcha_site_key: 'site-key', registration_enabled: true, ...config };
			},
			post: async (action, body) => {
				calls.push(['post', action, body]);
				const answer = (answers[action] || []).shift();
				if (answer instanceof Error) throw answer;
				return answer || { success: true };
			}
		},
		FHCaptcha: {
			mount: element => {
				const number = widgets.push(element) - 1;
				return { fresh: async () => 'solved-' + number, reset: () => calls.push(['reset', element]) };
			}
		},
		setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
		clearTimeout() {},
		setInterval: () => 1,
		clearInterval() {}
	};
	vm.createContext(context);
	vm.runInContext(source, context, { filename: 'auth.js' });
	const form = fields => {
		const target = { reset() { calls.push(['form-reset']); } };
		for (const [name, value] of Object.entries(fields)) target[name] = { value };
		return { preventDefault() {}, target };
	};
	return { context, document, window, calls, widgets, timers, form, message: () => document.getElementById('authMessage').textContent };
}

test('a captcha the server demands at sign-in is shown, whatever the settings said at first', async () => {
	const page = loadAuth({
		config: { recaptcha_on_login: false, login_captcha_required: false },
		answers: { user_login: [{ success: false, error: 'captcha needed', require_captcha: true }, { success: false, error: 'wrong' }] }
	});
	await settled();
	assert.deepEqual(page.widgets, []);
	await page.context.handleLogin(page.form({ username: 'owner', password: 'Secret1!' }));
	await settled();
	assert.equal(page.document.getElementById('recaptchaContainer').style.display, 'flex');
	assert.deepEqual(page.widgets, ['authCaptchaWidget']);

	await page.context.handleLogin(page.form({ username: 'owner', password: 'Secret1!' }));
	const sent = page.calls.filter(call => call[1] === 'user_login').map(call => call[2].captcha_response);
	assert.deepEqual(sent, ['', 'solved-0']);
	assert.deepEqual(page.calls.filter(call => call[0] === 'reset'), [['reset', 'authCaptchaWidget'], ['reset', 'authCaptchaWidget']], 'an answer works once');
	assert.equal(page.widgets.length, 1);
});

test('a refused sign-up gets a fresh captcha, because an answer works once', async () => {
	const page = loadAuth({ config: { recaptcha_register_always: true }, answers: { user_register: [{ success: false, error: 'taken' }, { success: false, error: 'taken' }] } });
	await settled();
	page.context.initRegisterCaptcha();
	const fields = { username: 'new', email: 'new@example.test', password: 'Secret1!', password2: 'Secret1!' };
	await page.context.handleRegister(page.form(fields));
	assert.deepEqual(page.calls.filter(call => call[0] === 'reset'), [['reset', 'authCaptchaRegisterWidget']]);
	assert.equal(page.calls.find(call => call[1] === 'user_register')[2].captcha_response, 'solved-0');
});

test('without that demand an ordinary wrong password shows no captcha', async () => {
	const page = loadAuth({ answers: { user_login: [{ success: false, error: 'wrong' }] } });
	await settled();
	await page.context.handleLogin(page.form({ username: 'owner', password: 'nope' }));
	await settled();
	assert.deepEqual(page.widgets, []);
	assert.equal(page.message(), 'wrong');
});
