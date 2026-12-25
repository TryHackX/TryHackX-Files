<?php

require_once dirname(__DIR__) . '/StorageImpact.php';

final class AdminGroupsController
{

	public static function handleAdminGroups()
	{
		$groups = array_map(function ($g) {
			$g['permissions'] = Permissions::parse($g['permissions'] ?? '');
			return $g;
		}, Database::getGroups());

		echo json_encode([
			'success' => true,
			'groups' => $groups,
			'catalog' => [
				'file' => array_map(fn($k) => __($k), Permissions::FILE_PERMS),
				'filter' => array_map(fn($k) => __($k), Permissions::FILTER_PERMS),
				'collection' => array_map(fn($k) => __($k), Permissions::COLLECTION_PERMS),
				'cfilter' => array_map(fn($k) => __($k), Permissions::CFILTER_PERMS),
				'myfiles' => array_map(fn($k) => __($k), Permissions::MYFILES_PERMS),
				'ui' => array_map(fn($k) => __($k), Permissions::UI_PERMS),
				'mfilter' => array_map(fn($k) => __($k), Permissions::MFILTER_PERMS),
				'mycoll' => array_map(fn($k) => __($k), Permissions::MYCOLL_PERMS),
				'mcfilter' => array_map(fn($k) => __($k), Permissions::MCFILTER_PERMS),
				'ads' => array_map(fn($k) => __($k), Permissions::ADS_PERMS),
				'moderation' => array_map(fn($k) => __($k), Permissions::MODERATION_PERMS),
				'premium' => array_map(fn($k) => __($k), Permissions::PREMIUM_PERMS),
				'staffOnly' => Permissions::STAFF_ONLY,
				'depends' => Permissions::DEPENDS,
			],
		]);
	}

	public static function handleAdminGroupSave()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = isset($input['id']) && $input['id'] !== '' ? (int) $input['id'] : null;

		$question = empty($input['confirmed']) ? StorageImpact::question(StorageImpact::ofGroup($id, $input)) : null;
		if ($question !== null) {
			echo json_encode(['success' => false, 'confirm' => $question]);
			return;
		}

		$result = Database::saveGroup($id, $input);
		if ($result['success']) {
			$perms = Permissions::normalize((array) ($input['permissions'] ?? []));
			Database::logAudit(
				$id ? 'group_updated' : 'group_created',
				'group: ' . trim($input['name'] ?? '') . ' (#' . $result['id'] . ')'
					. ($perms ? ' perms: ' . implode(' ', $perms) : '')
			);
		}
		echo json_encode($result);
	}

	public static function handleAdminGroupDelete()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if (!$id) {
			echo json_encode(['success' => false, 'error' => __('api.missing_group_id')]);
			return;
		}

		$group = Database::getGroupById($id);
		$refusal = GroupRepository::deletionRefusal($group);
		if ($refusal !== null) {
			echo json_encode(['success' => false, 'error' => $refusal]);
			return;
		}
		if (empty($input['confirmed'])) {
			$paid = count(GroupRepository::paidMembers($id));
			$question = [
				...($paid > 0 ? [__('panel.grp.del_paid', ['n' => $paid])] : []),
				...StorageImpact::ofGroupRemoval($id),
			];
			if ($question !== []) {
				echo json_encode(['success' => false, 'confirm' => [
					'title' => __('panel.grp.del_title'),
					'text' => implode(' ', $question),
					'button' => __('panel.grp.del_anyway'),
				]]);
				return;
			}
		}

		$name = (string) $group['name'];
		$result = Database::deleteGroup($id);
		if ($result['success']) {
			Database::logAudit('group_deleted', 'group #' . $id . ' ' . $name);
			foreach ($result['paid_members'] ?? [] as $userId) {
				PaymentRepository::recordAdminAction(PaymentRepository::KIND_ADMIN_REVOKE, null, $userId, (int) $_SESSION['user_id'], 'PLN', $name);
				Notifications::send($userId, 'plan.revoked', ['subject' => $name, 'link' => filehostUrl('panel.php?tab=premium')]);
			}
		}
		echo json_encode(['success' => $result['success']] + array_diff_key($result, ['paid_members' => true]));
	}

	public static function handleAdminSetUserGroup()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$userId = (int) ($input['user_id'] ?? 0);
		$groupId = isset($input['group_id']) && $input['group_id'] !== '' && (int) $input['group_id'] > 0
			? (int) $input['group_id']
			: null;

		if (!$userId) {
			echo json_encode(['success' => false, 'error' => __('api.missing_user_id')]);
			return;
		}

		$account = Database::getUserById($userId);
		$paidUntil = (int) ($account['group_expires_at'] ?? 0);
		$forever = !empty($input['forever']);
		if ($groupId !== null && (int) ($account['group_id'] ?? 0) === $groupId && $paidUntil > time() && !$forever) {
			echo json_encode(['success' => true, 'unchanged' => true]);
			return;
		}

		$question = empty($input['confirmed']) ? StorageImpact::question(StorageImpact::ofMove($userId, $groupId)) : null;
		if ($question !== null) {
			echo json_encode(['success' => false, 'confirm' => $question]);
			return;
		}

		if (Database::setUserGroup($userId, $groupId)) {
			$name = (string) ($account['username'] ?? '');
			$group = $groupId !== null ? '#' . $groupId . ' ' . (Database::getGroupById($groupId)['name'] ?? '') : 'default';
			Database::logAudit('user_group_set', "user #$userId $name → group $group" . ($paidUntil > time() ? ', plan until ' . date('Y-m-d H:i', $paidUntil) . ' ended' : ''));
			echo json_encode(['success' => true]);
		} else {
			echo json_encode(['success' => false, 'error' => __('api.set_group_failed')]);
		}
	}
}
