<?php

final class LanguageController
{
	private const LISTS = [
		'enabled' => 'enabled_languages',
		'switcher' => Lang::LIST_SWITCHER,
		'users' => Lang::LIST_USERS,
	];

	private static function answer(array $data): void
	{
		echo json_encode($data);
	}

	private static function refuse(string $error, array $more = []): void
	{
		self::answer(['success' => false, 'error' => __($error)] + $more);
	}

	/** @return array<string, mixed> */
	private static function input(): array
	{
		$input = json_decode((string) file_get_contents('php://input'), true);
		return is_array($input) ? $input : [];
	}

	private static function code(mixed $value): string
	{
		$code = is_string($value) ? strtolower(trim($value)) : '';
		return preg_match(LanguagePack::CODE, $code) === 1 ? $code : '';
	}

	public static function handleList(): void
	{
		Lang::invalidateCache();
		$enabled = Lang::enabled();
		$switcher = Lang::forSwitcher();
		$users = Lang::forUsers();
		$reference = Lang::shipped('en');
		$total = count($reference);
		$rows = [];
		foreach (Lang::available() as $code => $name) {
			$translated = count(array_intersect_key(Lang::strings($code), $reference));
			$rows[] = [
				'code' => $code,
				'name' => $name,
				'enabled' => isset($enabled[$code]),
				'switcher' => isset($switcher[$code]),
				'users' => isset($users[$code]),
				'builtIn' => in_array($code, Lang::BUILT_IN, true),
				'shipped' => in_array($code, Lang::SHIPPED, true),
				'added' => LanguagePack::exists($code),
				'strings' => $translated,
				'total' => $total,
				'coverage' => (int) floor(100 * $translated / $total),
			];
		}
		self::answer([
			'success' => true,
			'languages' => $rows,
			'default' => (string) Database::getSetting('default_language', 'pl'),
			'known' => array_map(
				static fn(string $code, string $name): array => ['code' => $code, 'name' => $name, 'installed' => Lang::installed($code)],
				array_keys(Lang::NAMES),
				Lang::NAMES
			),
		]);
	}

	public static function handleToggle(): void
	{
		$input = self::input();
		$code = self::code($input['code'] ?? '');
		$scope = is_string($input['scope'] ?? null) ? $input['scope'] : 'enabled';
		$on = !empty($input['enabled']);
		if ($code === '' || !Lang::installed($code) || !isset(self::LISTS[$scope])) {
			self::refuse('api.lang_unknown');
			return;
		}
		if ($scope === 'enabled' && !$on && in_array($code, Lang::BUILT_IN, true)) {
			self::refuse('api.lang_builtin');
			return;
		}
		$list = array_keys($scope === 'enabled' ? Lang::enabled() : Lang::subset(self::LISTS[$scope]));
		$list = $on ? array_unique([...$list, $code]) : array_diff($list, [$code]);
		if ($list === []) {
			self::refuse('api.lang_last_one');
			return;
		}
		Database::setSetting(self::LISTS[$scope], implode(',', $list));
		Lang::invalidateCache();
		Database::logAudit('language_toggled', $code . " [{$scope}] → " . ($on ? 'on' : 'off'));
		self::answer(['success' => true]);
	}

	/** @param array<string, string> $strings */
	private static function install(string $code, array $strings): bool
	{
		$new = !Lang::installed($code);
		$before = (string) Database::getSetting(self::LISTS['enabled'], '');
		if ($new) {
			Database::setSetting(self::LISTS['enabled'], implode(',', array_keys(Lang::enabled())));
		}
		$saved = LanguagePack::write($code, $strings);
		if (!$saved && $new) {
			Database::setSetting(self::LISTS['enabled'], $before);
		}
		Lang::invalidateCache();
		return $saved;
	}

	public static function handleDuplicate(): void
	{
		$input = self::input();
		$source = self::code($input['source'] ?? '');
		$code = self::code($input['code'] ?? '');
		if ($source === '' || !Lang::installed($source)) {
			self::refuse('api.lang_unknown');
		} elseif ($code === '') {
			self::refuse('api.lang_bad_code');
		} elseif (Lang::installed($code)) {
			self::refuse('api.lang_exists');
		} elseif (!self::install($code, Lang::strings($source))) {
			self::refuse('api.lang_write_failed');
		} else {
			Database::logAudit('language_duplicated', $source . ' → ' . $code);
			self::answer(['success' => true, 'code' => $code]);
		}
	}

	public static function handleUpload(): void
	{
		$input = self::input();
		$code = self::code($input['code'] ?? '');
		if ($code === '') {
			self::refuse('api.lang_bad_code');
			return;
		}
		if (in_array($code, Lang::BUILT_IN, true)) {
			self::refuse('api.lang_builtin_upload');
			return;
		}
		$checked = LanguagePack::check(is_array($input['strings'] ?? null) ? $input['strings'] : []);
		$report = [
			'left_out' => array_map(
				static fn(array $keys): array => ['n' => count($keys), 'keys' => array_slice($keys, 0, 5)],
				array_filter($checked['skipped'] + ['unfilled' => $checked['unfilled']])
			),
		];
		if ($checked['strings'] === []) {
			self::refuse('api.lang_bad_payload', $report);
			return;
		}
		$new = !Lang::installed($code);
		$strings = $checked['strings'] + (!empty($input['keep']) ? LanguagePack::read($code) : []);
		if (!self::install($code, $strings)) {
			self::refuse('api.lang_write_failed');
			return;
		}
		Database::logAudit('language_installed', $code . ' (' . count($checked['strings']) . ' strings)');
		self::answer(['success' => true, 'code' => $code, 'strings' => count($checked['strings']), 'enabled' => !$new] + $report);
	}

	public static function handleDelete(): void
	{
		$code = self::code(self::input()['code'] ?? '');
		if ($code === '' || !LanguagePack::exists($code)) {
			self::refuse(in_array($code, Lang::SHIPPED, true) ? 'api.lang_builtin' : 'api.lang_unknown');
			return;
		}
		if (!LanguagePack::delete($code)) {
			self::refuse('api.lang_write_failed');
			return;
		}
		Lang::invalidateCache();
		if (!Lang::installed($code)) {
			if ((string) Database::getSetting('default_language', 'pl') === $code) {
				Database::setSetting('default_language', 'pl');
			}
			foreach (self::LISTS as $setting) {
				$list = array_map('trim', explode(',', (string) Database::getSetting($setting, '')));
				if (in_array($code, $list, true)) {
					Database::setSetting($setting, implode(',', array_diff($list, [$code])));
				}
			}
			Lang::invalidateCache();
		}
		Database::logAudit('language_deleted', $code);
		self::answer(['success' => true]);
	}

	public static function handleExport(): void
	{
		$code = self::code($_GET['code'] ?? 'en');
		if ($code === '' || !Lang::installed($code)) {
			self::refuse('api.lang_unknown');
			return;
		}
		$strings = Lang::strings($code);
		self::answer([
			'success' => true,
			'code' => $code,
			'strings' => ($_GET['missing'] ?? '') === '1' ? array_diff_key(Lang::shipped('en'), $strings) : $strings,
		]);
	}
}
