'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function loadEvents(html, actions) {
	const toasts = [];
	const page = createPage({ html, globals: { t: () => 'Błąd', FHUi: { toast: (...args) => toasts.push(args) }, FHPanelActions: Object.freeze(actions) } });
	page.run('panel-events.js');
	return Object.assign(page, { toasts });
}

function fire(target, type, properties = {}) {
	const event = Object.assign({ type }, properties);
	target.dispatchEvent(event);
	return event;
}

test('declarative attributes invoke only explicit actions', () => {
	const calls = [];
	const handler = "event.preventDefault(); sample('ok', 7, this.checked); return false";
	const { $, errors } = loadEvents(`<input type="checkbox" checked data-fh-click="${handler}">`, { sample: (...args) => calls.push(args) });
	const control = $('input');
	assert.equal(control.getAttribute('data-fh-click'), handler);
	const event = fire(control, 'click');
	assert.deepEqual(JSON.parse(JSON.stringify(calls)), [['ok', 7, true]]);
	assert.equal(event.defaultPrevented, true);
	assert.equal(event._stop, true);
	assert.deepEqual(errors, []);
});

test('event delegation handles dynamically inserted declarative controls', () => {
	const calls = [];
	const { document } = loadEvents('', { dynamicAction: value => calls.push(value) });
	document.body.insertAdjacentHTML('beforeend', `<button data-fh-click="dynamicAction('created later')"></button>`);
	const button = document.querySelector('button');
	assert.equal(button.hasAttribute('onclick'), false);
	assert.equal(button.getAttribute('data-fh-click'), "dynamicAction('created later')");
	fire(button, 'click');
	assert.deepEqual(calls, ['created later']);
});

test('a form with an action is sent by the action alone, which may ask which button it was', () => {
	const calls = [];
	const { $ } = loadEvents('<form data-fh-submit="save(event.submitter, 1)"><input><button type="submit">Save</button></form><form id="plain"></form>', { save: (...args) => calls.push(args) });
	const event = fire($('form'), 'submit', { submitter: $('button') });
	assert.equal(event.defaultPrevented, true);
	assert.deepEqual(calls, [[$('button'), 1]]);
	fire($('form'), 'submit');
	assert.equal(calls[1][0], null);
	assert.ok(!fire($('#plain'), 'submit').defaultPrevented);
});

test('keydown actions are delegated without inline JavaScript', () => {
	const calls = [];
	const { $ } = loadEvents(`<input data-fh-keydown="submitPanelOnEnter(event, 'fileDownload')">`, { submitPanelOnEnter: (...args) => calls.push(args) });
	const event = fire($('input'), 'keydown', { key: 'Enter' });
	assert.equal(calls.length, 1);
	assert.equal(calls[0][0], event);
	assert.equal(calls[0][1], 'fileDownload');
});

test('a failed image hides its holder with an inline display, not the overridable hidden attribute', () => {
	const { $, errors } = loadEvents(`<div class="qr-holder"><img data-fh-error="this.parentNode.style.display='none'"></div>`, {});
	fire($('img'), 'error');
	assert.equal($('.qr-holder').style.display, 'none');
	assert.deepEqual(errors, []);
});

test('prototype functions and unsupported expressions are rejected', () => {
	const { $, errors, toasts } = loadEvents('<button data-fh-click="constructor()"></button><a data-fh-click="window.alert(1)"></a>', {});
	fire($('button'), 'click');
	fire($('a'), 'click');
	assert.equal(errors.length, 2);
	assert.equal(toasts.length, 2);
});
