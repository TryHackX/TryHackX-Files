'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { flush } = require('./support/page');
const { open } = require('./support/upload-page');

const fileOf = (name, extra = {}) => new File(['content of ' + name], name, Object.assign({ lastModified: 5, type: 'text/plain' }, extra));
const fileEntry = (name, path) => ({ isDirectory: false, name, fullPath: path, file: found => found(fileOf(name)) });

function folder(name, tree, parent = '', batch = 2) {
	const fullPath = parent + '/' + name;
	const entries = Object.entries(tree).map(([child, inside]) => (inside ? folder(child, inside, fullPath, batch) : fileEntry(child, fullPath + '/' + child)));
	return {
		isDirectory: true, name, fullPath,
		createReader: () => {
			let place = 0;
			return { readEntries: found => { found(entries.slice(place, place + batch)); place += batch; } };
		}
	};
}

const itemOf = thing => ({ kind: 'file', webkitGetAsEntry: () => (thing.isDirectory ? thing : null), getAsFile: () => (thing.isDirectory ? null : thing) });

async function openSources(options = {}) {
	const page = await open(Object.assign({ user: 7 }, options));
	page.window.File = File;
	page.drop = async (...things) => {
		page.document.dispatchEvent({ type: 'drop', dataTransfer: { types: ['Files'], items: things.map(itemOf), files: [] }, preventDefault() {} });
		await flush(20);
	};
	page.paste = async (things, { types = ['Files'], target = page.document.body } = {}) => {
		const event = { type: 'paste', bubbles: true, clipboardData: { types, items: things.map(itemOf), files: things }, preventDefault() { this.stopped = true; } };
		target.dispatchEvent(event);
		await flush();
		return Boolean(event.stopped);
	};
	page.names = () => page.rows().map(row => row.querySelector('.file-name').textContent);
	page.finishAll = async () => {
		for (let i = 0; page.live().length && i < 50; i += 1) await page.live()[0].finish(200, `id${page.requests.length}x${i}:t`);
	};
	return page;
}

const HOLIDAY = { 'a.jpg': null, 'Thumbs.db': null, '.DS_Store': null, day2: { 'a.jpg': null, 'b.jpg': null, empty: {} } };

test('a dropped folder is sent file by file, without the files of the system', async () => {
	const page = await openSources();
	await page.drop(folder('Holiday', HOLIDAY), fileOf('loose.txt'));
	assert.deepEqual(page.names(), ['loose.txt', 'a.jpg', 'a.jpg', 'b.jpg'], 'two files of one name in two folders are two files');
	assert.equal(page.rows()[2].querySelector('.file-name').title, 'Holiday/day2/a.jpg');
});

test('a signed-in person is offered a collection named after the folder, once all of it is there', async () => {
	const page = await openSources({ api: { user_create_collection: { success: true, url: '/app/c/k1', id: 'k1' } } });
	await page.drop(folder('Holiday', HOLIDAY), fileOf('loose.txt'));
	assert.equal(page.$('.folder-prompt'), null);
	await page.finishAll();
	assert.match(page.$('.folder-prompt').textContent, /“Holiday”.*files: 3/);
	await page.click('.folder-prompt .login-prompt-btn');
	assert.deepEqual([page.byId('collName').value, page.byId('collCount').textContent], ['Holiday', '3']);
	page.byId('collForm').requestSubmit();
	await flush();
	assert.equal(page.sent('user_create_collection')[0].body.file_ids.length, 3);
	assert.equal(page.$('.folder-prompt'), null);
});

test('no collection is offered to a guest, for one file, or after the offer was closed', async () => {
	const guest = await openSources({ user: 0 });
	await guest.drop(folder('Holiday', HOLIDAY));
	await guest.finishAll();
	assert.equal(guest.$('.folder-prompt'), null);

	const page = await openSources();
	await page.drop(folder('One', { 'a.txt': null }), folder('Two', { 'b.txt': null, 'c.txt': null }));
	await page.finishAll();
	assert.equal(page.$$('.folder-prompt').length, 1);
	await page.click('.folder-prompt .btn-icon');
	await page.pick('later.txt');
	await page.finishAll();
	assert.equal(page.$$('.folder-prompt').length, 0);
});

test('too many files, an empty folder and one that cannot be read are refused before anything starts', async () => {
	const page = await openSources({ config: { batchFiles: 3 } });
	const many = names => Object.fromEntries(names.map(name => [name, null]));
	const refused = async (reason, ...things) => {
		await page.drop(...things);
		assert.match(page.toasts().at(-1), reason);
	};
	await refused(/“Big”.*3 files/, folder('Big', { in: many(['1', '2']), out: many(['3', '4']) }));
	await refused(/“No more”/, folder('Fits', many(['5', '6'])), folder('No more', many(['7', '8'])));
	await refused(/“Empty”/, folder('Empty', { 'Thumbs.db': null }));
	await refused(/“Locked”/, { isDirectory: true, name: 'Locked', createReader: () => ({ readEntries: (_found, failed) => failed(new Error('no')) }) });
	await refused(/3 files/, ...['9', '10', '11', '12'].map(name => fileOf(name)));
	assert.deepEqual(page.names(), ['5', '6']);
});

test('a chosen folder works like a dropped one', async () => {
	const page = await openSources();
	const input = page.byId('folderInput');
	input.files = [['a.txt', 'Trip/a.txt'], ['b.txt', 'Trip/in/b.txt'], ['desktop.ini', 'Trip/desktop.ini']].map(([name, path]) => Object.assign(fileOf(name), { webkitRelativePath: path }));
	input.dispatchEvent({ type: 'change' });
	await flush();
	assert.deepEqual(page.names(), ['a.txt', 'b.txt']);
	await page.finishAll();
	assert.match(page.$('.folder-prompt').textContent, /“Trip”/);
	await page.drop(folder('Trip', { 'a.txt': null, in: { 'b.txt': null } }));
	assert.equal(page.names().length, 2, 'the same folder again, dropped this time');
});

test('a picture from the clipboard gets a name with the time, a copied file keeps its own', async () => {
	const page = await openSources();
	const now = page.window.Date.now();
	assert.equal(await page.paste([fileOf('image.png', { lastModified: now, type: 'image/png' })]), true);
	await page.paste([fileOf('report.pdf', { lastModified: now }), fileOf('image.png', { lastModified: now - 86400000 })]);
	const [picture, ...copied] = page.names();
	assert.match(picture, /^Pasted picture \d{4}-\d\d-\d\d \d\d-\d\d-\d\d\.png$/);
	assert.deepEqual(copied, ['report.pdf', 'image.png']);
});

test('pasting text into a field and pasting over a dialog are left alone', async () => {
	const page = await openSources();
	const picture = [fileOf('image.png', { lastModified: page.window.Date.now() })];
	assert.equal(await page.paste(picture, { types: ['text/plain', 'Files'], target: page.byId('uoPassword') }), false);
	assert.equal(await page.paste([], { types: ['text/plain'] }), false);
	page.byId('qrOverlay').classList.add('show');
	assert.equal(await page.paste(picture), false);
	assert.deepEqual(page.names(), []);
});

test('a site that takes no folders says so and does not listen to the clipboard', async () => {
	const page = await openSources({ config: { folders: false }, without: ['folderInput', 'folderBtn'] });
	await page.drop(folder('Holiday', HOLIDAY), fileOf('loose.txt'));
	assert.deepEqual(page.names(), ['loose.txt']);
	assert.match(page.toasts()[0], /“Holiday” is a folder/);
	assert.equal(await page.paste([fileOf('image.png')]), false);
});
