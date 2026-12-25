<?php

final class Clock
{
	public const QUARTER = 900;

	private static ?string $serverZone = null;

	public static function serverZone(): string
	{
		return self::$serverZone ?? date_default_timezone_get();
	}

	public static function useSiteZone(): void
	{
		self::$serverZone ??= date_default_timezone_get();
		$zone = (string) Database::getSetting('app_timezone', '');
		if ($zone === '' || !@date_default_timezone_set($zone)) {
			date_default_timezone_set(self::$serverZone);
		}
	}

	public static function date(int $at, ?string $language = null): string
	{
		$text = static fn(string $key, array $params = []): string => $language === null
			? Lang::t($key, $params)
			: Lang::translateFor($language, $key, $params);
		[$day, $month, $year] = explode(' ', date('j n Y', $at));
		$names = explode(' ', $text('common.months'));
		return $text('common.date_format', ['day' => $day, 'month' => $names[(int) $month - 1] ?? $month, 'year' => $year]);
	}

	public static function moment(int $at, ?string $language = null): string
	{
		return self::date($at, $language) . ', ' . date('H:i T', $at);
	}

	public static function startOf(int $days, ?int $now = null): int
	{
		return self::at($now ?? time())->modify('today')->modify('-' . (max(1, $days) - 1) . ' days')->getTimestamp();
	}

	/** @return list<string> */
	public static function lastDays(int $days, ?int $now = null): array
	{
		$day = self::at(self::startOf($days, $now));
		$names = [];
		for ($i = 0; $i < max(1, $days); $i++) {
			$names[] = $day->modify("+{$i} days")->format('Y-m-d');
		}
		return $names;
	}

	public static function day(mixed $text): ?int
	{
		$date = is_string($text) ? DateTimeImmutable::createFromFormat('!Y-m-d', trim($text)) : false;
		return $date !== false && $date->format('Y-m-d') === trim($text) ? $date->getTimestamp() : null;
	}

	public static function endOfDay(int $midnight): int
	{
		return self::at($midnight)->modify('+1 day')->getTimestamp() - 1;
	}

	private static function at(int $time): DateTimeImmutable
	{
		return (new DateTimeImmutable())->setTimestamp($time);
	}
}
