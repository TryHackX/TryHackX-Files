'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { readFile } = require('./support/page');

test('the sentence of an empty list takes the whole width and wraps', () => {
	const css = readFile('public/assets/css/panel-tables.css');
	assert.match(css, /\.as-cards > tbody td\[colspan\]\s*\{\s*flex:\s*1 1 100%;/);
	assert.match(readFile('public/assets/css/panel.css'), /\.table-wrap td\.empty\s*\{[^}]*white-space:\s*normal;/);
});
