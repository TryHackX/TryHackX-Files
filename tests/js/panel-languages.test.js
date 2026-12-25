'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readScript } = require('./support/page');

const source = readScript('panel-languages.js');
const load = (options = {}) => loadPanelModule('panel-languages.js', Object.assign({ tab: 'settings', loose: false }, options));

test('language module exposes a frozen language-management API', () => {
	const { window } = load();
	assert.equal(Object.isFrozen(window.FHPanelLanguages), true);
	for (const action of ['loadLanguages', 'toggleLanguage', 'exportLanguage', 'openLanguageUpload', 'submitLanguageUpload', 'saveUserLanguage']) {
		assert.equal(typeof window.FHPanelLanguages[action], 'function', action);
	}
});

test('language loader is a no-op outside language settings', async () => {
	const { window, calls } = load();
	await window.FHPanelLanguages.loadLanguages();
	assert.deepEqual(calls, []);
});

test('language templates use declarative event attributes', () => {
	assert.doesNotMatch(source, /(?<!\.)\bon(?:click|submit|change|input|error|load)\s*=/i);
	assert.match(source, /data-fh-click=/);
	assert.match(source, /data-fh-change=/);
});
