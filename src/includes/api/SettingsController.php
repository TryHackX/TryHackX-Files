<?php

require_once dirname(__DIR__) . '/SettingsSaver.php';

final class SettingsController
{
	public static function handleHistory(): void
	{
		echo json_encode(['success' => true] + SettingsHistory::page((int) ($_GET['page'] ?? 1)));
	}

	public static function handleUndo(): void
	{
		$input = readBoundedJsonBody();
		$saved = SettingsHistory::undo((int) ($input['id'] ?? 0), ($input['impact_confirmed'] ?? false) === true);
		if ($saved === null) {
			echo json_encode(['success' => false, 'error' => __('panel.hist.nothing')]);
			return;
		}
		echo json_encode($saved->error === ''
			? ['success' => true, 'message' => __('panel.hist.undone') . $saved->notes]
			: ['success' => false, 'error' => $saved->error, 'confirm' => StorageImpact::question($saved->impact)]);
	}
}
