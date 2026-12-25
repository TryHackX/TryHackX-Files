'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const cssDir = path.join(__dirname, '../../public/assets/css');
const read = (name) => fs.readFileSync(path.join(cssDir, name), 'utf8');
const strip = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const base = strip(read('base.css'));
const pageFiles = fs.readdirSync(cssDir).filter((f) => f.endsWith('.css') && !['base.css', 'install.css'].includes(f));

test('design tokens and the reset are defined once, in base.css', () => {
	assert.match(base, /:root\s*\{[^}]*--text-muted:/);
	assert.match(base, /\.light\s*\{[^}]*--text-muted:/);
	for (const file of pageFiles) {
		const css = strip(read(file));
		assert.doesNotMatch(css, /(^|\})\s*:root\s*\{/, `${file} redefines :root`);
		assert.doesNotMatch(css, /(^|\})\s*\.light\s*\{/, `${file} redefines the .light tokens`);
		assert.doesNotMatch(css, /(^|\})\s*\.lang-switch\s*\{/, `${file} copies the language switch`);
		assert.doesNotMatch(css, /(^|\})\s*\.auth-box\s*\{/, `${file} copies the account modal`);
		assert.doesNotMatch(css, /(^|\})\s*\.toast-stack\s*\{/, `${file} copies the toast stack`);
		assert.doesNotMatch(css, /(^|[},])\s*(?:\.modal-bg|\.captcha-overlay|\.auth-modal|\.modal|\.modal-btns|\.btn-danger)\s*[{,]/, `${file} copies the dialogs`);
	}
});

test('a dialog taller than the screen keeps its top and its buttons within reach', () => {
	assert.match(base, /@media \(max-width: 600px\) \{[^@]*:is\(\.auth-modal, \.captcha-overlay, \.modal-bg\) > \*\s*\{\s*margin-block:\s*auto;/);
	assert.match(base, /\.modal-body > \.modal-btns:last-child,\s*\.modal-body > :is\(form, div\) > \.modal-btns:last-child\s*\{\s*position:\s*sticky;\s*bottom:\s*0;/);
});

test('fingers get a cross of at least 32 pixels, and names on the collection page three lines', () => {
	assert.match(strip(read('panel-features.css')), /@media \(pointer: coarse\) \{[^@]*\.filter-chip button\s*\{\s*width:\s*3[2-9]px;\s*height:\s*3[2-9]px;/);
	assert.match(strip(read('download.css')), /@media \(max-width: 600px\) \{\s*\.coll-file \.cn\s*\{[^}]*-webkit-line-clamp:\s*3;/);
});

const hex = (s) => s.match(/#([0-9a-f]{6})/i)[1];
const lum = (h) => {
	const c = [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16) / 255)
		.map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
	return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
};
const ratio = (a, b) => {
	const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p);
	return (x + 0.05) / (y + 0.05);
};
const rootTokens = base.match(/:root\s*\{([^}]*)\}/)[1];
const lightTokens = base.match(/\.light\s*\{([^}]*)\}/)[1];
const token = (block, name) => hex(block.match(new RegExp(`--${name}:\\s*([^;]+);`))[1]);

const mix = (top, under, share) => [0, 2, 4].map((i) => Math.round(parseInt(top.slice(i, i + 2), 16) * share + parseInt(under.slice(i, i + 2), 16) * (1 - share)).toString(16).padStart(2, '0')).join('');
const themes = {
	dark: (name) => token(rootTokens, name),
	light: (name) => token(new RegExp(`--${name}:`).test(lightTokens) ? lightTokens : rootTokens, name)
};

test('every colour used for text meets 4.5:1 on the card and on the field colour, in both themes', () => {
	for (const [theme, color] of Object.entries(themes)) {
		for (const name of ['text', 'text-secondary', 'text-muted', 'accent-text', 'success', 'danger', 'warning']) {
			for (const under of ['bg-card', 'bg-secondary']) assert.ok(ratio(color(name), color(under)) >= 4.5, `${theme}: --${name} on --${under} ${ratio(color(name), color(under)).toFixed(2)}`);
		}
	}
});

test('white text meets 4.5:1 on the fills, and badges on their own tint', () => {
	const forms = strip(read('panel-forms.css'));
	for (const [theme, color] of Object.entries(themes)) {
		for (const fill of ['accent', 'accent-hover', 'danger-fill']) assert.ok(ratio('ffffff', color(fill)) >= 4.5, `${theme}: white on --${fill}`);
		for (const [badge, name] of [['success', 'success'], ['danger', 'danger'], ['info', 'accent-text']]) {
			const share = Number(forms.match(new RegExp(`\\.badge-${badge}\\s*\\{\\s*background:\\s*color-mix\\(in srgb, var\\(--${name}\\) (\\d+)%`))[1]) / 100;
			assert.ok(ratio(color(name), mix(color(name), color('bg-card'), share)) >= 4.5, `${theme}: .badge-${badge}`);
		}
	}
});

test('the accent behind white text is never used as the colour of text', () => {
	const root = path.join(__dirname, '../..');
	const places = [...fs.readdirSync(cssDir).map(name => 'public/assets/css/' + name), ...fs.readdirSync(path.join(root, 'src/includes/panel')).map(name => 'src/includes/panel/' + name)];
	for (const file of places) assert.doesNotMatch(fs.readFileSync(path.join(root, file), 'utf8'), /(?<![\w-])color:\s*var\(--accent\)/, file);
});

test('every kind of notice the panel uses has a style', () => {
	const css = pageFiles.map(read).join('\n');
	const views = path.join(__dirname, '../../src/includes/panel');
	const kinds = new Set(fs.readdirSync(views).flatMap(name => Array.from(fs.readFileSync(path.join(views, name), 'utf8').matchAll(/\balert-([a-z]+)\b/g), match => match[1])));
	assert.ok(kinds.has('warning') && kinds.has('error'));
	for (const kind of kinds) assert.match(css, new RegExp(`\\.alert-${kind}\\s*\\{`), kind);
});

test('the hidden attribute wins over any class that sets display', () => {
	assert.match(base, /(^|\})\s*\[hidden\]\s*\{\s*display:\s*none\s*!important;\s*\}/);
});

test('toasts are drawn above every dialog and backdrop', () => {
	const stack = Number(base.match(/\.toast-stack\s*\{[^}]*z-index:\s*(\d+)/)[1]);
	for (const file of fs.readdirSync(cssDir).filter((f) => f.endsWith('.css'))) {
		const css = strip(read(file));
		for (const rule of css.matchAll(/([^{}]+)\{([^{}]*z-index:\s*(\d+)[^{}]*)\}/g)) {
			const selector = rule[1].trim();
			if (/\.toast\b|\.toast-stack|\.modern-notification|#notification/.test(selector)) continue;
			assert.ok(Number(rule[3]) < stack, `${file}: "${selector}" (z-index ${rule[3]}) would cover the toasts`);
		}
	}
});

test('a red button keeps a red edge on hover', () => {
	assert.match(base, /\.btn\.btn-danger\s*\{\s*border-color:\s*var\(--danger\);/);
	assert.ok(base.indexOf('.btn.btn-danger {') > base.indexOf('.btn:hover {'), 'equal weight, so the later rule wins');
});

test('every keyboard stop gets the accent focus ring, not the browser default', () => {
	const ring = base.match(/\.logo:focus-visible,\s*\.premium-teaser:focus-visible,\s*input\[type="checkbox"\]:focus-visible,\s*input\[type="radio"\]:focus-visible\s*\{([^}]*)\}/);
	assert.ok(ring, 'logo, premium teaser, checkboxes and radios share the ring');
	assert.match(ring[1], /outline:\s*2px solid var\(--accent-text\)/);
	assert.match(base, /th\[tabindex\]:focus-visible\s*\{[^}]*outline:\s*2px solid var\(--accent-text\);[^}]*outline-offset:\s*-2px;/);
});

test('nothing takes the ring away from a box to tick, and a switch shows it on its slider', () => {
	for (const file of ['base.css', ...pageFiles]) {
		for (const [, selectors, body] of strip(read(file)).matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
			if (!/outline:\s*none/.test(body)) continue;
			for (const selector of selectors.split(/,(?![^(]*\))/)) assert.doesNotMatch(selector, /(^|\s)input(?::focus|:focus-visible)?\s*$/, `${file}: ${selector.trim()}`);
		}
	}
	assert.match(strip(read('panel-features.css')), /\.lang-toggle input:focus-visible \+ span\s*\{\s*outline:\s*2px solid/);
});

test('the header wraps on phones instead of widening the page', () => {
	const phone = base.match(/@media \(max-width: 600px\) \{\s*header\s*\{([^}]*)\}\s*\.header-actions\s*\{([^}]*)\}/);
	assert.ok(phone, 'base.css keeps the phone header block');
	assert.match(phone[1], /flex-wrap:\s*wrap/);
	assert.match(phone[2], /flex-wrap:\s*wrap/);
	assert.match(base, /(^|\})\s*header\s*\{[^}]*position:\s*relative/);
});

test('form controls are at least 16px on phones (no iOS focus zoom)', () => {
	const phone = base.match(/@media \(max-width: 768px\)\s*\{\s*input:not\(\[type="checkbox"\]\)[^{]*\{\s*font-size:\s*16px;\s*\}\s*select,\s*textarea\s*\{\s*font-size:\s*16px\s*!important;\s*\}/);
	assert.ok(phone, 'inputs by specificity, selects and text areas with !important');
});

test('no stylesheet animates every property', () => {
	for (const file of fs.readdirSync(cssDir).filter((f) => f.endsWith('.css'))) {
		assert.doesNotMatch(read(file), /transition:\s*all\b/, `${file} uses transition: all`);
	}
});

test('reduced motion still switches animation off everywhere', () => {
	assert.match(base, /@media \(prefers-reduced-motion: reduce\)\s*\{\s*\*,\s*\*::before,\s*\*::after\s*\{[^}]*animation-duration:\s*0\.01ms !important;[^}]*transition-duration:\s*0\.01ms !important;/);
});

test('the price list is loaded by the page of plans only', () => {
	const { index, premium } = Object.fromEntries(['index', 'premium'].map((name) => [name, strip(read(name + '.css'))]));
	assert.match(premium, /\.plan-card\s*\{/);
	assert.doesNotMatch(index, /\.(?:plan|promo)-[a-z]/);
	const root = path.join(__dirname, '../../public');
	assert.deepEqual(fs.readdirSync(root).filter((name) => name.endsWith('.php') && fs.readFileSync(path.join(root, name), 'utf8').includes('/assets/css/premium.css')), ['premium.php']);
});

test('every page that shows the site header links base.css before its own stylesheet', () => {
	const root = path.join(__dirname, '../..');
	const pages = {
		'public/index.php': 'index.css',
		'public/premium.php': 'premium.css',
		'public/download.php': 'download.css',
		'public/collection.php': 'download.css',
		'public/panel.php': 'panel.css',
		'src/includes/panel_reauth_page.php': 'index.css'
	};
	for (const [page, own] of Object.entries(pages)) {
		const html = fs.readFileSync(path.join(root, page), 'utf8');
		const b = html.indexOf('/assets/css/base.css');
		assert.ok(b > 0, `${page} links base.css`);
		assert.ok(b < html.indexOf(`/assets/css/${own}`), `${page} links base.css before ${own}`);
		assert.doesNotMatch(html, /<style[\s>][\s\S]*?\.coll-file/, `${page} carries page rules inline`);
	}
});

test('a link in a sentence never falls back to the blue of the browser, and any rule of its own place wins', () => {
	assert.match(base, /:where\(a:not\(\[class\]\)\) \{\s*color: var\(--accent-text\);/);
	for (const file of ['base.css', ...pageFiles]) assert.doesNotMatch(strip(read(file)), /(?<!where\()a:not\(\[class\]\)/, file);
});
