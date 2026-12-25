'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const { createMiniDocument } = require('./support/mini-dom');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/auth.js'), 'utf8');
const apiSource = fs.readFileSync(path.join(__dirname, '../../public/assets/js/api.js'), 'utf8');

function loadAuth(pathname, logoutAnswer, uploadSession = null) {
	const document = createMiniDocument();
	const modal = document.add('div', 'authModal');
	modal.className = 'auth-modal show';
	for (const id of ['authMessage', 'authGuest', 'authUser']) {
		const node = document.createElement('div');
		node.id = id;
		modal.appendChild(node);
	}
	const timers = [];
	const location = {
		pathname, search: '', href: 'https://files.example' + pathname, reloaded: 0,
		reload() { this.reloaded += 1; }
	};
	const posts = [];
	const window = {
		location,
		history: { replaceState() {} },
		FHUploadSession: uploadSession || { current: () => 'TOK', clear() { window.cleared = true; }, replace() {} }
	};
	window.window = window;
	const context = {
		window, document, console: { log() {}, error() {}, warn() {} }, URL, URLSearchParams, Promise, JSON,
		t: key => key,
		FHCaptcha: { configure() {}, load() {}, render: () => 1, reset() {}, getResponse: () => '' },
		setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
		clearTimeout() {},
		setInterval: () => 1,
		clearInterval() {}
	};
	vm.createContext(context);
	vm.runInContext(apiSource, context, { filename: 'api.js' });
	window.FHApi.get = async () => ({ success: true });
	window.FHApi.post = async (action, body) => { posts.push({ action, body }); return logoutAnswer(); };
	context.FHApi = window.FHApi;
	vm.runInContext(source, context, { filename: 'auth.js' });
	return { context, window, location, posts, timers, document };
}

test('signing out on a public page loads the page again, once the message was shown', async () => {
	const { context, window, location, posts, timers, document } = loadAuth('/download.php', async () => ({ success: true }));
	await context.handleLogout();
	assert.deepEqual(posts.map(p => p.action), ['user_logout']);
	assert.equal(window.cleared, true, 'the upload session goes with the sign-in');
	assert.equal(document.getElementById('authMessage').textContent, 'js.logged_out');
	assert.equal(location.reloaded, 0, 'not before the message could be read');
	timers.forEach(timer => timer.fn());
	assert.equal(location.reloaded, 1);
});

test('a sign-out that did not happen is an error, not "signed out"', async () => {
	for (const [answer, message] of [
		[async () => { throw new Error('offline'); }, 'common.connection_error'],
		[async () => ({ success: false, error: 'refused' }), 'refused']
	]) {
		const { context, window, location, timers, document } = loadAuth('/', answer);
		await context.handleLogout();
		timers.forEach(timer => timer.fn());
		assert.equal(location.reloaded, 0);
		assert.equal(document.getElementById('authMessage').textContent, message);
		assert.equal(window.cleared, undefined, 'the upload session stays with the account');
	}
});

test('a session that already ended counts as signed out', async () => {
	const { context, location, timers } = loadAuth('/', async () => ({ success: false, code: 'signed_out' }));
	await context.handleLogout();
	timers.forEach(timer => timer.fn());
	assert.equal(location.reloaded, 1);
});

test('signing out in the panel still goes to the home page', async () => {
	const { context, location, timers } = loadAuth('/panel.php', async () => ({ success: true }));
	await context.handleLogout();
	timers.forEach(timer => timer.fn());
	assert.equal(location.reloaded, 0);
	assert.notEqual(location.href, 'https://files.example/panel.php');
});

test('signing in tells the upload page to read its session again, whether or not the token changed', async () => {
	const signIn = async answer => {
		const session = {
			calls: [],
			current: () => 'TOK',
			clear() { this.calls.push('clear'); },
			replace(token) { this.calls.push('replace ' + token); },
			refresh() { this.calls.push('refresh'); }
		};
		const { context, document } = loadAuth('/', async () => answer, session);
		document.add('button', 'loginBtn');
		const form = document.createElement('form');
		form.username = { value: 'someone' };
		form.password = { value: 'Secret1!x' };
		await context.handleLogin({ preventDefault() {}, target: form });
		return session.calls;
	};
	const user = { id: 5, username: 'someone', is_admin: false };

	assert.deepEqual(await signIn({ success: true, user }), ['refresh'], 'kept: same token, new owner');
	assert.deepEqual(
		await signIn({ success: true, user, upload_token: 'NEW', upload_token_expires_at: 4102444800 }),
		['replace NEW'],
		'replaced: the new token is announced'
	);
	assert.deepEqual(await signIn({ success: false, error: 'nope' }), [], 'a refused sign-in changes nothing');
});
