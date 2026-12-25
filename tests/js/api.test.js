'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function load(api = {}) {
	const page = createPage({ api, href: 'https://files.example/download.php?id=abc' });
	page.document.head.insertAdjacentHTML('beforeend', '<meta name="csrf-token" content="TOKEN"><meta name="api-base" content="https://files.example/files/api.php">');
	page.run('bootstrap.js', 'api.js');
	return page;
}

test('a write is a POST with the token to the right address, a read is a GET without it', async () => {
	const { window, calls } = load({ report_file: { success: true, n: 1 }, info: { success: true } });
	const answer = await window.FHApi.post('report_file', { id: 'a b', deep: { x: 1 } });
	assert.deepEqual(JSON.parse(JSON.stringify(answer)), { success: true, n: 1 });
	assert.equal(calls[0].method, 'POST');
	assert.equal(calls[0].url, 'https://files.example/files/api.php?action=report_file');
	assert.equal(calls[0].headers.get('X-CSRF-Token'), 'TOKEN');
	assert.equal(calls[0].headers.get('Content-Type'), 'application/json');
	assert.deepEqual(calls[0].body, { id: 'a b', deep: { x: 1 } });

	await window.FHApi.get('info', { id: 'ą&b', skipped: null, missing: undefined, zero: 0 });
	assert.equal(calls[1].method, 'GET');
	assert.equal(calls[1].url, 'https://files.example/files/api.php?action=info&id=%C4%85%26b&zero=0');
	assert.equal(calls[1].headers.get('X-CSRF-Token'), null);
	assert.equal(calls[1].init.cache, 'no-store');
});

test('a form is sent as it is, so the browser sets its own boundary', async () => {
	const { window, calls } = load({ delete: { success: true } });
	const form = new window.FormData();
	form.append('token', 'x');
	await window.FHApi.postForm('delete', form);
	assert.equal(calls[0].method, 'POST');
	assert.equal(calls[0].body, form);
	assert.equal(calls[0].headers.get('Content-Type'), null);
	assert.equal(calls[0].headers.get('X-CSRF-Token'), 'TOKEN');
});

test('a refusal is an answer; a page that is not JSON is an error; an empty body is an empty answer', async () => {
	const { window } = load({
		refused: { __status: 429, success: false, error: 'slow down' }, broken: { __status: 502, __body: '<html>Bad Gateway</html>' }, empty: { __status: 200, __body: '' }
	});
	assert.equal((await window.FHApi.get('refused')).error, 'slow down');
	await assert.rejects(window.FHApi.get('broken'), /HTTP 502/);
	assert.deepEqual(JSON.parse(JSON.stringify(await window.FHApi.get('empty'))), {});
});

test('a checkout leaves the page through a form with the token and a fresh idempotency key', () => {
	const { window, $ } = load();
	window.FHApi.navigatePost('checkout', { plan: 7 });
	const form = $('form');
	assert.equal(form.submitted, true);
	assert.equal(form.method, 'POST');
	assert.equal(form.action, 'https://files.example/files/api.php?action=checkout&plan=7');
	const field = name => form.querySelector(`input[name="${name}"]`).value;
	assert.equal(field('_csrf'), 'TOKEN');
	assert.match(field('_idempotency_key'), /^[0-9a-f-]{32,36}$/);
});
