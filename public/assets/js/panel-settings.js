(function () {
	'use strict';

	const t = (key, params) => window.t(key, params);
	const { esc, jsArg, formatSize, formatDate } = window.FHUtil;
	const showModal = (id) => window.showModal(id);
	const closeModal = (id) => window.closeModal(id);
	const showConfirm = (...args) => window.showConfirm(...args);
	const showNotification = (...args) => window.showNotification(...args);
	const reloadFiles = () => window.FHPanelCore.reloadFiles();

	let pendingPasswordAction = null;
	function toggleEmailFields() {
		const method = document.getElementById('emailMethod')?.value;
		const show = (id, on) => {
			const block = document.getElementById(id);
			if (block) block.style.display = on ? 'block' : 'none';
		};
		show('smtpFields', method === 'smtp');
		show('phpMailGuardField', method === 'php');
		const plain = document.getElementById('smtpPlainNote');
		if (plain) plain.hidden = document.getElementById('smtpEncryption').value !== '' || document.getElementById('smtpUser').value.trim() === '';
	}

	function toggleRecaptchaFields() {
		const enabled = document.getElementById('recaptchaEnabled')?.checked;
		const fields = document.getElementById('recaptchaFields');
		if (fields) fields.style.display = enabled ? 'block' : 'none';
	}

	// Hidden fields are sent as well: they keep the keys of the other providers.
	function toggleCaptchaProviderFields() {
		const selected = document.getElementById('captchaProvider')?.value;
		if (!selected) return;
		document.querySelectorAll('[data-captcha-provider]').forEach(block => {
			block.style.display = block.dataset.captchaProvider === selected ? 'block' : 'none';
		});
	}

	const unsaved = new Set();

	function mark(section, changed) {
		if (changed) unsaved.add(section); else unsaved.delete(section);
		section.querySelectorAll('[data-unsaved]').forEach(note => { note.hidden = !changed; });
	}

	function markSaved(id) {
		const section = document.getElementById(id);
		if (section) mark(section, false);
	}

	const field = (form, name) => form.querySelector(`[name="${name}"]`);

	function watchForms() {
		const sections = [...document.querySelectorAll('[data-settings-form]')];
		['premiumSettings', 'adsSettings'].forEach(id => {
			const section = document.getElementById(id);
			if (section) sections.push(section);
		});
		sections.forEach(section => {
			['input', 'change'].forEach(type => section.addEventListener(type, () => mark(section, true)));
		});
		document.querySelectorAll('[data-settings-form]').forEach(form => {
			form.noValidate = true;
			form.addEventListener('submit', sendForm);
		});
		window.addEventListener('beforeunload', event => {
			if (!unsaved.size) return;
			event.preventDefault();
			event.returnValue = '';
		});
	}

	const ask = question => new Promise(resolve => {
		showConfirm(question.title, question.text, () => resolve(true), { confirmLabel: question.button });
	});

	function zeroQuestion(form) {
		const risky = { panel_reauth_minutes: 'panel.set.zero_gate', storage_grace_days: 'panel.set.zero_grace' };
		const name = Object.keys(risky).find(key => {
			const input = field(form, key);
			return input && input.value.trim() !== '' && Number(input.value) === 0 && Number(input.defaultValue) !== 0;
		});
		return name ? { title: t('panel.set.zero_title'), text: t(risky[name]), button: t('panel.set.save') } : null;
	}

	async function removalQuestion(form) {
		if (field(form, 'setting_group')?.value !== 'storage') return null;
		try {
			return (await FHApi.post('admin_storage_impact', Object.fromEntries(new FormData(form)))).confirm || null;
		} catch {
			return null;
		}
	}

	async function sendForm(event) {
		event.preventDefault();
		const form = event.target;
		const wrong = [...form.elements].find(input => input.offsetParent !== null && !input.checkValidity());
		if (wrong) {
			wrong.reportValidity();
			return;
		}
		if (!await window.FHReauth.ensure(field(form, 'action')?.value !== 'save_notification_timing')) return;
		const removal = await removalQuestion(form);
		const question = removal || zeroQuestion(form);
		if (question && !await ask(question)) return;
		if (removal) {
			const confirmed = document.createElement('input');
			confirmed.type = 'hidden';
			confirmed.name = 'impact_confirmed';
			confirmed.value = '1';
			form.append(confirmed);
		}
		mark(form, false);
		form.submit();
	}

	watchForms();

	function confirmCleanup() {
		showModal('cleanupModal');
	}

	async function previewCleanup(event) {
		event?.preventDefault();
		const form = document.getElementById('cleanupForm');
		if (!form) return;
		const data = new FormData(form);
		const days = Number(data.get('cleanup_days') || 0);
		let sizeMb = Number(data.get('cleanup_size') || 0);
		if (data.get('cleanup_unit') === 'GB') sizeMb *= 1024;
		try {
			const preview = await FHApi.post('admin_cleanup_preview', {
				older_than_days: days > 0 ? days : '',
				larger_than_mb: sizeMb > 0 ? sizeMb : ''
			});
			if (!preview.success) throw new Error(preview.error || t('api.invalid_request'));
			if (!preview.count) {
				showNotification(t('panel.modal.cleanup_empty'), 'info');
				return;
			}
			closeModal('cleanupModal');
			showConfirm(
				t('panel.modal.cleanup_confirm_title'),
				t('panel.modal.cleanup_confirm_body', {
					n: preview.count,
					size: formatSize(preview.total_size)
				}),
				async () => {
					try {
						const result = await FHApi.post('admin_cleanup_execute', { nonce: preview.nonce });
						if (!result.success) throw new Error(result.error || t('api.invalid_request'));
						showNotification(t('panel.ctl.cleanup_done', { n: result.deleted }), 'success');
						reloadFiles();
					} catch (error) {
						showNotification(error.message, 'error');
					}
				},
				{ confirmLabel: t('panel.modal.cleanup_confirm_button') }
			);
		} catch (error) {
			showNotification(error.message, 'error');
		}
	}

	function initPanelValidation() {
		window.FHUi.passwordMeter('panel', 'panelNewPass', 'panelNewPassConfirm');

		const emailInput = document.getElementById('panelNewEmail');
		const confirmEmailInput = document.getElementById('panelConfirmEmail');
		if (emailInput && confirmEmailInput) {
			const checkEmailMatch = () => {
				const e1 = emailInput.value.trim(), e2 = confirmEmailInput.value.trim();
				const status = document.getElementById('panelEmailMatchStatus');
				if (!e2) { status.className = 'field-status'; confirmEmailInput.classList.remove('error', 'success'); return; }
				const ok = e1 === e2 && e1.length > 0;
				status.textContent = ok ? t('panel.acct.emails_match') : t('panel.acct.emails_differ');
				status.className = 'field-status show ' + (ok ? 'status-ok' : 'status-bad');
				confirmEmailInput.classList.toggle('success', ok);
				confirmEmailInput.classList.toggle('error', !ok);
			};
			emailInput.addEventListener('input', checkEmailMatch);
			confirmEmailInput.addEventListener('input', checkEmailMatch);
		}
	}

	function loadRememberDevices() {
		const host = document.getElementById('rememberDevices');
		if (!host) return;
		FHApi.get('user_remember_devices').then(data => {
			if (!data.success) throw new Error(data.error);
			host.innerHTML = data.devices.map(device => `<div class="remember-device${device.current ? ' is-current' : ''}">
				<div>
					<strong title="${esc(device.agent)}">${esc(device.name)}${device.current ? ` <span class="remember-current">${esc(t('panel.acct.devices_this'))}</span>` : ''}</strong>
					<small>${esc(device.ip || '?')} · ${esc(t('panel.acct.device_seen', { when: formatDate(device.seen) }))}${device.until
						? ` · ${esc(t('panel.acct.device_until', { when: formatDate(device.until) }))}` : ''}</small>
				</div>
				${device.current ? '' : `<button type="button" class="btn btn-sm" data-fh-click="signDeviceOut(${device.id}, ${jsArg(device.name)}, this)"><i class="fa-solid fa-right-from-bracket"></i> ${esc(t('panel.acct.device_out'))}</button>`}
			</div>`).join('');
		}).catch(() => {
			host.textContent = t('common.connection_error');
		});
	}

	function signDeviceOut(id, name, btn) {
		promptForPassword(t('panel.acct.device_out'), t('panel.acct.device_out_msg', { name }), (pass) => {
			FHApi.post('user_device_sign_out', { id: String(id), password: pass }).then(data => {
				if (data.success) showNotification(t('panel.acct.device_outed', { name }), 'success');
				else showNotification(data.error || t('api.invalid_request'), 'error', btn);
				loadRememberDevices();
			}).catch(error => showNotification(error.message, 'error', btn));
		});
	}

	function revokeRememberDevices(btn) {
		promptForPassword(t('panel.acct.devices_revoke_title'), t('panel.acct.devices_revoke_msg'), (pass) => {
			FHApi.post('user_remember_revoke', { password: pass }).then(data => {
				if (data.success) {
					showNotification(t('panel.acct.devices_revoked', { n: data.revoked }), 'success', btn);
					loadRememberDevices();
				} else {
					showNotification(data.error || t('api.invalid_request'), 'error', btn);
				}
			}).catch(error => showNotification(error.message, 'error', btn));
		});
	}

	function loadUserStats() {
		loadRememberDevices();
		if (!document.getElementById('uStatFiles')) return;
		FHApi.get('user_stats').then(data => {
			if (data.success && data.stats) {
				document.getElementById('uStatFiles').textContent = data.stats.files_count;
				document.getElementById('uStatStorage').textContent = formatSize(data.stats.total_size);
				document.getElementById('uStatDownloads').textContent = data.stats.total_downloads;
			}
		}).catch(() => { });
	}

	function promptForPassword(title, message, callback) {
		document.getElementById('pwdConfirmTitle').textContent = title;
		document.getElementById('pwdConfirmMessage').textContent = message;
		document.getElementById('confirmPasswordInput').value = '';
		pendingPasswordAction = callback;
		showModal('passwordConfirmModal');
		setTimeout(() => document.getElementById('confirmPasswordInput').focus(), 100);
	}

	function submitPasswordConfirm() {
		const pass = document.getElementById('confirmPasswordInput').value;
		if (!pass) return;
		closeModal('passwordConfirmModal');
		if (pendingPasswordAction) { pendingPasswordAction(pass); pendingPasswordAction = null; }
	}

	function changeUserPassword(form) {
		const newp = form.new_password.value;
		const confirm = form.new_password_confirm.value;
		const submitBtn = form.querySelector('button[type="submit"]');
		if (newp !== confirm) { showNotification(t('panel.acct.pw_mismatch'), 'error', submitBtn); return; }
		promptForPassword(t('panel.acct.pw_confirm_title'), t('panel.acct.pw_confirm_msg'), (currentPass) => {
			FHApi.post('user_change_password', { current_password: currentPass, new_password: newp }).then(data => {
				if (data.success) {
					showNotification(t('panel.acct.pw_updated'), 'success', submitBtn);
					form.reset();
					setTimeout(() => window.location.reload(), 1800);
				} else {
					showNotification(data.error || t('panel.acct.pw_error'), 'error', submitBtn);
				}
			}).catch(() => showNotification(t('common.connection_error'), 'error', submitBtn));
		});
	}

	function changeUserEmail(form) {
		const newEmail = form.new_email.value.trim();
		const confirmEmail = form.confirm_new_email.value.trim();
		const submitBtn = form.querySelector('button[type="submit"]');
		if (newEmail !== confirmEmail) { showNotification(t('panel.acct.email_mismatch'), 'error', submitBtn); return; }
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(newEmail)) { showNotification(t('panel.acct.email_bad'), 'error', submitBtn); return; }
		promptForPassword(t('panel.acct.email_confirm_title'), t('panel.acct.email_confirm_msg'), (currentPass) => {
			FHApi.post('user_request_email_change', { new_email: newEmail, password: currentPass }).then(data => {
				if (data.success) {
					showNotification(data.message, 'success', submitBtn);
					form.reset();
					setTimeout(() => location.reload(), 2200);
				} else {
					showNotification(data.error || t('panel.acct.email_error'), 'error', submitBtn);
				}
			}).catch(() => showNotification(t('common.connection_error'), 'error', submitBtn));
		});
	}

	function confirmDeleteAllFiles(btn) {
		promptForPassword(t('panel.acct.del_files_title'), t('panel.acct.del_files_msg', { fate: window.FHPanelLists.fate() }), (pass) => {
			FHApi.post('user_delete_files', { password: pass })
				.then(data => {
					if (data.success) {
						showNotification(data.deleted ? t('panel.acct.del_files_ok', { n: data.deleted }) : t('panel.acct.del_files_none'), data.deleted ? 'success' : 'info', btn);
						if (data.deleted) setTimeout(() => location.reload(), 1800);
					} else {
						showNotification(data.error || t('panel.acct.del_files_failed'), 'error', btn);
					}
				})
				.catch(() => showNotification(t('common.connection_error'), 'error', btn));
		});
	}

	function confirmDeleteAccount(btn) {
		promptForPassword(t('panel.acct.del_account_title'), t('panel.acct.del_account_msg'), (pass) => {
			FHApi.post('user_delete_account', { password: pass })
				.then(data => {
					if (data.success) {
						showNotification(t('panel.acct.del_account_ok'), 'success', btn);
						setTimeout(() => window.location.href = 'index.php', 1800);
					} else {
						showNotification(data.error || t('panel.acct.del_account_failed'), 'error', btn);
					}
				})
				.catch(() => showNotification(t('common.connection_error'), 'error', btn));
		});
	}

	window.FHPanelSettings = Object.freeze({
		toggleEmailFields, markSaved, revokeRememberDevices, signDeviceOut,
		toggleRecaptchaFields, toggleCaptchaProviderFields, confirmCleanup, previewCleanup,
		initPanelValidation, loadUserStats, submitPasswordConfirm,
		changeUserPassword, changeUserEmail,
		confirmDeleteAllFiles, confirmDeleteAccount
	});
}());
