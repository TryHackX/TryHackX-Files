<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php ?>
	<div>
		<?php if ($myAdsNotice !== null): ?>
			<div class="alert alert-<?= $myAdsNotice['kind'] ?>" role="status" style="margin-bottom:16px;"<?= $myAdsNotice['state'] === 'pending' ? ' data-order="' . htmlspecialchars($myAdsNotice['order'], ENT_QUOTES) . '"' : '' ?>>
				<i class="fa-solid <?= PaymentCheckout::NOTICE_ICONS[$myAdsNotice['kind']] ?>"></i>
				<span><?= htmlspecialchars($myAdsNotice['text']) ?></span>
			</div>
		<?php endif; ?>
	</div>

	<?php ?>
	<?php $adsContact = trim((string) Database::getSetting('ads_contact', '')); ?>
	<?php if ($adsContact !== ''): ?>
		<div class="settings-section myads-contact">
			<h2><i class="fa-solid fa-envelope-open-text"></i> <?= _h('panel.myads.contact_title') ?></h2>
			<div class="md-body"><?= Markdown::render($adsContact) ?></div>
		</div>
	<?php endif; ?>

	<div class="settings-section">
		<h2><i class="fa-solid fa-tags"></i> <?= _h('panel.myads.packages_title') ?></h2>
		<?php if (AdsSettings::sellingEnabled()): ?>
			<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.myads.packages_intro') ?></p>
			<div class="myads-packages" id="myAdsPackages"><p class="empty"><?= _h('common.loading') ?></p></div>
		<?php else: ?>
			<p class="empty"><?= _h('panel.myads.selling_paused') ?></p>
		<?php endif; ?>
	</div>

	<div class="settings-section">
		<h2><i class="fa-solid fa-rectangle-ad"></i> <?= _h('panel.myads.mine_title') ?></h2>
		<p style="color: var(--text-secondary); margin: 0 0 18px;"><?= _h('panel.myads.mine_intro') ?></p>
		<div id="myAdsList"><p class="empty"><?= _h('common.loading') ?></p></div>
	</div>

