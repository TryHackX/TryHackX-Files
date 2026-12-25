<?php

final class PublicPage
{
	/** @return array{id: mixed, username: mixed, is_admin: mixed}|null */
	public static function viewer(): ?array
	{
		return isset($_SESSION['user_id']) ? [
			'id' => $_SESSION['user_id'],
			'username' => $_SESSION['user_name'] ?? __('error.user_fallback'),
			'is_admin' => $_SESSION['is_admin'] ?? false,
		] : null;
	}

	/** @param array<string, mixed> $data */
	public static function data(string $id, array $data, string $attribute = 'config'): string
	{
		return '<div id="' . $id . '" hidden data-' . $attribute . '="' . self::json($data) . '"></div>';
	}

	/** @param array<string, mixed>|null $data */
	public static function json(?array $data): string
	{
		$json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
		return htmlspecialchars($json === false ? '{}' : $json, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
