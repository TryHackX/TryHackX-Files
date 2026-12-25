<?php

require_once __DIR__ . '/SettingsForm.php';

final class StorageSettings
{
	private const LARGEST_MB = 1073741824;

	public array $blockedKept = [];
	public array $blockedRefused = [];
	public string $error = '';
	/** @var array<string, string|int> */
	public array $values;
	private readonly SettingsForm $form;

	/** @return array<string, array<int, mixed>> */
	public static function fields(): array
	{
		return [
			'max_upload_folder_mb' => ['size', 0, 0, self::LARGEST_MB, 'panel.set.folder_limit', 'upload_folder_unit'],
			'min_free_disk_mb' => ['size', FILEHOST_FREE_DISK_MB, 0, self::LARGEST_MB, 'panel.set.disk_reserve', 'min_free_disk_unit'],
			'guest_daily_upload_mb' => ['size', FILEHOST_GUEST_DAILY_MB, 0, self::LARGEST_MB, 'panel.set.guest_daily', 'guest_daily_upload_unit'],
			'system_max_file_size_mb' => ['size', 5120, 1, self::LARGEST_MB, 'panel.set.system_max', 'system_max_unit'],
			'auto_delete_days' => ['number', 0, 0, 36500, 'panel.set.autodelete'],
			'file_quarantine_days' => ['number', 0, 0, 3650, 'panel.set.quarantine_days'],
			'file_quarantine_max_mb' => ['size', FILEHOST_QUARANTINE_MAX_MB, 0, self::LARGEST_MB, 'panel.set.quarantine_max', 'file_quarantine_max_unit'],
			'trash_for_users' => ['switch', '1', 'panel.set.trash_users'],
			'storage_enforce' => ['switch', '1', 'panel.set.storage_enforce'],
			'storage_enforce_file_size' => ['switch', '0', 'panel.set.storage_enforce_files'],
			'storage_grace_days' => ['number', 15, 0, 365, 'panel.set.storage_grace'],
			'blocked_extensions' => ['text', '', 20000, 'panel.set.blocked_ext'],
			'thumbnail_max_px' => ['number', 400, 64, 2000, 'panel.set.thumb_size'],
			'upload_resume_hours' => ['number', 24, 0, 168, 'panel.set.upload_resume'],
			'upload_part_mb' => ['number', 16, 1, 90, 'panel.set.upload_part'],
			'download_resume_hours' => ['number', 24, 0, 168, 'panel.set.resume_hours'],
			'download_finish_minutes' => ['number', 60, 0, 1440, 'panel.set.finish_minutes'],
			'previews_by_server' => ['switch', '1', 'panel.set.previews_by_server'],
			'embed_cache_minutes' => ['number', 10, 0, 1440, 'panel.set.embed_cache'],
			'collection_counts_file_downloads' => ['switch', '0', 'panel.set.coll_counts'],
			'collection_upload_exempt' => ['switch', '1', 'panel.set.coll_exempt'],
			'collection_protected_file_policy' => ['choice', 'prompt_skip', [
				'prompt_skip' => 'panel.set.coll_policy_prompt', 'remember_access' => 'panel.set.coll_policy_remember',
				'require_collection_password' => 'panel.set.coll_policy_require',
			], 'panel.set.coll_protected_policy'],
		];
	}

	/** @param array<string, mixed> $form */
	public function __construct(array $form)
	{
		$this->form = SettingsForm::read('storage', $form);
		$this->values = $this->form->values;

		$typed = is_string($form['blocked_extensions'] ?? null) ? $form['blocked_extensions'] : '';
		$blocked = $this->extensions($typed);
		// Always blocked: these would run as pages of this site.
		$this->blockedKept = array_values(array_diff(Database::ACTIVE_DOCUMENT_EXTENSIONS, $blocked));
		$this->values['blocked_extensions'] = implode(',', array_merge($blocked, $this->blockedKept));

		$folder = (int) $this->values['max_upload_folder_mb'];
		$largest = (int) $this->values['system_max_file_size_mb'];
		$above = array_column(array_filter(
			Database::getGroups(),
			static fn(array $group): bool => (int) $group['max_file_size_mb'] > $largest
		), 'name');
		if ($folder > 0 && $folder < $largest) {
			$this->error = __('panel.ctl.folder_lt_system');
		} elseif ($above !== []) {
			$this->error = __('panel.ctl.system_lt_groups', ['groups' => implode(', ', $above)]);
		}
		if (Retention::tightened((int) Database::getSetting('auto_delete_days', 0), (int) $this->values['auto_delete_days'])) {
			$this->values['auto_delete_since'] = time();
		}
	}

	private function extensions(string $typed): array
	{
		$blocked = [];
		foreach (preg_split('/[\s,;]+/', strtolower($typed), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
			$extension = ltrim($entry, '*.');
			if (preg_match('/\A[a-z0-9]{1,16}\z/', $extension) === 1) {
				$blocked[$extension] = $extension;
			} elseif ($extension !== '') {
				$this->blockedRefused[] = $entry;
			}
		}
		return array_map('strval', array_values($blocked));
	}

	public function notes(): string
	{
		return $this->form->notes()
			. ($this->blockedKept !== [] ? ' ' . __('panel.ctl.blocked_ext_kept', ['list' => implode(', ', $this->blockedKept)]) : '')
			. ($this->blockedRefused !== [] ? ' ' . __('panel.ctl.blocked_ext_refused', ['list' => implode(', ', $this->blockedRefused)]) : '');
	}
}
