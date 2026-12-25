'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, readFile } = require('./support/page');

const answers = {
	requirements: { success: true, checks: [] },
	python_health: { success: true, python: { ok: true } },
	test_db: { success: true, message: 'Connection successful!', db_exists: true, tables_exist: true },
	db_prepare: { success: true }, create_tables: { success: true },
	default_settings: { success: true, kept: true, app_name: 'My own name', account_quota_mb: 500, email_method: 'php', email_sender_valid: false },
	create_admin: { success: true }, write_config: { success: true }, finalize: { success: true, python_reloaded: true }
};

function wizard(changes = {}) {
	const source = readFile('public/install.php');
	const html = '<meta name="filehost-installer-csrf" content="token">' + source.slice(source.indexOf('<body')).replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
	const page = createPage({ html });
	page.window.fetch = async (address, init) => {
		const action = new URL(address, 'https://files.example/').searchParams.get('api');
		page.calls.push({ action, body: JSON.parse(init.body || '{}') });
		return { ok: true, status: 200, json: async () => Object.assign({}, answers, changes)[action], text: async () => '' };
	};
	page.run('install.js');
	page.install = async () => {
		page.byId('testDbBtn').click();
		await page.flush();
		page.byId('toStep4').disabled = false;
		page.byId('toStep4').click();
		for (let i = 0; i < 12; i += 1) { await page.flush(); await page.timers.advance(200); }
	};
	return page;
}

test('a folder typed in after the test asks for the test again', async () => {
	const page = wizard();
	page.byId('testDbBtn').click();
	await page.flush();
	assert.equal(page.byId('toStep3').disabled, false);
	assert.match(page.byId('db-alert').textContent, /Their data and settings stay/);
	page.type('uploads_path', '/mnt/disk');
	assert.equal(page.byId('toStep3').disabled, true);
	page.byId('testDbBtn').click();
	await page.flush();
	assert.equal(page.sent('test_db').pop().body.uploads_path, '/mnt/disk');
});

test('the summary says what was really set', async () => {
	const page = wizard();
	page.byId('uploads_path').value = '/mnt/disk';
	await page.install();
	const text = page.byId('summaryBox').textContent;
	for (const part of ['My own name', '/mnt/disk', '500 MiB', 'kept from the database', 'Settings > E-mail']) assert.ok(text.includes(part), part + ' in ' + text);
});

test('a refused administrator leads back to the account, other errors to the database', async () => {
	const page = wizard({ create_admin: { success: false, error: 'The name is taken', step: 3 } });
	await page.install();
	assert.equal(page.byId('install-alert').textContent, 'The name is taken');
	assert.equal(page.byId('editDetailsBtn').dataset.back, '3');
});
