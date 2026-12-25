(function () {
	'use strict';

	const NAMES_SHOWN = 5;
	const PASSWORD_MIN = 8;
	const byId = id => document.getElementById(id);
	const say = text => window.FHPanelDialogs.say('bulkOptionsMessage', text, 'error');

	let work = null;
	let resetPassword = null;

	function showPasswordFields() {
		byId('boPasswordFields').hidden = byId('boPasswordAction').value !== 'set';
	}

	function wire() {
		resetPassword = window.FHUi.passwordMeter('bo', 'boPassword', 'boPassword2');
		byId('boPasswordAction').addEventListener('change', showPasswordFields);
	}

	function showBulkOptions(files) {
		if (!resetPassword) wire();
		work = files;
		byId('bulkOptionsModal').querySelector('form').reset();
		window.FHPanelDialogs.say('bulkOptionsMessage', '');
		resetPassword();
		showPasswordFields();
		byId('boIntro').textContent = window.t('panel.bo.intro', { n: files.ids.length });
		const more = files.names.length - NAMES_SHOWN;
		byId('boNames').replaceChildren(...files.names.slice(0, NAMES_SHOWN)
			.concat(more > 0 ? [window.t('panel.pick.more_names', { n: more })] : [])
			.map(name => window.FHUi.node('li', '', name)));
		const none = byId('boCollection').options[0];
		byId('boCollection').replaceChildren(none, ...files.collections.map(collection => {
			const option = window.FHUi.node('option', '', collection.name);
			option.value = collection.id;
			return option;
		}));
		byId('boCollectionRow').hidden = !files.collections.length;
		window.showModal('bulkOptionsModal');
	}

	function read() {
		const options = {};
		const number = (id, name) => {
			const value = byId(id).value.trim();
			if (value !== '') options[name] = Math.max(0, parseInt(value, 10) || 0);
		};
		number('boExpiry', 'expiry_days');
		number('boMaxDl', 'max_downloads');
		if (byId('boLimitAction').value) options.on_limit_action = byId('boLimitAction').value;
		if (byId('boOneTime').value) options.one_time = byId('boOneTime').value === 'on';
		if (byId('boPasswordAction').value === 'clear') options.clear_password = true;
		if (byId('boPasswordAction').value === 'set') options.password = byId('boPassword').value;
		if (byId('boCollection').value) options.collection_id = byId('boCollection').value;
		return options;
	}

	function saveBulkOptions() {
		const options = read();
		if (!Object.keys(options).length) return say(window.t('panel.bo.nothing'));
		if ('password' in options && options.password.length < PASSWORD_MIN) return say(window.t('panel.fo.pw_short'));
		if ('password' in options && options.password !== byId('boPassword2').value) return say(window.t('panel.fo.pw_mismatch'));
		const { ids, names, button, after } = work;
		window.closeModal('bulkOptionsModal');
		return window.FHPanelLists.sendRows({
			ids, names, button, after, action: 'user_set_files_options', extra: { options }, result: 'changed',
			done: n => window.t('panel.bo.done', { n }), words: { progress: 'panel.bo.progress', partly: 'panel.pick.partly_done' }
		});
	}

	window.FHPanelBulkOptions = Object.freeze({ showBulkOptions, saveBulkOptions });
}());
