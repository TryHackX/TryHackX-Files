'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, templateHtml, dictionaryOf, flush } = require('./support/page');

const MB = 1024 * 1024;
const HTML = templateHtml('public/drop.php');
const ENGLISH = dictionaryOf('en');
const CONFIG = { id: 'box1', bytes: 100 * MB, files: 5, uploadUrl: '/api/upload', partSize: 16 * MB, maxSize: 80 * MB, parallel: 3, batchFiles: 500, folders: true, blockedExtensions: ['exe'] };

async function openDrop({ locked = false, api = {}, config = {}, seedLocal = {} } = {}) {
	const page = createPage({ html: HTML, dictionary: ENGLISH, seedLocal, api: Object.assign({
		drop_session: { success: true, token: 'BOX', max_size: 80 * MB, valid: true, files_limit: 0, files_uploaded: 0 },
		token_info: { success: true, valid: true }, upload_status: { success: true, status: 'running' }, delete: { success: true }
	}, api) });
	if (locked) page.byId('dropZone').remove(); else page.byId('dropPwForm').remove();
	page.document.head.insertAdjacentHTML('beforeend', '<meta name="session-user" content="7"><meta name="api-base" content="/api.php">');
	page.byId('dropBootstrap').dataset.config = JSON.stringify(locked ? { id: 'box1' } : Object.assign({}, CONFIG, config));
	page.run('bootstrap.js', 'util.js', 'api.js', 'ui.js', 'file-icons.js');
	page.proofs = [];
	page.window.FHCaptcha = {
		settings: { enabled: true, lifetime: 120 },
		withProof: async send => {
			const answer = await send('');
			return answer.require_captcha ? (page.proofs.length ? send(page.proofs.shift()) : null) : answer;
		}
	};
	page.reloads = 0;
	page.location.reload = () => { page.reloads += 1; };
	page.run('upload-options.js', 'upload-sources.js', 'upload-session.js', 'upload-parts.js', 'uploader.js', 'drop.js');
	await flush();
	page.pick = async (...files) => {
		page.byId('fileInput').files = files.map((file, index) => Object.assign({ name: 'f' + index, size: MB, lastModified: index, slice: () => 'part' }, file));
		page.byId('fileInput').dispatchEvent({ type: 'change' });
		await flush();
	};
	page.row = index => {
		const row = page.$$('#fileList .file-item:not(.removing)')[index];
		return row && [row.querySelector('.file-status-main').textContent, row.querySelector('.file-status-sub').textContent];
	};
	page.left = () => [page.byId('dropBytes').textContent, page.byId('dropFiles').textContent];
	return page;
}

test('files go with the session of the box, and the page counts what is left', async () => {
	const page = await openDrop();
	await page.pick({ name: 'a.jpg' }, { name: 'b.jpg' });
	assert.deepEqual(page.sent('drop_session').map(call => call.body), [{ box: 'box1' }]);
	assert.equal(page.sent('verify_captcha').length, 0);
	assert.deepEqual(page.requests.map(request => request.headers['X-Upload-Token']), ['BOX', 'BOX']);
	await page.requests[0].finish(200, 'one:secret');
	await page.requests[1].finish(200, 'two:secret');
	assert.deepEqual(page.left(), ['98 MiB', '3']);
	assert.equal(page.byId('dropThanks').textContent, ENGLISH['drop.thanks'].replace(':n', '2'));
	assert.equal(page.window.sessionStorage.getItem('dropSession:box1'), 'BOX');
	assert.equal(page.window.sessionStorage.getItem('uploadToken'), null, 'the home page keeps its own session');
	assert.ok(!page.byId('fileList').textContent.includes('/f/'), 'no link of the file is shown');
});

test('a file sent by mistake can be taken back', async () => {
	const page = await openDrop();
	await page.pick({ name: 'a.jpg' });
	await page.requests[0].finish(200, 'one:secret');
	const remove = page.$('#fileList .remove');
	remove.click();
	remove.click();
	await flush();
	const [call] = page.sent('delete');
	assert.deepEqual([call.body.get('id'), call.body.get('token')], ['one', 'secret']);
	assert.deepEqual(page.left(), ['100 MiB', '5']);
	assert.equal(page.byId('dropThanks').classList.contains('show'), false);
});

test('a full or closed box says so', async () => {
	const page = await openDrop();
	await page.pick({ name: 'a.jpg' }, { name: 'b.jpg' }, { name: 'c.jpg' });
	const refuse = (index, status, detail) => page.requests[index].finish(status, JSON.stringify({ detail, code: 'drop_box' }));
	await refuse(0, 507, 'This drop box has no room for this file');
	await refuse(1, 507, 'This drop box takes no more files');
	await refuse(2, 403, 'This drop box is closed');
	assert.deepEqual([0, 1, 2].map(index => page.row(index)[1]), [ENGLISH['up.box_full'], ENGLISH['up.box_files'], ENGLISH['up.box_closed']]);

	const closed = await openDrop({ api: { drop_session: { success: false, code: 'drop_box', error: 'Closed since yesterday' } } });
	await closed.pick({ name: 'a.jpg' });
	assert.equal(closed.requests.length, 0);
	assert.equal(closed.row(0)[1], 'Closed since yesterday');
});

test('the check that a person is there comes before the session; closing it leaves the file to try again', async () => {
	const needed = call => (call.body.captcha_proof === 'solved' ? { success: true, token: 'BOX' } : { success: false, require_captcha: true });
	const page = await openDrop({ api: { drop_session: needed } });
	await page.pick({ name: 'a.jpg' });
	assert.equal(page.row(0)[0], ENGLISH['up.verify_needed']);
	page.proofs.push('solved');
	page.$('#fileList .retry').click();
	await flush();
	assert.equal(page.requests.length, 1);
});

test('an upload begun on another page is not continued into the box', async () => {
	const film = { name: 'film.mkv', size: 60 * MB, lastModified: 7 };
	const key = 'k'.repeat(64);
	const elsewhere = { unfinishedUploads: JSON.stringify({ [`7|${film.size}|7|film.mkv`]: { key, until: Date.now() + 1e7 } }) };
	const page = await openDrop({ seedLocal: elsewhere });
	await page.pick(film);
	assert.equal(page.requests[0].url, '/api/upload/start');
	assert.equal(page.requests[0].headers['X-Upload-Token'], 'BOX');
});

test('the password opens the page, a wrong one is explained', async () => {
	const answers = [{ success: false, error: 'Wrong password' }, { success: true }];
	const page = await openDrop({ locked: true, api: { drop_unlock: () => answers.shift() } });
	page.type('dropPwInput', 'first try');
	page.byId('dropPwForm').requestSubmit();
	await flush();
	assert.equal(page.byId('dropPwError').textContent, 'Wrong password');
	assert.equal(page.reloads, 0);
	page.type('dropPwInput', 'second try');
	page.byId('dropPwForm').requestSubmit();
	await flush();
	assert.deepEqual(page.sent('drop_unlock').map(call => call.body), [{ box: 'box1', password: 'first try' }, { box: 'box1', password: 'second try' }]);
	assert.equal(page.reloads, 1);
});
