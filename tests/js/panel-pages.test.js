'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, templateHtml } = require('./support/page');

const HTML = '<table><tbody id="sitePagesBody"></tbody></table>' + templateHtml('src/includes/panel/modals_pages.php');
const LIST = {
	success: true, languages: { pl: 'Polski', en: 'English' }, values: { site: 'My <b>site</b>', payments: '' },
	pages: [
		{ page: 'rules', name: '<i>Rules</i>', icon: 'fa-scale-balanced', url: 'https://files.example/rules', languages: { pl: 'shown', en: 'draft' } },
		{ page: 'contact', name: 'Contact', icon: 'fa-envelope', url: '', languages: {} }
	]
};
const TEXT = { success: true, body: 'Old text', updated_at: 77, updated_by: 'admin', template: 'Run by [[your name]], ask {email}' };

async function load(api = {}) {
	const page = loadPanelModule('panel-pages.js', { tab: 'settings', html: HTML, api: Object.assign({ admin_site_pages: LIST, admin_site_page: TEXT, admin_site_page_save: { success: true, gaps: [], updated_at: 78 } }, api) });
	page.pages = page.window.FHPanelPages;
	page.body = () => page.byId('sitePageBody').value;
	page.type = text => { page.byId('sitePageBody').value = text; page.byId('sitePageBody').dispatchEvent({ type: 'input' }); };
	page.pick = language => { page.byId('sitePageLanguage').value = language; page.pages.pickSitePageLanguage(); };
	await page.pages.loadSitePages();
	return page;
}

test('the list says which language is ready and which is a draft; names stay text', async () => {
	const { $$, byId } = await load();
	assert.deepEqual($$('.badge').map(badge => [badge.textContent, badge.classList.contains('badge-success')]), [['Polski', true], ['panel.pages.draft {"language":"English"}', false]]);
	assert.equal($$('#sitePagesBody b, #sitePagesBody strong > i:not(.fa-solid)').length, 0);
	assert.match(byId('sitePagesBody').textContent, /<i>Rules<\/i>/);
	assert.deepEqual($$('#sitePagesBody a').map(link => link.getAttribute('href')), ['https://files.example/rules'], 'a page nobody sees has no link');
});

test('the text opens in the language of the panel, else in the one it was written in', async () => {
	const page = await load();
	await page.pages.openSitePage('rules');
	assert.deepEqual(page.opened, ['sitePageModal']);
	assert.equal(page.sent('admin_site_page')[0].params.language, 'en');
	assert.equal(page.body(), 'Old text');
	assert.match(page.byId('sitePageValues').textContent, /My <b>site<\/b>/);
	assert.match(page.byId('sitePageValues').textContent, /panel\.pages\.value_none/);
});

test('a template replaces a text only after a yes, and its gaps are named until they are filled', async () => {
	const page = await load();
	await page.pages.openSitePage('rules');
	page.pages.fillSitePage();
	assert.equal(page.body(), 'Old text');
	page.confirms[0][2]();
	assert.equal(page.body(), TEXT.template);
	assert.equal(page.byId('sitePageGaps').hidden, false);
	assert.match(page.byId('sitePageGaps').textContent, /your name/);
	page.type('Run by Ann');
	assert.equal(page.byId('sitePageGaps').hidden, true);
});

test('another language is loaded at once, or after a yes when something would be lost', async () => {
	const page = await load();
	await page.pages.openSitePage('rules');
	page.pick('pl');
	await page.flush();
	assert.equal(page.sent('admin_site_page').length, 2);
	page.type('Half a sentence');
	page.pick('en');
	await page.flush();
	assert.equal(page.sent('admin_site_page').length, 2);
	assert.equal(page.byId('sitePageLanguage').value, 'pl', 'the choice goes back until the yes');
	page.confirms[0][2]();
	await page.flush();
	assert.equal(page.sent('admin_site_page')[2].params.language, 'en');
});

test('saving names the version it was made from; a refusal keeps the dialog and the text', async () => {
	const page = await load({ admin_site_page_save: [{ success: false, error: 'Changed elsewhere' }, { success: true, gaps: ['x'], updated_at: 79 }] });
	await page.pages.openSitePage('rules');
	page.type('New text');
	await page.pages.saveSitePage();
	assert.deepEqual(page.sent('admin_site_page_save')[0].body, { page: 'rules', language: 'en', body: 'New text', known: 77 });
	assert.deepEqual([page.closed, page.body()], [[], 'New text']);
	assert.equal(page.byId('sitePageMessage').textContent, 'Changed elsewhere');
	await page.pages.saveSitePage();
	assert.deepEqual(page.closed, ['sitePageModal']);
	assert.deepEqual(page.notes.at(-1), ['panel.pages.saved_draft', 'error']);
});

test('the preview takes the place of the text and gives it back', async () => {
	const page = await load({ admin_site_page_preview: { success: true, html: '<p>Ready</p>' } });
	await page.pages.openSitePage('rules');
	await page.pages.previewSitePage();
	assert.deepEqual([page.byId('sitePagePreview').textContent, page.byId('sitePageBody').hidden, page.byId('sitePagePreviewBtn').getAttribute('aria-pressed')], ['Ready', true, 'true']);
	await page.pages.previewSitePage();
	assert.deepEqual([page.byId('sitePagePreview').hidden, page.byId('sitePageBody').hidden, page.body()], [true, false, 'Old text']);
});
