<?php

require_once __DIR__ . '/../AdsSettings.php';
require_once __DIR__ . '/../AdCreative.php';
require_once __DIR__ . '/../AdErrors.php';
require_once __DIR__ . '/../PremiumSettings.php';
require_once __DIR__ . '/../SettingsSaver.php';

final class AdsController
{

	public static function handleAdminAdsSettings()
	{
		$saved = SettingsSaver::save('ads', json_decode(file_get_contents('php://input'), true) ?: []);
		if ($saved->error !== '') {
			echo json_encode(['success' => false, 'error' => $saved->error]);
			return;
		}
		echo json_encode([
			'success' => true,
			'settings' => AdsSettings::all() + PremiumSettings::invoice(),
			'notes' => $saved->notes,
		]);
	}

	public static function handleAdminAds()
	{
		$out = [
			'success' => true,
			'ads' => array_map([AdsController::class, 'adminView'], AdRepository::all()),
			'zones' => AdsSettings::zoneCatalog(),
			'pendingCount' => AdReview::pendingCount(),
		];
		if (Permissions::has('ads.manage')) {
			$out['settings'] = AdsSettings::all() + PremiumSettings::invoice();
		}
		echo json_encode($out);
	}

	public static function handleAdminAdSave()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);

		$data = AdCreative::validate($input, true);
		if (isset($data['error'])) {
			echo json_encode(['success' => false, 'error' => $data['error']]);
			return;
		}
		if (!AdCreative::mayAuthorMarkup((string) ($data['type'] ?? 'image'))) {
			http_response_code(403);
			AdErrors::deny('type_admin');
			return;
		}
		if (($data['status'] ?? '') === 'active' && !AdsSettings::zoneHasRoom((string) $data['zone'], $id)) {
			echo json_encode(['success' => false, 'error' => __('ads.err_zone_full')]);
			return;
		}
		$existing = null;
		if ($id) {
			$existing = AdRepository::get($id);
			if (!$existing) {
				echo json_encode(['success' => false, 'error' => __('ads.err_not_found')]);
				return;
			}
			if (!AdCreative::mayAuthorMarkup((string) $existing['type'])) {
				http_response_code(403);
				AdErrors::deny('type_admin');
				return;
			}
			if (!empty($existing['owner_id']) || !empty($existing['former_owner'])) {
				$data['image_url'] = (string) $existing['image_url'];
				foreach (['type', 'zone', 'status', 'weight', 'starts_at', 'ends_at', 'html', 'adsense_slot'] as $fixed) {
					$data[$fixed] = $existing[$fixed] ?? null;
				}
			}
		}
		$replacesFile = $existing && !empty($existing['image_path']) && $data['image_url'] !== ''
			&& $data['image_url'] !== (string) $existing['image_url'];
		$waits = $data['type'] === 'image' && $data['status'] === 'active' && $data['image_url'] === ''
			&& (!$existing || empty($existing['image_path']));
		if ($waits) {
			$data['status'] = 'paused';
		}
		$res = AdRepository::save($id ?: null, $data);
		if (empty($res['success'])) {
			AdErrors::deny((string) ($res['error'] ?? 'db'));
			return;
		}
		if ($replacesFile) {
			AdBanner::drop($id);
		}
		Database::logAudit($id ? 'ad_updated' : 'ad_created', (string) ($data['name'] ?? ''));
		echo json_encode($res + ($waits ? ['waitsForImage' => true, 'message' => __('ads.waits_for_image')] : []));
	}

	public static function handleAdminAdDelete()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		$result = AdRepository::delete($id);
		if ($result !== 'deleted') {
			AdErrors::deny($result === 'blocked' ? 'open_order' : 'not_found');
			return;
		}
		Database::logAudit('ad_deleted', '#' . $id);
		echo json_encode(['success' => true]);
	}

	public static function handleAdminAdAction()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		$action = (string) ($input['do'] ?? '');
		$needs = in_array($action, ['approve', 'reject'], true) ? 'ads.approve' : 'ads.manage';
		if (!Permissions::has($needs)) {
			http_response_code(403);
			echo json_encode(['success' => false, 'error' => __('api.unauthorized')]);
			return;
		}
		if ($action === 'reject' && !empty($input['refund']) && !Permissions::has('ads.refund')) {
			http_response_code(403);
			echo json_encode(['success' => false, 'error' => __('api.unauthorized')]);
			return;
		}
		$ad = AdRepository::get($id);
		if (!$ad) {
			echo json_encode(['success' => false, 'error' => __('ads.err_not_found')]);
			return;
		}

		$addonTopUp = $ad['status'] !== 'pending'
			&& array_filter(AdRepository::childrenOf($id), fn($c) => $c['status'] === 'pending');
		switch ($action) {
			case 'approve':
				$zonesToFill = $addonTopUp ? [] : [(string) $ad['zone']];
				foreach (AdRepository::childrenOf($id) as $child) {
					if ($child['status'] === 'pending') {
						$zonesToFill[] = (string) $child['zone'];
					}
				}
				foreach ($zonesToFill as $zoneToFill) {
					if (!AdsSettings::zoneHasRoom($zoneToFill, $id)) {
						echo json_encode(['success' => false, 'error' => __('ads.err_zone_full')]);
						return;
					}
				}
				$problem = '';
				$version = (string) ($input['version'] ?? '');
				AdBanner::copyToChildren($id);
				$updated = $addonTopUp
					? AdReview::approveChildren($id, (int) $_SESSION['user_id'], $problem, $version)
					: AdReview::approve($id, (int) $_SESSION['user_id'], $problem, $version);
				if (!$updated) {
					if ($problem === 'changed') {
						echo json_encode(['success' => false, 'changed' => true, 'error' => __('ads.err_changed')]);
						return;
					}
					AdErrors::deny($problem);
					return;
				}
				Database::logAudit('ad_approved', '#' . $id . ' ' . $ad['name'], (int) ($ad['owner_id'] ?? 0) ?: null);
				if (!empty($ad['owner_id'])) {
					Notifications::send((int) $ad['owner_id'], 'ad.approved', [
						'subject' => (string) $ad['name'],
						'data' => Notifications::until((int) ($updated['ends_at'] ?? 0)),
						'link' => APP_URL . '/panel.php?tab=myads',
					]);
				}
				echo json_encode(['success' => true]);
				return;

			case 'reject':
				$reason = trim((string) ($input['reason'] ?? ''));
				$orders = !empty($input['refund']) ? AdLifecycle::refundableOrders($id) : [];
				$rejected = $addonTopUp
					? AdReview::rejectChildren($id, $reason)
					: AdReview::reject($id, $reason);
				if (!$rejected) {
					echo json_encode(['success' => false, 'error' => __('ads.err_not_pending')]);
					return;
				}
				Database::logAudit('ad_rejected', '#' . $id . ' ' . $ad['name'] . ($reason !== '' ? ' — ' . $reason : ''), (int) ($ad['owner_id'] ?? 0) ?: null);
				$refunds = [];
				foreach ($orders as $order) {
					$res = PaymentRefunds::request($order, (int) $_SESSION['user_id']);
					$refunds[] = [
						'orderId' => (string) $order['ext_order_id'],
						'amount' => PaymentRefunds::amountLabel($order),
						'state' => $res['state'],
						'text' => $res['state'] === 'failed'
							? PremiumSalesController::refundError($res['error'])
							: __('panel.ads.refund_' . ($res['state'] === 'ok' ? 'ok' : 'pending')),
					];
				}
				if (!empty($input['refund']) && $refunds === []) {
					$refunds[] = ['orderId' => '', 'amount' => '', 'state' => 'failed', 'text' => __('ads.err_nothing_to_refund')];
				}
				if (!empty($ad['owner_id'])) {
					Notifications::send((int) $ad['owner_id'], 'ad.rejected', [
						'subject' => (string) $ad['name'],
						'data' => ['reason' => $reason],
						'link' => APP_URL . '/panel.php?tab=myads',
					]);
				}
				echo json_encode(['success' => true, 'refunds' => $refunds]);
				return;

			case 'pause':
			case 'resume':
				$from = $action === 'pause' ? 'active' : 'paused';
				if ($ad['status'] !== $from) {
					echo json_encode(['success' => false, 'error' => __('ads.err_bad_status')]);
					return;
				}
				if ($action === 'resume' && $ad['type'] === 'image' && empty($ad['image_path']) && empty($ad['image_url'])) {
					AdErrors::deny('no_image');
					return;
				}
				if (!AdLifecycle::setPaused($id, $action === 'pause')) {
					echo json_encode(['success' => false, 'error' => __('ads.err_bad_status')]);
					return;
				}
				$reason = trim((string) ($input['reason'] ?? ''));
				Database::logAudit($action === 'pause' ? 'ad_paused' : 'ad_resumed', '#' . $id . ($reason !== '' ? ' — ' . $reason : ''));
				if (!empty($ad['owner_id'])) {
					Notifications::send((int) $ad['owner_id'], $action === 'pause' ? 'ad.paused' : 'ad.resumed', [
						'subject' => (string) $ad['name'],
						'data' => $action === 'pause'
							? ($reason !== '' ? ['reason' => $reason, 'variant' => 'reason'] : [])
							: Notifications::until((int) (AdRepository::get($id)['ends_at'] ?? 0)),
						'link' => APP_URL . '/panel.php?tab=myads',
					]);
				}
				echo json_encode(['success' => true]);
				return;
		}
		echo json_encode(['success' => false, 'error' => __('ads.err_bad_action')]);
	}

	public static function handleAdminAdQueue()
	{
		$groups = [];
		foreach (AdReview::pending() as $row) {
			$groups[(int) (($row['parent_ad_id'] ?? null) ?: $row['id'])][] = $row;
		}
		$queue = [];
		foreach ($groups as $rootId => $members) {
			$primary = null;
			$children = [];
			foreach ($members as $m) {
				if ((int) $m['id'] === $rootId) {
					$primary = $m;
				} else {
					$children[] = $m;
				}
			}
			$addonOnly = $primary === null;
			$root = $primary ?? AdRepository::get($rootId) ?? [];
			if ($root === []) {
				continue;
			}
			$card = self::adminView($root + [
				'owner_name' => $members[0]['owner_name'] ?? '',
				'package_name' => $members[0]['package_name'] ?? '',
				'amount_minor' => $members[0]['amount_minor'] ?? null,
				'currency' => $members[0]['currency'] ?? '',
			]);
			$orders = AdLifecycle::refundableOrders($rootId);
			$card['orders'] = array_map(static fn(array $order): array => [
				'id' => (string) $order['ext_order_id'],
				'amount' => PaymentRefunds::amountLabel($order),
			], $orders);
			$card['orderTotal'] = $orders === [] ? '' : PaymentRefunds::amountLabel([
				'amount_minor' => array_sum(array_map(static fn(array $order): int => (int) $order['amount_minor'], $orders)),
				'currency' => $orders[0]['currency'],
			]);
			$card['version'] = AdReview::version(array_column([$root, ...$children], null, 'id'));
			$card['addonOnly'] = $addonOnly;
			$card['edited'] = !empty($root['approved_at']) && !$addonOnly;
			$card['waitingSince'] = (int) ($root['resubmitted_at'] ?? 0)
				?: min(array_map(static fn(array $m): int => (int) $m['updated_at'], $members));
			$card['approvable'] = !$addonOnly || ($root['status'] === 'active'
				&& ($root['ends_at'] === null ? empty($root['owner_id']) : (int) $root['ends_at'] > time()));
			$card['canRefund'] = Permissions::has('ads.refund');
			$card['children'] = array_map(fn($c) => [
				'id' => (int) $c['id'],
				'zone' => (string) $c['zone'],
				'zoneLabel' => isset(AdRenderer::ZONES[$c['zone']]) ? __(AdRenderer::ZONES[$c['zone']]['label']) : (string) $c['zone'],
				'imageUrl' => !empty($c['image_path'])
					? APP_URL . '/api.php?action=ad_banner&id=' . (int) $c['id'] : '',
				'ownBanner' => !empty($c['image_path']) && empty($c['banner_inherited']),
			], $children);
			$queue[] = $card;
		}
		echo json_encode(['success' => true, 'queue' => $queue]);
	}

	public static function handleAdUpload()
	{
		$id = (int) ($_POST['id'] ?? 0);
		$ad = AdRepository::get($id);
		if (!$ad) {
			echo json_encode(['success' => false, 'error' => __('ads.err_not_found')]);
			return;
		}
		$isManager = Permissions::has('ads.manage');
		$editableStates = ['draft', 'pending', 'rejected'];
		$editable = in_array($ad['status'], $editableStates, true);
		if (!empty($ad['parent_ad_id'])) {
			$parent = AdRepository::get((int) $ad['parent_ad_id']);
			$editable = $parent && in_array($parent['status'], $editableStates, true);
		}
		$ownsEditable = (int) ($ad['owner_id'] ?? 0) === (int) $_SESSION['user_id']
			&& $editable && Permissions::has('ads.buy');
		if (!$isManager && !$ownsEditable) {
			http_response_code(403);
			echo json_encode(['success' => false, 'error' => __('api.unauthorized')]);
			return;
		}
		$res = AdBanner::save($id, $_FILES['file'] ?? []);
		if (empty($res['success'])) {
			echo json_encode(['success' => false, 'error' => __('ads.err_upload_' . ($res['error'] ?? 'upload'), ['max' => formatSize(AdBanner::maxBytes())])]);
			return;
		}
		$activated = !empty($_POST['activate']) && $isManager && empty($ad['owner_id']) && empty($ad['former_owner'])
			&& $ad['status'] === 'paused' && AdsSettings::zoneHasRoom((string) $ad['zone'], $id)
			&& AdLifecycle::setPaused($id, false);
		echo json_encode([
			'success' => true,
			'activated' => $activated,
			'url' => APP_URL . '/api.php?action=ad_banner&id=' . $id . '&t=' . time(),
		]);
	}

	public static function handleAdminAdsStats()
	{
		$days = max(1, min(365, (int) ($_GET['days'] ?? 30)));
		$perAd = array_map(function ($row) {
			$row['zoneLabel'] = isset(AdRenderer::ZONES[$row['zone']])
				? __(AdRenderer::PAGES[AdRenderer::ZONES[$row['zone']]['page']]) . ' · ' . __(AdRenderer::ZONES[$row['zone']]['label'])
				: (string) $row['zone'];
			return $row;
		}, AdStats::perAd($days));
		sendCachedJson([
			'success' => true,
			'days' => $days,
			'totals' => AdStats::totals($days),
			'series' => AdStats::series($days),
			'perAd' => $perAd,
		]);
	}

	public static function handleAdminAdPackages()
	{
		echo json_encode([
			'success' => true,
			'packages' => AdPackageRepository::all(),
			'zones' => AdsSettings::zoneCatalog(),
			'checkout' => PremiumSettings::checkoutState(),
		]);
	}

	public static function handleAdminAdPackageSave()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		if (trim((string) ($input['name'] ?? '')) === '') {
			echo json_encode(['success' => false, 'error' => __('ads.err_name')]);
			return;
		}
		if (($input['kind'] ?? 'placement') !== 'boost' && !isset(AdRenderer::ZONES[(string) ($input['zone'] ?? '')])) {
			echo json_encode(['success' => false, 'error' => __('ads.err_zone')]);
			return;
		}
		$res = AdPackageRepository::save($id ?: null, $input);
		if (empty($res['success'])) {
			AdErrors::deny((string) ($res['error'] ?? 'db'));
			return;
		}
		Database::logAudit($id ? 'ad_package_updated' : 'ad_package_created', (string) $input['name']);
		echo json_encode($res);
	}

	public static function handleAdminAdPackageDelete()
	{
		$input = json_decode(file_get_contents('php://input'), true) ?: [];
		$id = (int) ($input['id'] ?? 0);
		$result = AdPackageRepository::delete($id);
		if (!in_array($result, ['deleted', 'disabled'], true)) {
			AdErrors::deny($result === 'missing' ? 'package' : 'db');
			return;
		}
		Database::logAudit($result === 'deleted' ? 'ad_package_deleted' : 'ad_package_disabled', '#' . $id);
		echo json_encode([
			'success' => true,
			'result' => $result,
			'message' => __($result === 'deleted' ? 'panel.ads.pkg_deleted' : 'panel.ads.pkg_disabled'),
		]);
	}

	private static function adminView(array $ad): array
	{
		return [
			'id' => (int) $ad['id'],
			'name' => (string) $ad['name'],
			'type' => (string) $ad['type'],
			'zone' => (string) $ad['zone'],
			'zoneLabel' => isset(AdRenderer::ZONES[$ad['zone']]) ? __(AdRenderer::ZONES[$ad['zone']]['label']) : $ad['zone'],
			'status' => (string) $ad['status'],
			'ownerId' => (int) ($ad['owner_id'] ?? 0),
			'ownerName' => (string) ($ad['owner_name'] ?? ''),
			'formerOwner' => !empty($ad['former_owner']),
			'pausedAt' => !empty($ad['paused_at']) ? (int) $ad['paused_at'] : null,
			'packageName' => (string) ($ad['package_name'] ?? ''),
			'amountMinor' => isset($ad['amount_minor']) ? (int) $ad['amount_minor'] : null,
			'currency' => (string) ($ad['currency'] ?? ''),
			'imageUrl' => !empty($ad['image_path'])
				? APP_URL . '/api.php?action=ad_banner&id=' . (int) $ad['id']
				: (string) $ad['image_url'],
			'hasUpload' => !empty($ad['image_path']),
			'targetUrl' => (string) $ad['target_url'],
			'altText' => (string) $ad['alt_text'],
			'html' => (string) ($ad['html'] ?? ''),
			'adsenseSlot' => (string) ($ad['adsense_slot'] ?? ''),
			'weight' => (int) $ad['weight'],
			'boostWeight' => (!empty($ad['boost_until']) && (int) $ad['boost_until'] > time()) ? (int) ($ad['boost_weight'] ?? 0) : 0,
			'boostUntil' => (!empty($ad['boost_until']) && (int) $ad['boost_until'] > time()) ? (int) $ad['boost_until'] : null,
			'startsAt' => $ad['starts_at'] !== null ? (int) $ad['starts_at'] : null,
			'endsAt' => $ad['ends_at'] !== null ? (int) $ad['ends_at'] : null,
			'rejectReason' => (string) ($ad['reject_reason'] ?? ''),
			'createdAt' => (int) $ad['created_at'],
		];
	}
}
