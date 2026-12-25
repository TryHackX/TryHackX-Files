<?php

require_once __DIR__ . '/../IconPacks.php';

final class IconController
{
	private static function refuse(int $status, string $error): void
	{
		http_response_code($status);
		echo json_encode(['success' => false, 'error' => $error]);
	}

	/** @return array{success: true, packs: list<array<string, mixed>>} */
	private static function installed(): array
	{
		return ['success' => true, 'packs' => array_map(static fn(array $pack): array => [
			'id' => $pack['id'],
			'title' => IconPacks::title($pack),
			'icons' => $pack['icons'],
			'styles' => $pack['styles'],
			'size' => formatSize($pack['bytes']),
			'added' => $pack['added'],
			'sheets' => array_map(static fn(bool $better): array => array_combine($pack['styles'], array_map(static fn(string $style): string => APP_URL . IconPacks::address($pack, $style, $better), $pack['styles'])), [false, true]),
		], IconPacks::all())];
	}

	public static function handleList(): void
	{
		header('Content-Type: application/json');
		echo json_encode(self::installed());
	}

	public static function handleAdd(): void
	{
		header('Content-Type: application/json');
		$file = $_FILES['file'] ?? null;
		if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
			$tooBig = !is_array($file) || in_array((int) ($file['error'] ?? 0), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
			self::refuse(400, $tooBig ? __('panel.icons.err_upload_limit', ['max' => ini_get('upload_max_filesize') ?: '?']) : __('panel.icons.err_upload'));
			return;
		}
		try {
			$pack = IconPacks::import($file['tmp_name']);
		} catch (IconPackRefused $refused) {
			self::refuse(400, __('panel.icons.err_' . $refused->getMessage(), $refused->params));
			return;
		}
		Database::logAudit('icon_pack_added', $pack['id']);
		echo json_encode(self::installed() + ['added' => $pack['id']]);
	}

	public static function handleRemove(): void
	{
		header('Content-Type: application/json');
		$id = readBoundedJsonBody(1000)['id'] ?? '';
		if (!is_string($id) || IconPacks::get($id) === null) {
			self::refuse(404, __('api.not_found'));
			return;
		}
		if ($id === (string) Database::getSetting('icon_pack', '')) {
			self::refuse(409, __('panel.icons.err_in_use'));
			return;
		}
		IconPacks::remove($id);
		Database::logAudit('icon_pack_removed', $id);
		echo json_encode(self::installed());
	}
}
