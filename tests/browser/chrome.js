'use strict';

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawn } = require('node:child_process');

const CANDIDATES = [
	process.env.CHROME_PATH,
	'/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
	'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
	'C:/Program Files/Google/Chrome/Application/chrome.exe',
	'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
];

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

function ownClipboard() {
	const written = [];
	window.copied = written;
	const clipboard = { writeText: text => { written.push(String(text)); return Promise.resolve(); } };
	Object.defineProperty(Navigator.prototype, 'clipboard', { configurable: true, get: () => clipboard });
}

async function startChrome() {
	const program = CANDIDATES.find(candidate => candidate && fs.existsSync(candidate));
	if (!program) throw new Error('No Chrome or Chromium found. Set CHROME_PATH.');
	const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'filehost-browser-'));
	const child = spawn(program, [
		'--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run', '--no-default-browser-check',
		'--disable-background-networking', '--disable-component-update', '--disable-gpu', ...(process.env.CI ? ['--no-sandbox'] : []), 'about:blank'
	], { stdio: ['ignore', 'ignore', 'pipe'] });
	const address = await new Promise((resolve, reject) => {
		let output = '';
		const timer = setTimeout(() => reject(new Error('Chrome did not start: ' + output)), 20000);
		child.stderr.on('data', chunk => {
			output += chunk;
			const match = /DevTools listening on (ws:\S+)/.exec(output);
			if (match) { clearTimeout(timer); resolve(match[1]); }
		});
		child.on('exit', code => reject(new Error(`Chrome ended with ${code}: ${output}`)));
	});
	const socket = new WebSocket(address);
	await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = () => reject(new Error('No connection to Chrome.')); });

	let last = 0;
	const waiting = new Map();
	const listeners = [];
	socket.onmessage = message => {
		const data = JSON.parse(message.data);
		if (data.id) {
			const { resolve, reject, method } = waiting.get(data.id);
			waiting.delete(data.id);
			if (data.error) reject(new Error(method + ': ' + data.error.message)); else resolve(data.result);
		} else listeners.slice().forEach(listener => listener(data));
	};
	const send = (method, params = {}, sessionId = undefined) => new Promise((resolve, reject) => {
		last += 1;
		waiting.set(last, { resolve, reject, method });
		socket.send(JSON.stringify({ id: last, method, params, sessionId }));
	});

	async function close() {
		const ended = new Promise(resolve => child.once('exit', resolve));
		await Promise.race([send('Browser.close').catch(() => {}), sleep(3000)]);
		await Promise.race([ended, sleep(3000)]);
		child.kill();
		for (let i = 0; i < 10; i += 1) {
			try { fs.rmSync(profile, { recursive: true, force: true }); break; } catch (_error) { await sleep(300); }
		}
	}

	async function openContext({ width, height, mobile }) {
		const { browserContextId } = await send('Target.createBrowserContext');
		const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId });
		const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
		const problems = [];
		const running = new Set();
		let lastRequest = Date.now();
		const downloads = new Map();
		const folder = fs.mkdtempSync(path.join(os.tmpdir(), 'filehost-download-'));
		const call = (method, params) => send(method, params, sessionId);
		listeners.push(event => {
			if (event.method === 'Browser.downloadProgress' && downloads.has(event.params.guid)) downloads.get(event.params.guid).state = event.params.state;
			if (event.method === 'Browser.downloadWillBegin') downloads.set(event.params.guid, { name: event.params.suggestedFilename, state: 'inProgress' });
			if (event.sessionId !== sessionId) return;
			if (event.method === 'Runtime.exceptionThrown') problems.push(event.params.exceptionDetails.exception?.description || event.params.exceptionDetails.text);
			if (event.method === 'Runtime.consoleAPICalled' && event.params.type === 'error') problems.push(event.params.args.map(arg => arg.value ?? arg.description).join(' '));
			if (event.method === 'Network.requestWillBeSent') { running.add(event.params.requestId); lastRequest = Date.now(); }
			if (/^Network\.(?:responseReceived|loadingFinished|loadingFailed)$/.test(event.method)) { running.delete(event.params.requestId); lastRequest = Date.now(); }
			if (event.method === 'Page.javascriptDialogOpening') call('Page.handleJavaScriptDialog', { accept: true }).catch(() => {});
		});
		await Promise.all([
			call('Page.enable'), call('Runtime.enable'), call('DOM.enable'), call('Network.enable'),
			call('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile }),
			call('Emulation.setTouchEmulationEnabled', { enabled: mobile }),
			call('Page.addScriptToEvaluateOnNewDocument', { source: `(${ownClipboard})()` }),
			send('Browser.setDownloadBehavior', { behavior: 'allowAndName', browserContextId, downloadPath: folder, eventsEnabled: true })
		]);

		const evaluate = async (source, ...args) => {
			const expression = typeof source === 'function' ? `(${source})(${args.map(arg => JSON.stringify(arg)).join(',')})` : source;
			const { result, exceptionDetails } = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
			if (exceptionDetails) throw new Error((exceptionDetails.exception?.description || exceptionDetails.text) + '\n' + expression.slice(0, 200));
			return result.value;
		};
		const until = async (what, source, ...args) => {
			const end = Date.now() + 20000;
			for (;;) {
				let value;
				try { value = await evaluate(source, ...args); } catch (error) { if (Date.now() > end) throw error; }
				if (value) return value;
				if (Date.now() > end) {
					const seen = await evaluate(() => location.href + ' | ' + document.title + ' | ' + [...document.querySelectorAll('[role="alert"], [role="status"], .auth-message.show, .file-status, h1, h2')].filter(node => node.offsetHeight).map(node => node.innerText.trim()).filter(Boolean).join(' / ').slice(0, 600));
					throw new Error(`Waited too long: ${what} (${seen})`);
				}
				await sleep(100);
			}
		};
		return {
			problems, evaluate, until, sleep,
			async goto(url) {
				running.clear();
				await call('Page.navigate', { url });
				await until('the page ' + url, () => document.readyState === 'complete' && location.href !== 'about:blank');
				await this.settled();
			},
			async settled() {
				const end = Date.now() + 10000;
				while (Date.now() < end && (running.size > 0 || Date.now() - lastRequest < 250)) await sleep(50);
			},
			async click(selector) {
				const box = await until('visible ' + selector, wanted => {
					const element = document.querySelector(wanted);
					if (!element) return null;
					element.scrollIntoView({ block: 'center', behavior: 'instant' });
					const rect = element.getBoundingClientRect();
					const x = rect.left + rect.width / 2;
					const y = rect.top + rect.height / 2;
					const hit = document.elementFromPoint(x, y);
					return rect.width > 0 && hit && (hit === element || element.contains(hit) || hit.contains(element)) ? { x, y } : null;
				}, selector);
				for (const type of ['mousePressed', 'mouseReleased']) await call('Input.dispatchMouseEvent', { type, ...box, button: 'left', clickCount: 1 });
			},
			async fill(selector, text) {
				await until('field ' + selector, wanted => { const field = document.querySelector(wanted); if (!field || !field.offsetWidth) return false; field.focus(); field.select?.(); return true; }, selector);
				await call('Input.insertText', { text });
				await until(selector + ' to hold what was typed', (wanted, typed) => document.querySelector(wanted).value === typed, selector, text);
			},
			async press(key) {
				const extra = key === 'Enter' ? { code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' } : { code: key, windowsVirtualKeyCode: key === 'Escape' ? 27 : 9 };
				await call('Input.dispatchKeyEvent', { type: 'keyDown', key, ...extra });
				await call('Input.dispatchKeyEvent', { type: 'keyUp', key, ...extra });
			},
			async pick(selector, files) {
				const { root } = await call('DOM.getDocument');
				const { nodeId } = await call('DOM.querySelector', { nodeId: root.nodeId, selector });
				await call('DOM.setFileInputFiles', { nodeId, files });
			},
			async downloaded() {
				const end = Date.now() + 30000;
				for (;;) {
					const done = Array.from(downloads).find(([guid, item]) => item.state === 'completed' && fs.existsSync(path.join(folder, guid)));
					if (done) { downloads.delete(done[0]); return { name: done[1].name, bytes: fs.readFileSync(path.join(folder, done[0])) }; }
					if (Date.now() > end) throw new Error('Nothing was downloaded: ' + JSON.stringify(Array.from(downloads.values())));
					await sleep(100);
				}
			},
			async screenshot(file) {
				const { data } = await call('Page.captureScreenshot', { format: 'png' });
				fs.writeFileSync(file, Buffer.from(data, 'base64'));
			},
			async close() {
				await send('Target.disposeBrowserContext', { browserContextId }).catch(() => {});
				fs.rmSync(folder, { recursive: true, force: true });
			}
		};
	}
	return { openContext, close };
}

module.exports = { startChrome };
