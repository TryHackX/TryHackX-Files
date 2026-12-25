'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, templateHtml, dictionaryOf, flush } = require('./support/page');

const HTML = templateHtml('public/download.php');
const ENGLISH = dictionaryOf('en');
const PROOF_NEEDED = { success: false, require_captcha: true };

async function open({ api = {}, preview = 'image', href = 'https://files.example/download.php?id=f1', config = {} } = {}) {
	const page = createPage({ html: HTML, dictionary: ENGLISH, api, href });
	page.byId('downloadBootstrap').dataset.config = JSON.stringify(Object.assign({
		fileId: 'f1', homeUrl: '/', downloadUrl: '/api/download?token=', previewUrl: '/api.php?action=preview&id=f1',
		thumbnailUrl: '/api/thumb?id=f1', embedCodes: { direct: 'https://files.example/e?f1', bbcode: '[img]f1[/img]', html: '<img>', markdown: '![]' }
	}, config));
	page.$('.preview').insertAdjacentHTML('beforeend', `<div id="previewLocked"></div><div id="previewSlot" data-type="${preview}" data-mime="video/mp4"></div>`);
	page.document.body.insertAdjacentHTML('beforeend', '<meta name="captcha" content="{&quot;enabled&quot;:true,&quot;recaptcha_site_key&quot;:&quot;KEY&quot;}">');
	page.run('bootstrap.js', 'util.js', 'api.js', 'ui.js', 'captcha.js', 'download.js');
	await flush();
	page.proofs = [];
	const real = page.window.FHCaptcha;
	page.window.FHCaptcha = Object.assign({}, real, { withProof: async send => {
		const answer = await send('');
		if (!answer.require_captcha) return answer;
		const proof = page.proofs.shift();
		return proof ? send(proof) : null;
	} });
	page.click = async selector => { page.$(selector).click(); await flush(); };
	page.submit = async (id, times = 1) => { for (let i = 0; i < times; i += 1) page.byId(id).requestSubmit(); await flush(); };
	page.download = '[data-download-action="download"]';
	page.toasts = () => page.$$('.toast-item').map(item => item.textContent);
	page.shown = id => page.byId(id).classList.contains('show');
	return page;
}

test('opening the page asks nobody for anything, least of all the captcha provider', async () => {
	const page = await open();
	assert.equal(page.calls.length, 0);
	assert.equal(page.$$('script').filter(script => /google|cloudflare|hcaptcha/.test(script.src || '')).length, 0);
	assert.equal(page.byId('embBb').textContent, '[img]f1[/img]');
});

test('a double click gets one token and starts one download', async () => {
	const page = await open({ api: { get_download_token: { success: true, token: 'T1' }, info: { success: true, data: { downloads: 9 } } } });
	page.$(page.download).click();
	await page.click(page.download);
	assert.equal(page.sent('get_download_token').length, 1);
	assert.deepEqual(page.location.assigned, ['/api/download?token=T1']);
	await page.timers.advance(1500);
	assert.equal(page.byId('downloadCount').textContent, '9');
});

test('a refusal keeps the page and says why, in red', async () => {
	const page = await open({ api: { get_download_token: [{ success: false, error: 'Another download of yours is still running.' }, new TypeError('Failed to fetch')] } });
	await page.click(page.download);
	await page.click(page.download);
	assert.deepEqual(page.toasts(), ['Another download of yours is still running.', ENGLISH['download.link_conn_error']]);
	assert.ok(page.$$('.toast-item').every(item => item.getAttribute('role') === 'alert'));
	assert.deepEqual(page.location.assigned, []);
});

test('a wrong password is forgotten: the next click asks again without spending a try', async () => {
	const page = await open({ api: { get_download_token: [{ success: false, require_password: true }, { success: false, require_password: true, wrong_password: true }, { success: false, require_password: true }, { success: true, token: 'T1' }] } });
	await page.click(page.download);
	assert.ok(page.shown('pwPromptOverlay'));
	assert.equal(page.byId('pwPromptError').style.display, 'none');
	page.byId('pwPromptInput').value = 'typo';
	await page.submit('pwPromptForm');
	assert.equal(page.byId('pwPromptError').style.display, 'block');
	page.press('Escape', page.document.body);
	assert.ok(!page.shown('pwPromptOverlay'));

	await page.click(page.download);
	assert.equal(page.sent('get_download_token')[2].body.pw, undefined);
	assert.equal(page.byId('pwPromptError').style.display, 'none');
	page.byId('pwPromptInput').value = 'right';
	await page.submit('pwPromptForm');
	assert.equal(page.sent('get_download_token')[3].body.pw, 'right');
	assert.deepEqual(page.location.assigned, ['/api/download?token=T1']);
});

test('a verification keeps the typed password, and giving it up keeps the page as it was', async () => {
	const page = await open({ api: { get_download_token: [{ success: false, require_password: true }, PROOF_NEEDED, { success: true, token: 'T1' }, PROOF_NEEDED] } });
	page.proofs.push('PROOF');
	await page.click(page.download);
	page.byId('pwPromptInput').value = 'right';
	await page.submit('pwPromptForm');
	assert.deepEqual(page.sent('get_download_token').at(-1).body, { id: 'f1', captcha_proof: 'PROOF', pw: 'right' });
	assert.equal(page.location.assigned.length, 1);
	await page.click(page.download);
	assert.equal(page.location.assigned.length, 1);
	assert.deepEqual(page.toasts(), []);
});

test('Enter in the delete field works like its button, once', async () => {
	const page = await open({ api: { delete: [{ success: false, error: 'Wrong delete token' }, PROOF_NEEDED, { success: true }] } });
	await page.submit('deleteForm');
	assert.equal(page.byId('deleteResult').textContent, ENGLISH['download.del_need_token']);
	assert.equal(page.sent('delete').length, 0);

	page.byId('deleteToken').value = ' secret ';
	await page.submit('deleteForm', 2);
	assert.equal(page.sent('delete').length, 1);
	assert.deepEqual(page.sent('delete')[0].body.list, [['id', 'f1'], ['token', 'secret']]);
	assert.equal(page.byId('deleteResult').textContent, 'Wrong delete token');
	assert.ok(page.byId('deleteResult').classList.contains('error'));

	page.proofs.push('PROOF');
	await page.submit('deleteForm');
	assert.equal(page.sent('delete')[2].body.get('captcha_proof'), 'PROOF');
	assert.ok(page.byId('deleteResult').classList.contains('success'));
	await page.timers.advance(2000);
	assert.deepEqual(page.location.assigned, ['/']);
});

test('copying twice leaves the button as it was', async () => {
	const page = await open();
	const button = page.$('[data-embed-key="bbcode"]');
	button.textContent = 'Copy';
	button.click();
	button.click();
	await flush();
	await page.click('[data-download-action="copy-link"]');
	assert.equal(button.textContent, 'Copy');
	assert.deepEqual(page.window.navigator.clipboard.written, ['[img]f1[/img]', '[img]f1[/img]', 'https://files.example/download.php?id=f1']);
	assert.deepEqual(page.toasts(), ['Copied', 'Copied', 'Copied']);
	page.window.navigator.clipboard.writeText = () => Promise.reject(new Error('no'));
	await page.click('[data-embed-key="bbcode"]');
	assert.equal(page.$$('.toast-item.error').length, 1);
});

test('a report is sent with what the form holds; a verification comes only when the server wants one', async () => {
	const page = await open({ api: { report_file: [PROOF_NEEDED, { success: true }, { success: false, error: 'Bad address', error_kind: 'validation' }] } });
	await page.click('[data-download-action="open-report"]');
	assert.ok(page.shown('reportModal'));
	assert.equal(page.calls.length, 0);
	assert.equal(page.byId('reportLink').value, 'https://files.example/download.php?id=f1');
	page.byId('reportName').value = 'Jan';
	page.proofs.push('PROOF');
	await page.submit('reportForm');
	const [first, second] = page.sent('report_file').map(call => call.body);
	assert.equal(first.captcha_proof, '');
	assert.deepEqual([second.captcha_proof, second.name, second.file_id], ['PROOF', 'Jan', 'f1']);
	assert.equal(page.byId('reportMessage').textContent, ENGLISH['report.sent']);
	await page.timers.advance(3000);
	assert.ok(!page.shown('reportModal'));

	await page.click('[data-download-action="open-report"]');
	await page.submit('reportForm');
	assert.equal(page.byId('reportMessage').className, 'report-message warning');
});

test('a film that breaks off goes on from the same place, and gives up with a reason', async () => {
	let status = 206;
	const page = await open({ preview: 'video', api: { preview_auth: { success: true }, preview: () => ({ status, text: async () => '' }) } });
	page.$('.preview').insertAdjacentHTML('beforeend', '<button id="unlock" data-download-action="unlock-preview"></button>');
	page.byId('unlock').click();
	page.byId('pwPromptInput').value = 'secret';
	page.byId('pwPromptForm').requestSubmit();
	await flush();
	const film = page.$('#previewSlot video');
	Object.assign(film, { paused: false, currentTime: 0, loads: 0, plays: 0 });
	film.load = () => { film.loads += 1; film.paused = true; film.currentTime = 0; film.dispatchEvent({ type: 'timeupdate' }); };
	film.play = () => { film.plays += 1; film.paused = false; };
	const breaks = async () => { film.dispatchEvent({ type: 'error' }); await flush(); await page.timers.advance(3000); };
	const note = () => page.$('.preview .preview-withheld');

	film.currentTime = 42;
	film.dispatchEvent({ type: 'timeupdate' });
	status = 429;
	await breaks();
	assert.equal(film.loads, 1);
	film.dispatchEvent({ type: 'loadedmetadata' });
	assert.deepEqual([film.currentTime, film.plays], [42, 1]);

	for (let step = 0; step < 5; step += 1) await breaks();
	assert.equal(film.loads, 5);
	assert.match(note().textContent, new RegExp(ENGLISH['download.player_busy'].slice(0, 30)));
	note().querySelector('button').click();
	assert.deepEqual([film.loads, note()], [6, null]);
	film.dispatchEvent({ type: 'loadedmetadata' });
	assert.equal(film.currentTime, 42);
});

test('a long film renews the permit of its password while it plays', async () => {
	const page = await open({ preview: 'video', api: { preview_auth: { success: true }, preview: { status: 403, text: async () => '' } } });
	page.$('.preview').insertAdjacentHTML('beforeend', '<button id="unlock" data-download-action="unlock-preview"></button>');
	await page.click('#unlock');
	page.byId('pwPromptInput').value = 'secret';
	await page.submit('pwPromptForm');
	const film = page.$('#previewSlot video');
	const plays = async minutes => { await page.timers.advance(minutes * 60000); film.dispatchEvent({ type: 'timeupdate' }); await flush(); };
	const asked = [];
	for (const minutes of [0, 19, 2, 1, 21]) {
		await plays(minutes);
		asked.push(page.sent('preview').length);
	}
	assert.deepEqual(asked, [0, 0, 1, 1, 2]);
	assert.equal(page.$('.preview .preview-withheld'), null, 'a refusal does not stop a film that plays');
});

test('a film the browser cannot play is not tried for ever, and a lost permit is named', async () => {
	for (const [status, text, loads] of [[206, 'download.player_failed', 1], [403, 'download.preview_withheld', 0], [404, 'download.err_gone', 0]]) {
		const page = await open({ preview: 'audio', api: { preview_auth: { success: true }, preview: { status, text: async () => '' } } });
		page.$('.preview').insertAdjacentHTML('beforeend', '<button id="unlock" data-download-action="unlock-preview"></button>');
		page.byId('unlock').click();
		page.byId('pwPromptInput').value = 'secret';
		page.byId('pwPromptForm').requestSubmit();
		await flush();
		const player = page.$('#previewSlot audio');
		Object.assign(player, { paused: true, currentTime: 0, loads: 0, load() { this.loads += 1; } });
		for (let step = 0; step < 3; step += 1) {
			player.dispatchEvent({ type: 'error' });
			await flush();
			await page.timers.advance(3000);
		}
		assert.equal(player.loads, loads, String(status));
		assert.ok(page.$('.preview .preview-withheld').textContent.startsWith(ENGLISH[text]), text);
	}
});

test('a locked preview opens with its password, or says that it is withheld', async () => {
	const page = await open({ api: { preview_auth: [{ success: false, require_password: true }, { success: true }, { success: true, preview: false }] } });
	page.$('.preview').insertAdjacentHTML('beforeend', '<button id="unlock" data-download-action="unlock-preview"></button>');
	await page.click('#unlock');
	page.byId('pwPromptInput').value = 'typo';
	await page.submit('pwPromptForm');
	assert.equal(page.byId('pwPromptError').style.display, 'block');
	page.byId('pwPromptInput').value = 'right';
	await page.submit('pwPromptForm');
	assert.match(page.$('#previewSlot img').src, /action=preview&id=f1&t=\d+$/);
	assert.equal(page.byId('previewLocked').hidden, true);
	assert.ok(!page.shown('pwPromptOverlay'));
	await page.click('#unlock');
	await page.submit('pwPromptForm');
	assert.equal(page.byId('previewSlot').textContent, ENGLISH['download.preview_withheld']);
	assert.deepEqual(page.sent('preview_auth').slice(0, 2).map(call => [call.body.id, call.body.pw]), [['f1', 'typo'], ['f1', 'right']]);
	assert.equal(page.sent('get_download_token').length, 0);
});

test('the reason carried in the address is dropped from it once the page has shown it', async () => {
	const page = await open({ href: 'https://files.example/download.php?id=f1&refused=parallel' });
	assert.deepEqual(page.window.history.entries, ['/download.php?id=f1']);
});

const answerOf = (bytes, status = 206) => ({ ok: status < 400, status, headers: { get: () => null }, arrayBuffer: async () => Uint8Array.from(bytes).buffer, text: async () => '' });
const bytesOf = text => [...Buffer.from(text, 'utf8')];

async function openText(bytes, { size = bytes.length, status = 206, language = 'pl' } = {}) {
	const page = await open({ preview: 'text', api: { preview: () => answerOf(bytes, status), preview_auth: { success: true } }, config: { size, textBytes: 64 } });
	page.document.documentElement.lang = language;
	page.$('.preview').insertAdjacentHTML('beforeend', '<button id="unlock" data-download-action="unlock-preview"></button>');
	await page.click('#unlock');
	await page.submit('pwPromptForm');
	await flush();
	page.text = () => page.$('.preview-text')?.textContent;
	return page;
}

test('the beginning of a text file is shown as text, never as markup, and only that much is asked for', async () => {
	const page = await openText(bytesOf('# Hi <img src=x onerror=evil()>\n<script>evil()</script>'), { size: 5000 });
	assert.equal(page.text(), '# Hi <img src=x onerror=evil()>\n<script>evil()</script>');
	assert.equal(page.$('.preview-text').children.length, 0);
	assert.equal(page.sent('preview')[0].headers.get('Range'), 'bytes=0-63');
	assert.match(page.$('.preview-text-bar').textContent, /64 B/);
	assert.equal(page.$('.preview-text').tabIndex, 0, 'a box that scrolls is reached with the keyboard');
});

test('older encodings are recognised, a letter cut in half at the end is not a reason to doubt UTF-8', async () => {
	assert.equal((await openText([0xbf, 0xf3, 0xb3, 0xe6])).text(), 'żółć', 'Windows-1250');
	assert.equal((await openText([0xc4, 0xe3, 0xba, 0xc3], { language: 'zh' })).text(), '你好', 'GB 18030');
	assert.equal((await openText([0xff, 0xfe, 0x7c, 0x01])).text(), 'ż', 'UTF-16');
	assert.equal((await openText([...bytesOf('żó'), 0xc5], { size: 900 })).text(), 'żó');
});

test('a file that is no text, an empty one and a refusal say so instead of showing rubbish', async () => {
	const said = async (...parts) => (await openText(...parts)).$('#previewSlot').textContent;
	assert.equal(await said([80, 75, 3, 0, 4]), ENGLISH['download.preview_unavailable']);
	assert.equal(await said([], { size: 0 }), ENGLISH['download.text_empty']);
	assert.equal(await said([], { size: 9, status: 403 }), ENGLISH['download.preview_withheld']);
	assert.equal(await said([], { size: 9, status: 503 }), ENGLISH['download.player_busy']);
});
