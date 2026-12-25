'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { flush } = require('./support/page');
const { open, ENGLISH } = require('./support/upload-page');

const MB = 1024 * 1024;
const KEY = 'k'.repeat(64);

async function openPanel(options = {}) {
	const { keptChoice = null, password = () => ({ success: true, key: 'P' + (page.given += 1), expires_in: 86400 }) } = options;
	const page = await open(Object.assign({}, options, {
		api: Object.assign({ upload_password: details => password(details) }, options.api),
		seedLocal: keptChoice ? { uploadOptions: JSON.stringify(keptChoice) } : {}
	}));
	page.given = 0;
	page.choose = async choice => {
		if ('password' in choice) page.byId('uoPassword').value = choice.password;
		if ('days' in choice) page.byId('uoDays').value = String(choice.days);
		if ('limit' in choice) page.byId('uoLimit').value = String(choice.limit);
		if ('once' in choice) page.byId('uoOnce').checked = choice.once;
		page.byId('uoPassword').dispatchEvent({ type: 'input', bubbles: true });
		await flush();
	};
	page.optionsOf = index => Object.fromEntries(Object.entries(page.requests[index].headers).filter(([name]) => /^X-(Expiry|Max|One|Upload-Password)/.test(name)));
	page.chips = selector => page.$$(selector + ' .option-chip').map(chip => chip.textContent);
	return page;
}

test('the options go with every file, and the password is given once, in the body', async () => {
	const page = await openPanel();
	await page.choose({ password: 'long enough', days: 7, limit: 5 });
	await page.pick('a.txt', 'b.txt');
	assert.deepEqual([page.optionsOf(0), page.optionsOf(1)], Array(2).fill({ 'X-Expiry-Days': '7', 'X-Max-Downloads': '5', 'X-Upload-Password': 'P1' }));
	const asked = page.sent('upload_password');
	assert.equal(asked.length, 1);
	assert.deepEqual([asked[0].body.password, asked[0].body.upload_token], ['long enough', 'T1']);
	assert.ok(!asked[0].url.includes('long') && page.requests.every(request => !JSON.stringify([request.url, request.headers]).includes('long enough')));
	assert.deepEqual(page.chips('#fileList .file-item'), Array(2).fill(['password', 'days: 7', 'downloads: 5']).flat());

	await page.requests[0].finish(200, 'one:t1');
	assert.ok(page.byId('pwbtn-one').classList.contains('has-pw'));
	assert.equal(page.chips('#r-one').length, 2, 'the end and the limit; the padlock shows the password');
});

test('later changes are for later files', async () => {
	const page = await openPanel({ parallel: 1 });
	await page.choose({ once: true, limit: 9 });
	assert.equal(page.byId('uoLimit').disabled, true);
	await page.pick('a.txt', 'b.txt');
	await page.choose({ once: false, limit: 3 });
	await page.pick('c.txt');
	await page.requests[0].finish(200, 'one:t1');
	await page.requests[1].finish(200, 'two:t2');
	assert.deepEqual([0, 1, 2].map(page.optionsOf), [{ 'X-One-Time': '1' }, { 'X-One-Time': '1' }, { 'X-Max-Downloads': '3' }]);
});

test('with a password that is too short nothing is sent, and it goes when there is a better one', async () => {
	const page = await openPanel();
	await page.choose({ password: 'short' });
	await page.pick('a.txt');
	assert.equal(page.requests.length, 0);
	assert.deepEqual(page.row(0), { name: 'a.txt', main: ENGLISH['up.refused'], sub: ENGLISH['up.pw_too_short'], retry: true });
	assert.equal(page.byId('uploadOptions').open, true);
	assert.equal(page.byId('uoPassword').getAttribute('aria-invalid'), 'true');

	await page.choose({ password: 'long enough' });
	await page.click('#fileList .retry');
	assert.deepEqual(page.optionsOf(0), { 'X-Upload-Password': 'P1' });
});

test('a password the server has forgotten is given once more, not for ever', async () => {
	const page = await openPanel();
	await page.choose({ password: 'long enough' });
	await page.pick('a.txt');
	const forgotten = JSON.stringify({ detail: 'Give the password for this file again', code: 'password' });
	await page.requests[0].finish(403, forgotten);
	assert.deepEqual([page.requests.length, page.optionsOf(1)], [2, { 'X-Upload-Password': 'P2' }]);
	await page.requests[1].finish(403, forgotten);
	assert.equal(page.requests.length, 2);
	assert.equal(page.row(0).retry, true);
});

test('a refused password is explained and the file can be tried again', async () => {
	const page = await openPanel({ password: () => ({ __status: 429, success: false, error: 'Too many attempts' }) });
	await page.choose({ password: 'long enough' });
	await page.pick('a.txt');
	assert.equal(page.requests.length, 0);
	assert.deepEqual([page.row(0).sub, page.row(0).retry], ['Too many attempts', true]);
});

test('a big file gets its options with the last step, also when another tab began it', async () => {
	const film = { name: 'film.mkv', size: 40 * MB, lastModified: 7, slice: () => 'part' };
	const page = await openPanel({ config: { partSize: 16 * MB, maxSizeMB: 5120 } });
	await page.choose({ password: 'long enough', days: 1 });
	page.window.localStorage.setItem('unfinishedUploads', JSON.stringify({ [`0|${film.size}|7|film.mkv`]: { key: KEY, until: Date.now() + 1e7 } }));
	await page.pick(film);
	const answered = page.requests.at(-1);
	assert.deepEqual([answered.method, answered.url, page.optionsOf(0)], ['GET', '/api/upload/part', {}]);
	await answered.finish(200, JSON.stringify({ received: film.size }));
	const finish = page.requests.at(-1);
	assert.deepEqual([finish.url, page.optionsOf(1)], ['/api/upload/finish', { 'X-Expiry-Days': '1', 'X-Upload-Password': 'P1' }]);
	assert.deepEqual(page.sent('upload_password')[0].body, { password: 'long enough', part_key: KEY });
	await finish.finish(403, JSON.stringify({ detail: 'again', code: 'password' }));
	assert.deepEqual(page.optionsOf(2), { 'X-Expiry-Days': '1', 'X-Upload-Password': 'P2' });
	await page.requests.at(-1).finish(200, 'abc:secret');
	assert.equal(page.row(0).main, 'Done');
});

test('the browser remembers the choice, but not the password', async () => {
	const page = await openPanel();
	await page.choose({ password: 'long enough', limit: 4, once: false });
	assert.equal(page.window.localStorage.getItem('uploadOptions'), JSON.stringify({ days: 0, limit: 4, once: false }));
	const later = await openPanel({ keptChoice: { days: 0, limit: 4, once: false } });
	assert.deepEqual(later.chips('#uploadOptionsSet'), ['downloads: 4']);
	await later.pick('a.txt');
	assert.deepEqual(later.optionsOf(0), { 'X-Max-Downloads': '4' });
	await later.choose({ limit: '' });
	assert.equal(later.window.localStorage.getItem('uploadOptions'), null);
});

test('a site without the panel sends files as before', async () => {
	const page = await openPanel({ without: ['uploadOptions'], keptChoice: { limit: 4 } });
	await page.pick('a.txt');
	assert.deepEqual(page.optionsOf(0), {});
	await page.requests[0].finish(200, 'one:t1');
	assert.equal(page.cards().length, 1);
});
