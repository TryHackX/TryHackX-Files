'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule } = require('./support/page');

const HTML = `<b id="mailWaiting"></b><small id="mailOldest"></small><b id="mailSentToday"></b><b id="mailDead"></b>
	<button id="mailTest"></button><button id="mailResend" hidden></button><div id="mailTestMessage"></div><table><tbody id="mailFailuresBody"></tbody></table>`;
const failure = { id: 1, to_email: 'reader@example.test', subject: '<b>Hi</b>', status: 'dead', attempts: 21, last_error: '550 No such <user>', updated_at: 1766618400, next_attempt_at: 1766618400 };
const queue = (extra = {}) => Object.assign({ success: true, waiting: 3, oldest: 1766618400, sent_today: 1234, dead: 1, failures: [failure], test: null }, extra);
const load = api => loadPanelModule('panel-mail.js', { tab: 'settings', loose: false, html: HTML, api });

async function sendTest(states, answer = { success: true, test: 'k1', email: 'me@example.test' }) {
	const left = [...states];
	const page = load({ admin_mail_test: answer, admin_mail_queue: call => queue({ test: call.params.test ? (left.length > 1 ? left.shift() : left[0]) : null }) });
	const done = page.window.FHPanelMail.sendTestMail();
	for (let i = 0; i < 40; i++) await page.timers.advance(2000);
	await done;
	return page;
}

test('the queue shows its numbers, and why a message did not go', async () => {
	const page = load({ admin_mail_queue: queue() });
	await page.window.FHPanelMail.loadMailQueue();
	assert.deepEqual(['mailWaiting', 'mailSentToday', 'mailDead'].map(id => page.byId(id).textContent), ['3', '1,234', '1']);
	assert.equal(page.byId('mailResend').hidden, false);
	assert.match(page.byId('mailFailuresBody').textContent, /550 No such <user>[\s\S]*panel\.mail\.given_up/);
	assert.equal(page.$$('#mailFailuresBody b, #mailFailuresBody user').length, 0);

	const calm = load({ admin_mail_queue: queue({ waiting: 0, oldest: 0, dead: 0, failures: [] }) });
	await calm.window.FHPanelMail.loadMailQueue();
	assert.deepEqual([calm.byId('mailResend').hidden, calm.byId('mailOldest').textContent], [true, '']);
	assert.match(calm.byId('mailFailuresBody').textContent, /panel\.mail\.no_failures/);
});

test('a test message reports that it went, why it did not, or that nobody sends mail', async () => {
	const waiting = { status: 'pending', error: '' };
	const sent = await sendTest([waiting, waiting, { status: 'sent', error: '' }]);
	assert.deepEqual(sent.notes.at(-1), ['panel.mail.test_sent {"email":"me@example.test"}', 'success']);
	const refused = await sendTest([{ status: 'pending', error: 'Connection refused' }]);
	assert.deepEqual(refused.notes.at(-1), ['panel.mail.test_failed {"error":"Connection refused"}', 'error']);
	const nobody = await sendTest([waiting]);
	assert.deepEqual(nobody.notes.at(-1), ['panel.mail.test_waiting', 'error']);
	const limited = await sendTest([waiting], { success: false, error: 'too many' });
	assert.deepEqual(limited.notes.at(-1), ['too many', 'error']);
});

test('failed messages go back to the queue after a question', async () => {
	const page = load({ admin_mail_queue: queue(), admin_mail_resend: { success: true, count: 1 } });
	page.window.FHPanelMail.resendFailedMail();
	assert.equal(page.sent('admin_mail_resend').length, 0);
	await page.confirms[0][2]();
	await page.flush();
	assert.equal(page.sent('admin_mail_resend').length, 1);
	assert.deepEqual(page.notes.at(-1), ['panel.mail.resent {"n":1}', 'success']);
	assert.equal(page.sent('admin_mail_queue').length, 1, 'the numbers are read again');
});
