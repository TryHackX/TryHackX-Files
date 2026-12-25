<?php

final class IntegrationController
{

	public static function handleUserCreateApiKey()
	{
		$maxKeys = 10;
		$userId = (int) $_SESSION['user_id'];
		if (Database::countUserApiKeys($userId) >= $maxKeys) {
			echo json_encode(['success' => false, 'error' => __('api.keys_limit', ['n' => $maxKeys])]);
			return;
		}

		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$label = trim((string) ($input['label'] ?? ''));
		if (mb_strlen($label) > 100) {
			$label = mb_substr($label, 0, 100);
		}

		$scopes = array_values(array_intersect(ApiKeyRepository::SCOPES, is_array($input['scopes'] ?? null) ? $input['scopes'] : []));
		if ($scopes === []) {
			echo json_encode(['success' => false, 'error' => __('panel.ak.no_scope')]);
			return;
		}
		$days = max(0, min(3650, (int) ($input['days'] ?? 0)));

		$key = 'fh_' . bin2hex(random_bytes(24));
		$keyHash = hash('sha256', $key);
		$prefix = substr($key, 0, 11);

		$id = Database::createApiKey($userId, $keyHash, $prefix, $label, $scopes, $days > 0 ? time() + $days * 86400 : null);
		if ($id === false) {
			echo json_encode(['success' => false, 'error' => __('api.key_failed')]);
			return;
		}
		Notifications::send($userId, 'security.api_key', [
			'subject' => $label !== '' ? $label : $prefix,
			'data' => ['ip' => getClientIP()],
			'link' => APP_URL . '/panel.php?tab=myfiles',
		]);

		echo json_encode([
			'success' => true,
			'id' => $id,
			'key' => $key,
			'prefix' => $prefix,
			'label' => $label,
			'scopes' => $scopes,
			'endpoint' => APP_URL . '/api/sharex',
			'url_template' => ShareLinks::prefixes()['file'],
			'embed_template' => APP_URL . '/api.php?action=embed&id=',
			'delete_template' => APP_URL . '/api.php?action=delete_link&id=',
		]);
	}

	public static function handleUserApiKeys()
	{
		$keys = array_map(function ($k) {
			return [
				'id' => (int) $k['id'],
				'prefix' => $k['key_prefix'],
				'label' => $k['label'],
				'createdAt' => (int) $k['created_at'],
				'lastUsedAt' => $k['last_used_at'] !== null ? (int) $k['last_used_at'] : 0,
				'scopes' => ApiKeyRepository::scopes($k['scopes']),
				'expiresAt' => (int) $k['expires_at'],
				'expired' => $k['expires_at'] !== null && (int) $k['expires_at'] <= time(),
			];
		}, Database::getUserApiKeys((int) $_SESSION['user_id']));

		echo json_encode(['success' => true, 'keys' => $keys]);
	}

	public static function handleUserRevokeApiKey()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if ($id <= 0) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}
		echo json_encode(['success' => Database::revokeApiKey($id, (int) $_SESSION['user_id'])]);
	}

	public static function handleUserCreateWebhook()
	{
		$maxWebhooks = 10;
		$allowedEvents = webhookAllowedEvents();
		$userId = (int) $_SESSION['user_id'];
		if (Database::countUserWebhooks($userId) >= $maxWebhooks) {
			echo json_encode(['success' => false, 'error' => __('api.webhooks_limit', ['n' => $maxWebhooks])]);
			return;
		}

		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$url = trim((string) ($input['url'] ?? ''));
		$problem = webhookUrlProblem($url);
		if ($problem !== '') {
			echo json_encode(['success' => false, 'error' => __('api.webhook_url_' . $problem)]);
			return;
		}

		$rawEvents = $input['events'] ?? $allowedEvents;
		if (is_string($rawEvents)) {
			$rawEvents = explode(',', $rawEvents);
		}
		$events = array_values(array_intersect(
			array_map(fn($e) => strtolower(trim((string) $e)), (array) $rawEvents),
			$allowedEvents
		));
		if (!$events) {
			$events = $allowedEvents;
		}

		$secret = bin2hex(random_bytes(16));
		$id = Database::createWebhook($userId, $url, $secret, implode(',', $events));
		if ($id === false) {
			echo json_encode(['success' => false, 'error' => __('api.webhook_failed')]);
			return;
		}
		Notifications::send($userId, 'security.webhook', [
			'subject' => (string) (parse_url($url, PHP_URL_HOST) ?: $url),
			'data' => ['ip' => getClientIP()],
			'link' => APP_URL . '/panel.php?tab=myfiles',
		]);

		echo json_encode([
			'success' => true,
			'id' => $id,
			'url' => $url,
			'events' => $events,
			'secret' => $secret,
		]);
	}

	public static function handleUserWebhooks()
	{
		$hooks = array_map(function ($w) {
			return [
				'id' => (int) $w['id'],
				'url' => $w['url'],
				'events' => array_map('trim', explode(',', (string) $w['events'])),
				'createdAt' => (int) $w['created_at'],
				'lastStatus' => $w['last_status'],
				'lastDeliveryAt' => $w['last_delivery_at'] !== null ? (int) $w['last_delivery_at'] : 0,
			];
		}, Database::getUserWebhooks((int) $_SESSION['user_id']));
		echo json_encode(['success' => true, 'webhooks' => $hooks]);
	}

	public static function handleUserDeleteWebhook()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if ($id <= 0) {
			echo json_encode(['success' => false, 'error' => __('api.missing_id')]);
			return;
		}
		echo json_encode(['success' => Database::deleteWebhook($id, (int) $_SESSION['user_id'])]);
	}
}
