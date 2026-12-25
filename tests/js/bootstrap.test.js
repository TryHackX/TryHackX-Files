'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, readFile, readScript } = require('./support/page');

function load({ dictionary = {}, globals = {}, api = {} } = {}) {
	const page = createPage({ dictionary, globals, api, href: 'https://files.example/download.php?id=abc' });
	page.document.head.insertAdjacentHTML('beforeend', '<meta name="csrf-token" content="TOKEN"><meta name="api-base" content="https://files.example/api.php">');
	page.run('bootstrap.js');
	return page;
}

test('t() replaces every placeholder in one pass, so ":n" cannot eat the front of ":name"', () => {
	const { window } = load({ dictionary: { 'panel.ua.clean_msg': 'Really delete :n file(s) belonging to “:name”?' } });
	assert.equal(window.t('panel.ua.clean_msg', { n: 12, name: 'bob' }), 'Really delete 12 file(s) belonging to “bob”?');
	assert.equal(window.t('panel.ua.clean_msg', { name: 'bob', n: 3 }), 'Really delete 3 file(s) belonging to “bob”?');
	assert.equal(window.t('panel.ua.clean_msg', { n: 1, name: 'x:n' }), 'Really delete 1 file(s) belonging to “x:n”?');
});

test('t() leaves unknown placeholders and missing keys alone', () => {
	const { window } = load({ dictionary: { a: 'Hello :who, :other' } });
	assert.equal(window.t('a', { who: 'you' }), 'Hello you, :other');
	assert.equal(window.t('no.such.key'), 'no.such.key');
	assert.equal(window.t('a'), 'Hello :who, :other');
	assert.equal(window.t('a', { who: 0 }), 'Hello 0, :other');
});

test('every ":name" token the shipped strings use is read the way the PHP side reads it, in all four languages alike', () => {
	const tokensOf = language => {
		const tokens = new Map();
		for (const match of readFile(`src/lang/${language}.php`).matchAll(/'([a-z0-9_.]+)' => (?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")/g)) {
			tokens.set(match[1], Array.from((match[2] ?? match[3]).replace(/\\[nrt]/g, ' ').matchAll(/(?<![:\w]):([A-Za-z_][A-Za-z0-9_]*)/g), token => token[1]).sort());
		}
		return tokens;
	};
	const english = tokensOf('en');
	assert.ok(english.size > 2000);
	const offenders = [];
	for (const language of ['en', 'pl', 'es', 'zh']) {
		const tokens = tokensOf(language);
		for (const [key, names] of english) {
			const own = tokens.get(key) || [];
			own.filter(name => /[A-Z0-9]/.test(name)).forEach(name => offenders.push(`${language} ${key} :${name}`));
			if (Array.from(new Set(own)).join() !== Array.from(new Set(names)).join()) offenders.push(`${language} ${key} [${own}] instead of [${names}]`);
		}
	}
	assert.deepEqual(offenders, []);
});

test('FHStorage keeps working when the browser refuses web storage', () => {
	const page = createPage();
	for (const name of ['localStorage', 'sessionStorage']) {
		Object.defineProperty(page.window, name, { configurable: true, get() { throw new Error('SecurityError: access is denied'); } });
	}
	page.run('bootstrap.js');
	const { FHStorage } = page.window;
	assert.equal(FHStorage.session.get('uploadToken'), null);
	FHStorage.session.set('uploadToken', 'abc');
	assert.equal(FHStorage.session.get('uploadToken'), 'abc', 'falls back to memory');
	FHStorage.session.remove('uploadToken');
	assert.equal(FHStorage.session.get('uploadToken'), null);
	assert.equal(FHStorage.local.get('theme'), null);
});

test('FHStorage uses the real storage when it works and survives a quota error', () => {
	const { window } = load();
	window.FHStorage.local.set('k', 7);
	assert.equal(window.localStorage.getItem('k'), '7');
	assert.equal(window.FHStorage.local.get('k'), '7');
	window.FHStorage.local.remove('k');
	assert.equal(window.localStorage.getItem('k'), null);

	const full = { getItem: () => null, removeItem() {}, setItem() { throw new Error('QuotaExceededError'); } };
	const page = load({ globals: { localStorage: full, sessionStorage: full } });
	assert.equal(page.window.FHStorage.session.set('k', 'v'), false);
	assert.equal(page.window.FHStorage.session.get('k'), 'v');
});

test('page scripts no longer touch web storage directly at load', () => {
	for (const file of ['index.js', 'upload-results.js', 'auth.js']) {
		assert.doesNotMatch(
			readScript(file),
			/(?<![A-Za-z.])(?:localStorage|sessionStorage)\.(?:getItem|setItem|removeItem)\(/,
			file + ' reads or writes web storage without the safe wrapper'
		);
	}
});

test('every write to this site carries the CSRF token; reads and other sites never get it', async () => {
	const { window, calls } = load();
	const tokenSent = () => calls.at(-1).headers.get('X-CSRF-Token');
	await window.fetch('/api.php?action=delete', { method: 'POST' });
	assert.equal(tokenSent(), 'TOKEN');
	await window.fetch('https://files.example/api.php?action=x', { method: 'put', headers: { 'Content-Type': 'text/plain' } });
	assert.equal(tokenSent(), 'TOKEN');
	assert.equal(calls.at(-1).headers.get('Content-Type'), 'text/plain', 'the caller\'s own headers stay');
	await window.fetch('/api.php?action=info');
	assert.equal(tokenSent(), null, 'a read');
	await window.fetch('https://elsewhere.example/api', { method: 'POST' });
	assert.equal(tokenSent(), null, 'another site');
	await window.fetch('/api.php', { method: 'POST', headers: { 'X-CSRF-Token': 'OWN' } });
	assert.equal(tokenSent(), 'OWN');
});

const STALE = { __status: 403, success: false, code: 'csrf' };
const RENEWED = { success: true, csrf: 'NEW', user_id: 5 };

function loadSignedIn(api, user = 5) {
	const page = createPage({ api, html: '<form><input type="hidden" name="_csrf" value="OLD"></form>' });
	page.document.head.insertAdjacentHTML('beforeend', `<meta name="csrf-token" content="OLD"><meta name="session-user" content="${user}"><meta name="api-base" content="/api.php">`);
	page.run('bootstrap.js');
	return Object.assign(page, { tokens: () => page.calls.map(call => call.headers.get('X-CSRF-Token')) });
}

test('a write refused for an old token gets a fresh one and is sent once more', async () => {
	const { window, calls, tokens, $ } = loadSignedIn({ user_logout: [STALE, { success: true }], session: RENEWED });
	const answer = await window.fetch('/api.php?action=user_logout', { method: 'POST', body: '{}' });
	assert.equal(answer.status, 200);
	assert.deepEqual(tokens(), ['OLD', null, 'NEW']);
	assert.equal(calls[2].init.body, '{}');
	assert.equal(window.CSRF_TOKEN, 'NEW');
	assert.equal($('input[name="_csrf"]').value, 'NEW', 'plain forms on the page get it too');
});

test('the repeat happens once, and never for another account', async () => {
	const twice = loadSignedIn({ x: STALE, session: RENEWED });
	assert.equal((await twice.window.fetch('/api.php?action=x', { method: 'POST' })).status, 403);
	assert.equal(twice.calls.length, 3);

	for (const [user, status, code] of [[0, 401, 'signed_out'], [9, 409, 'account_changed']]) {
		const page = loadSignedIn({ user_delete_files: STALE, session: { success: true, csrf: 'NEW', user_id: user } });
		const answer = await page.window.fetch('/api.php?action=user_delete_files', { method: 'POST' });
		assert.equal(answer.status, status);
		assert.equal((await answer.json()).code, code);
		assert.equal(page.calls.length, 2, 'the change is not repeated');
	}
});

test('other refusals pass through untouched, body included', async () => {
	const { window, calls } = loadSignedIn({ x: { __status: 403, success: false, code: 'recent_auth_required' }, session: {} });
	const answer = await window.fetch('/api.php?action=x', { method: 'POST' });
	assert.equal((await answer.json()).code, 'recent_auth_required');
	assert.equal(calls.length, 1);
});
