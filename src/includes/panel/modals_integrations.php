<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="createApiKeyModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-key"></i> <?= _h('panel.ak.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="createApiKeyMessage" class="auth-message"></div>
			<form id="akFormView" novalidate data-fh-submit="submitCreateApiKey()">
				<div class="form-group">
					<label><?= _h('panel.ak.label') ?></label>
					<input type="text" id="akLabel" maxlength="100" placeholder="<?= _h('panel.ak.label_ph') ?>">
					<small><?= _h('panel.ak.label_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.ak.scopes') ?></label>
					<?php foreach (ApiKeyRepository::SCOPES as $scope): ?>
						<label class="form-check"><input type="checkbox" name="akScope" value="<?= $scope ?>"<?= $scope === 'upload' ? ' checked' : '' ?>><span><?= _h('panel.ak.scope_' . $scope) ?></span></label>
					<?php endforeach; ?>
					<small><?= _h('panel.ak.scopes_hint') ?></small>
				</div>
				<div class="form-group">
					<label for="akDays"><?= _h('panel.ak.until') ?></label>
					<select id="akDays" class="input">
						<option value="0"><?= _h('panel.apikey.forever') ?></option>
						<?php foreach ([30, 90, 365] as $days): ?>
							<option value="<?= $days ?>"><?= _h('panel.ak.days', ['time' => Lang::days($days)]) ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<p class="text-muted" style="margin-bottom:14px;"><?= _h('panel.ak.rights') ?>
					<a href="#" data-fh-click="event.preventDefault(); openDocModal('api')"><?= _h('panel.ak.api_docs') ?></a></p>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('createApiKeyModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-primary"><?= _h('panel.ak.generate') ?></button>
				</div>
			</form>
			<div id="akResultView" data-guard="secret" style="display:none;">
				<p style="margin-bottom:8px;"><i class="fa-solid fa-circle-check" style="color:var(--success)"></i> <?= __('panel.ak.created') ?></p>
				<div class="field-row">
					<input type="text" id="akKey" aria-label="<?= _h('panel.apikey.th_key') ?>" readonly class="mono" data-fh-click="this.select()">
					<button type="button" class="btn btn-primary" data-fh-click="copyApiKey()"><i class="fa-solid fa-copy"></i> <?= _h('common.copy') ?></button>
				</div>
				<div class="modal-btns">
					<button type="button" class="btn btn-primary" id="akSharex" data-fh-click="downloadSharexConfig()"><i class="fa-solid fa-download"></i> <?= _h('panel.ak.download_sharex') ?></button>
					<button type="button" class="btn" data-fh-click="closeModal('createApiKeyModal')"><?= _h('common.close') ?></button>
				</div>
				<p id="akSharexHint" style="color:var(--text-muted); font-size:.85rem; margin-top:10px;">
					<?= __('panel.ak.import_hint') ?>
				</p>
				<p id="akSharexOwn" style="color:var(--text-muted); font-size:.85rem; margin-top:10px;" hidden><?= _h('panel.ak.sharex_own') ?></p>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="revokeApiKeyModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-trash"></i> <?= _h('panel.ak.revoke_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<input type="hidden" id="revokeKeyId">
			<p><?= __('panel.ak.revoke_q', ['name' => $slot('revokeKeyLabel')]) ?></p>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('revokeApiKeyModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-danger" data-fh-click="confirmRevokeApiKey()"><?= _h('panel.ak.revoke') ?></button>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="createWebhookModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-bell"></i> <?= _h('panel.whm.title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<div id="createWebhookMessage" class="auth-message"></div>
			<form id="whFormView" novalidate data-fh-submit="submitCreateWebhook()">
				<div class="form-group">
					<label><?= _h('panel.whm.url') ?></label>
					<input type="url" id="whUrl" maxlength="500" placeholder="https://example.com/hook">
					<small><?= _h('panel.whm.url_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.whm.events') ?></label>
					<label class="form-check"><input type="checkbox" id="whEvUpload" checked><span>upload</span></label>
					<label class="form-check"><input type="checkbox" id="whEvDownload" checked><span>download</span></label>
					<label class="form-check"><input type="checkbox" id="whEvDelete" checked><span>delete</span></label>
				</div>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('createWebhookModal')"><?= _h('common.cancel') ?></button>
					<button type="submit" class="btn btn-primary"><?= _h('panel.whm.create') ?></button>
				</div>
			</form>
			<div id="whResultView" data-guard="secret" style="display:none;">
				<p style="margin-bottom:8px;"><i class="fa-solid fa-circle-check" style="color:var(--success)"></i> <?= __('panel.whm.created') ?></p>
				<div class="field-row">
					<input type="text" id="whSecret" aria-label="<?= _h('panel.whm.secret') ?>" readonly class="mono" data-fh-click="this.select()">
					<button type="button" class="btn btn-primary" data-fh-click="copyWebhookSecret()"><i class="fa-solid fa-copy"></i> <?= _h('common.copy') ?></button>
				</div>
				<p style="color:var(--text-muted); font-size:.85rem; margin-top:10px;">
					<?= __('panel.whm.verify_hint') ?>
				</p>
				<div class="modal-btns">
					<button type="button" class="btn" data-fh-click="closeModal('createWebhookModal')"><?= _h('common.close') ?></button>
				</div>
			</div>
		</div>
	</div>
</div>

<div class="modal-bg" id="deleteWebhookModal">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-trash"></i> <?= _h('panel.whm.del_title') ?></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<div class="modal-body">
			<input type="hidden" id="delWebhookId">
			<p><?= __('panel.whm.del_q', ['url' => $slot('delWebhookUrl')]) ?></p>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('deleteWebhookModal')"><?= _h('common.cancel') ?></button>
				<button type="button" class="btn btn-danger" data-fh-click="confirmDeleteWebhook()"><?= _h('common.delete') ?></button>
			</div>
		</div>
	</div>
</div>

