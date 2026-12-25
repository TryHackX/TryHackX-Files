'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function open(chosen, device = 'dark') {
	const listeners = [];
	const media = { matches: device === 'light', addEventListener: (_type, listener) => listeners.push(listener) };
	const page = createPage({ html: '<button data-fh-action="toggle-theme" title="Theme"></button>', dictionary: { 'nav.theme': 'Theme: :theme', 'theme.auto': 'as on this device', 'theme.light': 'light', 'theme.dark': 'dark' }, globals: { matchMedia: query => { assert.equal(query, '(prefers-color-scheme: light)'); return media; } } });
	page.document.documentElement.setAttribute('data-theme', chosen);
	if (chosen === 'light') page.document.documentElement.classList.add('light');
	page.run('theme.js', 'bootstrap.js', 'ui.js');
	const light = () => page.document.documentElement.classList.contains('light');
	return Object.assign(page, {
		light,
		press: () => [page.window.FHUi.toggleTheme(), light()],
		device: name => { media.matches = name === 'light'; listeners.forEach(listener => listener()); }
	});
}

test('without a choice the page looks as the device does, also when that changes', () => {
	assert.equal(open('auto', 'light').light(), true);
	const page = open('auto', 'dark');
	assert.equal(page.light(), false);
	page.device('light');
	assert.equal(page.light(), true);
});

test('a chosen theme does not care about the device', () => {
	const light = open('light', 'dark');
	assert.equal(light.light(), true);
	light.device('light');
	light.device('dark');
	assert.equal(light.light(), true);
	const dark = open('dark', 'light');
	assert.equal(dark.light(), false);
});

test('the name of the theme stands at the button that was pressed, one message however quickly it is pressed', () => {
	const page = open('auto', 'dark');
	const press = () => page.$('button').dispatchEvent({ type: 'click', bubbles: true });
	press();
	press();
	assert.deepEqual(page.$$('.toast-item').map(item => [item.querySelector('.toast-text').textContent, item.classList.contains('is-anchored')]), [['Theme: dark', true]]);
	assert.equal(page.$$('.toast-stack .toast-item').length, 0, 'nothing at the bottom of the page');
});

test('the button goes to the other theme, back, and to the device; each press is remembered and said', () => {
	const page = open('auto', 'dark');
	assert.deepEqual(page.press(), ['light', true]);
	assert.match(page.document.cookie, /^theme=light; path=\/; max-age=31536000; SameSite=Lax/);
	assert.equal(page.$('button').title, 'Theme: light');
	assert.deepEqual(page.press(), ['dark', false]);
	assert.deepEqual(page.press(), ['auto', false]);
	assert.match(page.document.cookie, /^theme=auto;/);
	assert.match(page.$('.toast-stack').textContent, /Theme: as on this device/);

	const bright = open('auto', 'light');
	assert.deepEqual([bright.press(), bright.press(), bright.press()], [['dark', false], ['light', true], ['auto', true]], 'on a light device the first press shows the dark one');
});
