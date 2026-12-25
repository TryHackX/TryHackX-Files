'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage } = require('./support/page');

function load() {
	const page = createPage({ html: '<div id="place"></div>' });
	page.run('file-icons.js');
	return page;
}

test('the ending decides the icon and the name of the type, whatever its letters', () => {
	const { window } = load();
	assert.equal(window.fileTypeLabel('photo.JPG', 'application/octet-stream'), 'JPEG');
	assert.match(window.fileIcon('Report.Final.PDF', ''), /fa-file-pdf/);
	assert.equal(window.fileTypeLabel('backup.tar.gz', ''), 'GZip');
});

test('an unknown ending falls back to the kind the server recognised, then to the ending itself', () => {
	const { window } = load();
	assert.match(window.fileIcon('clip.xyz', 'video/x-unknown'), /fa-file-video/);
	assert.equal(window.fileTypeLabel('clip.xyz', 'video/x-unknown'), 'video/x-unknown');
	assert.equal(window.fileTypeLabel('data.xyz', ''), 'XYZ');
	assert.match(window.fileIcon('data.constructor', ''), /class="fa-solid fa-file" title="CONSTRUCTOR"/);
	assert.match(window.fileIcon('', ''), /class="fa-solid fa-file"/);
});

test('a name and a type from a stranger stay text in the icon', () => {
	const { window, byId } = load();
	for (const [name, mime] of [['a."><img src=x onerror=evil()>', ''], ['a.xyz', '"><svg onload=evil()>/x']]) {
		byId('place').innerHTML = window.fileIcon(name, mime);
		assert.equal(byId('place').children.length, 1);
		assert.equal(byId('place').children[0].children.length, 0);
		assert.deepEqual(Object.keys(byId('place').children[0].attributes || {}).filter(attribute => /^on/.test(attribute)), []);
		assert.equal(window.fileIconElement(name, mime).title, byId('place').children[0].title);
	}
});
