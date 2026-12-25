'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function filePage(api) {
	const page = createPage({
		html: `<div id="downloadBootstrap"></div><h1 id="fileName">Protected file</h1><input id="reportTitle" value="Protected file"><b id="downloadCount">0</b>
			<button id="get" data-download-action="download">get</button><button id="close" data-download-action="close-password">x</button>
			<div id="pwPromptOverlay" class="captcha-modal"><p id="pwPromptError"></p><form id="pwPromptForm"><input id="pwPromptInput"></form></div>`,
		href: 'https://files.example/download.php?id=abc',
		globals: { t: key => key },
		api: Object.assign({ info: { success: true, data: { downloads: 1 } } }, api)
	});
	page.document.title = 'Protected file - Files';
	page.byId('downloadBootstrap').dataset.config = JSON.stringify({ fileId: 'abc', downloadUrl: '/api/download?token=' });
	page.window.FHCaptcha = { withProof: async send => {
		const answer = await send('');
		return answer.require_captcha ? send('PROOF') : answer;
	} };
	page.run('util.js', 'api.js');
	page.window.FHUi = { toast() {}, singleFlight: (_key, task) => Promise.resolve(task()) };
	page.run('download.js');
	const act = async id => { page.byId(id).dispatchEvent({ type: 'click', bubbles: true }); await page.flush(); };
	const answer = async password => {
		page.byId('pwPromptInput').value = password;
		page.byId('pwPromptForm').dispatchEvent({ type: 'submit', bubbles: true });
		await page.flush();
	};
	return Object.assign(page, { act, answer, sentPasswords: () => page.sent('get_download_token').map(call => call.body.pw) });
}

const guard = right => call => {
	if (!call.body.pw) return { success: false, require_password: true };
	return call.body.pw === right ? { success: true, token: 'T', name: 'Contract.pdf' } : { success: false, require_password: true, wrong_password: true };
};

test('a refused password is forgotten, so the next click neither sends it again nor opens on an error', async () => {
	const page = filePage({ get_download_token: guard('right') });
	const error = () => page.byId('pwPromptError').style.display;
	await page.act('get');
	assert.equal(error(), 'none');
	await page.answer('wrong');
	assert.equal(error(), 'block');
	await page.act('close');
	await page.act('get');
	assert.deepEqual(page.sentPasswords(), [undefined, 'wrong', undefined]);
	assert.equal(error(), 'none');
	await page.answer('right');
	assert.equal(page.location.assigned.length, 1);
	assert.equal(page.byId('fileName').textContent, 'Contract.pdf', 'the name appears with the right password');
	assert.equal(page.document.title, 'Contract.pdf - Files');
	assert.equal(page.byId('reportTitle').value, 'Contract.pdf');
});

test('after the captcha the same, still unchecked password goes out without typing it twice', async () => {
	const page = filePage({
		get_download_token: call => (call.body.pw && !call.body.captcha_proof ? { success: false, require_captcha: true } : guard('right')(call))
	});
	await page.act('get');
	await page.answer('right');
	assert.deepEqual(page.sentPasswords(), [undefined, 'right', 'right']);
	assert.equal(page.location.assigned.length, 1);
});
