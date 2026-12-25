(function () {
	'use strict';

	const { esc, formatDate, formatNumber, sortValue } = window.FHUtil;
	const { createList, messageRow } = window.FHPanelLists;
	const t = (key, params) => window.t(key, params);
	const byId = id => document.getElementById(id);
	const EVERY = 2000;
	const TRIES = 30;

	function drawFailure(mail) {
		const next = mail.status === 'dead' ? t('panel.mail.given_up') : t('panel.mail.next_try', { when: formatDate(mail.next_attempt_at) });
		return `<tr>
			<td${sortValue(mail.updated_at)}>${formatDate(mail.updated_at)}</td>
			<td>${esc(mail.to_email)}<br><small>${esc(mail.subject)}</small></td>
			<td>${esc(mail.last_error || '—')}</td>
			<td>${esc(next)}<br><small>${esc(t('panel.mail.attempts', { n: mail.attempts }))}</small></td>
		</tr>`;
	}

	function draw(data) {
		byId('mailWaiting').textContent = formatNumber(data.waiting);
		byId('mailSentToday').textContent = formatNumber(data.sent_today);
		byId('mailDead').textContent = formatNumber(data.dead);
		byId('mailOldest').textContent = data.waiting ? t('panel.mail.oldest', { when: formatDate(data.oldest) }) : '';
		byId('mailResend').hidden = !data.dead;
		byId('mailFailuresBody').innerHTML = data.failures.length ? data.failures.map(drawFailure).join('') : messageRow(4, t('panel.mail.no_failures'));
	}

	const queue = createList({
		key: 'mailqueue', places: [['mailFailuresBody', 4]], url: () => window.FHApi.url('admin_mail_queue'), rows: data => data.failures, draw
	});

	const say = (key, type, params) => window.flashMessage('mailTestMessage', t(key, params), type, 0);
	const pause = () => new Promise(resolve => setTimeout(resolve, EVERY));

	async function follow(sent) {
		say('panel.mail.test_sending', 'info', { email: sent.email });
		for (let i = 0; i < TRIES; i++) {
			await pause();
			const now = await window.FHApi.get('admin_mail_queue', { test: sent.test });
			if (now.success && now.test && (now.test.status === 'sent' || now.test.error)) {
				if (now.test.status === 'sent') say('panel.mail.test_sent', 'success', { email: sent.email });
				else say('panel.mail.test_failed', 'error', { error: now.test.error });
				return;
			}
		}
		say('panel.mail.test_waiting', 'error');
	}

	function sendTestMail() {
		return window.FHUi.singleFlight('panel-mail-test', async () => {
			try {
				const sent = await window.FHApi.post('admin_mail_test', {});
				if (sent.success) await follow(sent);
				else window.flashMessage('mailTestMessage', sent.error || t('common.error'), 'error', 0);
			} catch (_error) {
				say('common.connection_error', 'error');
			}
			queue.load();
		}, byId('mailTest'));
	}

	function resendFailedMail() {
		window.showConfirm(t('panel.mail.resend'), t('panel.mail.resend_q'), async () => {
			try {
				const answer = await window.FHApi.post('admin_mail_resend', {});
				if (answer.success) say('panel.mail.resent', 'success', { n: answer.count });
				else window.flashMessage('mailTestMessage', answer.error || t('common.error'), 'error', 0);
			} catch (_error) {
				say('common.connection_error', 'error');
			}
			queue.load();
		}, { danger: false, icon: 'fa-paper-plane', confirmLabel: t('panel.mail.resend') });
	}

	window.FHPanelMail = Object.freeze({ loadMailQueue: () => queue.load(), sendTestMail, resendFailedMail });
}());
