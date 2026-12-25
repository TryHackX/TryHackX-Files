(function () {
	'use strict';

	const FILES_PER_REQUEST = 200;
	const { toast } = window.FHUi;
	const byId = id => document.getElementById(id);

	function create({ results, onProtected }) {
		const overlay = byId('pwSetOverlay');
		const save = document.querySelector('#pwSetForm button[type="submit"]');
		const close = window.FHUi.dismissable(overlay);
		const resetMeter = window.FHUi.passwordMeter('pwSet', 'pwSetInput', 'pwSetInput2');
		let shownId = null;
		let unfinished = [];

		function show(id) {
			const file = results.get(id);
			if (!file || !file.token) return;
			shownId = id;
			unfinished = [];
			save.textContent = t('common.save');
			byId('pwSetFileName').textContent = file.name;
			byId('pwSetTitle').textContent = file.hasPassword ? t('up.pw_title_change') : t('up.pw_title_set');
			byId('pwSetInput').value = '';
			byId('pwSetInput2').value = '';
			byId('pwSetError').style.display = 'none';
			byId('pwSetClearBtn').style.display = file.hasPassword ? '' : 'none';

			const several = results.all().length > 1;
			byId('pwSetApplyAllRow').style.display = several ? '' : 'none';
			byId('pwSetApplyAll').checked = false;
			byId('pwSetClearAllBtn').style.display = several && results.all().some(one => one.hasPassword) ? '' : 'none';

			resetMeter();
			overlay.classList.add('show');
			setTimeout(() => byId('pwSetInput').focus(), 100);
		}

		function hide() {
			close();
			shownId = null;
		}

		function fail(text) {
			byId('pwSetError').textContent = text;
			byId('pwSetError').style.display = 'block';
		}

		async function apply(ids, body) {
			const files = ids.map(id => results.get(id)).filter(file => file && file.token);
			const failed = [];
			let error = '';
			for (let start = 0; start < files.length; start += FILES_PER_REQUEST) {
				const part = files.slice(start, start + FILES_PER_REQUEST);
				let answer = null;
				try {
					answer = await window.FHApi.post('set_file_password', Object.assign({ files: part.map(file => ({ id: file.id, token: file.token })) }, body));
				} catch (_error) {
					error = t('common.connection_error');
				}
				const refused = new Set(answer && (answer.success || Array.isArray(answer.failed)) ? answer.failed || [] : part.map(file => file.id));
				if (refused.size && answer && answer.error) error = answer.error;
				part.forEach(file => {
					if (refused.has(file.id)) {
						failed.push(file);
						return;
					}
					file.hasPassword = !body.clear;
					results.markPassword(file.id, !body.clear);
					onProtected(file);
				});
			}
			results.save();
			return { all: files.length, done: files.length - failed.length, failed, error };
		}

		function showUnfinished(result, key, fallback) {
			if (!result.done) {
				fail(result.error || fallback);
				return;
			}
			fail(t(key, { ok: result.done, all: result.all, names: result.failed.map(file => file.name).join(', ') }));
			unfinished = result.failed.map(file => file.id);
			if (key === 'up.pw_set_some') save.textContent = t('up.pw_retry_rest');
		}

		async function setPassword() {
			const password = byId('pwSetInput').value;
			if (!password) return fail(t('up.pw_required'));
			if (password.length < 8) return fail(t('up.pw_too_short'));
			if (password !== byId('pwSetInput2').value) return fail(t('up.pw_mismatch'));
			const target = byId('pwbtn-' + shownId);
			const chosen = unfinished.length ? unfinished : (byId('pwSetApplyAll').checked ? results.all().map(file => file.id) : [shownId]);
			const result = await apply(chosen, { password });
			if (result.failed.length || !result.all) return showUnfinished(result, 'up.pw_set_some', t('up.pw_set_fail'));
			hide();
			return toast(result.all > 1 ? t('up.pw_set_all_ok', { n: result.done }) : t('up.pw_set_ok'), { type: 'success', target });
		}

		async function clearPassword() {
			const target = byId('pwbtn-' + shownId);
			const result = await apply([shownId], { clear: true });
			if (result.failed.length || !result.all) return showUnfinished(result, 'up.pw_cleared_some', t('up.pw_clear_fail'));
			hide();
			return toast(t('up.pw_removed'), { type: 'success', target });
		}

		async function clearAllPasswords() {
			const target = byId('pwbtn-' + shownId);
			const chosen = results.all().filter(file => file.hasPassword).map(file => file.id);
			if (!chosen.length) return hide();
			const result = await apply(chosen, { clear: true });
			if (result.failed.length) return showUnfinished(result, 'up.pw_cleared_some', t('up.pw_clear_fail'));
			hide();
			return toast(t('up.pw_removed_all', { n: result.done }), { type: 'success', target });
		}

		function submitPassword(event) {
			event.preventDefault();
			return window.FHUi.singleFlight('index-pw-set', setPassword, event.submitter || save);
		}

		byId('pwSetForm').addEventListener('submit', submitPassword);
		byId('pwSetCancelBtn').addEventListener('click', hide);
		byId('pwSetClearBtn').addEventListener('click', clearPassword);
		byId('pwSetClearAllBtn').addEventListener('click', clearAllPasswords);

		return { show };
	}

	window.FHUploadPassword = { create };
}());
