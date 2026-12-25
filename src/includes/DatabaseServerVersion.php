<?php

declare(strict_types=1);

const FILEHOST_MIN_MYSQL_VERSION = '8.0.1';
const FILEHOST_MIN_MARIADB_VERSION = '10.6.0';

function filehostDatabaseServerVersionProblem(string $reported): ?string
{
	$reported = trim($reported);
	$isMariaDb = stripos($reported, 'mariadb') !== false;

	if ($isMariaDb) {
		$candidate = (string) preg_replace('/^5\.5\.5-(?=\d)/', '', $reported);
	} else {
		$candidate = $reported;
	}

	if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?/', $candidate, $match)) {
		return null;
	}
	$version = $match[1] . '.' . $match[2] . '.' . ($match[3] ?? '999');

	if ($isMariaDb) {
		if (version_compare($version, FILEHOST_MIN_MARIADB_VERSION, '<')) {
			return 'MariaDB ' . $version . ' is too old - MariaDB 10.6 or newer is required '
				. '(the e-mail outbox needs SELECT ... FOR UPDATE SKIP LOCKED).';
		}
		return null;
	}

	if (version_compare($version, FILEHOST_MIN_MYSQL_VERSION, '<')) {
		return 'MySQL ' . $version . ' is too old - MySQL 8.0.1 or newer is required '
			. '(the e-mail outbox needs SELECT ... FOR UPDATE SKIP LOCKED).';
	}
	return null;
}
