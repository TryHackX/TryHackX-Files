'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, dictionaryOf, flush } = require('./support/page');

const ENGLISH = dictionaryOf('en');
const PAGE = '<main id="page"><button id="start">Start</button><div id="inline"></div></main>';

function open({ provider = 'recaptcha_v2', enabled = true, api = {}, html = PAGE } = {}) {
	const page = createPage({ html, dictionary: ENGLISH, api });
	const meta = page.document.createElement('meta');
	meta.setAttribute('name', 'captcha');
	meta.setAttribute('content', JSON.stringify({ enabled, captcha_provider: provider, recaptcha_site_key: enabled ? 'KEY' : '', lifetime: 30 }));
	page.document.head.appendChild(meta);
	page.run('bootstrap.js', 'util.js', 'api.js', 'ui.js', 'captcha.js');
	page.sdkScripts = () => page.$$('head script').filter(script => script.src);
	page.widgets = [];
	page.sdk = {
		render: (element, options) => { page.widgets.push({ element, options, resets: 0 }); return page.widgets.length - 1; },
		getResponse: id => page.widgets[id].answer || '',
		reset: id => { page.widgets[id].resets += 1; page.widgets[id].answer = ''; }
	};
	page.arrive = async (name = 'grecaptcha') => { page.window[name] = page.sdk; page.window.__fhCaptchaOnLoad(); await flush(); };
	page.block = async () => { page.sdkScripts().at(-1).dispatchEvent({ type: 'error' }); await flush(); };
	page.solve = async (index, token = 'answer') => { page.widgets[index].options.callback(token); await flush(); };
	page.said = () => page.$('#captchaOverlay .captcha-note').textContent;
	return page;
}

test('nothing is fetched from the provider until a verification is shown', async () => {
	const page = open();
	assert.deepEqual({ ...page.window.FHCaptcha.settings }, { enabled: true, captcha_provider: 'recaptcha_v2', recaptcha_site_key: 'KEY', lifetime: 30 });
	assert.equal(page.sdkScripts().length, 0);
	const widget = page.window.FHCaptcha.mount('inline');
	assert.deepEqual(page.sdkScripts().map(script => script.src), ['https://www.google.com/recaptcha/api.js?onload=__fhCaptchaOnLoad&render=explicit']);
	assert.equal(page.$('#inline .captcha-note').textContent, ENGLISH['common.loading']);
	await page.arrive();
	assert.equal(page.$('#inline .captcha-note').textContent, '');
	assert.equal(page.widgets[0].options.sitekey, 'KEY');
	page.widgets[0].answer = 'solved';
	assert.equal(widget.getResponse(), 'solved');
	widget.reset();
	assert.equal(widget.getResponse(), '');
});

test('every provider gets its own script; the invisible one runs by itself', async () => {
	const turnstile = open({ provider: 'turnstile' });
	turnstile.window.FHCaptcha.mount('inline');
	assert.match(turnstile.sdkScripts()[0].src, /^https:\/\/challenges\.cloudflare\.com\/turnstile\//);
	await turnstile.arrive('turnstile');
	assert.equal(turnstile.widgets.length, 1);

	const invisible = open({ provider: 'recaptcha_v3' });
	const tokens = [];
	invisible.window.FHCaptcha.mount('inline', { callback: token => tokens.push(token) });
	assert.equal(invisible.sdkScripts()[0].src, 'https://www.google.com/recaptcha/api.js?render=KEY');
	invisible.window.grecaptcha = { ready: run => run(), execute: async () => 'v3-token' };
	invisible.sdkScripts()[0].dispatchEvent({ type: 'load' });
	await flush();
	assert.deepEqual(tokens, ['v3-token']);
	assert.equal(invisible.$('#inline .captcha-widget').style.display, 'none');
});

test('a blocked script is explained, and "try again" fetches it once more for everybody waiting', async () => {
	const page = open();
	page.window.FHCaptcha.mount('inline');
	const asked = page.window.FHCaptcha.ask();
	assert.equal(page.sdkScripts().length, 1);
	await page.block();
	const notes = [page.$('#inline .captcha-note'), page.$('#captchaOverlay .captcha-note')];
	for (const note of notes) {
		assert.match(note.textContent, /could not be loaded/);
		assert.equal(note.getAttribute('role'), 'alert');
	}
	const before = page.sdkScripts().length;
	notes.forEach(note => note.querySelector('button').click());
	assert.equal(page.sdkScripts().length, before + 1);
	assert.equal(notes[0].textContent, ENGLISH['common.loading']);
	await page.arrive();
	assert.equal(page.widgets.length, 2);
	page.$('#captchaOverlay .captcha-actions button').click();
	assert.equal(await asked, null);
});

test('a script that never answers counts as blocked after fifteen seconds, and still works if it comes later', async () => {
	const page = open();
	page.window.FHCaptcha.mount('inline');
	await page.timers.advance(14000);
	assert.equal(page.$('#inline .captcha-note').textContent, ENGLISH['common.loading']);
	await page.timers.advance(1000);
	assert.match(page.$('#inline .captcha-note').textContent, /could not be loaded/);
	page.window.grecaptcha = page.sdk;
	page.$('#inline .captcha-note button').click();
	assert.equal(page.widgets.length, 1);
});

test('the question covers the page, returns the proof and gives the focus back', async () => {
	const page = open({ api: { verify_captcha: { success: true, token: 'PROOF', files_limit: 5 } } });
	page.byId('start').focus();
	const asked = page.window.FHCaptcha.ask({ text: 'Prove it' });
	assert.equal(page.window.FHCaptcha.ask(), asked, 'one question at a time');
	assert.equal(page.byId('captchaOverlay').getAttribute('role'), 'dialog');
	assert.equal(page.$('#captchaOverlay p').textContent, 'Prove it');
	assert.equal(page.byId('page').inert, true);
	assert.equal(page.document.activeElement.textContent, 'Cancel');
	await page.arrive();
	await page.solve(0);
	assert.equal((await asked).token, 'PROOF');
	assert.deepEqual(page.sent('verify_captcha')[0].body, { captcha_response: 'answer' });
	assert.equal(page.byId('captchaOverlay'), null);
	assert.equal(page.byId('page').inert, false);
	assert.equal(page.document.activeElement.id, 'start');
});

test('a refused answer stays in the window with the reason; Escape gives up', async () => {
	const page = open({ api: { verify_captcha: [
		{ success: false }, { __status: 429, success: false, error: 'Try again in 79 s.', retry_after: 79 }, new TypeError('Failed to fetch')
	] } });
	const asked = page.window.FHCaptcha.ask();
	await page.arrive();
	const seen = [];
	for (let i = 0; i < 3; i += 1) {
		await page.solve(0);
		seen.push(page.said());
	}
	page.widgets[0].options['error-callback']();
	seen.push(page.said());
	assert.deepEqual(seen, [ENGLISH['captcha.failed'], 'Try again in 79 s.', 'Connection error', ENGLISH['captcha.failed']]);
	assert.equal(page.widgets[0].resets, 4);
	let elsewhere = 0;
	page.document.addEventListener('keydown', () => { elsewhere += 1; });
	page.press('Escape', page.document.body);
	assert.equal(await asked, null);
	assert.equal(elsewhere, 0, 'a dialog under it stays open');
});

test('a request that needs a proof is repeated with it, and dropped when the visitor gives up', async () => {
	const page = open({ api: { verify_captcha: { success: true, token: 'PROOF' } } });
	const proofs = [];
	const send = async proof => { proofs.push(proof); return proof ? { success: true } : { success: false, require_captcha: true }; };
	const result = page.window.FHCaptcha.withProof(send);
	await flush();
	await page.arrive();
	await page.solve(0);
	assert.deepEqual(await result, { success: true });
	assert.deepEqual(proofs, ['', 'PROOF']);

	const given = page.window.FHCaptcha.withProof(send);
	await flush();
	page.press('Escape', page.document.body);
	assert.equal(await given, null);
	assert.deepEqual(await page.window.FHCaptcha.withProof(async () => ({ success: false, error: 'x' })), { success: false, error: 'x' });
});

test('without a key the place says that nothing can be shown instead of staying empty', async () => {
	const page = open({ enabled: false });
	page.window.FHCaptcha.mount('inline');
	await flush();
	assert.match(page.$('#inline .captcha-note').textContent, /could not be loaded/);
	assert.equal(page.sdkScripts().length, 0);
});

test('the panel gate puts the answer into its form', async () => {
	const page = open({ html: '<form><input type="hidden" id="reauthCaptchaResponse"><div id="reauthCaptcha"></div></form>' });
	page.run('reauth-captcha.js');
	await page.arrive();
	await page.solve(0, 'token');
	assert.equal(page.byId('reauthCaptchaResponse').value, 'token');
	page.widgets[0].options['error-callback']();
	assert.equal(page.byId('reauthCaptchaResponse').value, '');
});
