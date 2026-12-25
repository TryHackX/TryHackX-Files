'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

const { createPage, readScript } = require('./support/page');

test('FHUploadSession stores, announces and clears the tab\'s upload token', () => {
	const { window, run } = createPage();
	run('bootstrap.js');
	const stored = key => window.sessionStorage.getItem(key);
	const seen = [];
	window.FHUploadSession.subscribe((token, expires) => seen.push([token, expires]));

	window.FHUploadSession.replace('NEW', 1234);
	assert.equal(stored('uploadToken'), 'NEW');
	assert.equal(stored('uploadTokenExpiry'), '1234');
	assert.equal(window.FHUploadSession.current(), 'NEW');

	window.FHUploadSession.clear();
	assert.equal(stored('uploadToken'), null);
	assert.equal(stored('uploadTokenExpiry'), null);
	assert.equal(window.FHUploadSession.current(), '');
	assert.deepEqual(seen, [['NEW', 1234], ['', 0]]);
});

test('signing out sends the token to be revoked and drops it; signing in adopts a handed-over one', () => {
	const auth = readScript('auth.js');
	const api = readScript('api.js');
	const signOut = api.slice(api.indexOf('async function signOut'), api.indexOf('window.FHApi = {'));
	assert.match(signOut, /FHApi\.post\('user_logout',\s*\{\s*upload_token:/);
	assert.match(signOut, /uploads\.clear\(\)/);
	assert.equal((auth.match(/^\s*finishSignIn\(data\);/gm) || []).length, 2, 'password and 2FA sign-in end the same way');
	assert.match(auth, /function finishSignIn\(data\) \{\s*adoptUploadToken\(data\);/);
	assert.match(auth, /FHUploadSession\.replace\(data\.upload_token/);

	for (const script of [auth, readScript('panel.js')]) {
		const logout = script.slice(script.indexOf('async function handleLogout'), script.indexOf('async function handleLogout') + 400);
		assert.match(logout, /FHApi\.signOut\(\)/);
	}
});
