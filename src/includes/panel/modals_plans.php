<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
<div class="modal-bg" id="planModal" data-guard="form">
	<div class="modal modal-lg">
		<div class="modal-header">
			<h3><i class="fa-solid fa-gem"></i> <span id="planModalTitle"><?= _h('panel.prem.add') ?></span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="savePlan()">
			<div id="planMessage" class="auth-message"></div>
			<input type="hidden" id="planId">

			<div class="form-row">
				<div class="form-group" data-plan-auto>
					<label><?= _h('common.name') ?></label>
					<input type="text" id="planName" maxlength="100" placeholder="<?= _h('panel.prem.name_ph') ?>">
				</div>
				<div class="form-group">
					<label><?= _h('panel.prem.group') ?></label>
					<select id="planGroup" class="input"></select>
					<small><?= _h('panel.prem.group_hint') ?></small>
				</div>
			</div>

			<?php ?>
			<div class="form-row">
				<div class="form-group">
					<label><?= _h('panel.prem.kind') ?></label>
					<select id="planKind" class="input" data-fh-change="onPlanKindChange()">
						<option value="paid"><?= _h('panel.prem.kind_paid') ?></option>
						<option value="free"><?= _h('panel.prem.kind_free') ?></option>
						<option value="guest"><?= _h('panel.prem.kind_guest') ?></option>
					</select>
					<small id="planKindHint"><?= _h('panel.prem.kind_hint_paid') ?></small>
				</div>
				<div class="form-group">
					<label class="form-check" style="margin-top:26px;">
						<input type="checkbox" id="planShowLimits" data-fh-change="onPlanLimitsToggle()"><span><?= _h('panel.prem.show_limits') ?></span>
					</label>
					<small><?= _h('panel.prem.show_limits_hint') ?></small>
				</div>
			</div>
			<div class="form-group" id="planLimitFields">
				<label><?= _h('panel.prem.limit_fields') ?></label>
				<div class="perm-grid">
					<?php foreach ([
						'quota' => 'premium.limit_quota',
						'file' => 'premium.limit_file',
						'files' => 'premium.limit_files',
						'concurrent' => 'premium.limit_concurrent',
						'retention' => 'premium.limit_retention',
						'transfer' => 'premium.limit_transfer',
					] as $field => $label): ?>
						<label class="perm-item">
							<input type="checkbox" class="plan-limit-field" value="<?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?>">
							<span><?= _h($label) ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<small><?= _h('panel.prem.limit_fields_hint') ?></small>
			</div>

			<?php ?>
			<div class="form-group" id="planAutoRow" style="display:none;">
				<label class="form-check">
					<input type="checkbox" id="planAutoContent" data-fh-change="showPlanFields()">
					<span><?= _h('panel.prem.auto') ?></span>
				</label>
				<small><?= _h('panel.prem.auto_hint') ?></small>
			</div>
			<div class="alert alert-info" id="planAutoNote" style="display:none;">
				<i class="fa-solid fa-wand-magic-sparkles"></i> <?= _h('panel.prem.auto_on_note') ?>
			</div>

			<div class="form-row" data-plan-auto>
				<div class="form-group">
					<label><?= _h('panel.prem.price') ?></label>
					<input type="text" id="planPrice" maxlength="50" placeholder="<?= _h('panel.prem.price_ph') ?>">
					<small><?= _h('panel.prem.price_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.prem.period') ?></label>
					<input type="text" id="planPeriod" maxlength="50" placeholder="<?= _h('panel.prem.period_ph') ?>">
				</div>
			</div>

			<div class="form-row" data-plan-sale>
				<div class="form-group">
					<label><?= _h('panel.prem.amount') ?></label>
					<input type="text" inputmode="decimal" id="planAmount" maxlength="12" placeholder="<?= _h('panel.prem.amount_ph') ?>" data-fh-input="onPlanAmountInput()">
					<small id="planAmountPreview" role="status"></small>
					<small><?= _h('panel.prem.amount_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.prem.currency') ?></label>
					<select id="planCurrency" class="input" data-fh-change="onPlanAmountInput()"></select>
					<small id="planCurrencyWarning" class="field-warning" hidden></small>
				</div>
			</div>

			<div class="form-row">
				<div class="form-group" data-plan-sale>
					<label><?= _h('panel.prem.duration') ?></label>
					<input type="number" id="planDuration" min="0" placeholder="0">
					<small><?= _h('panel.prem.duration_hint') ?></small>
				</div>
				<div class="form-group">
					<label><?= _h('panel.prem.badge') ?></label>
					<input type="text" id="planBadge" maxlength="50" placeholder="<?= _h('panel.prem.badge_ph') ?>">
				</div>
			</div>

			<div class="form-group" data-plan-auto>
				<label for="planDescription"><?= _h('panel.prem.description') ?></label>
				<select id="planDescFormat" aria-label="<?= _h('panel.prem.description_format') ?>" class="input" style="max-width:200px; margin-bottom:8px;">
					<option value="markdown">Markdown</option>
					<option value="html">HTML</option>
				</select>
				<textarea id="planDescription" rows="5" maxlength="10000" class="auth-input" placeholder="<?= _h('panel.prem.markdown_ph') ?>"></textarea>
				<small><?= _h('panel.prem.description_hint') ?></small>
			</div>

			<div class="form-group" data-plan-auto>
				<label><?= _h('panel.prem.features') ?></label>
				<textarea id="planFeatures" rows="4" maxlength="10000" class="auth-input" placeholder="<?= _h('panel.prem.features_ph') ?>"></textarea>
				<small><?= _h('panel.prem.features_hint') ?></small>
			</div>

			<h4 style="margin: 18px 0 10px;" data-plan-sale><i class="fa-solid fa-cart-shopping"></i> <?= _h('panel.prem.checkout') ?></h4>
			<div class="form-group" data-plan-sale>
				<select id="planCheckoutType" class="input" aria-label="<?= _h('panel.prem.checkout') ?>" data-fh-change="onPlanCheckoutTypeChange()">
					<option value="builtin"><?= _h('panel.prem.checkout_builtin') ?></option>
					<option value="link"><?= _h('panel.prem.checkout_link') ?></option>
					<option value="html"><?= _h('panel.prem.checkout_html') ?></option>
					<option value="none"><?= _h('panel.prem.checkout_none') ?></option>
				</select>
				<small><?= _h('panel.prem.checkout_hint') ?></small>
				<small id="planBuiltinHint" style="display:none; color:var(--accent-text);"><?= _h('panel.prem.checkout_builtin_hint') ?></small>
			</div>
			<div class="form-group" id="planCheckoutUrlRow" data-plan-sale>
				<label><?= _h('panel.prem.checkout_url') ?></label>
				<input type="text" id="planCheckoutUrl" maxlength="500" placeholder="https://...">
			</div>
			<div class="form-group" id="planCheckoutHtmlRow" style="display:none;" data-plan-sale>
				<label><?= _h('panel.prem.checkout_snippet') ?></label>
				<textarea id="planCheckoutHtml" rows="5" maxlength="100000" class="auth-input" placeholder="&lt;p&gt;Bank transfer: …&lt;/p&gt; &lt;a href=&quot;https://…&quot;&gt;Pay&lt;/a&gt;"></textarea>
				<small><?= _h('panel.prem.checkout_snippet_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.prem.button_label') ?></label>
				<input type="text" id="planButtonLabel" maxlength="80" placeholder="<?= _h('premium.buy') ?>">
			</div>

			<div class="form-row">
				<div class="form-group">
					<label class="form-check"><input type="checkbox" id="planHighlighted"><span><?= _h('panel.prem.highlighted') ?></span></label>
				</div>
				<div class="form-group">
					<label class="form-check"><input type="checkbox" id="planEnabled"><span><?= _h('panel.prem.plan_enabled') ?></span></label>
				</div>
			</div>
			<div class="form-group">
				<label><?= _h('panel.prem.sort_order') ?></label>
				<input type="number" id="planSortOrder" value="0" style="max-width:140px;">
			</div>

			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('planModal')"><?= _h('common.cancel') ?></button>
				<button type="submit" class="btn btn-primary"><?= _h('common.save') ?></button>
			</div>
		</form>
	</div>
</div>

<div class="modal-bg" id="pluginModal" data-guard="form">
	<div class="modal">
		<div class="modal-header">
			<h3><i class="fa-solid fa-puzzle-piece" id="pluginIcon"></i> <span id="pluginName">—</span></h3>
			<button class="btn-icon modal-close" aria-label="<?= _h('common.close') ?>" data-fh-click="leaveModal(this)"><i class="fa-solid fa-xmark"></i></button>
		</div>
		<form class="modal-body" novalidate data-fh-submit="savePlugin(false)">
			<div id="pluginMessage" class="auth-message"></div>
			<div class="plugin-notes doc-view" id="pluginNotes"></div>
			<a href="#" target="_blank" rel="noopener noreferrer" class="detail-link" id="pluginDocs" style="display:none;">
				<i class="fa-solid fa-book"></i> <?= _h('panel.plug.docs') ?>
			</a>
			<div id="pluginFields" style="margin-top:16px;"></div>
			<div class="modal-btns">
				<button type="button" class="btn" data-fh-click="closeModal('pluginModal')"><?= _h('common.close') ?></button>
				<button type="button" class="btn" id="pluginTestBtn" data-fh-click="testPaymentPlugin()" style="display:none">
					<i class="fa-solid fa-plug-circle-check"></i> <?= _h('panel.plug.test') ?>
				</button>
				<button type="submit" class="btn"><?= _h('common.save') ?></button>
				<button type="button" class="btn btn-primary" data-fh-click="savePlugin(true)">
					<i class="fa-solid fa-arrow-right"></i> <?= _h('panel.plug.use') ?>
				</button>
			</div>
		</form>
	</div>
</div>
