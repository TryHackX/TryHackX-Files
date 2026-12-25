'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

const MESSAGES = JSON.stringify({ valid: 'Code :pct%', validPlan: 'Only for :plan, :pct%', invalid: 'Unknown code', busy: 'Reserved now', connectionError: 'No connection' }).replace(/"/g, '&quot;');
const card = id => `<div class="plan" data-plan-price="${id}"><strong>19,00 PLN</strong></div>
	<form class="plan-checkout-form" method="post" action="/api.php?action=checkout&plan=${id}" data-plan-id="${id}"><button type="submit">Buy</button></form>`;

function pricing(answers = {}) {
	const page = createPage({
		html: `<div id="premiumBootstrap" data-messages="${MESSAGES}"></div>${card(1)}${card(2)}<input id="promoInput"><button id="promoApply" type="button">Apply</button><p id="promoStatus"></p>`,
		api: answers
	});
	page.run('util.js', 'api.js', 'premium.js');
	page.sentForms = [];
	page.$$('form').forEach(form => { form.submit = () => page.sentForms.push(form.getAttribute('action')); });
	page.submit = async (index) => {
		const form = page.$$('form')[index];
		const event = { type: 'submit', cancelable: true, prevented: false, preventDefault() { this.prevented = true; } };
		form.dispatchEvent(event);
		if (!event.prevented) page.sentForms.push(form.getAttribute('action'));
		await page.flush();
		return event;
	};
	return page;
}

test('a code typed but not applied is checked before the payment starts', async () => {
	const page = pricing({ promo_check: { success: true, valid: true, code: 'SPRING', scope: 'all', percentOff: 20, prices: { 1: '15,20 PLN', 2: '40,00 PLN' } } });
	page.byId('promoInput').value = 'spring ';
	await page.submit(0);
	assert.deepEqual(page.sent('promo_check').map(call => call.params.code), ['SPRING']);
	assert.deepEqual(page.sentForms, ['/api.php?action=checkout&plan=1&code=SPRING']);
	assert.equal(page.$('[data-plan-price="1"] .plan-price-new').textContent, '15,20 PLN');
	assert.ok(page.$('[data-plan-price="2"]').classList.contains('is-reduced'));
});

test('a wrong or reserved code stops the payment and says why', async () => {
	for (const [answer, text] of [
		[{ success: true, valid: false }, 'Unknown code'],
		[{ success: true, valid: false, busy: true }, 'Reserved now'],
		[{ success: false }, 'No connection'],
		[new Error('offline'), 'No connection']
	]) {
		const page = pricing({ promo_check: answer });
		page.byId('promoInput').value = 'WRONG';
		await page.submit(0);
		assert.deepEqual(page.sentForms, [], text);
		assert.equal(page.byId('promoStatus').textContent, text);
		assert.equal(page.$('form button').disabled, false, 'the buyer can try again');
		assert.equal(page.document.activeElement.id, 'promoInput');
	}
});

test('a code for one plan changes only that plan', async () => {
	const page = pricing({ promo_check: { success: true, valid: true, code: 'ONLY2', scope: 'plan', planName: 'Pro', percentOff: 50, prices: { 2: '25,00 PLN' } } });
	page.byId('promoInput').value = 'ONLY2';
	page.byId('promoApply').click();
	await page.flush();
	assert.equal(page.byId('promoStatus').textContent, 'Only for Pro, 50%');
	assert.equal(page.$('[data-plan-price="1"] .plan-price-new'), null);
	assert.deepEqual(page.$$('form').map(form => form.getAttribute('action')), ['/api.php?action=checkout&plan=1', '/api.php?action=checkout&plan=2&code=ONLY2']);

	page.type('promoInput', 'ONLY');
	assert.equal(page.$('[data-plan-price="2"] .plan-price-new'), null, 'an edited code takes the discount away');
	assert.deepEqual(page.$$('form').map(form => form.getAttribute('action')), ['/api.php?action=checkout&plan=1', '/api.php?action=checkout&plan=2']);
});

test('buying is one request, however often the button is pressed, and works again after coming back', async () => {
	const page = pricing();
	await page.submit(0);
	assert.equal((await page.submit(0)).prevented, true);
	assert.equal(page.sentForms.length, 1);
	assert.equal(page.$('form button').disabled, true);
	page.window.dispatchEvent({ type: 'pageshow' });
	assert.equal(page.$('form button').disabled, false);
	await page.submit(0);
	assert.equal(page.sentForms.length, 2);
});

function waiting(answers, markup = '<div class="premium-notice is-info" data-order="fh-1"><i class="fa-solid fa-clock"></i><span>Waiting</span></div>') {
	const page = createPage({ html: markup, api: { order_status: answers } });
	page.run('util.js', 'api.js', 'order-status.js');
	return page;
}

test('the page waits for the payment and then says what happened', async () => {
	const pending = { success: true, state: 'pending', kind: 'info', icon: 'fa-clock', text: 'Waiting' };
	const page = waiting([pending, pending, { success: true, state: 'done', kind: 'success', icon: 'fa-circle-check', text: 'Your plan is on' }]);
	await page.timers.advance(10000);
	assert.equal(page.sent('order_status').length, 2);
	assert.equal(page.$('span').textContent, 'Waiting');
	await page.timers.advance(5000);
	assert.equal(page.$('span').textContent, 'Your plan is on');
	assert.equal(page.$('i').className, 'fa-solid fa-circle-check');
	assert.equal(page.$('div').className, 'premium-notice is-success');
	assert.equal(page.sent('order_status')[0].params.order, 'fh-1');
	await page.timers.advance(60000);
	assert.equal(page.sent('order_status').length, 3, 'it stops asking');
});

test('it gives up after a minute, sooner when the server is silent', async () => {
	const pending = waiting({ success: true, state: 'pending' });
	await pending.timers.advance(300000);
	assert.equal(pending.sent('order_status').length, 12);
	const silent = waiting(new Error('offline'));
	await silent.timers.advance(300000);
	assert.equal(silent.sent('order_status').length, 6);
	const nothing = waiting({}, '<div class="premium-notice">Hello</div>');
	await nothing.timers.advance(60000);
	assert.deepEqual(nothing.calls, []);
});

test('the same script serves the notice in the panel', async () => {
	const page = waiting({ success: true, state: 'held', kind: 'warning', icon: 'fa-circle-exclamation', text: 'Being checked' }, '<div class="alert alert-info" data-order="fh-2"><i class="x"></i><span>Waiting</span></div>');
	await page.timers.advance(5000);
	assert.equal(page.$('div').className, 'alert alert-warning');
	assert.equal(page.$('span').textContent, 'Being checked');
});

test('going to a payment sends one form, with the token and a key against doubles', () => {
	const page = createPage({ html: '<main></main>' });
	page.window.CSRF_TOKEN = 'token-1';
	page.run('util.js', 'api.js');
	const sent = [];
	const create = page.document.createElement.bind(page.document);
	page.document.createElement = name => Object.assign(create(name), name === 'form' ? { submit() { sent.push(this); } } : {});
	const go = () => page.window.FHApi.navigatePost('ad_checkout', { ad: 5 });
	assert.equal(go(), true);
	assert.equal(go(), false);
	assert.equal(sent.length, 1);
	const fields = Object.fromEntries(sent[0].elements.map(field => [field.name, field.value]));
	assert.equal(fields._csrf, 'token-1');
	assert.match(fields._idempotency_key, /^[0-9a-f-]{32,36}$/);
	page.window.dispatchEvent({ type: 'pageshow' });
	assert.equal(go(), true, 'after coming back the buyer can go again');
});
