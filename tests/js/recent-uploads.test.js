'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { flush } = require('./support/page');
const { open, ENGLISH } = require('./support/upload-page');

const DAY = 86400;
const seconds = () => Math.floor(Date.now() / 1000);
const kept = (id, extra = {}) => Object.assign({ id, name: id + '.txt', token: 'token-' + id, at: seconds() - DAY, hasPassword: false, until: 0, limit: 0, once: false }, extra);
const seeded = (on, ...files) => ({ recentUploads: JSON.stringify({ on, files }) });
const known = (...ids) => ({ files_state: { success: true, files: Object.fromEntries(ids.map(id => [id, { until: 0, closed: '' }])) } });

async function openRecent(options = {}) {
	const page = await open(options);
	await flush();
	page.memory = () => JSON.parse(page.window.localStorage.getItem('recentUploads') || 'null');
	page.recent = () => page.$$('#recentList .result-name').map(name => name.textContent);
	page.upload = async (name, id) => {
		await page.pick(name);
		await page.live()[0].finish(200, id + ':secret');
	};
	return page;
}

test('nothing is remembered before a guest agrees, then what is on the page and what comes later', async () => {
	const page = await openRecent();
	assert.equal(page.byId('recentAsk').hidden, true);
	await page.upload('a.txt', 'one');
	assert.equal(page.byId('recentAsk').hidden, false);
	assert.equal(page.memory(), null);

	await page.click('#recentYes');
	await page.upload('b.txt', 'two');
	assert.deepEqual(page.memory().files.map(file => [file.id, file.token]), [['one', 'secret'], ['two', 'secret']]);
	assert.equal(page.byId('recentUploads').hidden, true, 'what is on the page is not listed twice');
	assert.equal(page.byId('recentAskText').textContent, ENGLISH['up.recent_on'].replace(':n', '30'));

	await page.click('#clearResults');
	await page.click('#clearResults');
	assert.deepEqual(page.recent(), ['b.txt', 'a.txt']);
});

test('a refusal is remembered and can be taken back; stopping forgets the list', async () => {
	const page = await openRecent();
	await page.upload('a.txt', 'one');
	await page.click('#recentNo');
	assert.deepEqual(page.memory(), { on: false, files: [] });
	assert.equal(page.byId('recentNo').hidden, true);
	await page.click('#recentYes');
	assert.equal(page.memory().files.length, 1);
	assert.equal(page.byId('recentNo').textContent, ENGLISH['up.recent_stop']);
	await page.click('#recentNo');
	assert.deepEqual(page.memory(), { on: false, files: [] });
});

test('files of an account are not kept, they are in its panel', async () => {
	const page = await openRecent({ user: 7, seedLocal: seeded(true) });
	await page.upload('a.txt', 'one');
	assert.equal(page.byId('recentAsk').hidden, true);
	assert.deepEqual(page.memory().files, []);
});

test('one question tells which files still exist, until when, and which links are closed', async () => {
	const until = seconds() + 3 * DAY;
	const page = await openRecent({
		seedLocal: seeded(true, kept('one', { hasPassword: true }), kept('gone'), kept('over'), kept('old', { at: seconds() - 31 * DAY })),
		api: { files_state: { success: true, files: { one: { until, closed: '' }, over: { until: 0, closed: 'expired' } } } }
	});
	assert.deepEqual(page.sent('files_state').map(call => call.params.ids), ['one,gone,over']);
	assert.deepEqual(page.recent(), ['over.txt', 'one.txt']);
	assert.deepEqual(page.memory().files.map(file => file.id), ['one', 'over']);
	const [over, one] = page.$$('#recentList .recent-item').map(row => row.querySelectorAll('.option-chip').map(chip => chip.textContent));
	assert.deepEqual(over, [ENGLISH['up.recent_closed']]);
	assert.equal(one.length, 2);
	assert.equal(page.$('#recentList .result-name').getAttribute('href') || page.$('#recentList .result-name').href, '/app/f/over');
});

test('without an answer the list stays as it was', async () => {
	const page = await openRecent({ seedLocal: seeded(true, kept('one')), api: { files_state: new Error('offline') } });
	assert.deepEqual(page.recent(), ['one.txt']);
	assert.equal(page.memory().files.length, 1);
});

test('a file is deleted from the list with its own token, and the list can be cleared', async () => {
	const page = await openRecent({ seedLocal: seeded(true, kept('one'), kept('two')), api: Object.assign({ delete: { success: true } }, known('one', 'two')) });
	const remove = page.$('#recentList .danger');
	await page.click(remove);
	assert.equal(page.sent('delete').length, 0, 'the first press only asks');
	await page.click(remove);
	assert.deepEqual([page.sent('delete')[0].body.get('id'), page.sent('delete')[0].body.get('token')], ['two', 'token-two']);
	assert.deepEqual(page.recent(), ['one.txt']);
	await page.click('#recentClear');
	await page.click('#recentClear');
	assert.deepEqual(page.memory(), { on: true, files: [] });
	assert.equal(page.byId('recentUploads').hidden, true);
});

test('only the last hundred are kept, and damaged memory does not break the page', async () => {
	const many = Array.from({ length: 100 }, (_, i) => kept('f' + i));
	const page = await openRecent({ seedLocal: seeded(true, ...many), api: known(...many.map(file => file.id)) });
	await page.upload('new.txt', 'new');
	const files = page.memory().files;
	assert.deepEqual([files.length, files[0].id, files.at(-1).id], [100, 'f1', 'new']);

	for (const broken of ['{', 'null', '{"on":"yes","files":{}}', '{"on":true,"files":[null,{"id":1}]}']) {
		const other = await openRecent({ seedLocal: { recentUploads: broken } });
		assert.deepEqual([other.recent(), other.errors], [[], []], broken);
	}
});

test('a password set later is remembered as well', async () => {
	const page = await openRecent({ seedLocal: seeded(true), api: { set_file_password: { success: true, failed: [] } } });
	await page.upload('a.txt', 'one');
	await page.click('#pwbtn-one');
	page.type('pwSetInput', 'long enough');
	page.type('pwSetInput2', 'long enough');
	page.byId('pwSetForm').requestSubmit();
	await flush();
	assert.equal(page.memory().files[0].hasPassword, true);
});

test('a site without the list works as before', async () => {
	const page = await openRecent({ without: ['recentUploads', 'recentAsk'], seedLocal: seeded(true, kept('one')) });
	await page.upload('a.txt', 'two');
	assert.equal(page.cards().length, 1);
	assert.equal(page.sent('files_state').length, 0);
	assert.deepEqual(page.errors, []);
});
