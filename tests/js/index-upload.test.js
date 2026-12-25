'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, dictionaryOf, readFile, flush } = require('./support/page');
const { open, ENGLISH, HTML } = require('./support/upload-page');

const MB = 1024 * 1024;
const REFUSED = '{"detail":"Invalid or missing upload token. Please verify reCAPTCHA."}';
const SESSION_FULL = '{"detail":"Upload session file limit reached"}';

const names = count => Array.from({ length: count }, (_, index) => `photo ${index + 1}.jpg`);

test('opening the page asks the server for nothing; the first file gets a session and carries it', async () => {
	const page = await open();
	assert.equal(page.calls.length, 0);

	await page.pick('a.txt');
	assert.deepEqual(page.calls.map(call => call.action), ['verify_captcha']);
	assert.equal(page.requests.length, 1);
	assert.equal(page.requests[0].headers['X-Upload-Token'], 'T1');
	assert.equal(page.requests[0].headers['X-Filename'], 'a.txt');
	assert.ok(page.requests[0].sent);
});

test('forty photos: forty rows, three at a time, every one sent, with as many sessions as it takes', async () => {
	const page = await open({ limit: 15 });
	await page.pick(...names(40));
	assert.equal(page.rows().length, 40);
	assert.equal(page.byId('queueText').textContent, 'Uploaded 0 of 40');
	assert.ok(page.byId('fileList').classList.contains('is-long'));
	let most = 0;
	for (let sent = 0; page.live().length; sent += 1) {
		most = Math.max(most, page.live().length);
		await page.live()[0].finish(200, `id${sent}:token${sent}`);
	}
	assert.equal(most, 3);
	assert.equal(page.requests.length, 40);
	assert.equal(page.cards().length, 40);
	assert.deepEqual(page.rows().map((_, index) => page.row(index).main).filter(text => text !== 'Done'), []);
	const perSession = page.requests.reduce((all, request) => Object.assign(all, { [request.headers['X-Upload-Token']]: (all[request.headers['X-Upload-Token']] || 0) + 1 }), {});
	assert.deepEqual(perSession, { T1: 15, T2: 15, T3: 10 });
	assert.equal(page.byId('queueText').textContent, 'Uploaded 40 of 40');
	assert.equal(page.sent('token_info').length, 0, 'the page counts the session itself');
});

test('the number of files at once is the one from the settings, and a removed row frees the queue', async () => {
	const page = await open({ parallel: 1 });
	await page.pick('a.txt', 'b.txt', 'c.txt');
	assert.equal(page.requests.length, 1);
	await page.click(page.rows()[1].querySelector('.remove'));
	await page.click(page.rows()[0].querySelector('.remove'));
	assert.equal(page.requests[0].aborted, true);
	assert.equal(page.requests.length, 2);
	assert.equal(page.requests[1].headers['X-Filename'], 'c.txt');
});

test('with a captcha the queue stops at the session limit, asks once and goes on with the next batch', async () => {
	const page = await open({ limit: 15, captcha: true });
	await page.pick(...names(20));
	assert.equal(page.asked(), true);
	assert.equal(page.requests.length, 0);
	assert.equal(page.rows().length, 20, 'the files wait in the list');

	await page.solve();
	assert.equal(page.asked(), false);
	while (page.live().length > 1) await page.live()[0].finish(200, `id${page.requests.length}:t`);
	assert.equal(page.requests.length, 15);
	assert.equal(page.asked(), false, 'not while the last one is still going');
	await page.live()[0].finish(200, 'last:t');
	assert.equal(page.asked(), true);
	assert.equal(page.requests.length, 15);

	await page.solve();
	while (page.live().length) await page.live()[0].finish(200, `id${page.requests.length}-${page.live().length}:t`);
	assert.equal(page.requests.length, 20);
	assert.equal(new Set(page.requests.map(request => request.headers['X-Filename'])).size, 20, 'no file goes twice');
	assert.equal(page.asked(), false);
	assert.deepEqual(page.questions.map(question => question.text), ['captcha.subtitle', 'captcha.subtitle']);
	assert.equal(page.sent('verify_captcha').length, 0, 'the window asks the server itself');
});

test('cancelling the verification keeps the files; retrying or picking another one asks again', async () => {
	const page = await open({ captcha: true });
	await page.pick('a.txt', 'b.txt');
	await page.answer(null);
	assert.equal(page.asked(), false);
	assert.deepEqual(page.row(0), { name: 'a.txt', main: 'Waiting for verification', sub: 'Click to retry', retry: true });

	await page.click('#queueRetry');
	assert.equal(page.asked(), true);
	await page.answer(null);
	await page.pick('c.txt');
	assert.equal(page.asked(), true);
	await page.solve();
	assert.deepEqual(page.requests.map(request => request.headers['X-Filename']), ['c.txt']);
});

test('a session about to end is renewed before a new batch, not in the middle of it', async () => {
	const page = await open({ captcha: true, kept: 'OLD', keptFor: 10 * 60 * 1000 });
	assert.equal(page.asked(), false);
	await page.pick('a.txt');
	assert.equal(page.asked(), true);
	assert.equal(page.requests.length, 0);
});

test('a kept session is checked first: what it has used counts, an ended one is replaced', async () => {
	const page = await open({ kept: 'KEPT', limit: 5, uploaded: 4 });
	assert.equal(page.sent('token_info')[0].headers.get('X-Upload-Token'), 'KEPT');
	assert.equal(page.sent('token_info')[0].params.token, undefined, 'the token stays out of the address');
	await page.pick('a.txt', 'b.txt');
	assert.deepEqual(page.requests.map(request => request.headers['X-Upload-Token']), ['KEPT', 'T1']);

	const ended = await open({ kept: 'KEPT', api: { token_info: { success: false, valid: false } } });
	await ended.pick('a.txt');
	assert.equal(ended.requests[0].headers['X-Upload-Token'], 'T1');

	const unknown = await open({ kept: 'KEPT', api: { token_info: { success: false, error: 'Too many requests', retry_after: 5 } } });
	await unknown.pick('a.txt');
	assert.equal(unknown.requests[0].headers['X-Upload-Token'], 'KEPT', 'a rate limit says nothing about the session');
});

test('a session older than its lifetime is not used any more', async () => {
	const page = await open();
	await page.pick('a.txt');
	await page.requests[0].finish(200, 'one:t');
	await page.timers.advance(121 * 60 * 1000);
	await page.pick('b.txt');
	assert.equal(page.requests[1].headers['X-Upload-Token'], 'T2');
});

test('files refused for their session go again on one new session, and only once', async () => {
	const page = await open();
	await page.pick('a.txt', 'b.txt');
	await page.requests[0].finish(403, REFUSED);
	await page.requests[1].finish(429, SESSION_FULL);
	assert.deepEqual(page.requests.map(request => request.headers['X-Upload-Token']), ['T1', 'T1', 'T2', 'T2']);
	assert.equal(page.asked(), false, 'nothing to verify without a captcha');

	await page.requests[2].finish(403, REFUSED);
	assert.equal(page.requests.length, 4);
	assert.deepEqual(page.row(0), { name: 'a.txt', main: 'Could not start the upload session', sub: 'Click to retry', retry: true });
});

test('with a captcha a refused file says why it waits and goes after the verification', async () => {
	const page = await open({ captcha: true, kept: 'KEPT' });
	await page.pick('a.txt', 'b.txt');
	await page.requests[0].finish(403, REFUSED);
	assert.equal(page.asked(), false, 'the other file is still going');
	assert.deepEqual(page.row(0), { name: 'a.txt', main: 'Verification expired', sub: 'The upload resumes once you are verified', retry: false });
	await page.requests[1].finish(200, 'id:t');
	assert.equal(page.asked(), true);
	await page.solve();
	assert.equal(page.requests.length, 3);
	assert.equal(page.requests[2].headers['X-Upload-Token'], 'T1');
});

test('a server that says "in 42 s" is asked again after 42 s, and the rows show the time', async () => {
	const answers = [{ __status: 429, success: false, retry_after: 42 }, { success: true, token: 'LATE' }];
	const page = await open({ api: { verify_captcha: answers } });
	await page.pick('a.txt', 'b.txt');
	assert.equal(page.row(0).sub, 'Starts by itself in 42 s');
	await page.timers.advance(12000);
	assert.equal(page.row(1).sub, 'Starts by itself in 30 s');
	await page.pick('c.txt');
	assert.equal(page.sent('verify_captcha').length, 1, 'nobody asks before the time is up');
	assert.equal(page.requests.length, 0);
	assert.equal(page.leaving(), true, 'the files still wait');
	await page.timers.advance(31000);
	assert.equal(page.requests.length, 3);
	assert.equal(page.requests[0].headers['X-Upload-Token'], 'LATE');
});

test('no session at all: the rows say so and the text itself is a retry button', async () => {
	const page = await open({ api: { verify_captcha: [{ success: false }, { success: true, token: 'LATE' }] } });
	await page.pick('a.txt', 'b.txt');
	assert.equal(page.requests.length, 0);
	assert.equal(page.sent('verify_captcha').length, 1, 'one question for the whole queue');
	assert.deepEqual(page.row(0), { name: 'a.txt', main: 'Could not start the upload session', sub: 'Click to retry', retry: true });
	await page.click(page.rows()[0].querySelector('.file-status-sub button'));
	assert.equal(page.requests.length, 1);
	assert.equal(page.requests[0].headers['X-Filename'], 'a.txt');
});

test('files lost with the network go by themselves when it is back, three times at most', async () => {
	const page = await open();
	page.window.navigator.onLine = false;
	await page.pick('a.txt', 'b.txt');
	await page.requests[0].lose();
	await page.requests[1].lose();
	assert.deepEqual(page.row(0), { name: 'a.txt', main: 'Network error', sub: 'It will go by itself once you are back online', retry: true });
	assert.equal(page.byId('queueRetry').hidden, false);

	page.window.dispatchEvent({ type: 'online' });
	await flush();
	assert.equal(page.requests.length, 4);
	for (let round = 0; round < 5; round += 1) {
		await page.live()[0]?.lose();
		await page.timers.advance(20000);
		page.window.dispatchEvent({ type: 'online' });
		await flush();
	}
	assert.equal(page.requests.filter(request => request.headers['X-Filename'] === 'a.txt').length, 4, 'the first try and three more');
});

test('a connection that broke just after the network came back is retried too', async () => {
	const page = await open();
	await page.pick('a.txt');
	page.window.dispatchEvent({ type: 'online' });
	await page.requests[0].lose();
	await page.timers.advance(1000);
	assert.equal(page.requests.length, 2);
});

test('the link appears with the answer of the upload server, whatever else hangs', async () => {
	const page = await open({ api: { token_info: () => new Promise(() => {}) } });
	await page.pick('a.txt');
	await page.requests[0].finish(200, 'abc:secret');
	assert.equal(page.cards().length, 1);
	assert.equal(page.$('#resultList .result-url').textContent, '/app/f/abc');
	assert.equal(page.$('#resultList .token-input').value, 'secret');
	assert.equal(page.byId('uploadStatus').textContent, 'Uploaded: a.txt. The link is in the list of uploaded files.');
});

test('results come back after a reload, without those of another account, and the list can be cleared', async () => {
	const page = await open({ user: 7 });
	await page.pick('a.txt', 'b.txt');
	await page.requests[0].finish(200, 'one:t1');
	await page.requests[1].finish(200, 'two:t2');
	const kept = JSON.parse(page.window.sessionStorage.getItem('uploadResults'));
	assert.deepEqual(kept, [
		{ id: 'one', name: 'a.txt', token: 't1', user: 7, hasPassword: false, until: 0, limit: 0, once: false },
		{ id: 'two', name: 'b.txt', token: 't2', user: 7, hasPassword: false, until: 0, limit: 0, once: false }
	]);

	const guest = { id: 'three', name: 'c.txt', token: 't3', user: 0, hasPassword: true };
	const again = await open({ user: 7, results: [...kept, guest] });
	assert.equal(again.cards().length, 3);
	assert.ok(again.byId('pwbtn-three').classList.contains('has-pw'));

	const other = await open({ user: 0, results: [...kept, guest] });
	assert.deepEqual(other.cards().map(card => card.id), ['r-three']);
	assert.equal(JSON.parse(other.window.sessionStorage.getItem('uploadResults')).length, 1, 'and they are gone from the browser too');

	await again.click('#clearResults');
	assert.equal(again.cards().length, 3, 'the first click only asks');
	await again.click('#clearResults');
	assert.equal(again.cards().length, 0);
	assert.equal(again.window.sessionStorage.getItem('uploadResults'), null);
	assert.equal(again.sent('delete').length, 0, 'the files stay on the server');
});

test('with the setting off nothing is kept and nothing comes back', async () => {
	const page = await open({ config: { keepResults: false }, results: [{ id: 'old', name: 'old.txt', token: 't' }] });
	assert.equal(page.cards().length, 0);
	await page.pick('a.txt');
	await page.requests[0].finish(200, 'one:t1');
	assert.equal(page.cards().length, 1);
	assert.equal(page.window.sessionStorage.getItem('uploadResults'), null);
});

test('broken data in the browser does not stop the page', async () => {
	const page = await open({ results: [null, { id: 5 }, { id: 'ok', name: '<b>x</b>', token: '' }] });
	assert.equal(page.cards().length, 1);
	assert.equal(page.$('#resultList .result-name').textContent, '<b>x</b>');
	page.window.sessionStorage.setItem('uploadResults', '{');
	assert.deepEqual(page.errors, []);
});

test('"copy all" copies the links, "copy with tokens" also what is needed to delete the files', async () => {
	const page = await open({ results: [{ id: 'one', name: 'a.txt', token: 't1' }, { id: 'two', name: 'b.txt', token: '' }] });
	assert.equal(page.byId('copyAll').hidden, false);
	assert.equal(page.byId('copyTokens').hidden, false);
	await page.click('#copyAll');
	await page.click('#copyTokens');
	assert.deepEqual(page.window.navigator.clipboard.written, [
		'/app/f/one\n/app/f/two',
		`a.txt\n/app/f/one\n${ENGLISH['up.delete_token_label']} t1\n\nb.txt\n/app/f/two`
	]);
	const single = await open({ results: [{ id: 'one', name: 'a.txt', token: 't1' }] });
	assert.equal(single.byId('copyAll').hidden, true);
	assert.equal(single.byId('copyTokens').hidden, true);
});

test('a file dropped anywhere on the page is uploaded; dragged text is left alone', async () => {
	const page = await open();
	const drop = (type, extra) => {
		const event = Object.assign({ type, bubbles: true }, extra);
		page.document.body.dispatchEvent(event);
		return event;
	};
	const files = { types: ['Files'], files: [{ name: 'dropped.txt', size: 5, lastModified: 1 }] };
	assert.equal(drop('dragover', { dataTransfer: files }).defaultPrevented, true);
	assert.ok(page.byId('dropZone').classList.contains('dragover'));
	assert.equal(drop('drop', { dataTransfer: files }).defaultPrevented, true);
	await flush();
	assert.equal(page.requests[0].headers['X-Filename'], 'dropped.txt');
	assert.ok(!page.byId('dropZone').classList.contains('dragover'));

	const text = { types: ['text/plain'], files: [] };
	assert.notEqual(drop('dragover', { dataTransfer: text }).defaultPrevented, true);
	assert.notEqual(drop('drop', { dataTransfer: text }).defaultPrevented, true);
});

test('a failed file can be picked again and keeps one row; a sent one is reported as a repeat', async () => {
	const page = await open();
	const film = { name: 'film.mp4', size: 100, lastModified: 5 };
	await page.pick(film);
	await page.requests[0].finish(507, '{"detail":"Storage quota exceeded"}');
	assert.equal(page.row(0).sub, ENGLISH['up.quota_full']);
	await page.pick(film);
	assert.equal(page.requests.length, 2);
	assert.equal(page.rows().length, 1);

	await page.requests[1].finish(200, 'id:t');
	await page.pick(film);
	assert.equal(page.requests.length, 2);
	assert.deepEqual(page.toasts(), ['“film.mp4” is already in the list']);

	await page.pick(Object.assign({}, film, { lastModified: 6 }));
	assert.equal(page.requests.length, 3, 'a newer version of the file is another file');

	const many = names(6).map((name, index) => ({ name, size: 5, lastModified: index }));
	await page.pick(...many);
	await page.pick(...many);
	assert.equal(page.toasts().at(-1), 'Already in the list (6): photo 1.jpg, photo 2.jpg, photo 3.jpg…', 'one message for all of them');
});

test('files that cannot be sent say why at once: blocked type, empty, too large', async () => {
	const page = await open();
	await page.pick({ name: 'virus.EXE' }, { name: 'empty.txt', size: 0 }, { name: 'film.mp4', size: 300 * MB });
	assert.deepEqual([0, 1, 2].map(index => page.row(index).sub), ['File type not allowed', 'The file has no content', 'Max 250 MiB']);
	assert.equal(page.requests.length, 0);
	assert.equal(page.byId('queueText').textContent, 'Uploaded 0 of 3, failed: 3');
	assert.equal(page.byId('queueRetry').hidden, true, 'nothing here can be retried');
	await page.click('#queueClear');
	assert.equal(page.rows().length, 0);
	assert.equal(page.byId('queueBar').hidden, true);
});

test('refusals of the upload server are explained in the page language, with a retry only where it can help', async () => {
	const page = await open();
	const refused = async (status, body) => {
		await page.pick(`f${status}${page.requests.length}.bin`);
		await page.requests.at(-1).finish(status, body);
		const { main, sub, retry } = page.row(page.rows().length - 1);
		return [main, sub, retry];
	};
	assert.deepEqual(await refused(507, '{"detail":"Server storage limit reached"}'), ['No space left', ENGLISH['up.storage_full'], false]);
	assert.deepEqual(await refused(507, '{"detail":"Daily guest limit reached"}'), ['The server refused the file', ENGLISH['up.guest_daily'], false]);
	assert.deepEqual(await refused(413, '{"detail":"File too large (Max 100 MiB)"}'), ['Too large', 'Max 100 MiB', false]);
	assert.deepEqual(await refused(400, '{"detail":"Empty file"}'), ['Empty file', 'The file has no content', false]);
	assert.deepEqual(await refused(403, '{"detail":"User is inactive"}'), ['The server refused the file', 'This account is inactive', false]);
	assert.deepEqual(await refused(403, '{"detail":"IP banned"}'), ['The server refused the file', 'Uploads from this address are blocked', false]);
	assert.deepEqual(await refused(429, '{"detail":"Too many uploads"}'), ['Error', ENGLISH['up.too_many'], true]);
	assert.deepEqual(await refused(503, '{"detail":"Upload settings unavailable"}'), ['Error', 'Try again', true]);
	assert.deepEqual(await refused(502, '<!DOCTYPE HTML><html>Bad Gateway</html>'), ['Error', 'Try again', true]);
	assert.equal(page.sent('verify_captcha').length, 1, 'none of them costs a new session');
	page.rows().forEach(row => assert.doesNotMatch(row.textContent, /detail|DOCTYPE/));
});

test('"retry all" sends every failed file again', async () => {
	const page = await open();
	await page.pick('a.txt', 'b.txt', 'virus.exe');
	await page.requests[0].finish(502);
	await page.requests[1].finish(502);
	await page.click('#queueRetry');
	assert.equal(page.requests.length, 4);
	assert.equal(page.row(2).main, 'Blocked');
});

test('stopping a small upload takes one click, a big or a long one asks first', async () => {
	const page = await open();
	await page.pick({ name: 'small.txt', size: 5 }, { name: 'big.iso', size: 30 * MB });
	const remove = index => page.rows()[index].querySelector('.remove');
	await page.click(remove(1));
	assert.equal(page.requests[1].aborted, undefined);
	assert.equal(remove(1).textContent, 'Stop it?');
	await page.click(remove(1));
	assert.equal(page.requests[1].aborted, true);
	assert.equal(page.rows().length, 1);

	await page.click(remove(0));
	assert.equal(page.requests[0].aborted, true, 'the small one goes at once');

	await page.pick({ name: 'slow.txt', size: 7 });
	await page.timers.advance(11000);
	await page.click(remove(0));
	assert.equal(page.requests[2].aborted, undefined);
	await page.timers.advance(5000);
	assert.equal(remove(0).textContent, '', 'the question goes away by itself');
	await page.click(remove(0));
	assert.equal(page.requests[2].aborted, undefined);
});

test('deleting a sent file takes a second click, from the row and from the card, and waits for the server', async () => {
	const answers = [{ success: false, error: 'Too many requests' }, { success: true }, { success: true }];
	const page = await open({ api: { delete: answers } });
	await page.pick('a.txt', 'b.txt');
	await page.requests[0].finish(200, 'one:t1');
	await page.requests[1].finish(200, 'two:t2');

	const remove = page.rows()[0].querySelector('.remove');
	assert.equal(remove.title, 'Delete the uploaded file');
	await page.click(remove);
	assert.equal(page.sent('delete').length, 0);
	assert.equal(remove.textContent, 'Delete?');
	await page.click(remove);
	assert.equal(page.rows().length, 2, 'a refused delete keeps the row');
	assert.equal(page.cards().length, 2);
	assert.equal(page.$('.toast-item.error').textContent, 'Could not delete the file from the server: Too many requests');
	await page.click(remove);
	await page.click(remove);
	assert.deepEqual(page.sent('delete')[1].body.list, [['id', 'one'], ['token', 't1']]);
	assert.equal(page.rows().length, 1);
	assert.equal(page.cards().length, 1);

	const card = page.cards()[0].querySelector('.result-btn.danger');
	await page.click(card);
	await page.click(card);
	assert.equal(page.rows().length, 0, 'the row of the deleted file goes with its card');
	assert.equal(page.window.sessionStorage.getItem('uploadResults'), null);
});

test('leaving the page asks while files go or wait, and not afterwards', async () => {
	const page = await open({ parallel: 1 });
	assert.equal(page.leaving(), false);
	await page.pick('a.txt', 'b.txt');
	assert.equal(page.leaving(), true);
	await page.requests[0].finish(200, 'one:t');
	assert.equal(page.leaving(), true);
	await page.requests[1].finish(200, 'two:t');
	assert.equal(page.leaving(), false);
});

test('one timer asks about all running uploads, backs off when told to and stops with the last one', async () => {
	const page = await open({ api: { upload_status: [{ success: true, status: 'running' }, { success: true, status: 'running' }, { success: false, retry_after: 20 }, { success: true, status: 'cancelled' }] } });
	await page.pick('a.txt', 'b.txt');
	await page.timers.advance(4000);
	assert.equal(page.sent('upload_status').length, 2);
	await page.timers.advance(4000);
	assert.equal(page.sent('upload_status').length, 3, 'the refusal ends the round');
	await page.timers.advance(19000);
	assert.equal(page.sent('upload_status').length, 3);
	await page.timers.advance(1000);
	assert.ok(page.requests.every(request => request.aborted), 'an administrator stopped them');
	assert.deepEqual(page.row(0), { name: 'a.txt', main: 'Stopped by an administrator', sub: ENGLISH['up.cancelled_admin_sub'], retry: false });
	await page.timers.advance(60000);
	assert.equal(page.timers.list.length, 0);
});

test('speed and time left come from the last seconds and are written for people', async () => {
	const page = await open();
	await page.pick({ name: 'film.mkv', size: 200 * MB });
	const [request] = page.requests;
	request.progress(0, 200 * MB);
	assert.equal(page.row(0).sub, '0%');
	await page.timers.advance(5000);
	request.progress(100 * MB, 200 * MB);
	assert.equal(page.row(0).sub, '50% · 20 MiB/s · 5 s');
	for (let second = 1; second <= 6; second += 1) {
		await page.timers.advance(1000);
		request.progress((100 + second) * MB, 200 * MB);
	}
	assert.equal(page.row(0).sub, '53% · 1 MiB/s · 2 min', 'the fast start no longer counts');
	assert.equal(page.$('.file-progress').getAttribute('aria-valuenow'), '53');
});

test('signing in here switches the session, the size limit and the collection button', async () => {
	const page = await open({ kept: 'GUEST', limit: 5, api: { user_create_collection: { success: true, id: 'c1', url: 'https://files.example/collection.php?id=c1' } } });
	await page.pick('before.txt');
	await page.requests[0].finish(200, 'zero:t0');
	assert.equal(page.byId('createCollectionHome').hidden, true);

	assert.equal(page.window.FHUploadCollection, undefined, 'a guest does not load what only an account can use');
	await page.signIn(7, false);
	assert.equal(page.$$('script[data-collections]').length, 0, 'a script that did not arrive is asked for again');
	await page.signIn(7);
	page.window.FHUploadSession.replace('MINE', Date.now() + 60 * 60 * 1000);
	await page.pick('one.txt', 'two.txt', { name: 'film.mp4', size: 300 * MB });
	assert.deepEqual(page.requests.slice(1).map(request => request.headers['X-Upload-Token']), ['MINE', 'MINE', 'MINE']);
	assert.equal(page.byId('limitSize').textContent, '5 GiB');
	await page.requests[1].finish(200, 'one:t1');
	assert.equal(page.byId('createCollectionHome').hidden, true, 'the guest file does not count');
	await page.requests[2].finish(200, 'two:t2');
	assert.equal(page.byId('createCollectionHome').hidden, false);

	await page.click('#createCollectionHome');
	assert.equal(page.byId('collCount').textContent, '2');
	page.byId('collForm').requestSubmit();
	await flush();
	assert.deepEqual(page.sent('user_create_collection')[0].body.file_ids, ['one', 'two']);
	assert.equal(page.byId('qrLink').textContent, 'https://files.example/collection.php?id=c1');

	page.window.updateLimits(null);
	assert.equal(page.byId('createCollectionHome').hidden, true);
	page.window.FHUploadSession.clear();
	await page.pick('after.txt');
	assert.equal(page.requests.at(-1).headers['X-Upload-Token'], 'T1', 'the token of the account is not used again');
});

test('a big file is asked about before it is sent, and a refusal is told before the bar moves', async () => {
	const refused = { status: 507, detail: 'Storage quota exceeded' };
	const page = await open({ api: { token_info: call => ({ success: true, valid: true, files_limit: 0, files_uploaded: 0, max_size: 250 * MB, refused: call.params.size ? refused : null }) } });
	await page.pick({ name: 'film.mp4', size: 9 * MB }, 'note.txt');
	assert.deepEqual([page.row(0).main, page.row(0).sub, page.row(0).retry], [ENGLISH['up.no_space'], ENGLISH['up.quota_full'], false]);
	assert.deepEqual(page.requests.map(request => request.headers['X-Filename']), ['note.txt'], 'a small one goes at once');
	assert.deepEqual(page.sent('token_info').map(call => [call.params.size, call.headers.get('X-Upload-Token')]), [[String(9 * MB), 'T1']]);
});

test('a session that is full or gone is renewed before a big file goes', async () => {
	const answers = [
		{ success: true, valid: true, files_limit: 5, files_uploaded: 1 },
		{ success: true, valid: true, refused: { status: 429, detail: 'Upload session file limit reached' } },
		{ success: false, valid: false },
		{ success: true, valid: true, refused: null }
	];
	const page = await open({ captcha: true, kept: 'OLD', api: { token_info: () => answers.shift() } });
	await page.pick({ name: 'film.mp4', size: 9 * MB });
	for (let step = 1; step <= 2; step += 1) {
		assert.deepEqual([page.asked(), page.requests.length], [true, 0], 'step ' + step);
		await page.solve();
	}
	assert.equal(page.requests.length, 1);
	assert.notEqual(page.requests[0].headers['X-Upload-Token'], 'OLD');
});

test('during a break the operator\'s words stand at the file, whichever server says them', async () => {
	const closed = { success: false, code: 'maintenance', error: 'Back at noon' };
	const asked = await open({ api: { verify_captcha: closed } });
	await asked.pick('a.txt', 'b.txt');
	assert.deepEqual([asked.row(0).sub, asked.row(1).sub, asked.row(0).retry, asked.requests.length], ['Back at noon', 'Back at noon', false, 0]);

	const sent = await open();
	await sent.pick('a.txt');
	await sent.requests[0].finish(503, '{"detail":"Back at noon","code":"maintenance"}');
	assert.deepEqual([sent.row(0).main, sent.row(0).sub], [ENGLISH['up.refused'], 'Back at noon']);
});

test('a file on the list of blocked ones is refused in the language of the page', async () => {
	const page = await open();
	await page.pick('a.txt');
	await page.requests[0].finish(403, '{"detail":"This file breaks the rules of this site and is not accepted","code":"blocked_file"}');
	assert.deepEqual([page.row(0).main, page.row(0).sub, page.row(0).retry], [ENGLISH['up.refused'], ENGLISH['up.against_rules'], false]);
});

test('a banned visitor reads the reason, and an answer that does not come stops nothing', async () => {
	const banned = await open({ api: { token_info: { success: false, code: 'banned', error: 'Banned until Monday.' } } });
	await banned.pick({ name: 'film.mp4', size: 9 * MB });
	assert.deepEqual([banned.row(0).main, banned.row(0).sub, banned.requests.length], [ENGLISH['up.refused'], 'Banned until Monday.', 0]);

	const lost = await open({ api: { token_info: new Error('offline') } });
	await lost.pick({ name: 'film.mp4', size: 9 * MB });
	assert.equal(lost.requests.length, 1);
});

test('signing in without a reload takes the limit of the own group', async () => {
	const page = await open({ api: { token_info: { success: false, max_size: 9 * 1024 * MB } } });
	page.window.FHSession.setUser(7);
	page.window.updateLimits({ id: 7 });
	await flush();
	assert.equal(page.byId('limitSize').textContent, '9 GiB');
	await page.pick({ name: 'film.mp4', size: 8 * 1024 * MB });
	assert.equal(page.requests.length, 1);
	page.window.updateLimits({ id: 7 });
	await flush();
	assert.equal(page.byId('limitSize').textContent, '9 GiB', 'nothing changed, nothing is reset');
});

test('the session line shows only while there is a captcha to solve again', async () => {
	const page = await open({ captcha: true, kept: 'KEPT', limit: 5, uploaded: 1 });
	assert.match(page.byId('sessionInfo').textContent, /^Session: (59|60) min \| Files: 4\/5$/);
	await page.pick('a.txt');
	assert.match(page.byId('sessionInfo').textContent, /3\/5$/);
	await page.requests[0].finish(507, '{}');
	assert.match(page.byId('sessionInfo').textContent, /4\/5$/, 'a refused file gives its place back');
	page.window.sessionStorage.setItem('uploadToken', 'KEPT');
	page.window.FHUploadSession.refresh();
	await flush();
	assert.equal(page.sent('token_info').length, 2, 'signing in keeps the session but not its limit');
	const plain = await open({ kept: 'KEPT', limit: 5 });
	assert.equal(plain.byId('sessionInfo').textContent, '');
});

test('what the scripts wrote follows a live language switch', async () => {
	const page = await open({ captcha: true, kept: 'KEPT', limit: 5 });
	await page.pick('done.txt', { name: 'huge.bin', size: 300 * MB });
	await page.requests[0].finish(200, 'one:t1');
	page.window.I18N = dictionaryOf('pl');
	page.document.dispatchEvent({ type: 'fh:languagechange' });
	assert.deepEqual(page.row(0), { name: 'done.txt', main: 'Gotowe', sub: 'Przesłano', retry: false });
	assert.equal(page.row(1).sub, 'Maks. 250 MiB');
	assert.equal(page.rows()[0].querySelector('.remove').title, 'Usuń przesłany plik');
	assert.equal(page.$('#resultList .token-label').textContent.trim(), 'Token usuwania (zapisz!):');
	assert.equal(page.byId('queueText').textContent, 'Wysłano 1 z 2, nie udało się: 1');
	assert.match(page.byId('sessionInfo').textContent, /^Sesja: \d+ min \| Pliki: 4\/5$/);
});

test('the guest page carries every element the scripts look for', () => {
	const document = createPage({ html: HTML }).document;
	const wanted = Array.from(['uploader', 'upload-session', 'index', 'upload-results', 'upload-password', 'upload-collection'].map(name => readFile(`public/assets/js/${name}.js`)).join('\n').matchAll(/(?:byId|getElementById)\('([A-Za-z0-9]+)'\)/g), match => match[1]);
	assert.ok(wanted.length > 40);
	assert.deepEqual([...new Set(wanted)].filter(id => !document.getElementById(id)), []);
});

test('a password for all files names the ones left without it and tries only those again', async () => {
	let refuse = ['id2'];
	const page = await open({
		api: { set_file_password: () => (refuse.length ? { success: false, failed: refuse, error: 'no' } : { success: true, failed: [] }) }
	});
	await page.pick('a.txt', 'b.txt', 'c.txt');
	for (let i = 1; i <= 3; i += 1) await page.live()[0].finish(200, `id${i}:tok${i}`);
	const submit = async () => { page.byId('pwSetForm').dispatchEvent({ type: 'submit', bubbles: true }); await flush(); };
	const save = () => page.$('#pwSetForm button[type="submit"]').textContent.trim();
	await page.click(page.byId('pwbtn-id1'));
	assert.equal(save(), 'Save');
	page.byId('pwSetInput').value = 'long enough';
	page.byId('pwSetInput2').value = 'long enough';
	page.byId('pwSetApplyAll').checked = true;
	await submit();

	const sent = () => page.sent('set_file_password').map(call => call.body);
	assert.equal(sent().length, 1, 'one request for all the files');
	assert.deepEqual(sent()[0].files, [{ id: 'id1', token: 'tok1' }, { id: 'id2', token: 'tok2' }, { id: 'id3', token: 'tok3' }]);
	assert.equal(page.byId('pwSetOverlay').classList.contains('show'), true);
	assert.equal(page.byId('pwSetError').textContent, 'The password was set for 2 of 3 files. Still without one: b.txt');
	assert.equal(save(), 'Try the rest again');
	assert.deepEqual(['id1', 'id2', 'id3'].map(id => page.byId('pwbtn-' + id).classList.contains('has-pw')), [true, false, true]);

	refuse = [];
	await submit();
	assert.deepEqual(sent()[1].files, [{ id: 'id2', token: 'tok2' }]);
	assert.equal(page.byId('pwSetOverlay').classList.contains('show'), false);
	assert.equal(page.byId('pwbtn-id2').classList.contains('has-pw'), true);
});
