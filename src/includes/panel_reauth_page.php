<?php

if (!defined('APP_ROOT')) {
	exit;
}
$reauthLocked = !empty($reauthLocked);
$reauthCaptchaRequired = !empty($reauthCaptchaRequired);
$reauthNotice = isset($reauthNotice) && is_string($reauthNotice) ? $reauthNotice : '';
?>
<!DOCTYPE html>
<html lang="<?= class_exists('Lang') ? Lang::current() : 'pl' ?>"<?= Theme::attributes() ?>>

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<?= Theme::script($appUrl) ?>
	<meta name="robots" content="noindex, nofollow">
	<?php if ($reauthCaptchaRequired): ?>
		<?php $i18nScope = 'public'; ?>
		<?php require __DIR__ . '/csrf_head.php'; ?>
		<?php require __DIR__ . '/i18n_head.php'; ?>
	<?php endif; ?>
	<title><?= _h('panel.reauth.title') ?> - <?= htmlspecialchars(filehostAppName(), ENT_QUOTES, 'UTF-8') ?></title>
	<link rel="stylesheet" href="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/assets/css/base.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/assets/css/index.css?v=<?= APP_VERSION ?>">
	<link rel="stylesheet" href="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/assets/css/background.css?v=<?= APP_VERSION ?>">
	<style>
		/*
		 * Everything visual comes from index.css. What is left here is the one thing that
		 * file cannot provide: this card is a whole page, not an overlay, so it needs its own
		 * shell. The offsets copy .auth-modal deliberately — raised toward the top on
		 * desktop, centred on phones — so the gate sits exactly where the sign-in box does.
		 */
		.reauth-shell {
			min-height: 100vh;
			display: flex;
			align-items: flex-start;
			justify-content: center;
			padding: 6vh 16px 24px;
		}

		.reauth-box {
			max-width: 440px;
		}

		.reauth-who {
			color: var(--text);
			font-weight: 600;
		}

		.reauth-notice {
			color: var(--text);
			margin-bottom: 10px;
		}

		.reauth-back {
			display: block;
			text-align: center;
			margin-top: 18px;
			font-size: 0.85rem;
			color: var(--text-secondary);
			text-decoration: none;
			transition: color 0.2s;
		}

		.reauth-back:hover {
			color: var(--text);
		}

		@media (max-width: 600px) {
			.reauth-shell {
				align-items: center;
				padding: 16px;
			}
		}
	</style>
</head>

<body>
	<?php $backgroundStill = true; ?>
	<?php require __DIR__ . '/bg_decoration.php'; ?>

	<main class="reauth-shell">
		<div class="auth-box reauth-box">
			<h1><?= _h('panel.reauth.title') ?></h1>
			<?php if ($reauthNotice !== ''): ?>
				<p class="reauth-notice"><?= htmlspecialchars($reauthNotice, ENT_QUOTES, 'UTF-8') ?></p>
			<?php endif; ?>
			<p><?= _h('panel.reauth.intro') ?>
				<span class="reauth-who"><?= htmlspecialchars($reauthUsername, ENT_QUOTES, 'UTF-8') ?></span></p>

			<?php if ($reauthError !== ''): ?>
				<div class="auth-message error show" id="reauthError" role="alert"><?= htmlspecialchars($reauthError, ENT_QUOTES, 'UTF-8') ?></div>
			<?php endif; ?>

			<?php if (!$reauthLocked): ?>
				<form method="post">
					<input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
					<input type="hidden" name="action" value="panel_reauth">
					<?php if ($reauthNotice !== ''): ?>
						<?php ?>
						<input type="hidden" name="reauth_reason" value="settings">
					<?php endif; ?>
					<?php ?>
					<input type="text" name="username" value="<?= htmlspecialchars($reauthUsername, ENT_QUOTES, 'UTF-8') ?>"
						autocomplete="username" readonly hidden>
					<div class="form-group">
						<label for="reauthPassword"><?= _h('panel.reauth.password') ?></label>
						<input class="auth-input" type="password" id="reauthPassword" name="password" required autofocus<?= $reauthError !== '' ? ' aria-invalid="true" aria-describedby="reauthError"' : '' ?>

							autocomplete="current-password" maxlength="<?= InputLimits::HARD_PASSWORD_MAX ?>">
					</div>
					<?php if ($reauthCaptchaRequired): ?>
						<?php ?>
						<div class="form-group">
							<label><?= _h('panel.reauth.captcha') ?></label>
							<input type="hidden" name="captcha_response" id="reauthCaptchaResponse">
							<div id="reauthCaptcha"></div>
						</div>
					<?php endif; ?>
					<button class="auth-submit" type="submit"><?= _h($reauthNotice !== '' ? 'panel.modal.confirm' : 'panel.reauth.submit') ?></button>
				</form>
			<?php endif; ?>

			<a class="reauth-back"
				href="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/?action=recovery"><?= _h('auth.forgot') ?></a>
			<a class="reauth-back"
				href="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/"><?= _h('panel.reauth.back') ?></a>
		</div>
	</main>

	<?php if ($reauthCaptchaRequired && !$reauthLocked): ?>
		<script src="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/assets/js/ui.js?v=<?= APP_VERSION ?>"></script>
		<script src="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/assets/js/captcha.js?v=<?= APP_VERSION ?>"></script>
		<script src="<?= htmlspecialchars($appUrl, ENT_QUOTES, 'UTF-8') ?>/assets/js/reauth-captcha.js?v=<?= APP_VERSION ?>"></script>
	<?php endif; ?>
</body>

</html>
