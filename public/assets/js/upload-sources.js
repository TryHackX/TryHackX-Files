(function () {
	'use strict';

	const SYSTEM_FILE = /^(\.DS_Store|Thumbs\.db|desktop\.ini|\._.*)$/i;
	const NAMELESS = /^image\.(png|jpe?g|gif|webp|bmp|tiff?|avif)$/i;
	const JUST_NOW_MS = 10000;
	const FOLDERS_PER_FILE = 4;
	const byId = id => document.getElementById(id);
	const refuse = (key, params) => window.FHUi.toast(window.t(key, params), { type: 'error' });

	const nextEntries = reader => new Promise((resolve, reject) => reader.readEntries(resolve, reject));
	const openEntry = entry => new Promise((resolve, reject) => entry.file(resolve, reject));

	async function readFolder(top, most) {
		const found = [];
		const folders = [top];
		for (let i = 0; i < folders.length; i += 1) {
			const reader = folders[i].createReader();
			for (let batch = await nextEntries(reader); batch.length; batch = await nextEntries(reader)) {
				batch.forEach(entry => {
					if (entry.isDirectory) folders.push(entry);
					else if (!SYSTEM_FILE.test(entry.name)) found.push(entry);
				});
				if (found.length > most || folders.length > (most + 1) * FOLDERS_PER_FILE) return null;
			}
		}
		return Promise.all(found.map(async entry => ({ file: await openEntry(entry), path: entry.fullPath.replace(/^\//, '') })));
	}

	function named(file) {
		if (!NAMELESS.test(file.name) || Date.now() - file.lastModified > JUST_NOW_MS) return file;
		const now = new Date();
		const two = number => String(number).padStart(2, '0');
		const time = [now.getFullYear(), two(now.getMonth() + 1), two(now.getDate())].join('-')
			+ ' ' + [two(now.getHours()), two(now.getMinutes()), two(now.getSeconds())].join('-');
		return new File([file], window.t('up.pasted_name', { time }) + '.' + file.name.split('.').pop().toLowerCase(), {
			type: file.type, lastModified: file.lastModified
		});
	}

	function carried(transfer) {
		const items = Array.from(transfer.items || []).filter(item => item.kind === 'file');
		if (!items.length) return Array.from(transfer.files || [], file => ({ file }));
		return items.map(item => {
			const entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
			return entry && entry.isDirectory ? { folder: entry } : { file: item.getAsFile() };
		}).filter(one => one.folder || one.file);
	}

	function wire({ add, most, extras }) {
		const dropZone = byId('dropZone');
		const fileInput = byId('fileInput');
		const folderInput = byId('folderInput');

		function addFiles(files) {
			if (files.length > most) refuse('up.too_many_at_once', { n: most });
			else if (files.length) add(files);
		}

		function addFolder(name, files) {
			if (!files.length) {
				refuse('up.folder_empty', { name });
				return;
			}
			add(files.map(one => one.file), { name, paths: new Map(files.map(one => [one.file, one.path])) });
		}

		async function take(things) {
			const loose = things.filter(one => one.file).map(one => one.file);
			addFiles(loose);
			let left = most - loose.length;
			for (const { folder } of things.filter(one => one.folder)) {
				const { name } = folder;
				if (!extras) {
					refuse('up.folder_off', { name });
					continue;
				}
				try {
					const files = await readFolder(folder, left);
					if (files === null) {
						refuse('up.folder_too_big', { name, n: most });
						return;
					}
					left -= files.length;
					addFolder(name, files);
				} catch (error) {
					refuse('up.folder_unreadable', { name });
				}
			}
		}

		byId('browseBtn').addEventListener('click', () => fileInput.click());
		dropZone.addEventListener('click', event => {
			if (event.target === dropZone || event.target.closest('.drop-zone-icon')) fileInput.click();
		});
		fileInput.addEventListener('change', () => {
			addFiles(Array.from(fileInput.files));
			fileInput.value = '';
		});

		if (folderInput) {
			byId('folderBtn').hidden = !('webkitdirectory' in folderInput);
			byId('folderBtn').addEventListener('click', () => folderInput.click());
			folderInput.addEventListener('change', () => {
				const files = Array.from(folderInput.files).filter(file => !SYSTEM_FILE.test(file.name))
					.map(file => ({ file, path: file.webkitRelativePath }));
				const name = files.length ? files[0].path.split('/')[0] : '';
				if (files.length > most) refuse('up.folder_too_big', { name, n: most });
				else if (files.length) addFolder(name, files);
				folderInput.value = '';
			});
		}

		const carriesFiles = event => Array.from((event.dataTransfer && event.dataTransfer.types) || []).includes('Files');
		document.addEventListener('dragover', event => {
			if (!carriesFiles(event)) return;
			event.preventDefault();
			dropZone.classList.add('dragover');
		});
		document.addEventListener('dragleave', event => {
			if (!event.relatedTarget) dropZone.classList.remove('dragover');
		});
		document.addEventListener('drop', event => {
			dropZone.classList.remove('dragover');
			if (!carriesFiles(event)) return;
			event.preventDefault();
			take(carried(event.dataTransfer));
		});

		document.addEventListener('paste', event => {
			const data = event.clipboardData;
			if (!extras || !data || document.querySelector('.captcha-overlay.show, .auth-modal.show')) return;
			const typing = event.target.closest && event.target.closest('input, textarea, [contenteditable]');
			if (typing && Array.from(data.types).includes('text/plain')) return;
			const things = carried(data);
			if (!things.length) return;
			event.preventDefault();
			take(things.map(one => (one.file ? { file: named(one.file) } : one)));
		});
	}

	window.FHUploadSources = Object.freeze({ wire });
}());
