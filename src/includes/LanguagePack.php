<?php

final class LanguagePack
{
	public const CODE = '/\A[a-z]{2,3}\z/';
	private const MAX_KEYS = 10000;
	private const MAX_TEXT = 10000;
	private const MAX_BYTES = 4 * 1024 * 1024;
	private const PLAIN_TAGS = ['b', 'strong', 'em', 'i', 'code', 'small'];

	public static function directory(): string
	{
		return defined('DATA_DIR') ? DATA_DIR . '/lang' : '';
	}

	private static function path(string $code): string
	{
		return self::directory() . '/' . $code . '.json';
	}

	public static function exists(string $code): bool
	{
		return preg_match(self::CODE, $code) === 1 && is_file(self::path($code));
	}

	/** @return list<string> */
	public static function codes(): array
	{
		$codes = array_map(static fn(string $file): string => basename($file, '.json'), glob(self::directory() . '/*.json') ?: []);
		return array_values(array_filter($codes, static fn(string $code): bool => preg_match(self::CODE, $code) === 1));
	}

	/** @return array<string, string> */
	public static function read(string $code): array
	{
		return self::inspect($code)['strings'];
	}

	/** @return array{strings: array<string, string>, skipped: array<string, list<string>>, unfilled: list<string>} */
	public static function inspect(string $code): array
	{
		$data = self::exists($code) ? json_decode((string) @file_get_contents(self::path($code)), true) : null;
		return self::check(is_array($data) ? $data : []);
	}

	/**
	 * @param array<array-key, mixed> $strings
	 * @return array{strings: array<string, string>, skipped: array<string, list<string>>, unfilled: list<string>}
	 */
	public static function check(array $strings): array
	{
		$reference = Lang::shipped('en');
		$kept = $unfilled = [];
		$skipped = ['unknown' => [], 'markup' => [], 'invalid' => []];
		foreach (array_slice($strings, 0, self::MAX_KEYS, true) as $key => $text) {
			$key = (string) $key;
			if (!isset($reference[$key])) {
				$skipped['unknown'][] = mb_substr($key, 0, 80);
			} elseif (!is_string($text) || trim($text) === '' || strlen($text) > self::MAX_TEXT || !mb_check_encoding($text, 'UTF-8')) {
				$skipped['invalid'][] = $key;
			} elseif (str_contains($text, '<') && !self::sameMarkup($text, $reference[$key])) {
				$skipped['markup'][] = $key;
			} else {
				$kept[$key] = $text;
				if (array_diff(self::variables($reference[$key]), self::variables($text)) !== []) {
					$unfilled[] = $key;
				}
			}
		}
		return ['strings' => $kept, 'skipped' => $skipped, 'unfilled' => $unfilled];
	}

	private static function sameMarkup(string $text, string $reference): bool
	{
		$allowed = self::tags($reference);
		if ($allowed === []) {
			return false;
		}
		$open = [];
		foreach (self::tags($text) as $tag) {
			$plain = preg_match('/\A<(\/?)([a-z]+)>\z/', $tag, $match) === 1 && in_array($match[2], self::PLAIN_TAGS, true);
			if (!$plain && !in_array($tag, $allowed, true) && $tag !== '<br>') {
				return false;
			}
			if (preg_match('/\A<(\/?)([a-z]+)/', $tag, $match) === 1 && $match[2] !== 'br') {
				$open[$match[2]] = ($open[$match[2]] ?? 0) + ($match[1] === '' ? 1 : -1);
			}
		}
		return array_filter($open) === [];
	}

	/** @return list<string> */
	private static function tags(string $text): array
	{
		preg_match_all('/<[^>]*>?/', $text, $match);
		return $match[0];
	}

	/** @return list<string> */
	private static function variables(string $text): array
	{
		preg_match_all('/:([a-z_]{1,40})/', $text, $match);
		return array_values(array_unique($match[1]));
	}

	/** @param array<string, string> $strings */
	public static function write(string $code, array $strings): bool
	{
		$json = json_encode($strings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
		$directory = self::directory();
		if (preg_match(self::CODE, $code) !== 1 || $json === false || strlen($json) > self::MAX_BYTES || $directory === ''
			|| (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory))) {
			return false;
		}
		$temporary = $directory . '/' . $code . '.' . bin2hex(random_bytes(8)) . '.tmp';
		if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !@rename($temporary, self::path($code))) {
			@unlink($temporary);
			return false;
		}
		@chmod(self::path($code), 0640);
		return true;
	}

	public static function delete(string $code): bool
	{
		return self::exists($code) && @unlink(self::path($code));
	}

	public static function importOldFiles(?string $from = null): void
	{
		foreach (glob(($from ?? dirname(__DIR__) . '/lang') . '/*.php') ?: [] as $file) {
			$code = basename($file, '.php');
			if (in_array($code, Lang::SHIPPED, true) || preg_match(self::CODE, $code) !== 1 || self::exists($code)) {
				continue;
			}
			$strings = require $file;
			if (is_array($strings) && !self::write($code, self::check($strings)['strings'])) {
				error_log('The language ' . $code . ' could not be copied to ' . self::directory());
			}
		}
	}
}
