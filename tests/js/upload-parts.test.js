'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { flush } = require('./support/page');
const { open, ENGLISH } = require('./support/upload-page');

const MB = 1024 * 1024;
const KEY = 'k'.repeat(64);
const PARTS = { partSize: 16 * MB, maxSizeMB: 5120 };
const film = (size = 100 * MB, extra = {}) => Object.assign({ name: 'film.mkv', size, lastModified: 7, slice: (from, to) => `${from / MB}-${Math.min(to, size) / MB}` }, extra);
const started = JSON.stringify({ key: KEY, received: 0, part: 16 * MB, expires_in: 86400 });
const has = bytes => JSON.stringify({ received: bytes });
const keptIn = page => JSON.parse(page.window.localStorage.getItem('unfinishedUploads') || '{}');
const kept = (extra = {}) => ({ unfinishedUploads: JSON.stringify({ [`0|${100 * MB}|7|film.mkv`]: Object.assign({ key: KEY, until: Date.now() + 1e7 }, extra) }) });
const last = page => page.requests.at(-1);
const sent = page => page.requests.map(request => `${request.method} ${request.url.replace('/api/upload', '')}`);

const openWith = (options = {}) => open(Object.assign({ config: PARTS }, options));

test('a big file goes in parts, larger ones on a quick connection; a small one goes whole', async () => {
	const page = await openWith();
	await page.pick(film(300 * MB), { name: 'small.txt', size: 20 * MB, lastModified: 1 });
	assert.deepEqual(sent(page), ['POST /start', 'POST ']);
	const start = page.requests[0];
	assert.deepEqual([start.headers['X-Filename'], start.headers['X-Upload-Size'], start.headers['X-Upload-Token']], ['film.mkv', String(300 * MB), 'T1']);
	await start.finish(200, started);
	assert.equal(Object.values(keptIn(page))[0].key, KEY);

	const bodies = [];
	for (let place = 0; place < 300 * MB;) {
		const part = last(page);
		assert.deepEqual([part.headers['X-Upload-Key'], part.headers['X-Upload-Offset']], [KEY, String(place)]);
		bodies.push(part.sent);
		if (place === 0) {
			part.progress(8 * MB, 16 * MB);
			assert.equal(page.row(0).sub, '3%');
			await page.timers.advance(5000);
		}
		place = Number(part.sent.split('-')[1]) * MB;
		await part.finish(200, has(place));
	}
	assert.deepEqual(bodies, ['0-16', '16-32', '32-64', '64-128', '128-192', '192-256', '256-300'], 'twice as much after each quick part, four times at most');
	assert.equal(sent(page).at(-1), 'POST /finish');
	await last(page).finish(200, 'abc:secret');
	assert.equal(page.row(0).main, 'Done');
	assert.equal(page.$('#resultList .result-url').textContent, '/app/f/abc');
	assert.equal(page.window.localStorage.getItem('unfinishedUploads'), null);
});

test('after a broken connection the server is asked what it has, and the rest goes', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	await last(page).lose();
	assert.deepEqual([page.row(0).main, page.row(0).sub], ['Waiting for the connection', 'Starts by itself in 1 s']);
	assert.equal(page.leaving(), true);
	await page.timers.advance(1000);
	assert.equal(sent(page).at(-1), 'GET /part');
	await last(page).finish(200, has(11 * MB));
	assert.deepEqual([last(page).headers['X-Upload-Offset'], last(page).sent], [String(11 * MB), '11-27']);
	assert.equal(page.row(0).sub.split(' ')[0], '11%');
	last(page).progress(4 * MB, 16 * MB);
	assert.equal(page.row(0).sub.split(' ')[0], '15%');
	assert.equal(page.sent('verify_captcha').length, 1, 'it costs no new session');
});

test('the place the server names counts, also when it differs from what the browser thinks', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	await last(page).finish(200, has(16 * MB));
	await last(page).finish(412, JSON.stringify({ code: 'offset', received: 5 * MB }));
	assert.equal(last(page).headers['X-Upload-Offset'], String(5 * MB));
});

test('a file picked again after the tab was closed goes on without a new session or captcha', async () => {
	const page = await openWith({ captcha: true, seedLocal: kept() });
	await page.pick(film());
	assert.equal(page.asked(), false);
	assert.deepEqual(sent(page), ['GET /part']);
	assert.equal(last(page).headers['X-Upload-Key'], KEY);
	await last(page).finish(200, has(100 * MB));
	assert.equal(sent(page).at(-1), 'POST /finish');
	await last(page).finish(200, 'abc:secret');
	assert.equal(page.cards().length, 1);
});

test('another file, another account and an old key start from the beginning', async () => {
	for (const options of [{ seedLocal: kept({ until: Date.now() - 1 }) }, { seedLocal: kept(), user: 5 }, { seedLocal: { unfinishedUploads: '{broken' } }]) {
		const page = await openWith(options);
		await page.pick(film());
		assert.deepEqual(sent(page), ['POST /start']);
	}
	const changed = await openWith({ seedLocal: kept() });
	await changed.pick(film(100 * MB, { lastModified: 8 }));
	assert.deepEqual(sent(changed), ['POST /start']);
});

test('it gives up after five tries that brought nothing, says how much is there, and a click goes on', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	await last(page).finish(200, has(16 * MB));
	for (let round = 0; round < 20 && !page.row(0).retry; round += 1) {
		await last(page).lose();
		await page.timers.advance(40000);
	}
	assert.deepEqual([page.row(0).main, page.row(0).sub], ['Network error', 'The server already has 16 MiB of 100 MiB. Click to go on']);
	assert.equal(page.requests.length, 8, 'the start, two parts and five questions');
	assert.equal(Object.keys(keptIn(page)).length, 1);
	await page.click(page.rows()[0].querySelector('.file-status-sub button'));
	assert.equal(sent(page).at(-1), 'GET /part');
	await last(page).finish(200, has(16 * MB));
	assert.equal(last(page).headers['X-Upload-Offset'], String(16 * MB));
});

test('answers that bring nothing do not go on for ever', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	for (let round = 0; round < 50 && !page.row(0).retry; round += 1) await last(page).finish(200, has(0));
	assert.equal(page.requests.length, 7);
	assert.equal(page.row(0).main, 'Network error');
});

test('without a network it waits, and goes on when the network is back', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	page.window.navigator.onLine = false;
	await last(page).lose();
	assert.equal(page.row(0).sub, ENGLISH['up.net_wait']);
	page.window.navigator.onLine = true;
	page.window.dispatchEvent({ type: 'online' });
	await flush();
	assert.equal(sent(page).at(-1), 'GET /part');
});

test('a connection that has gone silent is broken off after two minutes', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	const part = last(page);
	await page.timers.advance(110000);
	part.progress(MB, 16 * MB);
	await page.timers.advance(110000);
	assert.equal(part.aborted, undefined, 'it moved meanwhile');
	await page.timers.advance(11000);
	assert.equal(part.aborted, true);
	assert.equal(sent(page).at(-1), 'GET /part');
});

test('where the server takes no parts the file goes the old way on the same session', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(404, '{"detail":"Uploads in parts are off"}');
	assert.deepEqual(sent(page), ['POST /start', 'POST ']);
	assert.equal(last(page).headers['X-Upload-Token'], 'T1');
	await last(page).finish(200, 'abc:secret');
	assert.equal(page.row(0).main, 'Done');

	const off = await open({ config: { partSize: 0, maxSizeMB: 5120 }, seedLocal: kept() });
	await off.pick(film());
	assert.deepEqual(sent(off), ['POST ']);
});

test('what has expired on the server starts again with a click', async () => {
	const page = await openWith({ seedLocal: kept() });
	await page.pick(film());
	await last(page).finish(404, '{"detail":"Unknown upload"}');
	assert.deepEqual([page.row(0).main, page.row(0).retry], [ENGLISH['up.kept_gone'], true]);
	assert.deepEqual(keptIn(page), {});
	await page.click(page.rows()[0].querySelector('.retry'));
	assert.equal(sent(page).at(-1), 'POST /start');
});

test('stopping it tells the server to forget it', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	const part = last(page);
	await page.click(page.rows()[0].querySelector('.remove'));
	await page.click(page.rows()[0].querySelector('.remove'));
	assert.equal(part.aborted, true);
	assert.deepEqual([sent(page).at(-1), last(page).headers['X-Upload-Key']], ['POST /cancel', KEY]);
	assert.deepEqual(keptIn(page), {});
	assert.equal(page.rows().length, 0);
	await page.timers.advance(60000);
	assert.equal(page.requests.length, 3, 'nothing is tried again');
});

test('refusals: an administrator, a blocked file, a break, a full account', async () => {
	const after = async (status, body, options) => {
		const page = await openWith(options);
		await page.pick(film());
		await last(page).finish(200, started);
		await last(page).finish(status, body);
		return [page.row(0).main, page.row(0).sub, page.row(0).retry, Object.keys(keptIn(page)).length];
	};
	assert.deepEqual(await after(409, '{"code":"cancelled"}'), [ENGLISH['up.cancelled_admin'], ENGLISH['up.cancelled_admin_sub'], false, 0]);
	assert.deepEqual(await after(403, '{"code":"blocked_file","detail":"x"}'), [ENGLISH['up.refused'], ENGLISH['up.against_rules'], false, 0]);
	assert.deepEqual(await after(503, '{"code":"maintenance","detail":"Back at noon"}'), [ENGLISH['up.refused'], 'Back at noon', false, 1]);
	assert.deepEqual(await after(507, '{"detail":"Storage quota exceeded"}'), [ENGLISH['up.no_space'], ENGLISH['up.quota_full'], false, 1]);
});

test('a session refused at the start is renewed like for any other file', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(429, '{"detail":"Upload session file limit reached"}');
	assert.deepEqual([sent(page).at(-1), last(page).headers['X-Upload-Token']], ['POST /start', 'T2']);
});

test('two tabs do not send the same file at once', async () => {
	const held = new Set();
	const locks = {
		async request(name, options, work) {
			assert.equal(options.ifAvailable, true);
			if (held.has(name)) return work(null);
			held.add(name);
			try { return await work({ name }); } finally { held.delete(name); }
		}
	};
	const first = await openWith({ locks });
	await first.pick(film());
	await last(first).finish(200, started);
	const second = await openWith({ locks, seedLocal: kept() });
	await second.pick(film());
	assert.equal(second.requests.length, 0);
	assert.deepEqual([second.row(0).main, second.row(0).sub], [ENGLISH['up.elsewhere'], ENGLISH['up.elsewhere_sub']]);
	assert.equal(Object.keys(keptIn(second)).length, 1);
});

test('an administrator can stop it between two parts too', async () => {
	const page = await openWith({ api: { upload_status: { success: true, status: 'cancelled' } } });
	await page.pick(film());
	await last(page).finish(200, started);
	await last(page).lose();
	await page.timers.advance(4000);
	assert.deepEqual([page.row(0).main, page.row(0).retry], [ENGLISH['up.cancelled_admin'], false]);
	assert.deepEqual(keptIn(page), {});
	const before = page.requests.length;
	await page.timers.advance(60000);
	assert.equal(page.requests.length, before);
});

test('stopping it while it waits for the connection asks the server nothing more', async () => {
	const page = await openWith();
	await page.pick(film());
	await last(page).finish(200, started);
	await last(page).lose();
	await page.click(page.rows()[0].querySelector('.remove'));
	await page.click(page.rows()[0].querySelector('.remove'));
	await page.timers.advance(60000);
	assert.deepEqual(sent(page), ['POST /start', 'POST /part', 'POST /cancel']);
});
