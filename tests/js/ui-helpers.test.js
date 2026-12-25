'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const { createPage, readFile, readScript, flush, panelScripts } = require('./support/page');

const scripts = fs.readdirSync(path.resolve(__dirname, '../../public/assets/js')).filter(name => name.endsWith('.js'));

function loadUi() {
	const page = createPage({ html: '<button id="save">Save</button>' });
	page.run('bootstrap.js', 'ui.js');
	return page;
}

test('toast() understands the legacy "type as a string" call shape', () => {
	const { window } = loadUi();
	const item = window.FHUi.toast('failed', 'error');
	assert.ok(item, 'a toast should have been created');
	assert.equal(item.getAttribute('role'), 'alert');
	assert.ok(item.classList.contains('error'));
});

test('every page that shows toasts loads the script that draws them', () => {
	for (const file of ['public/index.php', 'public/download.php', 'public/collection.php']) {
		assert.match(readFile(file), /assets\/js\/ui\.js/, file);
	}
	assert.ok(panelScripts().includes('ui'));
});

test('a button that asks first runs on the second click and gives up after four seconds', async () => {
	const { window, timers, byId } = loadUi();
	const button = byId('save');
	let runs = 0;
	const click = () => window.FHUi.confirmClick(button, { icon: 'fa-broom', text: 'Sure?' }, () => { runs += 1; });
	click();
	assert.equal(button.textContent, 'Sure?');
	assert.ok(button.querySelector('i.fa-broom') && button.classList.contains('is-armed'));
	await timers.advance(4000);
	assert.equal(button.textContent, 'Save');
	click();
	assert.equal(runs, 0, 'the question starts again');
	click();
	assert.equal(runs, 1);
	assert.equal(button.textContent, 'Save');
	assert.ok(!button.classList.contains('is-armed'));
	await timers.advance(10000);
	assert.equal(button.textContent, 'Save');
});

test('no caller passes a bare type string or a third options argument to the toast API any more', () => {
	for (const file of scripts.filter(name => name !== 'ui.js')) {
		assert.doesNotMatch(readScript(file), /FHUi\??\.toast\([^)]*,\s*'(?:error|info|success|copy)'/, file + ' still uses toast(message, \'type\')');
	}
});

test('the password meter ticks the rules off, follows the shortest allowed length and compares the repeat', () => {
	const rules = ['Len', 'Upper', 'Digit', 'Spec'];
	const page = createPage({ html: `<input type="password" id="pass" minlength="8"><input type="password" id="again"><i id="xPwdBar"></i>
		<ul id="xReqs">${rules.map(rule => `<li id="xReq${rule}"></li>`).join('')}</ul><div id="xPassMatch"></div>`, globals: { t: key => key } });
	page.run('ui.js');
	const { window, byId, type } = page;
	const met = () => rules.filter(rule => byId('xReq' + rule).classList.contains('valid'));
	const said = () => [byId('xPassMatch').textContent, byId('again').className];
	const reset = window.FHUi.passwordMeter('x', 'pass', 'again');
	type('pass', 'abc');
	assert.deepEqual([met(), byId('xPwdBar').style.width], [[], '0%']);
	type('pass', 'Abcdef1!');
	assert.deepEqual([met(), byId('xPwdBar').style.width], [rules, '100%']);
	byId('pass').minLength = 12;
	type('pass', 'Abcdef1!');
	assert.deepEqual(met(), ['Upper', 'Digit', 'Spec']);

	const typing = value => { byId('again').value = value; byId('again').dispatchEvent({ type: 'input' }); };
	typing('Abc');
	assert.deepEqual(said(), ['', ''], 'not finished is not wrong');
	byId('again').dispatchEvent({ type: 'change' });
	assert.deepEqual(said(), ['pwd.match_bad', 'error'], 'left like that it is');
	typing('Abx');
	assert.deepEqual(said(), ['pwd.match_bad', 'error']);
	typing('Abcdef1!');
	assert.deepEqual(said(), ['pwd.match_ok', 'success']);
	type('pass', 'Abcdef1!2');
	assert.deepEqual(said(), ['pwd.match_bad', 'error'], 'the first field may change as well');
	assert.deepEqual([byId('pass').getAttribute('aria-describedby'), byId('again').getAttribute('aria-describedby'), byId('xPassMatch').getAttribute('role')], ['xReqs', 'xPassMatch', 'status']);
	reset();
	assert.deepEqual([met(), said(), byId('xPwdBar').style.width], [[], ['', ''], '0%']);
	assert.equal(typeof window.FHUi.passwordMeter('nothing', 'missing', 'missing'), 'function');
});

test('every password field gets an eye inside it; sending the form or closing its window hides the password again', () => {
	const seen = [];
	const page = createPage({
		html: '<form id="form"><input type="password" id="pass" autocomplete="current-password"></form><input type="text" id="name">',
		dictionary: { 'common.show_password': 'Show the password' },
		globals: {
			getComputedStyle: () => ({ marginTop: '8px', marginRight: '0px', marginBottom: '0px', marginLeft: '0px', maxWidth: '320px' }),
			IntersectionObserver: class {
				constructor(report) { seen.push(report); }
				observe() {}
			}
		}
	});
	page.run('bootstrap.js', 'ui.js');
	page.document.dispatchEvent({ type: 'DOMContentLoaded' });
	const input = page.byId('pass');
	const holder = input.parentElement;
	const eye = holder.querySelector('button.pw-eye');
	assert.deepEqual([holder.className, holder.style.margin, holder.style.maxWidth, input.style.margin], ['pw-field', '8px 0px 0px 0px', '320px', '0']);
	assert.deepEqual([eye.type, eye.title, eye.getAttribute('aria-pressed'), page.$$('.pw-eye').length], ['button', 'Show the password', 'false', 1]);
	const look = () => eye.dispatchEvent({ type: 'click', bubbles: true });
	const state = () => [input.type, eye.getAttribute('aria-pressed'), Boolean(eye.querySelector('.fa-eye-slash'))];
	look();
	assert.deepEqual(state(), ['text', 'true', true]);
	look();
	assert.deepEqual(state(), ['password', 'false', false]);

	look();
	page.byId('form').dispatchEvent({ type: 'submit' });
	assert.deepEqual(state(), ['password', 'false', false], 'a sent password is not left for the browser to remember as text');
	look();
	seen[0]([{ isIntersecting: false, target: { offsetParent: {}, _fhShow: input._fhShow } }]);
	assert.equal(input.type, 'text', 'scrolled away is not closed');
	seen[0]([{ isIntersecting: false, target: { offsetParent: null, _fhShow: input._fhShow } }]);
	assert.deepEqual(state(), ['password', 'false', false]);
	page.window.FHUi.addEyes(page.document);
	assert.equal(page.$$('.pw-eye').length, 1, 'never two');
});

test('a password field with its eye follows the live language switch like any other', () => {
	const form = (label, placeholder) => `<form><label for="pass">${label}</label><input type="password" id="pass" placeholder="${placeholder}"><p>${label}</p></form>`;
	const page = loadLanguageSwitch(skeleton('Witaj', 'Zamknij', form('Hasło', 'Podaj hasło')));
	page.window.getComputedStyle = () => ({ marginTop: '0px', marginRight: '0px', marginBottom: '0px', marginLeft: '0px', maxWidth: 'none' });
	page.window.FHUi.addEyes(page.document);
	page.$('form').append(page.window.FHUi.node('div', 'added-by-a-script', ''));
	page.window.FHLang.apply(fetched(skeleton('Hello', 'Close', form('Password', 'Type the password'))), '/?lang=en');
	assert.deepEqual([page.byId('pass').getAttribute('placeholder'), page.$('form p').textContent, page.$('form label').textContent], ['Type the password', 'Password', 'Password']);
	assert.match(page.$('.pw-eye').getAttribute('data-fh-i18n-title'), /common\.show_password/, 'its own name is written again too');
});

test('no page script reads the theme back from web storage any more', () => {
	for (const file of scripts) {
		assert.doesNotMatch(readScript(file), /(?:local|session)Storage\.(?:get|set)Item\(\s*'theme'/, file);
		assert.doesNotMatch(readScript(file), /\.local\.(?:get|set)\(\s*'theme'/, file);
	}
	assert.doesNotMatch(readScript('index.js'), /function toggleTheme/);
	assert.doesNotMatch(readScript('auth.js'), /function toggleTheme|window\.toggleTheme\s*=/);
	assert.doesNotMatch(readScript('panel.js'), /document\.cookie\s*=/);
});

const PL = { 'common.loading': 'Ładowanie…', greeting: 'Witaj' };
const EN = { 'common.loading': 'Loading…', greeting: 'Hello' };
const skeleton = (greeting, close, rest = '') => `<header><div class="lang-switch"><a class="lang-opt" href="/?lang=en">EN</a></div></header><p id="greeting">${greeting}</p><button id="closeBtn" title="${close}"></button>${rest}`;
const fetched = body => `<!DOCTYPE html><html lang="en"><head><title>Page</title></head><body>${body}<script type="application/json" id="i18n-data">${JSON.stringify(EN)}</script></body></html>`;

function loadLanguageSwitch(html, { href = 'https://files.example/', api = {} } = {}) {
	const page = createPage({ html, lang: 'pl', dictionary: PL, href, api });
	const announced = [];
	page.document.addEventListener('fh:languagechange', event => announced.push(event.detail.lang));
	page.run('bootstrap.js', 'ui.js');
	return Object.assign(page, { announced });
}

test('the live language switch still translates the page after scripts added nodes to <body>', () => {
	const { window, document, byId, announced } = loadLanguageSwitch(skeleton('Witaj', 'Zamknij'), { href: 'https://files.example/?action=reset&token=SECRET' });
	const button = byId('closeBtn');
	button.setAttribute('aria-label', 'Zamknij');
	button.setAttribute('data-fh-aria-from-title', '');
	document.body.insertAdjacentHTML('beforeend', '<div class="toast-stack" data-fh-runtime>Skopiowano</div><iframe></iframe><div class="extension-widget"></div>');

	window.FHLang.apply(fetched(skeleton('Hello', 'Close')), '/?lang=en&action=reset&token=SECRET');

	assert.equal(byId('greeting').textContent, 'Hello', 'text below <body> is translated');
	assert.equal(button.getAttribute('title'), 'Close');
	assert.equal(button.getAttribute('aria-label'), 'Close', 'a label derived from the title follows it');
	assert.equal(window.I18N.greeting, 'Hello');
	assert.equal(window.LANG, 'en');
	assert.equal(document.documentElement.getAttribute('lang'), 'en');
	assert.equal(document.title, 'Page');
	assert.equal(document.querySelector('.toast-stack').textContent, 'Skopiowano', 'run-time nodes are left alone');
	assert.deepEqual(window.history.entries, ['/'], 'neither lang nor the reset token goes back into the address bar');
	assert.deepEqual(announced, ['en']);
});

test('dialog titles named at run time and textarea placeholders follow the live language switch', () => {
	const dialog = (title, placeholder, text) => `<div id="reportModal"><h3>${title}</h3><textarea id="reportInfo" placeholder="${placeholder}">${text}</textarea></div>`;
	const { window, $, byId } = loadLanguageSwitch(skeleton('Witaj', 'Zamknij', dialog('Zgłoś naruszenie', 'Opisz problem…', 'Domyślny opis')));
	const heading = $('#reportModal h3');
	heading.id = 'reportModal-title';
	heading.setAttribute('data-fh-runtime-id', '');
	const note = byId('reportInfo');
	note.value = 'what the visitor typed';

	window.FHLang.apply(fetched(skeleton('Hello', 'Close', dialog('Report a violation', 'Describe the problem…', 'Default description'))), '/?lang=en');

	assert.equal(heading.textContent, 'Report a violation', 'the title is translated despite its run-time id');
	assert.equal(heading.id, 'reportModal-title', 'and keeps the id aria-labelledby points at');
	assert.equal(note.getAttribute('placeholder'), 'Describe the problem…');
	assert.equal(note.value, 'what the visitor typed', 'what someone typed is never touched');
	assert.equal(note.textContent, 'Domyślny opis', 'nor is the text a textarea starts with');
});

test('dialog headings get a stable id, never a random one, marked as added at run time where the page is translated live', () => {
	for (const file of ['auth.js', 'panel.js']) {
		const source = readScript(file);
		assert.doesNotMatch(source, /Math\.random\(\)\.toString\(36\)/, file + ' still names headings at random');
		assert.match(source, /\(modal\.id \|\| 'fh-dialog-' \+ index\) \+ '-title'/, file);
	}
	assert.match(readScript('auth.js'), /setAttribute\('data-fh-runtime-id', ''\)/);
});

test('numbers a script wrote stay when the language changes, and only their captions are translated', () => {
	const tiles = (caption, views, unread, size) => `<div class="stat"><h3>${views}</h3><p>${caption}</p></div><span id="badge">${unread}</span><b id="size">${size}</b>`;
	const { window, $, byId } = loadLanguageSwitch(skeleton('Witaj', 'Zamknij', tiles('Wyświetlenia', '1 240', '3', '31')));
	window.FHLang.apply(fetched(skeleton('Hello', 'Close', tiles('Impressions', '—', '0', '0'))), '/?lang=en');
	assert.deepEqual([$('.stat p').textContent, $('.stat h3').textContent, byId('badge').textContent, byId('size').textContent], ['Impressions', '1 240', '3', '31']);
});

const SWITCH = '<header><div class="lang-switch"><a class="lang-opt active" hreflang="pl" href="/panel.php?tab=files&lang=pl">PL</a><a class="lang-opt" hreflang="en" href="/panel.php?tab=files&lang=en">EN</a></div></header>';
function openPage({ user = 7, lang = 'pl', html = SWITCH, href = 'https://files.example/panel.php?tab=files', picked = null, reload = false } = {}) {
	const page = createPage({ html, lang, dictionary: PL, href, seed: picked ? { pickedLanguage: picked } : {}, api: {
		'/panel.php': { __body: fetched(SWITCH.replace('active', '').replace('class="lang-opt" hreflang="en"', 'class="lang-opt active" hreflang="en"')) }, user_set_language: { success: true }
	} });
	page.document.head.insertAdjacentHTML('beforeend', `<meta name="session-user" content="${user}"><meta name="api-base" content="/api.php">`);
	if (reload) page.document.body.setAttribute('data-lang-reload', '');
	page.run('bootstrap.js', 'api.js', 'ui.js');
	return page;
}
const saved = page => page.sent('user_set_language').map(call => call.body);

test('a language picked in the header is kept with the account', async () => {
	const page = openPage();
	page.$('[hreflang="en"]').click();
	await flush();
	assert.equal(page.window.LANG, 'en');
	assert.deepEqual(saved(page), [{ language: 'en' }]);
	const guest = openPage({ user: 0 });
	guest.$('[hreflang="en"]').click();
	await flush();
	assert.deepEqual([guest.window.LANG, saved(guest)], ['en', []]);
	guest.document.dispatchEvent({ type: 'fh:signedin' });
	guest.$('[hreflang="pl"]').click();
	await flush();
	assert.deepEqual(saved(guest), [], 'the page did not change to that language');
});

test('the panel is loaded again instead, and the new page keeps the pick once', async () => {
	const panel = openPage({ reload: true });
	let stopped = false;
	panel.document.addEventListener('click', event => { stopped = Boolean(event.defaultPrevented); });
	panel.$('[hreflang="en"]').click();
	await flush();
	assert.deepEqual([stopped, panel.calls.length, panel.window.sessionStorage.getItem('pickedLanguage')], [false, 0, 'en']);

	const loaded = openPage({ reload: true, lang: 'en', picked: 'en', href: 'https://files.example/panel.php?tab=files&lang=en' });
	await flush();
	assert.deepEqual(saved(loaded), [{ language: 'en' }]);
	assert.deepEqual(loaded.window.history.entries, ['/panel.php?tab=files'], 'reloading later does not pick it again');
	assert.equal(loaded.window.sessionStorage.getItem('pickedLanguage'), null);

	const stayed = openPage({ reload: true, picked: 'en' });
	await flush();
	assert.deepEqual([saved(stayed), stayed.window.sessionStorage.getItem('pickedLanguage')], [[], null], 'whoever stayed on the page picked nothing');
	const link = openPage({ lang: 'en', href: 'https://files.example/panel.php?lang=en' });
	await flush();
	assert.deepEqual(saved(link), [], 'a link from somebody else changes no account');
});

test('the live language switch never copies a "Loading…" placeholder over what the page rendered', () => {
	const list = text => `<div id="myList"><p class="empty">${text}</p></div>`;
	const { window, byId } = loadLanguageSwitch(skeleton('Witaj', 'Zamknij', list('Brak plików')));
	window.FHLang.apply(fetched(skeleton('Hello', 'Close', list('Loading…'))), '/?lang=en');
	assert.equal(byId('myList').textContent, 'Brak plików');
	assert.equal(window.LANG, 'en');
});

test('a page whose top level no longer matches falls back to a normal navigation, untouched', async () => {
	const other = fetched('<main>Something else entirely</main><aside></aside><footer></footer><nav></nav>');
	const { window, location, byId, $ } = loadLanguageSwitch(skeleton('Witaj', 'Zamknij'), { api: { '/': { __body: other } } });

	assert.throws(() => window.FHLang.apply(other, '/?lang=en'), /structure/);
	assert.equal(byId('greeting').textContent, 'Witaj');
	assert.equal(window.I18N.greeting, 'Witaj', 'the dictionary is not swapped either');

	$('.lang-opt').click();
	await flush();
	assert.deepEqual(location.assigned, ['/?lang=en']);
});

test('singleFlight() runs a task once while it is in flight and marks the control busy', async () => {
	const { window, byId } = loadUi();
	const button = byId('save');
	let release;
	let runs = 0;
	const task = () => { runs += 1; return new Promise(resolve => { release = resolve; }); };

	const first = window.FHUi.singleFlight('create', task, button);
	const second = window.FHUi.singleFlight('create', task, button);
	assert.equal(runs, 1, 'the second call must be swallowed');
	assert.equal(button.disabled, true);
	assert.equal(button.getAttribute('aria-busy'), 'true');
	assert.equal(await second, undefined);

	release('done');
	assert.equal(await first, 'done');
	assert.equal(button.disabled, false);
	assert.equal(button.getAttribute('aria-busy'), null);
	assert.equal(await window.FHUi.singleFlight('create', () => Promise.resolve('again'), button), 'again', 'after it settles the same key can run again');
});

test('singleFlight() releases the key and the control when the task throws', async () => {
	const { window, byId } = loadUi();
	const button = byId('save');
	await assert.rejects(window.FHUi.singleFlight('boom', () => Promise.reject(new Error('nope')), button), /nope/);
	assert.equal(button.disabled, false);
	await assert.rejects(window.FHUi.singleFlight('boom', () => { throw new Error('sync'); }, button), /sync/);
	assert.equal(await window.FHUi.singleFlight('boom', () => 'ok', button), 'ok');
});
