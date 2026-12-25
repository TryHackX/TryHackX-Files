<?php

require_once __DIR__ . '/../PremiumSettings.php';
require_once __DIR__ . '/../SettingsSaver.php';

final class PremiumAdminController
{

	public static function handleAdminPlans()
	{
		echo json_encode([
			'success' => true,
			'plans' => PlanRepository::all(),
			'grantable' => PlanRepository::grantable(),
			'groups' => array_map(
				fn($g) => ['id' => (int) $g['id'], 'name' => $g['name'], 'sellable' => PlanRepository::isSellable($g)],
				array_values(array_filter(
					Database::getGroups(),
					fn($g) => ($g['slug'] ?? null) !== 'moderator'
				))
			),
			'checkout' => PremiumSettings::checkoutState(),
			'settings' => PremiumSettings::all(),
			'activateUrl' => APP_URL . '/api.php?action=premium_activate',
			'hasToken' => trim((string) Database::getSecretSetting('premium_api_token', '')) !== '',
		]);
	}

	public static function handleAdminPlanSave()
	{
		try {
			$input = readBoundedJsonBody(65536);
		} catch (Throwable $e) {
			http_response_code($e instanceof LengthException ? 413 : 400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$id = (int) ($input['id'] ?? 0);
		$res = PlanRepository::save($id ?: null, $input);
		if (!empty($res['success'])) {
			Database::logAudit($id ? 'plan_updated' : 'plan_created', (string) ($input['name'] ?? ''));
		}
		echo json_encode($res);
	}

	public static function handleAdminPlanDelete()
	{
		try {
			$input = readBoundedJsonBody(65536);
		} catch (Throwable $e) {
			http_response_code($e instanceof LengthException ? 413 : 400);
			echo json_encode(['success' => false, 'error' => __('api.invalid_request')]);
			return;
		}
		$id = (int) ($input['id'] ?? 0);
		$plan = $id ? PlanRepository::get($id) : null;
		if ($plan && !empty($plan['is_system'])) {
			echo json_encode(['success' => false, 'error' => __('api.plan_is_system')]);
			return;
		}
		$result = PlanRepository::delete($id);
		if (in_array($result, ['deleted', 'disabled'], true)) {
			Database::logAudit($result === 'deleted' ? 'plan_deleted' : 'plan_disabled', '#' . $id . ' ' . ($plan['name'] ?? ''));
			echo json_encode([
				'success' => true,
				'result' => $result,
				'message' => __($result === 'deleted' ? 'panel.prem.deleted' : 'panel.prem.delete_disabled'),
			]);
			return;
		}
		echo json_encode(['success' => false, 'error' => __($result === 'missing' ? 'api.plan_not_found' : 'api.db_error')]);
	}

	public static function handleAdminPremiumSettings()
	{
		$saved = SettingsSaver::save('premium', json_decode(file_get_contents('php://input'), true) ?: []);
		echo json_encode($saved->error !== ''
			? ['success' => false, 'error' => $saved->error]
			: ['success' => true, 'notes' => $saved->notes, 'settings' => PremiumSettings::all()]);
	}

	public static function handleAdminPremiumToken()
	{
		$token = bin2hex(random_bytes(24));
		Database::setSecretSetting('premium_api_token', $token);
		Database::logAudit('premium_token_regenerated', '');
		echo json_encode(['success' => true, 'token' => $token]);
	}

	public static function handleAdminPaymentPlugins()
	{
		$out = [];
		foreach (PaymentPlugins::all() as $id => $def) {
			$out[] = [
				'id' => $id,
				'name' => $def['name'],
				'icon' => $def['icon'],
				'methods' => $def['methods'],
				'type' => $def['type'],
				'serverSide' => $def['server_side'],
				'builtIn' => !empty($def['built_in']),
				'active' => !empty($def['built_in']) && PaymentPlugins::builtinProvider() === $id,
				'docs' => $def['docs'],
				'fields' => PaymentPlugins::form($id),
				'testable' => !empty($def['built_in']),
				'testMode' => !empty($def['built_in']) && PaymentPlugins::isTestMode($id),
				'notes' => __($def['notes']),
			];
		}
		echo json_encode(['success' => true, 'plugins' => $out]);
	}

	public static function handleAdminPaymentPluginSave()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (string) ($input['id'] ?? '');
		$values = is_array($input['values'] ?? null) ? $input['values'] : [];
		$clear = array_values(array_filter((array) ($input['clear'] ?? []), 'is_string'));
		$problem = PaymentPlugins::problem($id, $values);
		if ($problem !== null) {
			echo json_encode(['success' => false, 'error' => __($problem === 'unknown' ? 'api.plugin_unknown' : 'panel.plug.err_' . $problem)]);
			return;
		}
		if (!PaymentPlugins::save($id, $values, $clear)) {
			echo json_encode(['success' => false, 'error' => __('api.db_error')]);
			return;
		}
		Database::logAudit('payment_plugin_saved', $id);
		echo json_encode(['success' => true, 'checkout' => PaymentPlugins::checkoutFor($id)]);
	}

	public static function handleAdminPaymentPluginTest()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = strtolower(trim((string) ($input['id'] ?? '')));
		if (!in_array($id, ['przelewy24', 'payu'], true)) {
			echo json_encode(['success' => false, 'error' => __('panel.plug.test_unsupported')]);
			return;
		}
		if ($id === 'przelewy24' ? !P24::isConfigured() : !PayU::isConfigured()) {
			echo json_encode(['success' => false, 'error' => __('panel.plug.test_unconfigured')]);
			return;
		}
		$success = $id === 'przelewy24' ? P24::testAccess() : PayU::accessToken(true) !== null;
		Database::logAudit('payment_plugin_tested', $id . ': ' . ($success ? 'success' : 'failed'));
		echo json_encode([
			'success' => $success,
			'message' => $success ? __('panel.plug.test_ok') : __('panel.plug.test_failed'),
			'error' => $success ? null : __('panel.plug.test_failed'),
		]);
	}
}
