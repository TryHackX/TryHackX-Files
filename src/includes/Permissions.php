<?php

final class Permissions
{
	private static ?string $currentCacheKey = null;
	private static array $currentCache = [];

	public const FILE_PERMS = [
		'files.view_all'          => 'perm.files.view_all',
		'files.search_all'        => 'perm.files.search_all',
		'files.sort_all'          => 'perm.files.sort_all',
		'files.collection_all'    => 'perm.files.collection_all',
		'files.see_owner'         => 'perm.files.see_owner',
		'files.see_ip'            => 'perm.files.see_ip',
		'files.advanced_filters'  => 'perm.files.advanced_filters',
		'files.coll_add'          => 'perm.files.coll_add',
	];

	public const FILTER_PERMS = [
		'filter.date'          => 'perm.filter.date',
		'filter.size'          => 'perm.filter.size',
		'filter.downloads'     => 'perm.filter.downloads',
		'filter.type'          => 'perm.filter.type',
		'filter.user'          => 'perm.filter.user',
		'filter.ip'            => 'perm.filter.ip',
		'filter.inactive'      => 'perm.filter.inactive',
		'filter.dead'          => 'perm.filter.dead',
		'filter.sharing'       => 'perm.filter.sharing',
		'filter.in_collection' => 'perm.filter.in_collection',
	];

	public const COLLECTION_PERMS = [
		'collections.view_all'   => 'perm.collections.view_all',
		'collections.filters'    => 'perm.collections.filters',
		'collections.delete_all' => 'perm.collections.delete_all',
	];

	public const MYFILES_PERMS = [
		'myfiles.filters' => 'perm.myfiles.filters',
	];

	public const UI_PERMS = [
		'tables.multi_sort' => 'perm.tables.multi_sort',
	];

	public const MYCOLL_PERMS = [
		'myfiles.collections'  => 'perm.myfiles.collections',
		'myfiles.coll_create'  => 'perm.myfiles.coll_create',
		'myfiles.coll_add'     => 'perm.myfiles.coll_add',
		'myfiles.coll_delete'  => 'perm.myfiles.coll_delete',
		'myfiles.coll_filters' => 'perm.myfiles.coll_filters',
		'myfiles.drop_boxes'   => 'perm.myfiles.drop_boxes',
	];

	public const MCFILTER_PERMS = [
		'mcfilter.date'      => 'perm.mcfilter.date',
		'mcfilter.size'      => 'perm.mcfilter.size',
		'mcfilter.files'     => 'perm.mcfilter.files',
		'mcfilter.downloads' => 'perm.mcfilter.downloads',
		'mcfilter.sharing'   => 'perm.mcfilter.sharing',
		'mcfilter.empty'     => 'perm.mcfilter.empty',
	];

	public const MFILTER_PERMS = [
		'mfilter.date'          => 'perm.mfilter.date',
		'mfilter.size'          => 'perm.mfilter.size',
		'mfilter.downloads'     => 'perm.mfilter.downloads',
		'mfilter.type'          => 'perm.mfilter.type',
		'mfilter.sharing'       => 'perm.mfilter.sharing',
		'mfilter.inactive'      => 'perm.mfilter.inactive',
		'mfilter.dead'          => 'perm.mfilter.dead',
		'mfilter.in_collection' => 'perm.mfilter.in_collection',
	];

	public const ADS_PERMS = [
		'ads.exempt' => 'perm.ads.exempt',
		'ads.buy' => 'perm.ads.buy',
		'ads.metrics' => 'perm.ads.metrics',
		'ads.approve' => 'perm.ads.approve',
		'ads.refund' => 'perm.ads.refund',
		'ads.manage' => 'perm.ads.manage',
		'ads.packages' => 'perm.ads.packages',
	];

	public const MODERATION_PERMS = [
		'moderation.reports.view' => 'perm.moderation.reports_view',
		'moderation.reports.resolve' => 'perm.moderation.reports_resolve',
		'moderation.files.delete' => 'perm.moderation.files_delete',
		'moderation.traffic.view' => 'perm.moderation.traffic_view',
		'moderation.audit.view' => 'perm.moderation.audit_view',
	];

	public const PREMIUM_PERMS = [
		'premium.metrics' => 'perm.premium.metrics',
		'premium.payments' => 'perm.premium.payments',
		'premium.subscribers' => 'perm.premium.subscribers',
		'premium.grants' => 'perm.premium.grants',
		'premium.bulk_grants' => 'perm.premium.bulk_grants',
		'premium.refunds' => 'perm.premium.refunds',
	];

	public const CFILTER_PERMS = [
		'cfilter.date'      => 'perm.cfilter.date',
		'cfilter.size'      => 'perm.cfilter.size',
		'cfilter.files'     => 'perm.cfilter.files',
		'cfilter.downloads' => 'perm.cfilter.downloads',
		'cfilter.user'      => 'perm.cfilter.user',
		'cfilter.sharing'   => 'perm.cfilter.sharing',
		'cfilter.empty'     => 'perm.cfilter.empty',
	];

	public const DEPENDS = [
		'files.search_all'       => 'files.view_all',
		'files.sort_all'         => 'files.view_all',
		'files.collection_all'   => 'files.view_all',
		'files.see_owner'        => 'files.view_all',
		'files.see_ip'           => 'files.view_all',
		'files.advanced_filters' => 'files.view_all',
		'filter.date'            => 'files.advanced_filters',
		'filter.size'            => 'files.advanced_filters',
		'filter.downloads'       => 'files.advanced_filters',
		'filter.type'            => 'files.advanced_filters',
		'filter.user'            => 'files.advanced_filters',
		'filter.ip'              => 'files.advanced_filters',
		'filter.inactive'        => 'files.advanced_filters',
		'filter.dead'            => 'files.advanced_filters',
		'filter.sharing'         => 'files.advanced_filters',
		'filter.in_collection'   => 'files.advanced_filters',
		'collections.view_all'   => 'files.view_all',
		'collections.filters'    => 'collections.view_all',
		'collections.delete_all' => 'collections.view_all',
		'cfilter.date'           => 'collections.filters',
		'cfilter.size'           => 'collections.filters',
		'cfilter.files'          => 'collections.filters',
		'cfilter.downloads'      => 'collections.filters',
		'cfilter.user'           => 'collections.filters',
		'cfilter.sharing'        => 'collections.filters',
		'cfilter.empty'          => 'collections.filters',
		'mfilter.date'           => 'myfiles.filters',
		'mfilter.size'           => 'myfiles.filters',
		'mfilter.downloads'      => 'myfiles.filters',
		'mfilter.type'           => 'myfiles.filters',
		'mfilter.sharing'        => 'myfiles.filters',
		'mfilter.inactive'       => 'myfiles.filters',
		'mfilter.dead'           => 'myfiles.filters',
		'mfilter.in_collection'  => 'myfiles.filters',
		'files.coll_add'         => 'files.view_all',
		'myfiles.coll_create'    => 'myfiles.collections',
		'myfiles.coll_add'       => 'myfiles.collections',
		'myfiles.coll_delete'    => 'myfiles.collections',
		'myfiles.coll_filters'   => 'myfiles.collections',
		'myfiles.drop_boxes'     => 'myfiles.collections',
		'mcfilter.date'          => 'myfiles.coll_filters',
		'mcfilter.size'          => 'myfiles.coll_filters',
		'mcfilter.files'         => 'myfiles.coll_filters',
		'mcfilter.downloads'     => 'myfiles.coll_filters',
		'mcfilter.sharing'       => 'myfiles.coll_filters',
		'mcfilter.empty'         => 'myfiles.coll_filters',
		'ads.refund' => 'ads.approve',
		'moderation.reports.resolve' => 'moderation.reports.view',
		'moderation.files.delete' => 'moderation.reports.view',
		'premium.payments' => 'premium.metrics',
		'premium.refunds' => 'premium.payments',
		'premium.grants' => 'premium.subscribers',
		'premium.bulk_grants' => 'premium.grants',
	];

	public const STAFF_ONLY = [
		'files.see_ip',
		'filter.ip',
		'ads.metrics',
		'ads.approve',
		'ads.refund',
		'ads.manage',
		'ads.packages',
		'moderation.reports.view',
		'moderation.reports.resolve',
		'moderation.files.delete',
		'moderation.traffic.view',
		'moderation.audit.view',
		'premium.metrics',
		'premium.payments',
		'premium.subscribers',
		'premium.grants',
		'premium.bulk_grants',
		'premium.refunds',
	];

	public const DEFAULT_MODERATOR_PERMS = [
		'files.view_all',
		'files.search_all',
		'files.sort_all',
		'files.see_owner',
		'files.see_ip',
		'files.advanced_filters',
		'filter.date',
		'filter.size',
		'filter.downloads',
		'filter.type',
		'filter.user',
		'filter.ip',
		'filter.inactive',
		'filter.dead',
		'filter.sharing',
		'filter.in_collection',
		'collections.view_all',
		'collections.filters',
		'cfilter.date',
		'cfilter.size',
		'cfilter.files',
		'cfilter.downloads',
		'cfilter.user',
		'cfilter.sharing',
		'cfilter.empty',
		'moderation.reports.view',
		'moderation.reports.resolve',
		'moderation.files.delete',
		'moderation.traffic.view',
	];

	public static function all(): array
	{
		return array_merge(
			array_keys(self::FILE_PERMS),
			array_keys(self::FILTER_PERMS),
			array_keys(self::COLLECTION_PERMS),
			array_keys(self::CFILTER_PERMS),
			array_keys(self::MYFILES_PERMS),
			array_keys(self::UI_PERMS),
			array_keys(self::MFILTER_PERMS),
			array_keys(self::MYCOLL_PERMS),
			array_keys(self::MCFILTER_PERMS),
			array_keys(self::ADS_PERMS),
			array_keys(self::MODERATION_PERMS),
			array_keys(self::PREMIUM_PERMS)
		);
	}

	public static function parse(?string $stored): array
	{
		if ($stored === null || trim($stored) === '') {
			return [];
		}
		$raw = array_map('trim', explode(',', $stored));
		return self::normalize($raw);
	}

	public static function serialize(array $perms): string
	{
		return implode(',', self::normalize($perms));
	}

	public static function normalize(array $perms): array
	{
		$known = self::all();
		$set = array_values(array_unique(array_filter(
			array_map(fn($p) => (string) $p, $perms),
			fn($p) => in_array($p, $known, true)
		)));

		do {
			$before = count($set);
			$set = array_values(array_filter($set, function ($p) use ($set) {
				$needs = self::DEPENDS[$p] ?? null;
				return $needs === null || in_array($needs, $set, true);
			}));
		} while (count($set) < $before);

		return array_values(array_filter($known, fn($p) => in_array($p, $set, true)));
	}

	public static function forCurrentUser(): array
	{
		$user = function_exists('getCurrentUser') ? getCurrentUser() : null;
		if (!$user) {
			self::$currentCacheKey = null;
			self::$currentCache = [];
			return [];
		}
		$cacheKey = (int) $user['id'] . ':'
			. (string) ($user['role'] ?? 'user') . ':'
			. (int) ($user['session_version'] ?? ($_SESSION['auth_version'] ?? 0));
		if (self::$currentCacheKey === $cacheKey) {
			return self::$currentCache;
		}
		self::$currentCacheKey = $cacheKey;
		self::$currentCache = self::ofUser($user);
		return self::$currentCache;
	}

	/**
	 * @param array<string, mixed> $user
	 * @return list<string>
	 */
	public static function ofUser(array $user): array
	{
		if (($user['role'] ?? 'user') === 'admin') {
			return self::all();
		}
		$group = Database::getUserGroup((int) $user['id']);
		$perms = array_values(array_diff(
			self::parse($group['permissions'] ?? ''),
			self::STAFF_ONLY
		));
		if (($user['role'] ?? 'user') === 'moderator') {
			$staffGroup = Database::getUserStaffGroup((int) $user['id']);
			$perms = self::normalize(array_merge(
				$perms,
				self::parse($staffGroup['permissions'] ?? '')
			));
		}
		return $perms;
	}

	public static function resetCurrentUserCache(): void
	{
		self::$currentCacheKey = null;
		self::$currentCache = [];
	}

	public static function has(string $permission): bool
	{
		return in_array($permission, self::forCurrentUser(), true);
	}

	public static function forGroup(?array $group, string $role = 'user'): array
	{
		if ($role === 'admin') {
			return self::all();
		}
		return array_values(array_diff(
			self::parse($group['permissions'] ?? ''),
			self::STAFF_ONLY
		));
	}

}
