<?php

declare(strict_types=1);

/**
 * @param list<string> $trustedProxies
 * @param array<string, mixed> $server
 */
function filehostResolveClientIp(array $server, array $trustedProxies, string $trustedHeader = ''): string
{
	$remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
	if ($remote === '') {
		return 'unknown';
	}
	$trustedProxies = array_values(array_filter(array_map('trim', $trustedProxies), 'strlen'));
	if ($trustedProxies === [] || !in_array($remote, $trustedProxies, true)) {
		return $remote;
	}

	$header = strtolower(trim($trustedHeader));
	if ($header === '' || $header === 'x-forwarded-for') {
		$chain = array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
		for ($i = count($chain) - 1; $i >= 0; $i--) {
			$candidate = $chain[$i];
			if ($candidate === '') {
				continue;
			}
			if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
				return $remote;
			}
			if (!in_array($candidate, $trustedProxies, true)) {
				return $candidate;
			}
		}
		return $remote;
	}

	$serverKey = [
		'cf-connecting-ip' => 'HTTP_CF_CONNECTING_IP',
		'x-real-ip' => 'HTTP_X_REAL_IP',
	][$header] ?? null;
	if ($serverKey === null) {
		return $remote;
	}
	$value = trim((string) ($server[$serverKey] ?? ''));
	return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : $remote;
}

function filehostThrottleKey(string $ip): string
{
	$packed = @inet_pton($ip);
	if ($packed === false || strlen($packed) !== 16) {
		return $ip;
	}
	if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
		$v4 = inet_ntop(substr($packed, 12));
		return $v4 !== false ? $v4 : $ip;
	}
	$network = inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8));
	return ($network !== false ? $network : $ip) . '/64';
}
