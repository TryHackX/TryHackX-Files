'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const { createPage, loadPanelModule, panelScripts, readFile, templateHtml } = require('./support/page');

const box = (id, extra = '', inside = '') => `<div class="modal-bg" id="${id}" ${extra}><div class="modal"><button type="button" class="modal-close" id="${id}Cross">x</button>
	<div class="auth-message" id="${id}Message"></div><input id="${id}Field"><button type="button" id="${id}Button">OK</button>${inside}</div></div>`;
const CONFIRM = `<div class="modal-bg" id="confirmModal"><i id="confirmIcon"></i><h3 id="confirmTitle"></h3><p id="confirmMessage"></p>
	<ul id="confirmNames" hidden></ul><button id="confirmCancel">no</button><button id="confirmBtn">yes</button></div>`;

function load(html = box('planModal', 'data-guard="form"')) {
	const page = loadPanelModule('panel.js', { html: '<button id="opener">open</button>' + html + CONFIRM, loose: false });
	page.dismissed = [];
	page.$$('.modal-bg').forEach(modal => modal.addEventListener('fh:modal-dismissed', () => page.dismissed.push(modal.id)));
	page.isOpen = id => page.byId(id).classList.contains('show');
	page.beside = id => ['mousedown', 'mouseup'].forEach(type => page.byId(id).dispatchEvent({ type }));
	page.cross = id => page.window.leaveModal(page.byId(id + 'Cross'));
	page.settle = () => page.timers.advance(60);
	page.focused = () => page.document.activeElement.id;
	page.open = async (id, from) => { if (from) page.byId(from).focus(); page.window.openModal(id); await page.settle(); };
	return page;
}

test('Escape that a dialog on top already handled leaves the dialog beneath open', () => {
	const { window, press, isOpen } = load();
	window.openModal('planModal');
	press('Escape', undefined, { defaultPrevented: true });
	press('Escape', undefined, { repeat: true });
	assert.equal(isOpen('planModal'), true, 'the form being filled stays open');
	press('Escape');
	assert.equal(isOpen('planModal'), false, 'an ordinary Escape still closes it');
});

test('every dismissal of an open dialog is announced to it, once', () => {
	const { window, press, dismissed } = load();
	window.openModal('planModal');
	window.openModal('confirmModal');
	press('Escape');
	assert.deepEqual(dismissed, ['confirmModal'], 'only the top-most one');
	window.closeModal('planModal');
	window.closeModal('planModal');
	assert.deepEqual(dismissed, ['confirmModal', 'planModal'], 'closing a closed dialog says nothing');
});

test('the keyboard goes back the way it came: from the second dialog to the first, from there to the page', async () => {
	const page = load();
	await page.open('planModal', 'opener');
	assert.equal(page.focused(), 'planModalField');
	await page.open('confirmModal', 'planModalButton');
	assert.equal(page.focused(), 'confirmCancel');
	page.press('Escape');
	await page.settle();
	assert.equal(page.focused(), 'planModalButton');
	page.press('Escape');
	await page.settle();
	assert.equal(page.focused(), 'opener');
	assert.equal(page.document.body.style.overflow, '');
});

test('when the button that opened a dialog is gone the keyboard stays in the dialog beneath', async () => {
	const page = load();
	await page.open('planModal', 'opener');
	await page.open('confirmModal', 'planModalButton');
	page.byId('planModalButton').remove();
	page.press('Escape');
	await page.settle();
	assert.equal(page.focused(), 'planModalField');
});

test('a dialog closed from under another one hands over where the keyboard goes back to', async () => {
	const page = load();
	await page.open('planModal', 'opener');
	await page.open('confirmModal', 'planModalButton');
	page.window.closeModal('planModal');
	page.press('Escape');
	await page.settle();
	assert.equal(page.focused(), 'opener');

	page.byId('opener').focus();
	page.window.openModal('planModal');
	page.window.closeModal('planModal');
	await page.settle();
	assert.equal(page.focused(), 'opener', 'a dialog closed at once does not take the keyboard with it');
});

test('Tab goes round inside the dialog on top, also when the keyboard was outside of it', async () => {
	const page = load();
	await page.open('planModal', 'opener');
	page.byId('planModalButton').focus();
	page.press('Tab');
	assert.equal(page.focused(), 'planModalCross');
	page.press('Tab', undefined, { shiftKey: true });
	assert.equal(page.focused(), 'planModalButton');
	page.byId('opener').focus();
	page.press('Tab');
	assert.equal(page.focused(), 'planModalCross');
});

test('an untouched form closes at once, whichever way', () => {
	for (const way of ['beside', 'escape', 'cross']) {
		const page = load();
		page.window.openModal('planModal');
		if (way === 'beside') page.beside('planModal');
		if (way === 'escape') page.press('Escape');
		if (way === 'cross') page.cross('planModal');
		assert.equal(page.isOpen('planModal'), false, way);
	}
});

test('a form with something typed in stays after a click beside it and asks on Escape and the cross', async () => {
	const page = load();
	await page.open('planModal', 'opener');
	page.type('planModalField', 'Premium');
	page.beside('planModal');
	assert.deepEqual([page.isOpen('planModal'), page.isOpen('confirmModal')], [true, false]);
	for (const out of [() => page.press('Escape'), () => page.cross('planModal')]) {
		out();
		assert.equal(page.byId('confirmTitle').textContent, 'panel.modal.leave_title');
		page.window.closeModal('confirmModal');
		assert.equal(page.isOpen('planModal'), true);
	}
	page.press('Escape');
	await page.settle();
	page.window.confirmAction();
	await page.settle();
	assert.deepEqual([page.isOpen('planModal'), page.isOpen('confirmModal'), page.focused()], [false, false, 'opener']);

	page.window.openModal('planModal');
	page.press('Escape');
	assert.equal(page.isOpen('planModal'), false, 'opened again it is untouched');
});

test('a press that began inside the form and ended beside it closes nothing', () => {
	const page = load();
	page.window.openModal('planModal');
	page.byId('planModalField').dispatchEvent({ type: 'mousedown' });
	page.byId('planModal').dispatchEvent({ type: 'mouseup' });
	assert.equal(page.isOpen('planModal'), true);
});

test('closing after a save never asks, nor does a dialog that went on to show its result', () => {
	const page = load();
	page.window.openModal('planModal');
	page.type('planModalField', 'Premium');
	page.window.openModal('planModal');
	page.press('Escape');
	assert.deepEqual([page.isOpen('planModal'), page.isOpen('confirmModal')], [false, false]);
	page.window.openModal('planModal');
	page.type('planModalField', 'Premium');
	page.window.closeModal('planModal');
	assert.deepEqual([page.isOpen('planModal'), page.isOpen('confirmModal')], [false, false]);
});

test('while a dialog shows something for the only time, only its buttons close it', () => {
	const page = load(box('createApiKeyModal', 'data-guard="form"', '<div id="akResultView" data-guard="secret" style="display:none"><input id="akKey"></div>'));
	const said = [];
	page.window.FHUi.toast = (text, options) => said.push([text, options.type]);
	page.window.openModal('createApiKeyModal');
	page.type('createApiKeyModalField', 'laptop');
	page.byId('akResultView').style.display = '';
	page.press('Escape');
	page.beside('createApiKeyModal');
	assert.equal(page.isOpen('createApiKeyModal'), true);
	assert.deepEqual(said, [['panel.modal.only_once', 'info'], ['panel.modal.only_once', 'info']]);
	page.cross('createApiKeyModal');
	assert.equal(page.isOpen('createApiKeyModal'), false);
});

test('an error in a dialog stays until the next attempt, a success goes by itself', async () => {
	const page = load();
	page.window.openModal('planModal');
	page.window.flashMessage('planModalMessage', 'Enter the address.', 'error', 4000);
	await page.timers.advance(20000);
	assert.equal(page.byId('planModalMessage').textContent, 'Enter the address.');
	page.byId('planModalButton').click();
	assert.equal(page.byId('planModalMessage').textContent, '');

	page.window.flashMessage('planModalMessage', 'Enter the address.', 'error');
	page.press('Enter', page.byId('planModalField'));
	assert.equal(page.byId('planModalMessage').classList.contains('show'), false);

	page.window.flashMessage('planModalMessage', 'Again.', 'error');
	page.window.closeModal('planModal');
	assert.equal(page.byId('planModalMessage').textContent, '', 'opened again it is clean');

	page.window.flashMessage('planModalMessage', 'Saved.', 'success');
	await page.timers.advance(3100);
	assert.equal(page.byId('planModalMessage').textContent, '');
});

test('a question may lead to another one', async () => {
	const page = load();
	const done = [];
	page.window.showConfirm('First', 'one', () => page.window.showConfirm('Second', 'two', () => done.push('yes'), { names: ['a.txt'], more: 3 }));
	page.window.confirmAction();
	assert.equal(page.isOpen('confirmModal'), true);
	assert.equal(page.byId('confirmTitle').textContent, 'Second');
	assert.deepEqual(page.$$('#confirmNames li').map(line => line.textContent), ['a.txt', 'panel.pick.more_names {"n":3}']);
	page.window.confirmAction();
	assert.deepEqual(done, ['yes']);
	page.window.confirmAction();
	assert.deepEqual(done, ['yes'], 'a yes counts once');
});

const PANEL = path.join(__dirname, '../../src/includes/panel');
const VIEWS = fs.readdirSync(PANEL).filter(name => /^modals.*\.php$/.test(name)).map(name => readFile('src/includes/panel/' + name)).join('\n');

test('every form dialog of the panel is guarded, and every cross goes through the guard', () => {
	const guarded = Array.from(VIEWS.matchAll(/<div class="modal-bg" id="([A-Za-z]+)" data-guard="form">/g), match => match[1]);
	for (const id of ['planModal', 'groupsModal', 'adFormModal', 'manageUserModal', 'createUserModal', 'collSettingsModal', 'createWebhookModal', 'promoFormModal']) {
		assert.ok(guarded.includes(id), id);
	}
	for (const id of ['akResultView', 'whResultView', 'rcListView']) assert.match(VIEWS, new RegExp(`id="${id}" data-guard="secret"`), id);
	const crosses = VIEWS.split('\n').filter(line => line.includes('modal-close'));
	assert.ok(crosses.length > 40);
	for (const line of crosses) assert.match(line, /leaveModal\(this\)|adCropCancel\(\)/);
});

test('every dialog a script opens is in one template, exactly once', () => {
	const scripts = path.join(__dirname, '../../public/assets/js');
	const opened = new Set(fs.readdirSync(scripts).filter(name => /^panel.*\.js$/.test(name))
		.flatMap(name => Array.from(readFile('public/assets/js/' + name).matchAll(/(?:showModal|openModal)\('([A-Za-z]+)'\)/g), match => match[1])));
	for (const elsewhere of ['authModal']) opened.delete(elsewhere);
	assert.ok(opened.size > 35);
	for (const id of opened) assert.equal(VIEWS.split(`id="${id}"`).length - 1, 1, id);
});

test('the panel loads the dialogs before the script that uses them', () => {
	const order = panelScripts();
	assert.ok(order.indexOf('panel-dialogs') > order.indexOf('ui') && order.indexOf('panel-dialogs') < order.indexOf('panel'));
});

test('a search inside a form does not send it with Enter, the other fields do', () => {
	const page = createPage({ html: '<div class="modal-bg show" id="filters"><form><input type="search" id="find"><input type="text" id="name"></form></div><input type="search" id="alone">', globals: { t: key => key } });
	page.run('panel-dialogs.js');
	assert.equal(page.press('Enter', page.byId('find')).defaultPrevented, true);
	assert.ok(!page.press('Enter', page.byId('name')).defaultPrevented);
	assert.ok(!page.press('a', page.byId('find')).defaultPrevented);
	page.byId('filters').classList.remove('show');
	assert.ok(!page.press('Enter', page.byId('alone')).defaultPrevented);
});
