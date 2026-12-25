'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, readFile } = require('./support/page');

function load({ row = 'tabs', tab = 'tab', content = 900, room = 335, tabLeft = 700, active = true } = {}) {
	const page = createPage({ html: `<div class="${row}"><a class="${tab}">a</a><a class="${tab}${active ? ' active' : ''}">b</a></div>` });
	const bar = page.$('.' + row);
	Object.assign(bar, { clientWidth: room, scrollWidth: content, scrollLeft: 0, getBoundingClientRect: () => ({ left: 20 }) });
	const second = page.$$('.' + tab)[1];
	second.offsetWidth = 98;
	second.getBoundingClientRect = () => ({ left: tabLeft - bar.scrollLeft });
	page.run('panel-tabs.js');
	return Object.assign(page, { bar, second });
}

test('a scrolled-away active tab is centred, in the tabs and in the sub-tabs', () => {
	assert.equal(load().bar.scrollLeft, 700 - 20 - (335 - 98) / 2);
	assert.equal(load({ row: 'sub-tabs', tab: 'sub-tab' }).bar.scrollLeft, 700 - 20 - (335 - 98) / 2);
	assert.equal(load({ tabLeft: 40 }).bar.scrollLeft, 0, 'never to a negative place');
	assert.equal(load({ active: false }).bar.scrollLeft, 0);
});

test('the position is settled again once late fonts have widened the tabs', () => {
	const { bar, second, window } = load();
	second.offsetWidth = 110;
	second.getBoundingClientRect = () => ({ left: 760 - bar.scrollLeft });
	window.dispatchEvent({ type: 'load' });
	assert.equal(bar.scrollLeft, 760 - 20 - (335 - 110) / 2);
});

test('a row fades out only on the side where there is more of it', () => {
	const { bar, document } = load({ tabLeft: 40 });
	const scrolled = to => { bar.scrollLeft = to; bar.dispatchEvent({ type: 'scroll' }); document.dispatchEvent({ type: 'scroll', target: bar }); return bar.dataset.more; };
	assert.equal(bar.dataset.more, 'right');
	assert.equal(scrolled(200), 'both');
	assert.equal(scrolled(565), 'left');
	assert.equal(scrolled(0), 'right');
	assert.equal(load({ room: 900, tabLeft: 40 }).bar.dataset.more, undefined, 'everything fits');
});

test('on phones the tabs, the sub-tabs and the sorting row of a list keep to one row', () => {
	const phone = readFile('public/assets/css/panel.css').match(/@media \(max-width: 600px\) \{([\s\S]*?)\n\}/);
	assert.match(phone[1], /\.tabs,\s*\.sub-tabs\s*\{[^}]*flex-wrap:\s*nowrap;[^}]*overflow-x:\s*auto;/);
	assert.match(readFile('public/assets/css/panel-tables.css'), /\.as-cards > thead > tr\s*\{[^}]*overflow-x:\s*auto;/);
});
