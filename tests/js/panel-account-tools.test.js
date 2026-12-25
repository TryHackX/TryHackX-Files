'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const source = readScript('panel-account-tools.js');
const HTML = '<table><tbody id="apiKeysBody"></tbody></table><table><tbody id="webhooksBody"></tbody></table>';

function load(api = {}, options = {}) {
	return loadPanelModule('panel-account-tools.js', Object.assign({ html: HTML, api, tab: 'account', loose: false }, options));
}

test('account tools expose a bounded action API and do not use innerHTML', () => {
	const { window } = load();
	assert.equal(Object.isFrozen(window.FHPanelAccountTools), true);
	for (const action of ['loadApiKeys', 'loadWebhooks', 'load2faStatus']) assert.equal(typeof window.FHPanelAccountTools[action], 'function', action);
	assert.doesNotMatch(source, /\.innerHTML\b/);
});

test('2FA enrolment validates the password before exposing the QR container', () => {
	const setupStart = source.indexOf('async function start2faSetup(button = null)');
	const setupEnd = source.indexOf('\n\tfunction cancel2faSetup()', setupStart);
	const setup = source.slice(setupStart, setupEnd);
	const apiCall = setup.indexOf("api().post('user_2fa_setup'");
	const failureBranch = setup.indexOf('if (!result.success)', apiCall);
	const enrolState = setup.indexOf("show2faState('enroll')", failureBranch);

	assert.ok(setupStart >= 0);
	assert.ok(apiCall >= 0);
	assert.ok(failureBranch > apiCall);
	assert.ok(enrolState > failureBranch);
	assert.match(setup, /notify\(result\.error \|\| t\('panel\.2fa\.setup_failed'\), 'error', button\)/);
	assert.match(setup, /finally \{\s*if \(button\) button\.disabled = false;/);
});

test('API key rows preserve hostile labels as text and emit declarative actions', async () => {
	const hostile = '<img src=x onerror=alert(1)>';
	const { window, byId } = load({ user_api_keys: { success: true, keys: [{ id: 7, label: hostile, prefix: 'abc', createdAt: 100, lastUsedAt: null }] } });

	await window.FHPanelAccountTools.loadApiKeys();
	const body = byId('apiKeysBody');
	assert.equal(body.children.length, 1);
	assert.ok(body.textContent.includes(hostile));
	assert.equal(body.querySelector('img'), null);
	const button = body.querySelector('button');
	assert.ok(button);
	assert.equal(button.hasAttribute('onclick'), false);
	assert.equal(button.getAttribute('data-fh-click'), 'askRevokeApiKey(this)');
	assert.equal(button.dataset.keyLabel, hostile);
});

test('webhook URLs, events and status are rendered as text nodes', async () => {
	const { window, byId } = load({
		user_webhooks: { success: true, webhooks: [{ id: 4, url: 'https://example.test/<script>', events: ['upload', '<img>'], lastDeliveryAt: 200, lastStatus: '<b>500</b>' }] }
	});

	await window.FHPanelAccountTools.loadWebhooks();
	const body = byId('webhooksBody');
	for (const text of ['https://example.test/<script>', '<img>', '<b>500</b>']) assert.ok(body.textContent.includes(text), text);
	assert.equal(body.querySelectorAll('script, img, b').length, 0);
	const button = body.querySelector('button');
	assert.equal(button.getAttribute('data-fh-click'), 'askDeleteWebhook(this)');
	assert.equal(button.hasAttribute('onclick'), false);
});

const KEY_WINDOW = `<input id="akLabel"><select id="akDays"><option value="0">a</option><option value="90">b</option></select>
	${['upload', 'read', 'delete'].map(scope => `<input type="checkbox" name="akScope" value="${scope}">`).join('')}<div id="akFormView"></div><div id="akResultView"></div>
	<input id="akKey"><button id="akSharex"></button><p id="akSharexHint"></p><p id="akSharexOwn" hidden></p><div id="createApiKeyMessage"></div>`;

test('a new key may only upload until something else is ticked, and only such a key goes into a ShareX file', async () => {
	const { window, byId, $$, sent } = load({ user_create_api_key: call => ({ success: true, key: 'fh_secret', scopes: call.body.scopes }) }, { html: KEY_WINDOW + '<div id="createApiKeyModal"></div>' });
	const box = scope => $$('[name="akScope"]').find(input => input.value === scope);
	const shown = () => ['akSharex', 'akSharexHint', 'akSharexOwn'].map(id => !byId(id).hidden);
	window.FHPanelAccountTools.openCreateApiKey();
	assert.deepEqual($$('[name="akScope"]').map(input => input.checked), [true, false, false]);
	await window.FHPanelAccountTools.submitCreateApiKey();
	assert.deepEqual(shown(), [true, true, false]);

	box('delete').checked = true;
	byId('akDays').value = '90';
	await window.FHPanelAccountTools.submitCreateApiKey();
	assert.deepEqual(sent('user_create_api_key').map(call => call.body), [{ label: '', scopes: ['upload'], days: 0 }, { label: '', scopes: ['upload', 'delete'], days: 90 }]);
	assert.deepEqual(shown(), [false, false, true]);

	window.FHPanelAccountTools.openCreateApiKey();
	assert.deepEqual([box('delete').checked, byId('akDays').value], [false, '0'], 'the next key starts from the least again');
});

test('the list says what each key may do and until when', async () => {
	const key = (id, extra) => Object.assign({ id, prefix: 'fh_1', label: 'k' + id, createdAt: 1766618400, lastUsedAt: 0, scopes: null, expiresAt: 0, expired: false }, extra);
	const { window, $$ } = load({ user_api_keys: { success: true, keys: [key(1), key(2, { scopes: ['upload', 'read'], expiresAt: 4000000000 }), key(3, { scopes: ['delete'], expiresAt: 1766618400, expired: true })] } });
	await window.FHPanelAccountTools.loadApiKeys();
	const rows = $$('#apiKeysBody tr').map(row => [...row.children].map(cell => cell.textContent));
	assert.deepEqual(rows.map(cells => cells.length), [7, 7, 7]);
	assert.deepEqual(rows.map(cells => cells[4]), ['panel.apikey.full', 'panel.apikey.can_upload, panel.apikey.can_read', 'panel.apikey.can_delete']);
	assert.equal(rows[0][5], 'panel.apikey.forever');
	assert.deepEqual(rows.map(cells => /panel\.apikey\.expired/.test(cells[5])), [false, false, true]);
});

test('the ShareX file is written in the syntax ShareX 14 reads', async () => {
	const files = [];
	const { window, byId } = load({
		user_create_api_key: {
			success: true, key: 'fh_secret', scopes: ['upload'], endpoint: 'https://files.example/api/sharex', url_template: 'https://files.example/download.php?id=',
			embed_template: 'https://files.example/api.php?action=embed&id=', delete_template: 'https://files.example/api.php?action=delete_link&id='
		}
	}, {
		html: KEY_WINDOW,
		globals: { URL: class extends URL { static createObjectURL(blob) { files.push(blob); return 'blob:1'; } static revokeObjectURL() {} } }
	});
	await window.FHPanelAccountTools.submitCreateApiKey();
	assert.equal(byId('akKey').value, 'fh_secret');
	window.FHPanelAccountTools.downloadSharexConfig();
	const config = JSON.parse(await files[0].text());
	assert.equal(config.URL, 'https://files.example/download.php?id={json:id}');
	assert.equal(config.ThumbnailURL, 'https://files.example/api.php?action=embed&id={json:id}');
	assert.equal(config.DeletionURL, 'https://files.example/api.php?action=delete_link&id={json:id}&token={json:delete_token}');
	assert.equal(config.ErrorMessage, '{json:detail}');
	assert.doesNotMatch(JSON.stringify(config), /\$/);
});

test('a list that could not be read is not shown as an empty one', async () => {
	const offline = () => { throw new TypeError('Failed to fetch'); };
	const views = [['loadApiKeys', 'user_api_keys', 'apiKeysBody', 'panel.apikey.none', 'keys'], ['loadWebhooks', 'user_webhooks', 'webhooksBody', 'panel.wh.none', 'webhooks']];
	for (const [loader, action, body, empty, field] of views) {
		for (const [answer, expected] of [[{ success: false, error: 'too many requests' }, 'too many requests'], [offline, 'common.connection_error'], [{ success: true, [field]: [] }, empty]]) {
			const { window, byId } = load({ [action]: answer });
			await window.FHPanelAccountTools[loader]();
			assert.ok(byId(body).textContent.startsWith(expected), loader + ': ' + byId(body).textContent);
		}
	}
});

test('an unreadable 2FA state offers neither switching on nor off', async () => {
	const states = '<div id="twofaLoading"></div><div id="twofaOff"></div><div id="twofaEnroll"></div><div id="twofaOn"><span id="twofaRcCount"></span></div>';
	for (const answer of [{ success: false, error: 'x' }, () => { throw new TypeError('Failed to fetch'); }]) {
		const { window, byId } = load({ user_2fa_status: answer }, { html: states });
		await window.FHPanelAccountTools.load2faStatus();
		assert.equal(byId('twofaLoading').textContent, 'panel.2fa.status_failed');
		assert.deepEqual(['twofaLoading', 'twofaOff', 'twofaOn'].map(id => byId(id).style.display), ['', 'none', 'none']);
	}
	const { window, byId } = load({ user_2fa_status: { success: true, enabled: true, recovery_remaining: 2 } }, { html: states });
	await window.FHPanelAccountTools.load2faStatus();
	assert.deepEqual(['twofaLoading', 'twofaOff', 'twofaOn'].map(id => byId(id).style.display), ['none', 'none', '']);
});

test('switching 2FA off says what else went with it', async () => {
	const html = '<input id="twofaOffPass" value="Secret1!"><div id="twofaDisableMsg"></div>';
	for (const [keys, expected] of [[0, 'panel.2fa.disabled panel.2fa.others_out'], [2, 'panel.2fa.disabled panel.2fa.others_out panel.2fa.keys_gone {"n":2}']]) {
		const { window, notes } = load({ user_2fa_disable: { success: true, revoked_keys: keys } }, { html });
		await window.FHPanelAccountTools.disable2fa();
		assert.deepEqual(notes, [[expected, 'success']]);
	}
});
