'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const { loadPanelModule, panelScripts, readFile, readScript } = require('./support/page');

const HANDLER = /data-fh-(?:click|submit|change|input|keydown|error)=\\?"((?:[^"\\]|\\')*)"/g;
const folder = path.join(__dirname, '..', '..', 'src', 'includes', 'panel');
const templates = ['public/panel.php', ...fs.readdirSync(folder).filter(name => name.endsWith('.php')).map(name => 'src/includes/panel/' + name)].map(readFile);
const scripts = panelScripts().filter(name => name.startsWith('panel')).map(name => name + '.js');

function names(source) {
	const written = Array.from(source.matchAll(HANDLER), match => match[1].replace(/<\?[\s\S]*?\?>|\$\{[^}]*\}/g, '0'))
		.flatMap(handler => handler.split(';').map(statement => (statement.trim().match(/^([A-Za-z_]\w*)\(/) || [])[1]));
	const built = Array.from(source.matchAll(/(?:click: |\$(?:selectionButton|saveBar)\([^)\n]*, )'(\w+)\(|createSorts\(\{ action: '(\w+)'|renderPager\([^\n]*, '(\w+)'/g), match => match[1] || match[2] || match[3]);
	const inRows = Array.from(source.matchAll(/rowButton\(`(?:\$\{own \? '(\w+)' : '(\w+)'\}|(\w+))\(/g), match => match.slice(1)).flat();
	return written.concat(built, inRows).filter(Boolean);
}

test('every button of the panel names an action that the panel has', () => {
	const page = loadPanelModule(scripts, { tab: 'none', loose: true });
	const known = page.window.FHPanelActions;
	const asked = new Set([...templates, ...scripts.map(readScript)].flatMap(names));
	assert.ok(asked.size > 150, 'the scan should find the buttons, it found ' + asked.size);
	assert.deepEqual([...asked].filter(name => typeof known[name] !== 'function').sort(), []);
});

test('two scripts of the panel never offer different things under one name', () => {
	const page = loadPanelModule(scripts, { tab: 'none', loose: true });
	const offered = {};
	const clashes = [];
	Object.keys(page.window).filter(name => /^FHPanel[A-Z]/.test(name) && !['FHPanelActions', 'FHPanelCore', 'FHPanelState', 'FHPanelLists', 'FHPanelDialogs'].includes(name)).forEach(module => {
		Object.entries(page.window[module]).forEach(([name, action]) => {
			if (offered[name] && offered[name].action !== action) clashes.push(`${name}: ${offered[name].module}, ${module}`);
			offered[name] = { action, module };
		});
	});
	assert.ok(Object.keys(offered).length > 150);
	assert.deepEqual(clashes, []);
});
