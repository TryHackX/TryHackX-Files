'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function load(responses) {
	const calls = [];
	const answer = (method, action, body) => { calls.push(body === undefined ? [method, action] : [method, action, body]); return Promise.resolve(responses.shift()); };
	const page = createPage({
		globals: {
			t: key => key,
			FHUi: { addEyes() {} },
			setTimeout: fn => { fn(); return 1; },
			fetch: url => answer('fetch', url).then(body => ({ json: async () => body })),
			FHApi: { get: (action, params) => answer('get', action, params), poll: action => answer('poll', action), post: (action, body) => answer('post', action, body), postForm: action => answer('postForm', action) }
		}
	});
	page.run('util.js', 'reauth.js');
	return { window: page.window, document: page.document, calls, press: page.press };
}

const tick = () => new Promise(resolve => setImmediate(resolve));

test('ordinary answers pass straight through', async () => {
	const { window, document, calls } = load([{ success: true, n: 1 }]);
	const data = await window.FHApi.post('admin_group_save', { id: 1 });
	assert.deepEqual(JSON.parse(JSON.stringify(data)), { success: true, n: 1 });
	assert.equal(calls.length, 1);
	assert.equal(document.getElementById('reauthModal'), null);
});

test('recent_auth_required asks for the password, confirms it and retries once', async () => {
	const { window, document, calls } = load([
		{ success: false, code: 'recent_auth_required', error: 'again' },
		{ success: true },
		{ success: true, saved: 1 },
	]);
	const pending = window.FHApi.post('admin_update_user', { user_id: 5, role: 'admin' });
	await tick();

	const dialog = document.getElementById('reauthModal');
	assert.ok(dialog, 'the password dialog opens');
	assert.equal(dialog.classList.contains('show'), true);
	assert.equal(document.getElementById(dialog.getAttribute('aria-labelledby')).textContent, 'panel.reauth.title');
	assert.equal(document.getElementById(document.getElementById('reauthModalPassword').getAttribute('aria-describedby')).getAttribute('role'), 'alert');
	document.getElementById('reauthModalPassword').value = 'Secret1!';
	document.getElementById('reauthModalForm').dispatchEvent({ type: 'submit' });

	const data = await pending;
	assert.deepEqual(JSON.parse(JSON.stringify(data)), { success: true, saved: 1 });
	assert.deepEqual(JSON.parse(JSON.stringify(calls)), [
		['post', 'admin_update_user', { user_id: 5, role: 'admin' }],
		['post', 'user_reauth', { password: 'Secret1!' }],
		['post', 'admin_update_user', { user_id: 5, role: 'admin' }],
	]);
	assert.equal(document.getElementById('reauthModal'), null, 'the dialog is removed afterwards');
});

test('a wrong password keeps the dialog open with the server message', async () => {
	const { window, document } = load([
		{ success: false, code: 'recent_auth_required', error: 'again' },
		{ success: false, error: 'Wrong password' },
	]);
	window.FHApi.post('admin_premium_token', {});
	await tick();
	document.getElementById('reauthModalPassword').value = 'nope';
	document.getElementById('reauthModalForm').dispatchEvent({ type: 'submit' });
	await tick();
	await tick();

	assert.ok(document.getElementById('reauthModal'));
	assert.equal(document.getElementById('reauthModalMessage').textContent, 'Wrong password');
});

test('Escape on the prompt is the prompt\'s: it does not travel on to close the form underneath', async () => {
	const refusal = { success: false, code: 'recent_auth_required', error: 'again' };
	const { window, document, press } = load([refusal]);
	const pending = window.FHApi.post('admin_plan_save', {});
	await tick();
	const underneath = [];
	document.addEventListener('keydown', event => underneath.push(event.key));
	const event = press('Escape', document.getElementById('reauthModal'));
	assert.equal(event.defaultPrevented, true);
	assert.deepEqual(underneath, []);
	assert.equal((await pending).code, 'recent_auth_required');
});

test('a prompt closed from outside settles, and the next refusal asks again', async () => {
	const refusal = { success: false, code: 'recent_auth_required', error: 'again' };
	const { window, document, calls, press } = load([refusal, refusal]);
	const first = window.FHApi.post('admin_plan_save', { id: 1 });
	await tick();
	document.getElementById('reauthModal').dispatchEvent({ type: 'fh:modal-dismissed' });
	assert.equal((await first).code, 'recent_auth_required', 'the caller gets its refusal back');
	assert.equal(document.getElementById('reauthModal'), null, 'the prompt is gone');

	const second = window.FHApi.post('admin_plan_save', { id: 1 });
	await tick();
	const again = document.getElementById('reauthModal');
	assert.ok(again, 'a new prompt is shown instead of waiting on the old one forever');
	assert.equal(again.classList.contains('show'), true);
	press('Escape', again);
	assert.equal((await second).code, 'recent_auth_required');
	assert.equal(calls.length, 2, 'each Save went out once and nothing was retried');
});

test('the prompt is marked as a run-time node for the live language switch', async () => {
	const { window, document } = load([{ success: false, code: 'recent_auth_required' }]);
	window.FHApi.post('admin_plan_save', {});
	await tick();
	assert.equal(document.getElementById('reauthModal').getAttribute('data-fh-runtime'), '');
});

test('cancelling hands the original refusal back to the caller', async () => {
	const refusal = { success: false, code: 'recent_auth_required', error: 'again' };
	const { window, document, calls, press } = load([refusal]);
	const pending = window.FHApi.get('anything');
	await tick();
	press('Escape', document.getElementById('reauthModal'));

	const data = await pending;
	assert.equal(data.code, 'recent_auth_required');
	assert.equal(calls.length, 1, 'nothing is retried');
});

test('after "cancel" the background refreshes stop asking, a click asks again', async () => {
	const refusal = { success: false, code: 'recent_auth_required' };
	const { window, document, calls, press } = load([refusal, refusal, refusal, { success: true }, { success: true, rows: 1 }]);
	const first = window.FHApi.poll('admin_active_downloads');
	await tick();
	press('Escape', document.getElementById('reauthModal'));
	await first;

	assert.equal((await window.FHApi.poll('admin_active_downloads')).code, 'recent_auth_required');
	assert.equal(document.getElementById('reauthModal'), null, 'no second prompt on its own');

	const click = window.FHApi.get('admin_users');
	await tick();
	document.getElementById('reauthModalPassword').value = 'Secret1!';
	document.getElementById('reauthModalForm').dispatchEvent({ type: 'submit' });
	assert.equal((await click).rows, 1);
	assert.deepEqual(calls.map(call => call[1]), ['admin_active_downloads', 'admin_active_downloads', 'admin_users', 'user_reauth', 'admin_users']);
});

test('several refusals at once share one prompt', async () => {
	const refusal = { success: false, code: 'recent_auth_required' };
	const { window, document } = load([refusal, refusal, { success: true }, { success: true, n: 1 }, { success: true, n: 2 }]);
	const confirmed = window.FHReauth.confirm();
	const listed = window.FHApi.get('admin_users');
	const removed = window.FHApi.post('admin_delete_files', { ids: ['f1'] });
	await tick();
	await tick();
	assert.equal(document.body.children.length, 1);
	document.getElementById('reauthModalPassword').value = 'Secret1!';
	document.getElementById('reauthModalForm').dispatchEvent({ type: 'submit' });
	assert.equal(await confirmed, true);
	assert.equal((await listed).success, true);
	assert.equal((await removed).success, true);
});
