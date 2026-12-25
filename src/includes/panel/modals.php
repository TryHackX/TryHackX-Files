<?php

if (!defined('APP_ROOT')) {
	exit;
}
$csrf = htmlspecialchars(csrfToken(), ENT_QUOTES);

$slot = function (string $id, string $style = 'color:var(--text)'): string {
	return '<strong id="' . $id . '" style="' . $style . '"></strong>';
};

$adsMaxLabel = formatSize(AdBanner::maxBytes());

$adUploader = function (string $prefix) use ($adsMaxLabel): string {
	return '<div class="ad-dropzone" id="' . $prefix . 'Drop">'
		. '<input type="file" id="' . $prefix . 'File" accept="image/jpeg,image/png,image/webp,image/gif" hidden>'
		. '<div class="ad-dropzone-idle" id="' . $prefix . 'DropIdle" role="button" tabindex="0" aria-label="' . _h('panel.ads.drop_text') . '">'
		. '<i class="fa-solid fa-cloud-arrow-up"></i>'
		. '<span>' . _h('panel.ads.drop_text') . '</span>'
		. '<small>' . __('panel.ads.drop_hint', ['max' => $adsMaxLabel]) . ' <span id="' . $prefix . 'DropDims"></span></small>'
		. '</div>'
		. '<div class="ad-dropzone-done" id="' . $prefix . 'DropDone" style="display:none;">'
		. '<img id="' . $prefix . 'DropThumb" alt="">'
		. '<div class="ad-dropzone-done-actions">'
		. '<button type="button" class="btn btn-sm" data-fh-click="adUploaderRecrop(\'' . $prefix . '\')"><i class="fa-solid fa-crop-simple"></i> ' . _h('panel.ads.crop_again') . '</button>'
		. '<button type="button" class="btn btn-sm" data-fh-click="adCropClear(\'' . $prefix . '\')"><i class="fa-solid fa-xmark"></i> ' . _h('common.delete') . '</button>'
		. '</div>'
		. '</div>'
		. '</div>';
};

$sizeRange = function (string $prefix) {
	$units = '';
	foreach (['MB' => 'MiB', 'GB' => 'GiB', 'TB' => 'TiB'] as $value => $label) {
		$units .= '<option value="' . $value . '">' . $label . '</option>';
	}
	$bound = function (string $id, string $label) use ($prefix, $units): string {
		return '<div class="form-group"><label>' . $label . '</label>'
			. '<div class="flt-size-pair">'
			. '<input type="number" id="' . $prefix . 'Size' . $id . '" class="input" min="0" step="0.01">'
			. '<select id="' . $prefix . 'Size' . $id . 'Unit" class="input" aria-label="' . _h('common.unit_of', ['field' => htmlspecialchars_decode($label)]) . '">' . $units . '</select>'
			. '</div></div>';
	};
	return '<div class="flt-size-row">'
		. $bound('Min', _h('panel.flt.min'))
		. $bound('Max', _h('panel.flt.max'))
		. '</div>';
};

$fileLists = in_array($tab, ['files', 'myfiles'], true);
$moderating = static fn(string $view): bool => $tab === 'moderate' && $modTab === $view;
$setting = static fn(string $view): bool => $tab === 'settings' && $settingsTab === $view;
$dialogs = [
	'core' => true,
	'files' => $fileLists,
	'bulk_options' => $tab === 'myfiles' || ($tab === 'files' && $isAdmin),
	'collection_create' => $fileLists,
	'files_all' => $tab === 'files',
	'files_mine' => $tab === 'myfiles',
	'integrations' => $tab === 'myfiles',
	'boxes' => $tab === 'boxes',
	'account' => $tab === 'user',
	'dashboard' => $tab === 'dashboard',
	'users' => $tab === 'users',
	'reports' => $moderating('reports'),
	'ads' => $moderating('ads'),
	'myads' => $tab === 'myads',
	'ads_crop' => $tab === 'myads' || $moderating('ads'),
	'premium' => $tab === 'users' || $moderating('premium'),
	'plans' => $setting('premium'),
	'promo' => $setting('premium'),
	'groups' => $setting('groups'),
	'languages' => $setting('languages'),
	'pages' => $setting('site'),
	'docs' => in_array($tab, ['settings', 'myfiles'], true),
];
foreach (array_keys(array_filter($dialogs)) as $dialog) {
	require __DIR__ . '/modals_' . $dialog . '.php';
}
