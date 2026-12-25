'use strict';

(function () {
	const APP = window.FHUtil.readConfig('indexBootstrap');
	const byId = id => document.getElementById(id);
	const uploadOptions = window.FHUploadOptions.create();
	let account = window.FHSession ? window.FHSession.userId() : 0;
	let collections = null;

	['uploadToken', 'uploadTokenExpiry'].forEach(key => window.FHStorage.local.remove(key));

	const results = window.FHUploadResults.create({
		appUrl: APP.appUrl,
		keep: APP.keepResults,
		describe: uploadOptions.describe,
		onChange: () => collections?.refresh(),
		onPassword: id => passwords.show(id),
		onDeleted: id => uploader.forget(id),
		onForget: id => recent.forget(id),
		onClear: () => recent.draw()
	});
	const passwords = window.FHUploadPassword.create({ results, onProtected: file => recent.keep(file) });

	function showLimit(bytes) {
		byId('limitSize').textContent = window.FHUtil.formatSize(bytes);
	}

	function openCollections() {
		if (collections || !account) return;
		if (window.FHUploadCollection) {
			collections = window.FHUploadCollection.create({ appUrl: APP.appUrl, results, account: () => account, exempt: APP.collUploadExempt, most: APP.collectionMax });
			collections.refresh();
			return;
		}
		if (document.querySelector('script[data-collections]')) return;
		const scripts = APP.collectionScripts.map(address => {
			const script = document.createElement('script');
			script.src = address;
			script.async = false;
			script.dataset.collections = '';
			script.addEventListener('error', () => scripts.forEach(one => one.remove()));
			return script;
		});
		scripts.at(-1).addEventListener('load', openCollections);
		document.head.append(...scripts);
	}

	function updateLimits(user) {
		const before = account;
		account = user ? Number(user.id) || 0 : 0;
		if (account !== before) {
			const bytes = (user ? APP.userLimitMB : APP.guestLimitMB) * 1024 * 1024;
			showLimit(bytes);
			uploader.setMaxSize(bytes);
		}
		openCollections();
		collections?.refresh();
	}

	byId('homeAuthOpen').addEventListener('click', () => window.showAuthModal?.());

	const uploader = window.FHUploader.create({
		options: uploadOptions,
		uploadUrl: APP.uploadUrl,
		partSize: Number(APP.partSize) || 0,
		parallel: APP.parallel,
		maxSize: APP.maxSizeMB * 1024 * 1024,
		blocked: APP.blockedExtensions,
		onResult: file => { results.add(file); results.save(); recent.keep(file); },
		onDelete: results.remove,
		onMaxSize: showLimit,
		onFolder: (folder, ids) => collections?.offerFolder(folder, ids)
	});
	window.FHUploadSources.wire({ add: uploader.add, most: APP.batchFiles, extras: APP.folders });
	openCollections();
	results.restore(account);
	const recent = window.FHRecentUploads.create({
		days: APP.recentDays,
		results: results.all,
		describe: uploadOptions.describe,
		copy: (target, url) => window.FHUploadResults.copyWithTip(target, url, t('common.copied')),
		onDelete: async file => {
			const gone = await results.remove(file);
			if (gone) uploader.forget(file.id);
			return gone;
		}
	});
	window.FHUtil.forgetParam('msg');

	window.updateLimits = updateLimits;
	if (typeof updateAuthUI === 'function') updateAuthUI();
})();
