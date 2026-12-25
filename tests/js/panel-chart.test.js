'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

const DAYS = Array.from({ length: 30 }, (_, i) => 'day ' + (i + 1));

function open(width = 660, more = {}) {
	const page = createPage({ html: '<div id="chart">loading</div><div id="other"></div>', globals: { t: key => key } });
	page.run('util.js', 'panel-chart.js');
	const holder = page.byId('chart');
	holder.clientWidth = width;
	const chart = Object.assign({
		name: 'Traffic', points: DAYS, marks: fits => page.window.FHPanelChart.some(DAYS, fits), format: value => value + ' B',
		series: [{ name: 'Up', values: DAYS.map((_, i) => i + 1) }, { name: 'Down', values: DAYS.map(() => 2), color: 'success' }]
	}, more);
	page.window.FHPanelChart.draw(holder, chart);
	const picture = holder.querySelector('svg');
	picture.getBoundingClientRect = () => ({ left: 100, width: width });
	return Object.assign(page, {
		holder, chart, value: () => holder.querySelector('.chart-value').textContent,
		point: (type, place, extra = {}) => picture.dispatchEvent(Object.assign({ type, clientX: 100 + 62 + (place + 0.5) * (width - 74) / DAYS.length, pointerType: 'mouse' }, extra)),
		key: key => page.press(key, holder)
	});
}

test('the chart is drawn in the width it has, with as many names under it as fit', () => {
	const names = page => page.$$('#chart text').filter(text => text.getAttribute('text-anchor') === 'middle').length;
	const phone = open(285);
	assert.equal(phone.$('#chart svg').getAttribute('viewBox'), '0 0 285 190');
	assert.ok(names(phone) >= 3 && names(phone) <= 4, String(names(phone)));
	const wide = open(1100);
	assert.equal(wide.$('#chart svg').getAttribute('viewBox'), '0 0 1100 300');
	assert.ok(names(wide) > 10);
});

test('the sums stand under it until a place is pointed at', () => {
	const page = open();
	assert.equal(page.value(), 'panel.chart.all · Up: 465 B · Down: 60 B');
	page.point('pointermove', 4);
	assert.equal(page.value(), 'day 5 · Up: 5 B · Down: 2 B');
	assert.equal(page.$('.chart-place').hasAttribute('hidden'), false);
	page.holder.dispatchEvent({ type: 'pointerout', pointerType: 'mouse', relatedTarget: page.byId('other') });
	assert.equal(page.value(), 'panel.chart.all · Up: 465 B · Down: 60 B');
	page.point('click', 9, { pointerType: 'touch' });
	page.holder.dispatchEvent({ type: 'pointerout', pointerType: 'touch', relatedTarget: null });
	assert.equal(page.value(), 'day 10 · Up: 10 B · Down: 2 B', 'after a tap it stays');
});

test('the arrow keys walk through the places, and stop at the ends', () => {
	const page = open();
	const at = () => page.value().split(' · ')[0];
	page.key('ArrowLeft');
	assert.equal(at(), 'day 30', 'the newest first');
	page.key('ArrowRight');
	assert.equal(at(), 'day 30');
	page.key('ArrowLeft');
	assert.equal(at(), 'day 29');
	page.key('Home');
	page.key('ArrowLeft');
	assert.equal(at(), 'day 1');
	assert.equal(page.key('Escape').defaultPrevented, true);
	assert.equal(at(), 'panel.chart.all');
	assert.ok(!page.key('Escape').defaultPrevented, 'nothing to leave: the key is somebody else\'s');
	assert.ok(!page.key('a').defaultPrevented);
});

test('a screen reader gets a name and a table; what the server wrote stays text', () => {
	const page = open(660, { points: ['<img src=x>', 'b'], marks: () => ['<b>', ''], series: [{ name: '<i>Up</i>', values: [1, 2] }, { name: 'Clicks', values: [3], line: true, format: value => value + '×' }] });
	assert.deepEqual([page.holder.getAttribute('role'), page.holder.getAttribute('aria-label'), page.holder.tabIndex], ['group', 'Traffic', 0]);
	assert.deepEqual(page.$$('#chart tr').map(row => row.children.map(cell => cell.textContent)), [['', '<i>Up</i>', 'Clicks'], ['<img src=x>', '1 B', '3×'], ['b', '2 B', '0×']]);
	assert.equal(page.$$('#chart img, #chart i, #chart b').length, 0);
	assert.equal(page.$$('#chart path').length, 1);
	assert.equal(page.value(), 'panel.chart.all · <i>Up</i>: 3 B · Clicks: 3×');
});

test('a message in its place is no chart any more', () => {
	const page = open();
	page.window.FHPanelChart.clear(page.holder, 'No data');
	assert.deepEqual([page.holder.textContent, page.holder.hasAttribute('role'), page.holder.hasAttribute('tabindex'), page.holder.classList.contains('chart')], ['No data', false, false, false]);
	page.key('ArrowLeft');
	assert.equal(page.holder.textContent, 'No data');
	assert.deepEqual(page.errors, []);
});
