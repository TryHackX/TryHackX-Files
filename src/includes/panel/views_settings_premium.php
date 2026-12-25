<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$premium = PremiumSettings::all();
	$premiumApiUrl = $appUrl . '/api.php?action=premium_activate';
	$premiumHasToken = trim((string) Database::getSecretSetting('premium_api_token', '')) !== '';
	?>
	<div class="settings-section" id="premiumSettings">
		<h2><i class="fa-solid fa-gem"></i> <?= _h('panel.prem.settings_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.prem.intro') ?></p>
		<div id="premiumMessage" class="auth-message"></div>

		<div class="form-group">
			<label class="form-check">
				<input type="checkbox" id="premEnabled"<?= $on($premium, 'premium_enabled') ?>><span><?= _h('panel.prem.enabled') ?></span>
			</label>
			<small><?= _h('panel.prem.enabled_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.page_title') ?></label>
			<input type="text" id="premTitle" maxlength="120" value="<?= $value($premium, 'premium_title') ?>" placeholder="<?= _h('premium.title') ?>">
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.page_intro') ?></label>
			<textarea id="premIntro" rows="4" class="auth-input" placeholder="<?= _h('panel.prem.markdown_ph') ?>"><?= $value($premium, 'premium_intro') ?></textarea>
			<small><?= _h('panel.prem.markdown_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.page_footer') ?></label>
			<textarea id="premFooter" rows="3" class="auth-input" placeholder="<?= _h('panel.prem.markdown_ph') ?>"><?= $value($premium, 'premium_footer') ?></textarea>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-eye"></i> <?= _h('panel.prem.where') ?></h3>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="premShowHeader"<?= $on($premium, 'premium_show_header') ?>><span><?= _h('panel.prem.where_header') ?></span></label>
		</div>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="premShowHome"<?= $on($premium, 'premium_show_home') ?>><span><?= _h('panel.prem.where_home') ?></span></label>
		</div>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="premShowPanel"<?= $on($premium, 'premium_show_panel') ?>><span><?= _h('panel.prem.where_panel') ?></span></label>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-file-invoice"></i> <?= _h('panel.prem.invoice_section') ?></h3>
		<p class="prem-csp-note"><i class="fa-solid fa-link"></i> <?= _h('panel.prem.invoice_shared_hint') ?></p>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="premInvoiceEnabled"<?= $on($premium, 'invoice_enabled') ?>><span><?= _h('panel.prem.invoice_enabled') ?></span></label>
			<small><?= _h('panel.prem.invoice_enabled_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.invoice_seller') ?></label>
			<textarea id="premInvoiceSeller" rows="3" class="auth-input" placeholder="<?= _h('panel.prem.invoice_seller_ph') ?>"><?= $value($premium, 'invoice_seller') ?></textarea>
		</div>
		<div class="flt-size-row">
			<div class="form-group">
				<label><?= _h('panel.prem.invoice_prefix') ?></label>
				<input type="text" id="premInvoicePrefix" maxlength="12" value="<?= $value($premium, 'invoice_prefix') ?>" placeholder="FH" style="max-width:140px;">
				<small><?= _h('panel.prem.invoice_prefix_hint') ?></small>
			</div>
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.invoice_footer') ?></label>
			<textarea id="premInvoiceFooter" rows="2" class="auth-input" placeholder="<?= _h('panel.prem.invoice_footer_ph') ?>"><?= $value($premium, 'invoice_footer') ?></textarea>
		</div>
		<div class="form-group">
			<label for="premInvoiceBuyerYears"><?= _h('panel.prem.invoice_buyer_years') ?></label>
			<input type="number" id="premInvoiceBuyerYears" value="<?= $value($premium, 'invoice_buyer_years') ?>" min="0" max="50" style="max-width:120px;">
			<small><?= _h('panel.prem.invoice_buyer_years_hint') ?></small>
		</div>
		<?= $saveBar('common.save', 'savePremiumSettings()') ?>
	</div>

	<div class="settings-section">
		<div class="section-head" style="margin-bottom: 10px;">
			<h2 style="margin:0;"><i class="fa-solid fa-list"></i> <?= _h('panel.prem.plans') ?></h2>
			<button type="button" class="btn btn-primary" data-fh-click="openPlanForm()">
				<i class="fa-solid fa-plus"></i> <?= _h('panel.prem.add') ?>
			</button>
		</div>
		<div class="alert alert-warning" id="premTestMode" hidden>
			<i class="fa-solid fa-flask"></i> <?= _h('premium.test_mode') ?>
		</div>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th><?= _h('common.name') ?></th>
						<th><?= _h('panel.prem.th_group') ?></th>
						<th><?= _h('panel.prem.th_price') ?></th>
						<th><?= _h('panel.prem.th_duration') ?></th>
						<th><?= _h('panel.prem.th_checkout') ?></th>
						<th><?= _h('panel.lang.th_enabled') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="plansBody"><tr><td colspan="7" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
	</div>

	<div class="settings-section">
		<div class="section-head" style="margin-bottom: 10px;">
			<h2 style="margin:0;"><i class="fa-solid fa-ticket"></i> <?= _h('panel.promo.title') ?></h2>
			<button type="button" class="btn btn-primary" data-fh-click="openPromoForm()">
				<i class="fa-solid fa-plus"></i> <?= _h('panel.promo.add') ?>
			</button>
		</div>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.promo.intro') ?></p>
		<div class="table-wrap">
			<table>
				<thead>
					<tr>
						<th><?= _h('panel.promo.th_code') ?></th>
						<th><?= _h('panel.promo.th_scope') ?></th>
						<th><?= _h('panel.promo.th_discount') ?></th>
						<th><?= _h('panel.promo.th_uses') ?></th>
						<th class="col-date"><?= _h('panel.promo.th_expires') ?></th>
						<th><?= _h('panel.lang.th_enabled') ?></th>
						<th class="col-actions"><?= _h('common.actions') ?></th>
					</tr>
				</thead>
				<tbody id="promoBody"><tr><td colspan="7" class="empty"><?= _h('common.loading') ?></td></tr></tbody>
			</table>
		</div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-puzzle-piece"></i> <?= _h('panel.plug.title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.plug.intro') ?></p>
		<div class="plugin-grid" id="pluginGrid"><?= _h('common.loading') ?></div>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-plug"></i> <?= _h('panel.prem.api_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 14px;"><?= _h('panel.prem.api_intro') ?></p>
		<div class="form-group">
			<label><?= _h('panel.prem.api_url') ?></label>
			<input type="text" readonly data-fh-click="this.select()" value="<?= htmlspecialchars($premiumApiUrl) ?>">
		</div>
		<pre class="prem-sample"><code>curl -X POST "<?= htmlspecialchars($premiumApiUrl) ?>" \
  -H "Authorization: Bearer &lt;token&gt;" \
  -H "Content-Type: application/json" \
  -d '{"plan_id": 1, "email": "buyer@example.com", "reference": "provider-txn-id"}'</code></pre>
		<p class="text-muted"><?= _h('panel.prem.api_fields') ?></p>
		<div id="premTokenBox" class="prem-token" style="display:none;"></div>
		<button type="button" class="btn" data-fh-click="regeneratePremiumToken()">
			<i class="fa-solid fa-key"></i> <span id="premTokenBtnLabel"><?= _h($premiumHasToken ? 'panel.prem.api_regenerate' : 'panel.prem.api_generate') ?></span>
		</button>
	</div>
