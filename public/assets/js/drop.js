(function () {
	'use strict';

	const byId = id => document.getElementById(id);
	const box = window.FHUtil.readConfig('dropBootstrap');
	const withProof = (action, body) => window.FHCaptcha.withProof(proof => (
		window.FHApi.post(action, Object.assign({ box: box.id }, body, proof ? { captcha_proof: proof } : {}))
	));

	function askForPassword(form) {
		const field = byId('dropPwInput');
		const problem = byId('dropPwError');
		const say = text => {
			problem.textContent = text;
			problem.hidden = text === '';
		};
		form.addEventListener('submit', event => {
			event.preventDefault();
			say('');
			window.FHUi.singleFlight('drop-unlock', async () => {
				try {
					const answer = await withProof('drop_unlock', { password: field.value });
					if (!answer) return;
					if (answer.success) {
						window.location.reload();
						return;
					}
					say(answer.error || window.t('common.connection_error'));
					field.select();
				} catch (error) {
					say(window.t('common.connection_error'));
				}
			}, byId('dropPwBtn'));
		});
	}

	function takeFiles() {
		const { msg, setText } = window.FHLang;
		const { formatSize } = window.FHUtil;
		const left = { bytes: box.bytes, files: box.files };
		let arrived = 0;

		function count(file, direction) {
			left.bytes = Math.max(0, left.bytes - direction * file.size);
			left.files = Math.max(0, left.files - direction);
			arrived += direction;
			byId('dropBytes').textContent = formatSize(left.bytes);
			byId('dropFiles').textContent = String(left.files);
			setText(byId('dropThanks'), arrived ? msg('drop.thanks', { n: arrived }) : '');
			byId('dropThanks').classList.toggle('show', arrived > 0);
		}

		async function takeBack(file) {
			const form = new FormData();
			form.append('id', file.id);
			form.append('token', file.token);
			let problem = window.t('common.connection_error');
			try {
				const answer = await window.FHApi.postForm('delete', form);
				if (answer.success) {
					count(file, -1);
					return true;
				}
				problem = answer.error || '';
			} catch (error) { }
			window.FHUi.toast(window.t('up.delete_failed') + (problem ? ': ' + problem : ''), { type: 'error' });
			return false;
		}

		const uploader = window.FHUploader.create({
			options: window.FHUploadOptions.create(),
			uploadUrl: box.uploadUrl,
			partSize: box.partSize,
			parallel: box.parallel,
			maxSize: box.maxSize,
			blocked: box.blockedExtensions,
			session: { key: 'dropSession:' + box.id, open: () => withProof('drop_session', {}) },
			onResult: file => count(file, 1),
			onDelete: takeBack,
			onMaxSize: bytes => { byId('limitSize').textContent = formatSize(bytes); },
			onFolder() {}
		});
		window.FHUploadSources.wire({ add: uploader.add, most: box.batchFiles, extras: box.folders });
	}

	const form = byId('dropPwForm');
	if (form) askForPassword(form);
	else takeFiles();
}());
