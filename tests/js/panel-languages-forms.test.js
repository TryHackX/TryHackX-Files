'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile, dictionaryOf } = require('./support/page');

const ENGLISH = dictionaryOf('en');
const say = (key, params = {}) => Object.entries(params).reduce((text, [name, value]) => text.replaceAll(':' + name, value), ENGLISH[key]);
const HTML = readFile('src/includes/panel/modals_languages.php').replace(/<\?(?:php|=)[\s\S]*?\?>/g, '') + '<table><tbody id="languagesBody"></tbody></table>';
const row = (code, changes = {}) => Object.assign({
	code, name: code.toUpperCase(), enabled: true, switcher: true, users: true, builtIn: false, shipped: false, added: true, strings: 90, total: 100, coverage: 90
}, changes);

async function open(api = {}) {
	const page = loadPanelModule('panel-languages.js', {
		html: HTML, tab: 'settings',
		api: Object.assign({ admin_languages: { success: true, default: 'en', known: [{ code: 'de', name: 'Deutsch', installed: false }], languages: [
			row('en', { builtIn: true, shipped: true, added: false, strings: 100, coverage: 100 }), row('es', { shipped: true }), row('fil')
		] } }, api)
	});
	page.window.t = say;
	page.languages = page.window.FHPanelLanguages;
	await page.languages.loadLanguages();
	page.cell = (line, column) => page.$$('#languagesBody tr')[line].querySelectorAll('td')[column];
	page.buttons = line => page.cell(line, 6).querySelectorAll('button').map(button => button.dataset.fhClick.split('(')[0]);
	page.send = async (code, strings) => {
		page.byId('langCode').value = code;
		page.languages.onLanguageCodeInput();
		page.byId('langFile').files = [{ text: JSON.stringify(strings) }];
		page.window.FileReader = class { readAsText(file) { this.result = file.text; this.onload(); } };
		page.languages.onLanguageFilePicked();
		await page.languages.submitLanguageUpload();
	};
	return page;
}

test('each language offers what can be done with it', async () => {
	const page = await open();
	assert.deepEqual(page.buttons(0), ['askDuplicateLanguage', 'exportLanguage']);
	assert.deepEqual(page.buttons(1), ['askDuplicateLanguage', 'exportLanguage', 'exportLanguage', 'askDeleteLanguage']);
	assert.equal(page.cell(1, 6).querySelectorAll('button')[3].title, ENGLISH['panel.lang.restore']);
	assert.equal(page.cell(2, 6).querySelectorAll('button')[2].title, 'Download the missing texts (10)');
	assert.equal(page.cell(2, 2).querySelector('.lang-coverage').title, 'Translated: 90 of 100. Missing ones are shown in English.');
});

test('taking away an own version of a shipped language is called restoring', async () => {
	const page = await open({ admin_language_delete: { success: true } });
	page.languages.askDeleteLanguage('es', 'ES');
	page.languages.askDeleteLanguage('fil', 'FIL');
	assert.deepEqual(page.confirms.map(call => call[0]), [ENGLISH['panel.lang.restore'], ENGLISH['panel.lang.del_title']]);
	await page.confirms[0][2]();
	assert.deepEqual(page.notes.at(-1), [ENGLISH['panel.lang.restored'], 'success']);
});

test('the question about keeping other texts appears only for a language that has some', async () => {
	const page = await open();
	page.languages.openLanguageUpload();
	const shown = code => { page.byId('langCode').value = code; page.languages.onLanguageCodeInput(); return !page.byId('langKeepRow').hidden; };
	assert.deepEqual(['de', 'fil', 'es', 'en', ''].map(shown), [false, true, true, false, false]);
	assert.equal(page.byId('langKeep').checked, true);
});

test('left out texts keep the window open and are listed as plain text', async () => {
	const page = await open({ admin_language_upload: [
		{ success: true, strings: 12, left_out: { markup: { n: 7, keys: ['a.b', '<img src=x>'] } } }, { success: true, strings: 3, left_out: {} }
	] });
	page.languages.openLanguageUpload();
	await page.send('fil', { 'a.b': '<x>' });
	assert.equal(page.sent('admin_language_upload')[0].body.keep, true);
	assert.deepEqual(page.closed, []);
	assert.equal(page.byId('languageUploadMessage').textContent, say('panel.lang.installed_partly', { n: 12 }));
	assert.deepEqual(page.$$('#langReport li').map(item => item.textContent), [say('panel.lang.left_markup', { n: 7, keys: 'a.b, <img src=x>…' })]);
	assert.equal(page.$$('#langReport img').length, 0);
	await page.send('fil', { 'a.b': 'x' });
	assert.equal(page.byId('langReport').hidden, true);
	assert.deepEqual(page.closed, ['languageUploadModal']);
});
