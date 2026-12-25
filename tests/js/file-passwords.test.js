'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, loadPanelModule } = require('./support/page');

const text = (key, params) => (params ? key + ' ' + JSON.stringify(params) : key);
const FHCaptcha = { withProof: async send => {
	const answer = await send('');
	return answer.require_captcha ? send('PROOF') : answer;
} };
const FILES = [{ id: 'f1', name: 'one.pdf' }, { id: 'f2', name: 'two.pdf' }, { id: 'f3', name: 'three.pdf' }];

function type(input, value) {
	input.value = value;
	input.dispatchEvent({ type: 'input' });
}

function fields(list) {
	const page = createPage({ html: '<div id="holder"></div>', globals: { t: text, FHUi: { addEyes() {} } } });
	page.run('api.js', 'file-passwords.js');
	const form = page.window.FHFilePasswords.mount(page.byId('holder'), list);
	return Object.assign(page, { form, inputs: page.$$('#holder input') });
}

test('one common field fills the empty ones and never a field typed by hand', () => {
	const { form, inputs, $$ } = fields(FILES);
	assert.equal(inputs.length, 4);
	const [common, one, two, three] = inputs;
	assert.deepEqual($$('#holder label').map(label => label.textContent), ['fpw.same', 'one.pdf', 'two.pdf', 'three.pdf']);
	assert.ok($$('#holder label').every((label, i) => label.htmlFor === inputs[i].id));
	type(two, 'own');
	type(common, 'shared');
	assert.deepEqual({ ...form.values() }, { f1: 'shared', f2: 'own', f3: 'shared' });
	type(three, '');
	type(common, 'changed');
	assert.deepEqual({ ...form.values() }, { f1: 'changed', f2: 'own', f3: 'changed' }, 'an emptied field follows the common one again');
	assert.equal(one.value, 'changed');
	assert.equal(fields(FILES.slice(0, 1)).inputs.length, 1, 'one file needs no common field');
});

test('wrong passwords are marked, and may be left out', () => {
	const { form, inputs, document } = fields(FILES);
	const [common, one, two] = inputs;
	type(common, 'guess');
	form.markWrong([{ id: 'f2' }]);
	assert.equal(two.getAttribute('aria-invalid'), 'true');
	assert.equal(document.getElementById(two.getAttribute('aria-describedby')).hidden, false);
	assert.equal(one.getAttribute('aria-invalid'), 'false');
	form.dropWrong();
	assert.deepEqual({ ...form.values() }, { f1: 'guess', f3: 'guess' });
	assert.equal(two.getAttribute('aria-invalid'), 'false');
	type(two, 'again');
	form.markWrong([{ id: 'f2' }]);
	type(two, 'again!');
	assert.equal(two.getAttribute('aria-invalid'), 'false', 'typing takes the mark off');
});

test('many passwords are sent in steps, with the wait the server asks for', async () => {
	const answers = [
		{ success: false, continue: true, checked: 30, left: 50 },
		{ __status: 429, success: false, continue: true, checked: 30, left: 20, retry_after: 2 },
		{ success: true, token: 'T' }
	];
	const page = createPage({ globals: { t: text }, api: { zip: () => answers.shift() } });
	page.run('api.js', 'file-passwords.js');
	const said = [];
	let done = null;
	page.window.FHFilePasswords.send('zip', { id: 'c' }, line => said.push(line)).then(answer => { done = answer; });
	await page.flush();
	assert.equal(page.sent('zip').length, 2);
	assert.match(said.at(-1), /fpw\.wait \{"seconds":2,"n":20\}/);
	await page.timers.advance(1000);
	assert.match(said.at(-1), /"seconds":1/);
	await page.timers.advance(1000);
	assert.equal(done.token, 'T');
	assert.deepEqual(page.sent('zip').map(call => call.body), [{ id: 'c' }, { id: 'c' }, { id: 'c' }]);
});

test('closing the dialog stops the steps', async () => {
	const page = createPage({ globals: { t: text }, api: { zip: { success: false, continue: true, left: 9, retry_after: 30 } } });
	page.run('api.js', 'file-passwords.js');
	let open = true;
	let ended = false;
	page.window.FHFilePasswords.send('zip', {}, () => {}, () => !open).then(() => { ended = true; });
	await page.flush();
	open = false;
	await page.timers.advance(1000);
	assert.equal(ended, true);
	assert.equal(page.sent('zip').length, 1);
});

function collectionPage(api) {
	const page = createPage({
		html: `<div id="collectionBootstrap"></div><a href="#" id="get" data-collection-download>zip</a>
			<div id="collMembersModal"><form id="collMembersForm"><div id="collMemberPasswordList"></div>
			<div id="collMembersMessage" hidden></div><button type="button" id="collMembersSkip" hidden>skip</button>
			<button type="submit" id="go">go</button></form></div>`,
		href: 'https://files.example/collection.php?id=abc',
		globals: { t: text, FHCaptcha },
		api
	});
	page.byId('collectionBootstrap').dataset.config = JSON.stringify({ collectionId: 'abc', zipUrl: 'https://files.example/api/collection?id=abc' });
	const toasts = [];
	page.run('util.js', 'api.js');
	page.window.FHUi = { addEyes() {}, toast: message => toasts.push(message), singleFlight: (_key, task) => Promise.resolve(task()) };
	page.run('file-passwords.js', 'collection.js');
	return Object.assign(page, {
		toasts,
		click: async id => { page.byId(id).dispatchEvent({ type: 'click', bubbles: true }); await page.flush(); },
		submit: async () => { page.byId('collMembersForm').dispatchEvent({ type: 'submit', bubbles: true }); await page.flush(); }
	});
}

test('one mistyped password downloads nothing until it is corrected or left out', async () => {
	const needs = { success: false, require_member_passwords: true, protected: FILES.slice(0, 2) };
	const wrong = { success: false, wrong: [FILES[1]], error: 'Wrong password for: two.pdf' };
	const page = collectionPage({
		collection_zip_token: call => (!call.body.confirm_member_passwords ? needs
			: call.body.passwords.f2 === 'typo' ? wrong : { success: true, token: 'DT', member_token: 'M', skipped: call.body.passwords.f2 ? [] : ['two.pdf'] })
	});
	await page.click('get');
	const [, one, two] = page.$$('#collMemberPasswordList input');
	type(one, 'good');
	type(two, 'typo');
	await page.submit();
	assert.deepEqual(page.location.assigned, []);
	assert.equal(page.byId('collMembersModal').classList.contains('show'), true);
	assert.equal(page.byId('collMembersMessage').textContent, 'Wrong password for: two.pdf');
	assert.equal(two.getAttribute('aria-invalid'), 'true');
	assert.equal(page.byId('collMembersSkip').hidden, false);

	await page.click('collMembersSkip');
	assert.deepEqual(page.sent('collection_zip_token').at(-1).body.passwords, { f1: 'good' });
	assert.equal(page.location.assigned.length, 1);
	assert.match(page.location.assigned[0], /dt=DT&m=M/);
	assert.deepEqual(page.toasts, ['collection.skipped_protected {"n":1}']);
	assert.equal(page.byId('collMembersModal').classList.contains('show'), false);
});

const PANEL_HTML = `<table><tbody id="filesBody"></tbody></table><div id="collLockedModal"><div id="clLockedMessage"></div><div id="clLockedList"></div><button id="clSkipBtn" hidden></button></div>
	<div id="collZipModal"><p id="czIntro"></p><div id="czError"></div><div id="czCollectionPasswordWrap"><input id="czPassword"></div>
	<div id="czMemberPasswords" hidden></div><button id="czSkipBtn" hidden></button><button id="czSubmitBtn"></button></div>`;
const panel = api => loadPanelModule(['file-passwords.js', 'panel-files.js'], { html: PANEL_HTML, api, globals: { FHCaptcha } });

test('the panel checks the passwords before it asks for the name of the new collection', async () => {
	const page = panel({
		list: { success: true, files: FILES.slice(0, 2), total: 2 },
		check_files_protected: { success: true, protected: FILES.slice(0, 2) },
		create_collection_from_all: call => (call.body.passwords.f2 === 'typo' ? { success: false, wrong: [FILES[1]], error: 'wrong: two.pdf' } : { success: true, rejected: [] })
	});
	const { files } = page;
	await files.loadFiles();
	page.tick('f1', 'f2');
	await files.openCollectionFromAll();
	const [, one, two] = page.$$('#clLockedList input');
	type(one, 'good');
	type(two, 'typo');
	await files.continueLockedFiles();
	assert.equal(page.sent('create_collection_from_all')[0].body.check_only, true);
	assert.deepEqual(page.closed, [], 'the dialog stays');
	assert.equal(two.getAttribute('aria-invalid'), 'true');
	assert.equal(page.byId('clSkipBtn').hidden, false);
	await files.continueLockedFiles(true);
	assert.deepEqual(page.sent('create_collection_from_all')[1].body.passwords, { f1: 'good' });
	assert.deepEqual(page.closed, ['collLockedModal']);
	assert.equal(page.opened.at(-1), 'createCollectionModal');
});

test('a collection with its own password still asks for files protected later', async () => {
	const page = panel({
		admin_collections: { success: true, total: 1, collections: [{ id: 'abc', name: 'c', hasPassword: true, zipUrl: 'https://files.example/api/collection?id=abc' }] },
		verify_collection_password: { success: true },
		collection_zip_token: call => (call.body.confirm_member_passwords
			? { success: true, token: 'DT', unlock: 'CT', member_token: 'M', skipped: [] }
			: { success: false, require_member_passwords: true, protected: FILES.slice(0, 1) })
	});
	const { files } = page;
	page.document.add('tbody', 'adminCollectionsBody');
	await files.loadAdminCollections();
	await files.downloadCollection('abc', true);
	page.byId('czPassword').value = 'collection password';
	await files.submitCollectionZipPassword();
	const [only] = page.$$('#czMemberPasswords input');
	type(only, 'member');
	await files.submitCollectionZipPassword();
	const sent = page.sent('collection_zip_token').map(call => call.body);
	assert.deepEqual(sent[1].passwords, { f1: 'member' });
	const url = new URL(page.location.assigned.at(-1));
	assert.deepEqual(['dt', 't', 'm'].map(name => url.searchParams.get(name)), ['DT', 'CT', 'M']);
});
