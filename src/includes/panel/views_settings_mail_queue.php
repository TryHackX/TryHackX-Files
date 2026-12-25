<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<div class="settings-section" id="mailQueue">
		<h2><i class="fa-solid fa-inbox"></i> <?= _h('panel.mail.title') ?></h2>
		<div class="stats">
			<div class="stat"><strong id="mailWaiting">—</strong><p><?= _h('panel.mail.waiting') ?></p><small id="mailOldest"></small></div>
			<div class="stat"><strong id="mailSentToday">—</strong><p><?= _h('panel.mail.sent_today') ?></p></div>
			<div class="stat"><strong id="mailDead">—</strong><p><?= _h('panel.mail.failed') ?></p></div>
		</div>
		<div class="section-head-actions is-centered">
			<button type="button" class="btn btn-primary" id="mailTest" data-fh-click="sendTestMail()"><i class="fa-solid fa-paper-plane"></i> <?= _h('panel.mail.test') ?></button>
			<button type="button" class="btn" id="mailResend" data-fh-click="resendFailedMail()" hidden><i class="fa-solid fa-rotate-right"></i> <?= _h('panel.mail.resend') ?></button>
		</div>
		<div id="mailTestMessage" class="auth-message"></div>
		<div class="table-wrap" style="margin-top:18px;">
			<table>
				<thead>
					<tr>
						<th class="col-date"><?= _h('common.date') ?></th>
						<th class="col-primary"><?= _h('panel.mail.th_mail') ?></th>
						<th class="col-text"><?= _h('panel.mail.th_reason') ?></th>
						<th><?= _h('panel.mail.th_next') ?></th>
					</tr>
				</thead>
				<tbody id="mailFailuresBody"><tr><td colspan="4" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
	</div>
