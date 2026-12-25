'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { loadPanelModule, readFile, readScript } = require('./support/page');

const HTML = `<div id="iconSettings">
	<select id="site_icon_pack"><option value="" selected>built in</option><option value="pro-7.3.1-aaaaaaaa">Pro</option></select>
	<div id="icon_style_group"><select id="site_icon_style"><option value="solid" selected>s</option><option value="regular">r</option><option value="thin">t</option></select></div>
	<div id="icon_better_group"><input type="checkbox" checked></div>
	<iframe id="iconPreview"></iframe><table><tbody id="iconPacksBody"></tbody></table>
	<input type="file" id="iconPackFile"><button id="iconPackAdd">add</button><div id="iconPackMessage"></div></div>`;
const pack = (id, styles) => ({
	id, title: 'Font <b>Awesome</b>', icons: 4321, styles, size: '6 MiB', added: 1,
	sheets: [0, 1].map(better => Object.fromEntries(styles.map(style => [style, `https://files.example/iconpacks/${id}/${style}-${better}.css`])))
});
const PRO = pack('pro-7.3.1-aaaaaaaa', ['solid', 'regular']);

async function load(packs, api = {}) {
	const page = loadPanelModule('panel-icons.js', {
		tab: 'settings',
		html: HTML,
		api: Object.assign({ admin_icons: { success: true, packs } }, api),
		globals: {
			getComputedStyle: () => ({ color: 'rgb(1, 2, 3)' }),
			MutationObserver: class { observe() {} },
			fileIcon: name => `<i class="fa-ext-${name.split('.')[1]}"></i>`
		}
	});
	page.icons = page.window.FHPanelIcons;
	page.shown = () => page.byId('iconPreview').srcdoc;
	page.pick = (id, value) => {
		page.byId(id).value = value;
		page.byId(id).dispatchEvent({ type: 'change', bubbles: true });
	};
	page.send = async name => {
		page.byId('iconPackFile').files = [{ name }];
		page.byId('iconPackFile').dispatchEvent({ type: 'change' });
		await page.flush();
	};
	await page.icons.loadIconPacks();
	return page;
}

test('with the built-in icons there is no style to choose, and the preview is a frame of its own', async () => {
	const { byId, shown } = await load([]);
	assert.deepEqual(['icon_style_group', 'icon_better_group'].map(id => byId(id).hidden), [true, true]);
	assert.match(shown(), /href="[^"]*\/assets\/fontawesome\/css\/all\.min\.css"/);
	assert.match(shown(), /fa-lock"><\/i>.*fa-ext-zip/s);
	assert.match(byId('iconPacksBody').textContent, /panel\.icons\.none/);
});

test('a chosen package is previewed as it would look, only in the styles it has', async () => {
	const { byId, shown, pick, $$ } = await load([PRO]);
	assert.equal(byId('iconPacksBody').querySelector('b'), null, 'names stay text');
	pick('site_icon_style', 'thin');
	pick('site_icon_pack', PRO.id);
	assert.deepEqual($$('#site_icon_style option').map(option => Boolean(option.disabled)), [false, false, true]);
	assert.equal(byId('site_icon_style').value, 'solid', 'a style that the package lacks is let go');
	assert.equal(byId('icon_style_group').hidden, false);
	assert.match(shown(), /solid-1\.css/);
	pick('site_icon_style', 'regular');
	const better = byId('icon_better_group').querySelector('input');
	better.checked = false;
	better.dispatchEvent({ type: 'change' });
	assert.match(shown(), /regular-0\.css/);
});

test('an added package is chosen at once, but the site changes only with the settings', async () => {
	const page = await load([], { admin_icons_add: { success: true, packs: [PRO], added: PRO.id } });
	await page.send('pro.zip');
	assert.equal(page.byId('site_icon_pack').value, PRO.id);
	assert.match(page.byId('iconPackMessage').textContent, /panel\.icons\.added/);
	assert.equal(page.$$('#iconPacksBody .badge').length, 0, 'not in use yet');
});

test('a refused file says why and changes nothing', async () => {
	const page = await load([], { admin_icons_add: { success: false, error: 'Not a zip' } });
	await page.send('photo.jpg');
	assert.equal(page.byId('iconPackMessage').textContent, 'Not a zip');
	assert.equal(page.byId('site_icon_pack').value, '');
});

test('the preview names only icons that the site draws anyway', () => {
	const drawn = readFile('src/includes/icon_names.php');
	const shown = readScript('panel-icons.js').match(/const SHOWN = \[([\s\S]*?)\];/)[1].match(/'([a-z -]+)'/g).map(name => name.slice(1, -1).split(' ')[0]);
	assert.ok(shown.length > 20);
	assert.deepEqual(shown.filter(name => !drawn.includes(`'${name}'`)), []);
});
