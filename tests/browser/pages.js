'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

if (typeof WebSocket === 'undefined') {
	if (process.execArgv.includes('--experimental-websocket')) throw new Error('This Node.js has no WebSocket; use version 20.10 or newer.');
	process.exit(spawnSync(process.execPath, ['--experimental-websocket', __filename], { stdio: 'inherit' }).status ?? 1);
}

const { startChrome } = require('./chrome');

const BASE = (process.env.FILEHOST_BROWSER_URL || 'http://localhost:8080').replace(/\/$/, '');
const USER = process.env.FILEHOST_BROWSER_USER || '';
const PASSWORD = process.env.FILEHOST_BROWSER_PASSWORD || '';
const COLLECTION_PASSWORD = 'Kolekcja-2026!';

const files = fs.mkdtempSync(path.join(os.tmpdir(), 'filehost-samples-'));
const sample = (name, content) => { fs.writeFileSync(path.join(files, name), content); return path.join(files, name); };

async function checkLayout(page, where) {
	const wide = await page.evaluate(() => {
		const width = document.documentElement.clientWidth;
		const lists = [...document.querySelectorAll('.table-wrap')].filter(box => box.scrollWidth > box.clientWidth).map(box => 'a list: ' + (box.querySelector('tbody')?.id || ''));
		if (document.documentElement.scrollWidth <= width) return lists;
		return [...lists, ...[...document.querySelectorAll('body *')].filter(element => element.getBoundingClientRect().right > width + 1).slice(0, 5).map(element => element.tagName + '.' + element.className)];
	});
	assert.deepEqual(wide, [], where + ' is wider than the screen');
}

async function signIn(page) {
	await page.click('#authBtn');
	await page.until('the cursor in the sign-in window', () => document.activeElement?.closest('#authModal'));
	await page.settled();
	await page.fill('#authModal form input[name="username"]', USER);
	await page.fill('#authModal form input[name="password"]', PASSWORD);
	await page.press('Enter');
	await page.until('signed in', user => document.getElementById('authUser').style.display === 'block' && document.getElementById('userName').textContent.trim() === user, USER);
	await page.settled();
	await page.evaluate(() => document.querySelector('#authModal .auth-close')?.click());
}

const results = page => page.evaluate(() => [...document.querySelectorAll('#resultList .result-item')].map(item => ({ name: item.querySelector('.result-name').textContent, url: item.querySelector('.result-url').textContent })));

async function uploadAndDownload(chrome, screen, tag) {
	const page = await chrome.openContext(screen);
	const content = `Zażółć gęślą jaźń ${tag} ${Date.now()}\n`.repeat(50);
	const name = `Zdjęcia z wakacji nad morzem 2026 - dzień ${tag}.txt`;
	await page.goto(BASE + '/');
	await checkLayout(page, 'the home page');
	await page.pick('#fileInput', [sample(name, content), sample(`drugi-${tag}.txt`, 'x' + tag)]);
	await page.until('two links', () => document.querySelectorAll('#resultList .result-item').length === 2);
	await checkLayout(page, 'the home page with results');
	const link = (await results(page)).find(result => result.name === name).url;

	await page.goto(link);
	await page.until('the file name', wanted => document.querySelector('.file-name').textContent.trim() === wanted, name);
	await checkLayout(page, 'the file page');
	await page.click('[data-download-action="download"]');
	const got = await page.downloaded();
	assert.equal(got.bytes.toString('utf8'), content, 'the downloaded file is the uploaded one');
	assert.equal(got.name, name);
	assert.deepEqual(page.problems, []);
	await page.close();
}

async function lockedCollection(chrome, screen, tag) {
	const page = await chrome.openContext(screen);
	await page.goto(BASE + '/');
	await signIn(page);
	await page.goto(BASE + '/');
	await page.pick('#fileInput', [sample(`faktura-${tag}.txt`, 'jeden'), sample(`umowa-${tag}.txt`, 'dwa')]);
	await page.until('two links', () => document.querySelectorAll('#resultList .result-item').length === 2);
	await page.click('#createCollectionHome');
	await page.sleep(200);
	await page.fill('#collName', 'Kolekcja ' + tag);
	await page.fill('#collPassword', COLLECTION_PASSWORD);
	await page.fill('#collPassword2', COLLECTION_PASSWORD);
	await page.click('#collForm button[type="submit"]');
	const url = await page.until('the collection link', () => document.getElementById('qrOverlay').classList.contains('show') && document.getElementById('qrLink').textContent);

	const visitor = await chrome.openContext(screen);
	await visitor.goto(url);
	assert.equal(await visitor.evaluate(wanted => document.documentElement.outerHTML.includes(wanted), `faktura-${tag}`), false, 'no file name before the password');
	await visitor.fill('#collPwInput', 'zle-haslo');
	await visitor.press('Enter');
	await visitor.until('the refusal', () => !document.getElementById('collPwError').hidden);
	await visitor.fill('#collPwInput', COLLECTION_PASSWORD);
	await visitor.press('Enter');
	await visitor.until('the files after the password', wanted => document.querySelector('.coll-files')?.textContent.includes(wanted), `faktura-${tag}`);
	await visitor.settled();
	await checkLayout(visitor, 'the unlocked collection');
	await visitor.click('[data-collection-download]');
	assert.equal((await visitor.downloaded()).bytes.subarray(0, 2).toString(), 'PK', 'the ZIP came');
	assert.deepEqual(visitor.problems, []);
	await visitor.close();

	await page.goto(BASE + '/panel.php?tab=myfiles');
	if (await page.evaluate(() => Boolean(document.querySelector('input[type="password"][name="password"]') && !document.getElementById('myFilesBody')))) {
		await page.fill('input[type="password"][name="password"]', PASSWORD);
		await page.press('Enter');
	}
	await page.until('my files', wanted => document.getElementById('myFilesBody')?.textContent.includes(wanted), `faktura-${tag}`);
	await page.until('my collections', wanted => document.getElementById('collectionsBody').textContent.includes(wanted), 'Kolekcja ' + tag);
	await checkLayout(page, 'the panel');
	await page.goto(BASE + '/panel.php?tab=user');
	await page.until('the account tab', () => document.querySelector('.settings-section'));
	await checkLayout(page, 'the account tab');
	assert.deepEqual(page.problems, []);
	await page.close();
}

(async () => {
	const started = Date.now();
	const chrome = await startChrome();
	let failed = 0;
	const step = async (name, task) => {
		try { await task(); console.log(`ok   ${name}`); } catch (error) { failed += 1; console.log(`FAIL ${name}\n${error.stack}`); }
	};
	try {
		for (const [label, screen] of [['phone', { width: 390, height: 844, mobile: true }], ['desktop', { width: 1366, height: 768, mobile: false }]]) {
			await step(`${label}: upload, link, download`, () => uploadAndDownload(chrome, screen, label));
			if (USER) await step(`${label}: sign in, collection with a password, panel`, () => lockedCollection(chrome, screen, label));
		}
	} finally {
		await chrome.close();
		fs.rmSync(files, { recursive: true, force: true });
	}
	console.log(`${failed ? 'FAILED' : 'Passed'} in ${Math.round((Date.now() - started) / 1000)} s`);
	process.exitCode = failed ? 1 : 0;
})();
