'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function loadUi(html = '') {
	const page = createPage({ html });
	page.run('ui.js');
	return Object.assign(page, { toast: (...parts) => page.window.FHUi.toast(...parts), stack: () => page.$('.toast-stack').children });
}

test('a success toast uses safe text and polite status semantics', () => {
	const { toast } = loadUi();
	const item = toast('<b>saved</b>', { type: 'success' });
	assert.equal(item.getAttribute('role'), 'status');
	assert.equal(item.getAttribute('aria-live'), 'polite');
	assert.equal(item.querySelector('.toast-text').textContent, '<b>saved</b>');
	assert.equal(item.querySelector('.toast-text').children.length, 0);
	assert.ok(item.classList.contains('success'));
	assert.ok(item.querySelector('.toast-icon i').classList.contains('fa-circle-check'));
});

test('an error toast is assertive and looks like an error; an unknown type is information', () => {
	const { toast } = loadUi();
	const item = toast('failed', { type: 'error' });
	assert.equal(item.getAttribute('role'), 'alert');
	assert.equal(item.getAttribute('aria-live'), 'assertive');
	assert.ok(item.classList.contains('error'));
	assert.ok(item.querySelector('.toast-icon i').classList.contains('fa-circle-xmark'));
	assert.ok(toast('hm', { type: 'constructor' }).classList.contains('info'));
});

test('a toast for something that has no place on the page joins the others instead of breaking', () => {
	const { document, toast, stack, errors } = loadUi();
	const item = toast('copied', { type: 'copy', target: document });
	assert.equal(stack().length, 1);
	assert.equal(item.classList.contains('is-anchored'), false);
	assert.deepEqual(errors, []);
});

test('rapid autosave messages coalesce and generic bursts stay bounded', () => {
	const { toast, stack } = loadUi();
	toast('saved 1', { type: 'success', key: 'autosave' });
	toast('saved 2', { type: 'success', key: 'autosave' });
	const latest = toast('failed', { type: 'error', key: 'autosave' });
	assert.equal(stack().length, 1);
	assert.equal(latest.textContent, 'failed');
	assert.ok(latest.classList.contains('error') && !latest.classList.contains('success'));
	for (let index = 0; index < 6; index += 1) toast(`message ${index}`);
	assert.equal(stack().length, 4);
});

test('a longer message stays longer, an error at least six seconds, nothing over twelve', async () => {
	const left = async (text, type) => {
		const page = loadUi();
		const item = page.toast(text, { type });
		for (let second = 1; second <= 13; second += 1) {
			await page.timers.advance(1000);
			if (!item.classList.contains('show')) return second;
		}
		return Infinity;
	};
	assert.equal(await left('Copied', 'copy'), 3);
	assert.equal(await left('Failed', 'error'), 6);
	assert.equal(await left('x'.repeat(120), 'info'), 9);
	assert.equal(await left('x'.repeat(900), 'error'), 12);
});

test('a toast that offers something stays fifteen seconds and does it once', async () => {
	const { toast, timers, stack } = loadUi();
	const done = [];
	const item = toast('deleted', { type: 'success', action: { label: '<b>Undo</b>', run: () => done.push('back') } });
	const button = item.querySelector('.toast-action');
	assert.deepEqual([button.type, button.textContent, item.querySelector('.toast-text').textContent], ['button', '<b>Undo</b>', 'deleted']);
	await timers.advance(14000);
	assert.ok(item.classList.contains('show'));
	button.click();
	await timers.advance(500);
	assert.deepEqual([done, stack().length], [['back'], 0]);

	const other = toast('deleted', { action: { label: 'Undo', run: () => done.push('no') } });
	await timers.advance(15000);
	assert.equal(other.classList.contains('show'), false);
	assert.deepEqual(done, ['back']);
});

test('a toast under the pointer or the focus waits, and counts again afterwards', async () => {
	const { toast, timers } = loadUi();
	const item = toast('read me', { type: 'info' });
	await timers.advance(2000);
	item.dispatchEvent({ type: 'mouseenter' });
	await timers.advance(60000);
	assert.ok(item.classList.contains('show'));
	item.dispatchEvent({ type: 'mouseleave' });
	await timers.advance(2000);
	assert.ok(item.classList.contains('show'));
	await timers.advance(1000);
	assert.ok(!item.classList.contains('show'));
});

test('Escape closes one toast: the focused one, otherwise the newest', async () => {
	const { document, toast, timers, press } = loadUi();
	const [first, second, third] = ['one', 'two', 'three'].map(text => toast(text));
	await timers.advance(0);
	press('Escape', first);
	assert.deepEqual([first, second, third].map(item => item.classList.contains('show')), [false, true, true]);
	press('Escape', document.body);
	assert.deepEqual([first, second, third].map(item => item.classList.contains('show')), [false, true, false]);
});

test('an anchored toast sits next to its button', () => {
	const { toast, byId } = loadUi('<button id="copy">Copy</button>');
	byId('copy').getBoundingClientRect = () => ({ left: 100, top: 200, right: 140, bottom: 230, width: 40, height: 30 });
	const item = toast('Copied', { type: 'copy', target: byId('copy') });
	assert.ok(item.classList.contains('is-anchored') && item.classList.contains('show'));
	assert.equal(item.style.top, '162px');
	assert.equal(item.parentNode.tagName, 'BODY');
});
