'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');

const { MiniEvents, MiniElement, MiniDOMParser, createMiniDocument } = require('./mini-dom');

const root = path.join(__dirname, '..', '..', '..');
const readFile = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const readScript = name => readFile('public/assets/js/' + name);

const flush = async (rounds = 12) => {
	for (let i = 0; i < rounds; i += 1) await new Promise(resolve => setImmediate(resolve));
};

class FakeTimers {
	constructor() {
		this.now = 0;
		this.next = 1;
		this.list = [];
	}

	add(fn, delay, every) {
		const id = this.next;
		this.next += 1;
		this.list.push({ id, fn, at: this.now + Math.max(0, Number(delay) || 0), every });
		return id;
	}

	clear(id) { this.list = this.list.filter(timer => timer.id !== id); }
	get delays() { return this.list.map(timer => timer.at - this.now); }

	async advance(ms) {
		const until = this.now + ms;
		for (;;) {
			const due = this.list.filter(timer => timer.at <= until).sort((a, b) => a.at - b.at || a.id - b.id)[0];
			if (!due) break;
			this.now = due.at;
			if (due.every) due.at += Math.max(1, due.every); else this.clear(due.id);
			due.fn();
			await flush(3);
		}
		this.now = until;
		await flush(3);
	}
}

class FakeStorage {
	constructor(seed = {}) { this.map = new Map(Object.entries(seed).map(([key, value]) => [key, String(value)])); }
	getItem(key) { return this.map.has(key) ? this.map.get(key) : null; }
	setItem(key, value) { this.map.set(key, String(value)); }
	removeItem(key) { this.map.delete(key); }
}

class FakeFormData {
	constructor(form) {
		this.list = [];
		if (form) {
			form.elements.filter(field => field.name && !field.disabled && field.tagName !== 'BUTTON' && (!/^(checkbox|radio)$/.test(field.type) || field.checked))
				.forEach(field => this.list.push([field.name, field.value]));
		}
	}
	append(key, value) { this.list.push([key, value]); }
	get(key) { const hit = this.list.find(entry => entry[0] === key); return hit ? hit[1] : null; }
	getAll(key) { return this.list.filter(entry => entry[0] === key).map(entry => entry[1]); }
	has(key) { return this.list.some(entry => entry[0] === key); }
	set(key, value) { this.list = this.list.filter(entry => entry[0] !== key).concat([[key, value]]); }
	entries() { return this.list[Symbol.iterator](); }
	[Symbol.iterator]() { return this.entries(); }
}

function templateHtml(relative) {
	return readFile(relative)
		.replace(/<\?php require __DIR__ \. '\/\.\.\/(src\/includes\/upload_\w+\.php)'; \?>/g, (_all, part) => readFile(part))
		.replace(/<\?= PublicPage::data\('(\w+)'[\s\S]*?\) \?>/g, '<div id="$1" hidden></div>')
		.replace(/<\?(?:php|=)[\s\S]*?(?:\?>|$)/g, '');
}

function dictionaryOf(language) {
	const entries = readFile(`src/lang/${language}.php`).matchAll(/'([a-z0-9_.]+)' => (?:'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)")/g);
	return Object.fromEntries(Array.from(entries, match => [match[1], (match[2] ?? match[3]).replace(/\\(['"\\])/g, '$1')]));
}

function fakeRequests() {
	const requests = [];
	class FakeXhr {
		constructor() {
			this.upload = {};
			this.headers = {};
			this.status = 0;
			this.responseText = '';
			requests.push(this);
		}
		open(method, url) { Object.assign(this, { method, url }); }
		setRequestHeader(name, value) { this.headers[name] = value; }
		send(body) { this.sent = body; }
		abort() {
			if (this.done) return;
			this.done = true;
			this.aborted = true;
			if (this.onabort) this.onabort();
		}
		progress(loaded, total) { this.upload.onprogress({ lengthComputable: true, loaded, total }); }
		async finish(status, body = '') {
			Object.assign(this, { done: true, status, responseText: body });
			this.onload();
			await flush();
		}
		async lose() {
			this.done = true;
			this.onerror();
			await flush();
		}
	}
	return { requests, FakeXhr };
}

function answerWith(value) {
	const status = (value && value.__status) || 200;
	const headers = Object.assign({ 'content-type': 'application/json' }, (value && value.__headers) || {});
	const body = value && value.__body !== undefined ? value.__body : JSON.stringify(value, (key, inner) => (/^__/.test(key) ? undefined : inner));
	return new Response([204, 304].includes(status) ? null : body, { status, headers });
}

function createPage(options = {}) {
	const { html = '', api = {}, loose = false, href = 'https://files.example/', seed = {}, seedLocal = {}, dictionary = null, lang = 'en', globals = {}, observe = false } = options;
	const document = createMiniDocument({ html, loose });
	document.documentElement.setAttribute('lang', lang);
	const timers = new FakeTimers();
	const started = Date.now();
	const { requests, FakeXhr } = fakeRequests();
	class PageDate extends Date {
		constructor(...parts) { super(...(parts.length ? parts : [PageDate.now()])); }
		static now() { return started + timers.now; }
	}
	const window = new MiniEvents();
	const calls = [];
	const errors = [];
	const url = new URL(href);
	const location = {
		get href() { return url.href; },
		set href(value) { this.assigned.push(String(value)); },
		get origin() { return url.origin; },
		get pathname() { return url.pathname; },
		get search() { return url.search; },
		get hash() { return url.hash; },
		get host() { return url.host; },
		get hostname() { return url.hostname; },
		assigned: [],
		reloads: 0,
		assign(value) { this.assigned.push(String(value)); },
		replace(value) { this.assigned.push(String(value)); },
		reload() { this.reloads += 1; }
	};
	const observers = [];
	const fetch = async (input, init = {}) => {
		const target = new URL(typeof input === 'string' ? input : input.url, url.href);
		const headers = new Headers(init.headers || {});
		let body = init.body === undefined ? undefined : init.body;
		if (typeof body === 'string') { try { body = JSON.parse(body); } catch (_error) { body = init.body; } }
		const call = {
			method: (init.method || 'GET').toUpperCase(), action: target.searchParams.get('action') || target.pathname, url: target.href,
			params: Object.fromEntries(target.searchParams), body, headers, init
		};
		calls.push(call);
		let answer = Object.prototype.hasOwnProperty.call(api, call.action) ? api[call.action] : { success: false, error: 'no answer for ' + call.action };
		if (Array.isArray(answer)) answer = answer.length > 1 ? answer.shift() : answer[0];
		if (typeof answer === 'function') answer = await answer(call);
		if (answer instanceof Error) throw answer;
		return answer && typeof answer.text === 'function' ? answer : answerWith(answer);
	};
	Object.assign(window, {
		window, self: window, document, location, fetch, Headers, Response, URL, URLSearchParams, Intl, Promise, console: {
			log() {}, info() {}, warn() {}, debug() {},
			error: (...args) => errors.push(args.map(part => (part instanceof Error ? part.stack : String(part))).join(' '))
		},
		history: { entries: [], replaceState(_state, _title, value) { this.entries.push(String(value)); }, pushState(_state, _title, value) { this.entries.push(String(value)); } },
		navigator: { onLine: true, clipboard: { written: [], writeText(text) { this.written.push(String(text)); return Promise.resolve(); } } },
		sessionStorage: new FakeStorage(seed),
		localStorage: new FakeStorage(seedLocal),
		crypto: webcrypto,
		innerWidth: 1280,
		innerHeight: 900,
		scrollX: 0,
		scrollY: 0,
		scrollTo() {},
		matchMedia: query => ({ matches: false, media: query, addEventListener() {}, removeEventListener() {} }),
		getComputedStyle: element => element.style,
		setTimeout: (fn, delay) => timers.add(fn, delay, 0),
		clearTimeout: id => timers.clear(id),
		setInterval: (fn, delay) => timers.add(fn, delay, delay),
		clearInterval: id => timers.clear(id),
		requestAnimationFrame: fn => timers.add(fn, 0, 0),
		cancelAnimationFrame: id => timers.clear(id),
		queueMicrotask,
		FormData: FakeFormData,
		XMLHttpRequest: FakeXhr,
		Date: PageDate,
		DOMParser: MiniDOMParser,
		Element: MiniElement,
		HTMLElement: MiniElement,
		Node: { TEXT_NODE: 3, ELEMENT_NODE: 1 },
		Event: class { constructor(type, init = {}) { Object.assign(this, { type, bubbles: false, defaultPrevented: false }, init); } },
		CustomEvent: class { constructor(type, init = {}) { Object.assign(this, { type, bubbles: false, defaultPrevented: false, detail: null }, init); } },
		MutationObserver: class {
			constructor(callback) { this.callback = callback; if (observe) observers.push(this); }
			observe() {}
			disconnect() {}
		},
		IntersectionObserver: class { observe() {} unobserve() {} disconnect() {} },
		ResizeObserver: class { observe() {} unobserve() {} disconnect() {} },
		Blob,
		TextDecoder,
		TextEncoder,
		alert: message => errors.push('alert: ' + message)
	}, globals);
	document.defaultView = window;
	if (dictionary) {
		const data = document.createElement('script');
		data.id = 'i18n-data';
		data.textContent = JSON.stringify(dictionary);
		document.head.appendChild(data);
	}
	vm.createContext(window);
	const run = (...names) => names.forEach(name => vm.runInContext(readScript(name), window, { filename: name }));
	const byId = id => document.getElementById(id);
	return {
		window, document, location, timers, calls, requests, errors, observers, run, flush, byId,
		$: selector => document.querySelector(selector),
		$$: selector => document.querySelectorAll(selector),
		sent: action => calls.filter(call => call.action === action),
		press(key, target = document.activeElement, extra = {}) {
			const event = Object.assign({ type: 'keydown', key }, extra);
			target.dispatchEvent(event);
			return event;
		},
		type(id, value) {
			const field = typeof id === 'string' ? byId(id) : id;
			field.value = value;
			field.dispatchEvent({ type: 'input' });
			field.dispatchEvent({ type: 'change' });
			return field;
		},
		evaluate: code => vm.runInContext(code, window)
	};
}

const PANEL_MODULES = [
	'FHPanelFilters', 'FHPanelFiles', 'FHPanelMyFiles', 'FHPanelCollections', 'FHPanelFileOptions', 'FHPanelAccountTools', 'FHPanelUsers', 'FHPanelLanguages', 'FHPanelGroups', 'FHPanelModeration',
	'FHPanelDashboard', 'FHPanelSettings', 'FHPanelNotifications', 'FHPanelDocs', 'FHPanelMyPremium', 'FHPanelPremium',
	'FHPanelPlans', 'FHPanelAdsCommon', 'FHPanelAds', 'FHPanelMyAds', 'FHPanelMail', 'FHPanelSettingsHistory', 'FHPanelPages', 'FHPanelIcons', 'FHPanelBulkOptions', 'FHPanelBoxes'
];
const panelScripts = () => Array.from(
	readFile('public/panel.php').match(/\$scripts = array_keys\(array_filter\(\[([\s\S]*?)\n\]\)\);/)[1].matchAll(/'([a-z-]+)' =>/g),
	match => match[1]
);
const FILE_MODULES = ['FHPanelFilters', 'FHPanelFiles', 'FHPanelMyFiles', 'FHPanelCollections', 'FHPanelFileOptions'];
const NEEDS = {
	'panel-files.js': ['panel-file-tools.js', 'panel-filters.js', 'panel-myfiles.js', 'panel-collections.js', 'panel-file-options.js'],
	'panel-myfiles.js': ['panel-file-tools.js', 'panel-filters.js', 'panel-collections.js', 'panel-file-options.js'],
	'panel-ads-common.js': ['panel-chart.js'],
	'panel-ads.js': ['panel-chart.js', 'panel-ads-common.js'],
	'panel-myads.js': ['panel-chart.js', 'panel-ads-common.js'],
	'panel-dashboard.js': ['panel-chart.js'],
	'panel-premium.js': ['panel-chart.js', 'panel-my-premium.js']
};
function inertModule(name) {
	const code = panelScripts().map(script => readScript(script + '.js')).find(source => source.includes(`window.${name} = `));
	const body = code.match(new RegExp(`window\\.${name} = Object\\.freeze\\(\\{([\\s\\S]*?)\\n?\\s*\\}\\);`)) || code.match(/const publicApi = \{([\s\S]*?)\n\s*\};/);
	const names = body[1].replace(/:[^,\n]*/g, '').split(',').map(part => part.trim()).filter(part => /^\w+$/.test(part));
	return Object.fromEntries(names.map(member => [member, () => Promise.resolve()]));
}

function loadPanelModule(files, options = {}) {
	const list = [].concat(files);
	const { config = {}, perms = [], isAdmin = true, tab = 'files', core = {}, elements = {}, globals = {}, loose = true, util = true } = options;
	const page = createPage(Object.assign({}, options, { loose, href: options.href || 'https://files.example/panel.php?tab=' + tab }));
	const { window, document } = page;
	document.add('div', 'panelBootstrap', { dataset: { config: JSON.stringify(Object.assign({ apiUrl: '/api.php', appUrl: 'https://files.example', host: 'files.example', tab, isAdmin, perms }, config)) } });
	Object.entries(elements).forEach(([id, value]) => {
		const element = document.getElementById(id) || document.add('input', id);
		Object.assign(element, typeof value === 'object' && value !== null ? value : { value });
	});
	const notes = [];
	const confirms = [];
	const opened = [];
	const closed = [];
	Object.assign(window, {
		t(key, params) {
			if (key === 'common.months') return '01 02 03 04 05 06 07 08 09 10 11 12';
			if (key === 'common.date_format') return [params.year, params.month, params.day].join('-');
			return params ? key + ' ' + JSON.stringify(params) : key;
		},
		LANG: options.lang || 'en',
		showNotification: (text, type) => notes.push([text, type]),
		flashMessage(id, text, type) { const box = document.getElementById(id); if (box) box.textContent = text; notes.push([text, type]); },
		openModal: id => { opened.push(id); const modal = document.getElementById(id); if (modal) modal.classList.add('show'); },
		closeModal: id => { closed.push(id); const modal = document.getElementById(id); if (modal) modal.classList.remove('show'); },
		showConfirm: (...args) => { confirms.push(args); }
	});
	window.showModal = window.openModal;
	if (util) page.run('util.js');
	page.run('api.js');
	page.run('ui.js');
	if (!list.includes('ui.js')) window.FHUi.toast = (text, settings) => notes.push([text, settings && settings.type]);
	if (!list.includes('panel.js')) {
		window.FHPanelCore = Object.assign({
			fetchLive: async (address, _key, _useEtag) => {
				const response = await window.fetch(address);
				return response.status === 304 ? { notModified: true, status: 304, data: null } : { notModified: false, status: response.status, data: await response.json() };
			},
			showSkeleton: () => false, finishSkeleton: () => false, bindLabels() {}, refreshUsers() {}, resetManageUserPasswordValidation() {}, resetCollectionValidation() {},
			renderPager: (...args) => window.FHPanelLists.renderPager(...args)
		}, core);
	} else PANEL_MODULES.forEach(name => { window[name] = inertModule(name); });
	Object.assign(window, globals);
	page.run('panel-lists.js');
	if (list.includes('panel.js')) page.run('panel-dialogs.js');
	page.run(...new Set(list.filter(name => !['ui.js', 'panel-lists.js', 'panel-dialogs.js'].includes(name))
		.flatMap(name => [...(NEEDS[name] || []), name])));
	const tick = (...ids) => ids.forEach(id => document.querySelector(`[data-pick="${id}"]`).click());
	return Object.assign(page, { notes, confirms, opened, closed, tick, files: Object.assign({}, ...FILE_MODULES.map(name => window[name])) });
}

module.exports = { createPage, loadPanelModule, panelScripts, readFile, readScript, templateHtml, dictionaryOf, flush, FakeTimers, inertModule };
