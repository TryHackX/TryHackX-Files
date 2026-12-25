<?php

final class AdErrors
{
	private static function text(string $code): string
	{
		$key = 'ads.err_' . $code;
		return Lang::has($key) ? __($key) : __($code === 'db' ? 'api.db_error' : 'common.error');
	}

	public static function deny(string $code): void
	{
		echo json_encode(['success' => false, 'error' => self::text($code)]);
	}
}
