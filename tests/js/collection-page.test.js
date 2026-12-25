'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, templateHtml, dictionaryOf, flush } = require('./support/page');

const HTML = templateHtml('public/collection.php');
const ENGLISH = dictionaryOf('en');

async function open(api = {}, href = 'https://files.example/collection.php?id=c1') {
	const page = createPage({ html: HTML, dictionary: ENGLISH, api, href });
	page.byId('collectionBootstrap').dataset.config = JSON.stringify({ collectionId: 'c1', zipUrl: '/api/collection?id=c1' });
	page.run('bootstrap.js', 'util.js', 'api.js', 'ui.js');
	page.proofs = [];
	page.window.FHCaptcha = { withProof: async send => {
		const answer = await send('');
		if (!answer.require_captcha) return answer;
		const proof = page.proofs.shift();
		return proof ? send(proof) : null;
	} };
	page.run('file-passwords.js', 'collection.js');
	await flush();
	page.button = page.$$('[data-collection-download]').find(link => !link.closest('[hidden]'));
	page.click = async target => { target.click(); await flush(); };
	page.toasts = () => page.$$('.toast-item').map(item => item.textContent);
	page.unlock = async password => { page.byId('collPwInput').value = password; page.byId('collPwForm').requestSubmit(); await flush(); };
	return page;
}

test('a double click asks for one token and starts one download', async () => {
	const page = await open({ collection_zip_token: { success: true, token: 'T1' } });
	page.button.click();
	await page.click(page.button);
	assert.equal(page.sent('collection_zip_token').length, 1);
	assert.deepEqual(page.location.assigned, ['https://files.example/api/collection?id=c1&dt=T1']);
	await page.timers.advance(1500);
	await page.click(page.button);
	assert.equal(page.location.assigned.length, 1, 'still starting');
	await page.timers.advance(1000);
	await page.click(page.button);
	assert.equal(page.location.assigned.length, 2);
});

test('a refusal shows the sentence of the server, a broken connection never a technical text', async () => {
	const page = await open({ collection_zip_token: [
		{ success: false, error: 'This collection has reached its limit' }, new TypeError('Failed to fetch'),
		{ __status: 502, __body: '<html>Bad Gateway</html>', __headers: { 'content-type': 'text/html' } }, { success: false }
	] });
	for (let i = 0; i < 4; i += 1) await page.click(page.button);
	assert.deepEqual(page.toasts(), ['This collection has reached its limit', 'Connection error', 'Connection error', 'Connection error']);
	assert.ok(page.$$('.toast-item').every(item => item.classList.contains('error')));
	assert.deepEqual(page.location.assigned, []);
});

test('the right password shows the page again, now with its files; a wrong one says why', async () => {
	const page = await open({ verify_collection_password: [{ success: false, error: 'Wrong password' }, new TypeError('Failed to fetch'), { success: true }] });
	await page.unlock('bad');
	assert.equal(page.byId('collPwError').textContent, 'Wrong password');
	assert.equal(page.byId('collPwBtn').disabled, false);
	await page.unlock('good');
	assert.equal(page.byId('collPwError').textContent, 'Connection error');
	assert.equal(page.location.reloads, 0);
	await page.unlock('good');
	assert.equal(page.location.reloads, 1);
	assert.deepEqual(page.sent('verify_collection_password').map(call => [Boolean(call.body.id), call.body.password]), [[true, 'bad'], [true, 'good'], [true, 'good']]);
});

test('the ZIP of an unlocked collection carries the proof the server gave with its token', async () => {
	const page = await open({ collection_zip_token: { success: true, token: 'T1', unlock: '99.abc' } });
	await page.click(page.button);
	assert.equal(page.location.assigned[0], 'https://files.example/api/collection?id=c1&dt=T1&t=99.abc');
});

test('an unlock that ran out brings the password form back instead of a raw error', async () => {
	const page = await open({ collection_zip_token: { success: false, require_password: true } });
	await page.click(page.button);
	assert.deepEqual(page.location.assigned, ['https://files.example/collection.php?id=c1&refused=locked']);
});

test('a verification before the download: solved it goes on, given up nothing happens', async () => {
	const page = await open({ collection_zip_token: [{ success: false, require_captcha: true }, { success: true, token: 'T1' }, { success: false, require_captcha: true }] });
	page.proofs.push('PROOF');
	await page.click(page.button);
	assert.equal(page.sent('collection_zip_token')[1].body.captcha_proof, 'PROOF');
	assert.equal(page.location.assigned.length, 1);
	await page.timers.advance(3000);
	await page.click(page.button);
	assert.equal(page.location.assigned.length, 1);
	assert.deepEqual(page.toasts(), []);
});

test('files with their own passwords: names as text, one request, the skipped ones are counted', async () => {
	const page = await open({ collection_zip_token: [
		{ success: false, require_member_passwords: true, protected: [{ id: 'f1', name: '<img src=x>' }, { id: 'f2', name: 'b.txt' }] },
		{ success: true, token: 'T1', member_token: 'M1', skipped: ['f2'] }
	] });
	await page.click(page.button);
	const modal = page.byId('collMembersModal');
	assert.ok(modal.classList.contains('show'));
	assert.equal(page.$$('#collMemberPasswordList img').length, 0);
	page.$$('#collMemberPasswordList input')[1].value = 'secret';
	page.byId('collMembersForm').requestSubmit();
	page.byId('collMembersForm').requestSubmit();
	await flush();
	assert.equal(page.sent('collection_zip_token').length, 2);
	assert.deepEqual(page.sent('collection_zip_token')[1].body, { id: 'c1', passwords: { f1: 'secret' }, confirm_member_passwords: true });
	assert.ok(!modal.classList.contains('show'));
	assert.equal(page.location.assigned[0], 'https://files.example/api/collection?id=c1&dt=T1&m=M1');
	assert.deepEqual(page.toasts(), ['Files left out, locked or not available: 1.']);
});

test('the window with file passwords keeps the focus inside and closes with Escape or a click beside it', async () => {
	const page = await open({ collection_zip_token: { success: false, require_member_passwords: true, protected: [{ id: 'f1', name: 'a' }] } });
	const modal = page.byId('collMembersModal');
	const show = async () => {
		page.button.focus();
		await page.click(page.button);
		await page.timers.advance(100);
		assert.ok(modal.classList.contains('show'));
	};
	await show();
	const close = page.$('#collMembersModal .modal-close');
	close.focus();
	page.press('Tab', close, { shiftKey: true });
	assert.equal(page.document.activeElement.type, 'submit');
	page.press('Tab', page.document.activeElement);
	assert.equal(page.document.activeElement, close);
	page.press('Escape', close);
	assert.ok(!modal.classList.contains('show'));
	assert.equal(page.document.activeElement, page.button);
	await show();
	modal.dispatchEvent({ type: 'mousedown' });
	modal.dispatchEvent({ type: 'mouseup' });
	assert.ok(!modal.classList.contains('show'));
});

test('the reason carried in the address is dropped from it once the page has shown it', async () => {
	const page = await open({}, 'https://files.example/collection.php?id=c1&refused=busy');
	assert.deepEqual(page.window.history.entries, ['/collection.php?id=c1']);
	assert.deepEqual((await open()).window.history.entries, []);
});
