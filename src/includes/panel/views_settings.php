<?php

if (!defined('APP_ROOT')) {
	exit;
}
?>
	<?php
	$on = static fn(array $stored, string $key): string => ($stored[$key] ?? '') === '1' ? ' checked' : '';
	$value = static fn(array $stored, string $key): string => htmlspecialchars((string) ($stored[$key] ?? ''), ENT_QUOTES);
	$saveBar = static fn(string $label = 'common.save', string $click = ''): string => '<div class="settings-save">'
		. '<button ' . ($click === '' ? 'type="submit" class="btn btn-primary"' : 'type="button" class="btn btn-primary" data-fh-click="' . $click . '"') . '>'
		. '<i class="fa-solid fa-floppy-disk"></i> ' . _h($label) . '</button> '
		. '<span class="unsaved-note" data-unsaved hidden><i class="fa-solid fa-circle-exclamation"></i> ' . _h('panel.set.unsaved') . '</span></div>';
	?>
	<nav class="sub-tabs" aria-label="<?= _h('panel.nav.settings') ?>">
		<?php foreach ($settingsTabs as $key => $label): ?>
			<a href="?tab=settings&stab=<?= $key ?>" class="sub-tab<?= $settingsTab === $key ? ' active" aria-current="page' : '' ?>"><?= _h($label) ?></a>
		<?php endforeach; ?>
	</nav>

	<?php $unreadableSecrets = AdminWarnings::unreadableSecrets(); ?>
	<?php if ($unreadableSecrets !== []): ?>
		<div class="alert alert-error"><i class="fa-solid fa-key"></i> <?= _h('panel.warn.secrets_unreadable', ['names' => implode(', ', $unreadableSecrets)]) ?></div>
	<?php endif; ?>

	<?php if (in_array($settingsTab, ['groups', 'notifications', 'languages', 'premium', 'ads', 'system'], true)): ?>
		<?php require __DIR__ . "/views_settings_{$settingsTab}.php"; ?>
	<?php else: ?>
		<?php if ($settingsTab === 'email'): ?>
			<?php require __DIR__ . '/views_settings_mail_queue.php'; ?>
		<?php endif; ?>
		<form method="POST" id="settingsForm" data-settings-form>
			<input type="hidden" name="_csrf" value="<?= $csrf ?>">
			<input type="hidden" name="action" value="save_settings">
			<input type="hidden" name="setting_group" value="<?= $settingsTab ?>">
			<input type="hidden" name="settings_state" value="<?= $settingsState ?? SettingsForm::state($settingsTab) ?>">

			<?php require __DIR__ . "/views_settings_{$settingsTab}.php"; ?>

			<?= $saveBar('panel.set.save') ?>
		</form>
	<?php endif; ?>
