<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$ads = AdsSettings::all() + PremiumSettings::invoice();
	$bannerKb = max(1, (int) $ads['ads_max_banner_kb']);
	$bannerInMb = $bannerKb >= 1024 && $bannerKb % 1024 === 0;
	$zonesOff = AdsSettings::disabledZones();
	$zoneSizes = json_decode($ads['ads_zone_dims'], true) ?: [];
	?>
	<div class="settings-section" id="adsSettings">
		<h2><i class="fa-solid fa-rectangle-ad"></i> <?= _h('panel.ads.settings_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.ads.settings_intro') ?></p>
		<div id="adsSettingsMessage" class="auth-message"></div>

		<div class="form-group">
			<label class="form-check">
				<input type="checkbox" id="adsEnabled"<?= $on($ads, 'ads_enabled') ?>><span><?= _h('panel.ads.enabled') ?></span>
			</label>
			<small><?= _h('panel.ads.enabled_hint') ?></small>
		</div>
		<div class="form-group">
			<label class="form-check">
				<input type="checkbox" id="adsAdminPreview"<?= $on($ads, 'ads_admin_preview') ?>><span><?= _h('panel.ads.admin_preview') ?></span>
			</label>
			<small><?= _h('panel.ads.admin_preview_hint') ?></small>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-chart-simple"></i> <?= _h('panel.ads.tracking') ?></h3>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="adsTrackImpressions"<?= $on($ads, 'ads_track_impressions') ?>><span><?= _h('panel.ads.track_impressions') ?></span></label>
		</div>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="adsTrackClicks"<?= $on($ads, 'ads_track_clicks') ?>><span><?= _h('panel.ads.track_clicks') ?></span></label>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-brands fa-google"></i> <?= _h('panel.ads.adsense') ?></h3>
		<div class="form-group">
			<label><?= _h('panel.ads.adsense_client') ?></label>
			<input type="text" id="adsAdsenseClient" maxlength="30" value="<?= $value($ads, 'ads_adsense_client') ?>" placeholder="ca-pub-0000000000000000">
			<small><?= _h('panel.ads.adsense_client_hint') ?></small>
		</div>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="adsAdsenseAuto"<?= $on($ads, 'ads_adsense_auto') ?>><span><?= _h('panel.ads.adsense_auto') ?></span></label>
			<small><?= _h('panel.ads.adsense_auto_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.ads.consent_mode') ?></label>
			<select id="adsConsentMode" class="input" style="max-width:420px;">
				<?php foreach (['off', 'bar', 'google'] as $mode): ?>
					<option value="<?= $mode ?>" <?= $ads['ads_consent_mode'] === $mode ? 'selected' : '' ?>><?= _h('panel.ads.consent_mode_' . $mode) ?></option>
				<?php endforeach; ?>
			</select>
			<small><?= _h('panel.ads.consent_mode_hint') ?></small>
		</div>
		<p class="prem-csp-note">
			<i class="fa-solid fa-triangle-exclamation"></i> <?= _h('panel.ads.csp_note') ?>
		</p>
		<p class="prem-csp-note">
			<i class="fa-solid fa-circle-info"></i> <?= _h('panel.ads.consent_note') ?>
		</p>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-cart-shopping"></i> <?= _h('panel.ads.selling') ?></h3>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="adsSellingEnabled"<?= $on($ads, 'ads_selling_enabled') ?>><span><?= _h('panel.ads.selling_enabled') ?></span></label>
			<small><?= _h('panel.ads.selling_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.ads.warn_days') ?></label>
			<input type="number" id="adsWarnDays" value="<?= $value($ads, 'ads_warn_days') ?>" min="0" max="30" style="max-width:120px;">
			<small><?= _h('panel.ads.warn_days_hint') ?></small>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-file-invoice"></i> <?= _h('panel.prem.invoice_section') ?></h3>
		<p class="prem-csp-note"><i class="fa-solid fa-link"></i> <?= _h('panel.prem.invoice_shared_hint') ?></p>
		<div class="form-group">
			<label class="form-check"><input type="checkbox" id="adsInvoiceEnabled"<?= $on($ads, 'invoice_enabled') ?>><span><?= _h('panel.prem.invoice_enabled') ?></span></label>
			<small><?= _h('panel.prem.invoice_enabled_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.invoice_seller') ?></label>
			<textarea id="adsInvoiceSeller" rows="3" class="auth-input" placeholder="<?= _h('panel.prem.invoice_seller_ph') ?>"><?= $value($ads, 'invoice_seller') ?></textarea>
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.invoice_prefix') ?></label>
			<input type="text" id="adsInvoicePrefix" maxlength="12" value="<?= $value($ads, 'invoice_prefix') ?>" placeholder="FH" style="max-width:140px;">
		</div>
		<div class="form-group">
			<label><?= _h('panel.prem.invoice_footer') ?></label>
			<textarea id="adsInvoiceFooter" rows="2" class="auth-input" placeholder="<?= _h('panel.prem.invoice_footer_ph') ?>"><?= $value($ads, 'invoice_footer') ?></textarea>
		</div>
		<div class="form-group">
			<label for="adsInvoiceBuyerYears"><?= _h('panel.prem.invoice_buyer_years') ?></label>
			<input type="number" id="adsInvoiceBuyerYears" value="<?= $value($ads, 'invoice_buyer_years') ?>" min="0" max="50" style="max-width:120px;">
			<small><?= _h('panel.prem.invoice_buyer_years_hint') ?></small>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-sliders"></i> <?= _h('panel.ads.limits') ?></h3>
		<div class="form-group">
			<label><?= _h('panel.ads.max_banner') ?></label>
			<div class="flt-size-pair" style="max-width:220px;">
				<input type="number" id="adsMaxBanner" value="<?= $bannerInMb ? intdiv($bannerKb, 1024) : $bannerKb ?>" min="0.1" step="any">
				<select id="adsMaxBannerUnit" class="input" aria-label="<?= _h('panel.ads.max_banner') ?>">
					<option value="KB" <?= $bannerInMb ? '' : 'selected' ?>>KiB</option>
					<option value="MB" <?= $bannerInMb ? 'selected' : '' ?>>MiB</option>
				</select>
			</div>
			<small><?= _h('panel.ads.max_banner_hint') ?></small>
		</div>
		<div class="form-group">
			<label><?= _h('panel.ads.zone_max') ?></label>
			<input type="number" id="adsZoneMax" value="<?= $value($ads, 'ads_zone_max') ?>" min="0" max="100" style="max-width:120px;">
			<small><?= _h('panel.ads.zone_max_hint') ?></small>
		</div>
		<div class="flt-size-row">
			<div class="form-group">
				<label><?= _h('panel.ads.grace_days') ?></label>
				<input type="number" id="adsGraceDays" value="<?= $value($ads, 'ads_grace_days') ?>" min="0" max="365" style="max-width:120px;">
				<small><?= _h('panel.ads.grace_days_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.review_comp') ?></label>
				<input type="number" id="adsReviewComp" value="<?= $value($ads, 'ads_review_comp_days') ?>" min="0" max="30" style="max-width:120px;">
				<small><?= _h('panel.ads.review_comp_hint') ?></small>
			</div>
		</div>
		<div class="flt-size-row">
			<div class="form-group">
				<label><?= _h('panel.ads.max_drafts') ?></label>
				<input type="number" id="adsMaxDrafts" value="<?= $value($ads, 'ads_max_drafts') ?>" min="0" max="100" style="max-width:120px;">
				<small><?= _h('panel.ads.max_drafts_hint') ?></small>
			</div>
			<div class="form-group">
				<label><?= _h('panel.ads.draft_days') ?></label>
				<input type="number" id="adsDraftDays" value="<?= $value($ads, 'ads_draft_days') ?>" min="0" max="365" style="max-width:120px;">
				<small><?= _h('panel.ads.draft_days_hint') ?></small>
			</div>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-location-dot"></i> <?= _h('panel.ads.zones_toggle') ?></h3>
		<p style="color: var(--text-secondary); margin: 0 0 10px;"><?= _h('panel.ads.zones_toggle_hint') ?> <?= _h('panel.ads.zone_dims_hint') ?></p>
		<div class="ads-zone-config" id="adsZonesList">
			<?php foreach (AdRenderer::ZONES as $zoneId => $zoneMeta): ?>
				<div class="ads-zone-row">
					<label class="perm-item">
						<input type="checkbox" class="ads-zone-check" value="<?= $zoneId ?>" <?= in_array($zoneId, $zonesOff, true) ? '' : 'checked' ?>>
						<span><?= _h(AdRenderer::PAGES[$zoneMeta['page']]) ?> · <?= _h($zoneMeta['label']) ?></span>
					</label>
					<span class="ads-zone-dims">
						<input type="number" class="ads-zone-w" data-zone="<?= $zoneId ?>" min="100" max="2000" value="<?= (int) ($zoneSizes[$zoneId][0] ?? 0) ?: '' ?>"
							placeholder="<?= (int) $zoneMeta['w'] ?>" aria-label="<?= _h('panel.ads.width_of', ['zone' => __($zoneMeta['label'])]) ?>">
						×
						<input type="number" class="ads-zone-h" data-zone="<?= $zoneId ?>" min="40" max="1200" value="<?= (int) ($zoneSizes[$zoneId][1] ?? 0) ?: '' ?>"
							placeholder="<?= (int) $zoneMeta['h'] ?>" aria-label="<?= _h('panel.ads.height_of', ['zone' => __($zoneMeta['label'])]) ?>">
						px
					</span>
				</div>
			<?php endforeach; ?>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-envelope-open-text"></i> <?= _h('panel.ads.contact') ?></h3>
		<div class="form-group">
			<textarea id="adsContact" aria-label="<?= _h('panel.ads.contact') ?>" rows="3" class="auth-input" placeholder="<?= _h('panel.ads.contact_ph') ?>"><?= $value($ads, 'ads_contact') ?></textarea>
			<small><?= _h('panel.ads.contact_hint') ?></small>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-file-lines"></i> ads.txt</h3>
		<div class="form-group">
			<label><?= _h('panel.ads.adstxt') ?></label>
			<textarea id="adsTxtContent" rows="3" class="auth-input" placeholder="google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0"><?= $value($ads, 'ads_txt_content') ?></textarea>
			<small><?= _h('panel.ads.adstxt_hint') ?> <code><?= htmlspecialchars(APP_URL) ?>/ads.txt</code></small>
		</div>

		<h3 style="margin: 20px 0 10px;"><i class="fa-solid fa-shield-halved"></i> <?= _h('panel.ads.csp_extra') ?></h3>
		<div class="form-group">
			<textarea id="adsCspExtra" aria-label="<?= _h('panel.ads.csp_extra') ?>" rows="2" class="auth-input" placeholder="https://cdn.example-ads.com https://*.example-ads.com"><?= $value($ads, 'ads_csp_extra') ?></textarea>
			<small><?= _h('panel.ads.csp_extra_hint') ?></small>
		</div>

		<p class="prem-csp-note">
			<i class="fa-solid fa-user-shield"></i> <?= __('panel.ads.exempt_note') ?>
			<a href="?tab=settings&stab=groups"><?= _h('panel.users.groups') ?></a>
		</p>

		<?= $saveBar('common.save', 'saveAdsSettings(this)') ?>
	</div>
