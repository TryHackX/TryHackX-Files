'use strict';

const { createPage, templateHtml, dictionaryOf, flush } = require('./page');

const HTML = templateHtml('public/index.php');
const ENGLISH = dictionaryOf('en');
const COLLECTIONS = ['file-passwords.js', 'upload-collection.js'];

async function open(options = {}) {
	const { user = 0, limit = 0, uploaded = 0, captcha = false, kept = null, keptFor = 60 * 60 * 1000, results = null, api = {}, config = {}, parallel = 3, seedLocal = {}, locks, without = [] } = options;
	let given = 0;
	const seed = kept ? { uploadToken: kept, uploadTokenExpiry: String(Date.now() + keptFor) } : {};
	if (results) seed.uploadResults = JSON.stringify(results);
	const page = createPage({
		html: HTML, dictionary: ENGLISH, seed, seedLocal,
		api: Object.assign({
			verify_captcha: () => { given += 1; return { success: true, token: 'T' + given, valid: true, files_limit: limit, files_uploaded: 0 }; },
			token_info: { success: true, valid: true, files_limit: limit, files_uploaded: uploaded },
			upload_status: { success: true, status: 'running' }
		}, api)
	});
	page.document.head.insertAdjacentHTML('beforeend', `<meta name="session-user" content="${user}"><meta name="api-base" content="/api.php"><meta name="share-links" content="{&quot;file&quot;:&quot;/app/f/&quot;,&quot;collection&quot;:&quot;/app/c/&quot;}">`);
	page.byId('indexBootstrap').dataset.config = JSON.stringify(Object.assign({
		appUrl: '/app', uploadUrl: '/api/upload', guestLimitMB: 250, userLimitMB: 5120, maxSizeMB: 250, blockedExtensions: ['exe'],
		parallel, keepResults: true, collUploadExempt: true, batchFiles: 500, folders: true, collectionMax: 200, recentDays: 30, collectionScripts: COLLECTIONS.map(name => '/app/assets/js/' + name)
	}, config));
	page.byId('uoDays').innerHTML = [0, 1, 7, 30].map(days => `<option value="${days}">${days}</option>`).join('');
	without.forEach(id => page.byId(id).remove());
	page.run('bootstrap.js', 'util.js', 'api.js', 'ui.js', 'file-icons.js');
	if (locks) page.window.navigator.locks = locks;
	page.questions = [];
	page.window.FHCaptcha = {
		settings: { enabled: captcha, lifetime: 120 },
		ask: options => new Promise(answer => page.questions.push({ answer, text: options.text.key }))
	};
	page.run('upload-options.js', 'upload-sources.js', 'upload-session.js', 'upload-parts.js', 'uploader.js', 'recent-uploads.js', 'upload-results.js', 'upload-password.js', ...(user ? COLLECTIONS : []), 'index.js');
	await flush();
	let picked = 0;
	page.pick = async (...files) => {
		page.byId('fileInput').files = files.map(file => {
			picked += 1;
			return typeof file === 'string' ? { name: file, size: 10 + picked, lastModified: picked } : Object.assign({ size: 10, lastModified: 1 }, file);
		});
		page.byId('fileInput').dispatchEvent({ type: 'change' });
		await flush();
	};
	page.signIn = async (id, loads = true) => {
		page.window.FHSession.setUser(id);
		page.window.updateLimits({ id });
		for (const script of page.$$('script[data-collections]')) {
			if (loads) page.run(script.src.split('/').pop());
			script.dispatchEvent({ type: loads ? 'load' : 'error' });
		}
		await flush();
	};
	page.rows = () => page.$$('#fileList .file-item:not(.removing)');
	page.row = index => {
		const row = page.rows()[index];
		return { name: row.querySelector('.file-name').textContent, main: row.querySelector('.file-status-main').textContent, sub: row.querySelector('.file-status-sub').textContent, retry: Boolean(row.querySelector('.retry')) };
	};
	page.cards = () => page.$$('#resultList .result-item');
	page.asked = () => page.questions.some(question => !question.done);
	page.answer = async result => { const question = page.questions.at(-1); question.done = true; question.answer(result); await flush(); };
	page.solve = () => { given += 1; return page.answer({ success: true, token: 'T' + given, files_limit: limit }); };
	page.toasts = () => page.$$('.toast-item').map(item => item.textContent);
	page.live = () => page.requests.filter(request => !request.done);
	page.leaving = () => { const event = { type: 'beforeunload' }; page.window.dispatchEvent(event); return Boolean(event.defaultPrevented); };
	page.click = async target => { (typeof target === 'string' ? page.$(target) : target).click(); await flush(); };
	return page;
}

module.exports = { open, ENGLISH, HTML };
