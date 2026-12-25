<?php

$i18nScope = 'public';
require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/Markdown.php';
require_once __DIR__ . '/../src/includes/PremiumSettings.php';
require_once __DIR__ . '/../src/includes/PlanCard.php';
require_once __DIR__ . '/../src/includes/AdRenderer.php';

MaintenanceMode::guardPage();
IpBan::guardPage();

$appUrl = APP_URL;

$currentUser = PublicPage::viewer();

if (!PremiumSettings::isEnabled()) {
	http_response_code(404);
	$pageTitle = __('premium.title');
	$pageIcon = 'fa-circle-question';
	$pageHeading = __('premium.disabled_heading');
	$pageMessage = __('premium.disabled');
	$pageLink = ['href' => $appUrl . '/', 'label' => __('common.back_home'), 'icon' => 'fa-house'];
	require __DIR__ . '/../src/includes/error_page.php';
	exit;
}

$settings = PremiumSettings::all();
$enabledPlans = PlanRepository::enabled();
$plans = array_map([PlanCard::class, 'view'], $enabledPlans);
$title = $settings['premium_title'] !== '' ? $settings['premium_title'] : __('premium.title');

$viewerId = (int) ($_SESSION['user_id'] ?? 0);
$currentGroupId = 0;
$currentExpiry = null;
$heldPlan = null;
if ($viewerId > 0) {
	$me = Database::getUserById($viewerId);
	$currentGroupId = (int) (Database::getUserGroup($viewerId)['id'] ?? $me['group_id'] ?? 0);
	$currentExpiry = isset($me['group_expires_at']) ? (int) $me['group_expires_at'] : null;
	$heldPlan = PlanRepository::heldBy($viewerId);
}
$heldUntil = $currentExpiry !== null ? Clock::date($currentExpiry) : '';

$checkoutProvider = PaymentCheckout::provider();
$checkoutTest = $checkoutProvider !== null && PaymentPlugins::isTestMode($checkoutProvider);
$checkoutOpen = $checkoutProvider !== null && (!$checkoutTest || !empty($_SESSION['is_admin']));
$sellsHere = $checkoutOpen && array_filter(
	$plans,
	static fn(array $p): bool => $p['kind'] === 'paid' && $p['checkoutType'] === 'builtin'
) !== [];

$notice = null;
$errCode = preg_replace('/[^a-z_]/', '', (string) ($_GET['err'] ?? ''));
if ($errCode !== '' && Lang::has('premium.err_' . $errCode)) {
	$notice = ['state' => 'error', 'kind' => 'error', 'text' => __('premium.err_' . $errCode), 'order' => ''];
} elseif (!empty($_GET['order']) && $viewerId > 0) {
	$notice = PaymentCheckout::notice((string) $_GET['order'], $viewerId, isset($_GET['error']));
}
?>
<!DOCTYPE html>
<html lang="<?= Lang::current() ?>"<?= Theme::attributes() ?>>

<head>
	<?php require_once __DIR__ . '/../src/includes/head_meta.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/csrf_head.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/i18n_head.php'; ?>
	<title><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($title) ?></title>
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/index.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/premium.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= $appUrl ?>/assets/css/notifications.css?v=<?= APP_VERSION ?>">
	<?php require __DIR__ . '/../src/includes/site_footer_assets.php'; ?>
	<?= AdRenderer::styles() ?>
</head>

<body>

	<div class="container is-wide">
		<?php require_once __DIR__ . '/../src/includes/header_ui.php'; ?>
		<main id="main" tabindex="-1">

		<?= AdRenderer::zone('premium_top') ?>

		<div class="hero">
			<?php ?>
			<h1>
				<?php if ($settings['premium_title'] !== ''): ?>
					<?= htmlspecialchars($settings['premium_title']) ?>
				<?php else: ?>
					<span><?= _h('premium.hero_lead') ?></span> <?= _h('premium.hero_rest') ?>
				<?php endif; ?>
			</h1>
		</div>

		<?php if ($notice !== null): ?>
			<div class="premium-notice is-<?= $notice['kind'] ?>" role="<?= $notice['kind'] === 'error' ? 'alert' : 'status' ?>"<?= $notice['state'] === 'pending' ? ' data-order="' . htmlspecialchars($notice['order'], ENT_QUOTES) . '"' : '' ?>>
				<i class="fa-solid <?= PaymentCheckout::NOTICE_ICONS[$notice['kind']] ?>"></i>
				<span><?= htmlspecialchars($notice['text']) ?></span>
			</div>
		<?php endif; ?>

		<?php if ($checkoutTest && $checkoutOpen): ?>
			<div class="premium-notice is-warning">
				<i class="fa-solid fa-flask"></i>
				<span><?= _h('premium.test_mode') ?></span>
			</div>
		<?php endif; ?>

		<?php if ($settings['premium_intro'] !== ''): ?>
			<div class="premium-intro md-body"><?= Markdown::render($settings['premium_intro']) ?></div>
		<?php endif; ?>

		<?php if (!$plans): ?>
			<p class="premium-empty"><?= _h('premium.none') ?></p>
		<?php else: ?>
			<div class="plan-grid">
				<?php foreach ($plans as $plan): ?>
					<?php
					$isGuestCard = $plan['kind'] === 'guest';
					$sameTier = !$isGuestCard && $currentGroupId > 0 && $plan['groupId'] === $currentGroupId;
					$owned = $sameTier && ($plan['kind'] !== 'paid' || ($heldPlan['plan_id'] ?? 0) === $plan['id']);
					$appliesNow = $owned || ($isGuestCard && $viewerId === 0);
					?>
					<div class="plan-card<?= $plan['highlighted'] ? ' is-featured' : '' ?><?= $appliesNow ? ' is-owned' : '' ?><?= $plan['kind'] !== 'paid' ? ' is-' . $plan['kind'] : '' ?>">
						<?php ?>
						<?php if ($plan['badge'] !== '' || $appliesNow): ?>
							<div class="plan-badges">
								<?php if ($plan['badge'] !== ''): ?>
									<span class="plan-badge-item accent"><?= htmlspecialchars($plan['badge']) ?></span>
								<?php endif; ?>
								<?php if ($appliesNow): ?>
									<span class="plan-badge-item success"><?= _h('premium.your_plan') ?></span>
								<?php endif; ?>
							</div>
						<?php endif; ?>
						<h2><?= htmlspecialchars($plan['name']) ?></h2>
						<div class="plan-price" data-plan-price="<?= (int) $plan['id'] ?>">
							<?php ?>
							<strong><?= $plan['price'] !== '' ? htmlspecialchars($plan['price']) : ($plan['kind'] !== 'paid' ? _h('premium.price_free') : '') ?></strong>
							<?php if ($plan['period'] !== ''): ?>
								<span><?= htmlspecialchars($plan['period']) ?></span>
							<?php elseif ($isGuestCard): ?>
								<span><?= _h('premium.period_no_account') ?></span>
							<?php endif; ?>
						</div>

						<?php if ($plan['descriptionHtml'] !== ''): ?>
							<div class="plan-desc md-body"><?= $plan['descriptionHtml'] ?></div>
						<?php endif; ?>

						<?php if ($plan['features']): ?>
							<ul class="plan-features">
								<?php foreach ($plan['features'] as $feature): ?>
									<li><i class="fa-solid fa-check"></i> <?= htmlspecialchars($feature) ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>

						<?php ?>
						<?php if ($plan['limits']): ?>
							<dl class="plan-limits">
								<?php foreach ($plan['limits'] as $limit): ?>
									<div class="plan-limit">
										<dt><i class="fa-solid <?= htmlspecialchars($limit['icon']) ?>"></i> <?= htmlspecialchars($limit['label']) ?></dt>
										<dd><?= htmlspecialchars($limit['value']) ?></dd>
									</div>
								<?php endforeach; ?>
							</dl>
						<?php endif; ?>

						<div class="plan-cta">
							<?php
							$forever = $sameTier && $currentExpiry === null;
							$replaces = $heldPlan !== null && !$sameTier;
							$ctaLabel = match (true) {
								$owned => __('premium.extend'),
								$sameTier => __('premium.extend_by'),
								$replaces => __('premium.switch'),
								default => $plan['buttonLabel'] !== '' ? $plan['buttonLabel'] : __('premium.buy'),
							};
							?>
							<?php if ($plan['kind'] !== 'paid'): ?>
								<?php ?>
								<?php if ($appliesNow): ?>
									<span class="plan-owned">
										<i class="fa-solid fa-circle-check"></i>
										<?= $isGuestCard ? _h('premium.guest_current') : _h('premium.free_current') ?>
									</span>
								<?php elseif ($viewerId === 0 && Database::getSetting('registration_enabled', '1') !== '1'): ?>
									<span class="plan-owned plan-owned-muted">
										<i class="fa-solid fa-circle-info"></i> <?= _h('premium.signup_closed') ?>
									</span>
								<?php elseif ($viewerId === 0): ?>
									<a class="btn btn-primary" href="<?= $appUrl ?>/?action=register">
										<i class="fa-solid fa-user-plus"></i>
										<?= $plan['buttonLabel'] !== '' ? htmlspecialchars($plan['buttonLabel']) : _h('premium.free_signup') ?>
									</a>
								<?php else: ?>
									<span class="plan-owned plan-owned-muted">
										<i class="fa-solid fa-circle-info"></i>
										<?= $isGuestCard ? _h('premium.guest_note') : _h('premium.free_note') ?>
									</span>
								<?php endif; ?>
							<?php else: ?>
								<?php if ($forever): ?>
								<?php elseif ($plan['checkoutType'] === 'builtin' && !$checkoutOpen): ?>
									<span class="plan-owned plan-owned-muted">
										<i class="fa-solid fa-circle-info"></i> <?= _h('premium.err_unconfigured') ?>
									</span>
								<?php elseif ($plan['checkoutType'] === 'builtin' && $viewerId === 0): ?>
									<a class="btn btn-primary" href="<?= $appUrl ?>/?action=login">
										<i class="fa-solid fa-right-to-bracket"></i> <?= _h('premium.login_to_buy') ?>
									</a>
								<?php elseif ($plan['checkoutType'] === 'builtin'): ?>
									<?php ?>
									<form class="plan-checkout-form" method="post"
										data-plan-id="<?= (int) $plan['id'] ?>"
										action="<?= htmlspecialchars($appUrl . '/api.php?action=checkout&plan=' . (int) $plan['id']) ?>">
										<input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES) ?>">
										<input type="hidden" name="_idempotency_key" value="<?= bin2hex(random_bytes(16)) ?>">
										<?php if ($replaces): ?>
											<label class="plan-switch">
												<input type="checkbox" name="switch" value="1" required>
												<span><?= $heldUntil !== ''
													? _h('premium.switch_until', ['plan' => $heldPlan['name'], 'date' => $heldUntil])
													: _h('premium.switch_forever', ['plan' => $heldPlan['name']]) ?></span>
											</label>
										<?php endif; ?>
										<button type="submit" class="btn btn-primary">
											<?= $sameTier ? '<i class="fa-solid fa-rotate-right"></i> ' : '' ?><?= htmlspecialchars($ctaLabel) ?>
										</button>
									</form>
								<?php elseif ($plan['checkoutType'] === 'link' && $plan['checkoutUrl'] !== ''): ?>
									<a class="btn btn-primary" href="<?= htmlspecialchars($plan['checkoutUrl']) ?>" rel="noopener">
										<?= htmlspecialchars($ctaLabel) ?>
									</a>
								<?php elseif ($plan['checkoutType'] === 'html'): ?>
									<?php ?>
									<?= CheckoutHtml::render((string) $plan['checkoutHtml']) ?>
								<?php endif; ?>
								<?php if ($owned || $forever): ?>
									<span class="plan-owned">
										<i class="fa-solid fa-circle-check"></i>
										<?= $heldUntil !== '' ? _h('premium.owned_until', ['date' => $heldUntil]) : _h('premium.owned') ?>
									</span>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php ?>
		<?php if ($sellsHere && $viewerId > 0): ?>
			<div class="promo-box">
				<label for="promoInput"><i class="fa-solid fa-ticket"></i> <?= _h('premium.promo_label') ?></label>
				<div class="promo-row">
					<input type="text" id="promoInput" maxlength="40" placeholder="<?= _h('premium.promo_ph') ?>" autocomplete="off">
					<button type="button" class="btn" id="promoApply"><?= _h('premium.promo_apply') ?></button>
				</div>
				<small id="promoStatus" role="status"></small>
			</div>
		<?php endif; ?>

		<?php if ($settings['premium_footer'] !== ''): ?>
			<div class="premium-footer md-body"><?= Markdown::render($settings['premium_footer']) ?></div>
		<?php endif; ?>

		<?= AdRenderer::zone('premium_bottom') ?>
		</main>
		<?php require __DIR__ . '/../src/includes/site_footer.php'; ?>
	</div>

	<?php ?>
	<?php require_once __DIR__ . '/../src/includes/auth_modal.php'; ?>
	<?php require_once __DIR__ . '/../src/includes/auth_scripts.php'; ?>

	<script src="<?= $appUrl ?>/assets/js/util.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/api.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/ui.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/notifications.js?v=<?= APP_VERSION ?>" defer></script>
	<?= PublicPage::data('premiumBootstrap', [
		'valid' => __('premium.promo_ok'),
		'validPlan' => __('premium.promo_ok_plan'),
		'invalid' => __('premium.promo_bad'),
		'busy' => __('premium.err_code_busy'),
		'connectionError' => __('common.connection_error'),
	], 'messages') ?>
	<script src="<?= $appUrl ?>/assets/js/order-status.js?v=<?= APP_VERSION ?>"></script>
	<script src="<?= $appUrl ?>/assets/js/premium.js?v=<?= APP_VERSION ?>"></script>
	<?= AdRenderer::scripts() ?>
</body>

</html>
