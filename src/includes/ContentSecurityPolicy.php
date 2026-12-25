<?php

function buildContentSecurityPolicy(array $settings): string
{
	$script = "'self'";
	$img = "'self' data: blob:";
	$connect = "'self'";
	$frame = "'self'";

	foreach (CaptchaService::cspOrigins($settings) as $origin) {
		$script .= ' ' . $origin;
		$frame .= ' ' . $origin;
		$connect .= ' ' . $origin;
	}

	$adsOn = ($settings['ads_enabled'] ?? '0') === '1';
	if ($adsOn && ($settings['ads_adsense_active'] ?? '0') === '1') {
		$script .= ' https://pagead2.googlesyndication.com https://googleads.g.doubleclick.net'
			. ' https://tpc.googlesyndication.com https://www.googletagservices.com'
			. ' https://ep2.adtrafficquality.google';
		$img .= ' https://*.googlesyndication.com https://*.doubleclick.net https://*.google.com'
			. ' https://*.google.pl https://ep1.adtrafficquality.google';
		$connect .= ' https://pagead2.googlesyndication.com https://*.doubleclick.net'
			. ' https://*.google.com https://ep1.adtrafficquality.google';
		$frame .= ' https://googleads.g.doubleclick.net https://tpc.googlesyndication.com'
			. ' https://*.doubleclick.net https://ep2.adtrafficquality.google';
	}
	if ($adsOn) {
		$extra = '';
		foreach (preg_split('/\s+/', trim((string) ($settings['ads_csp_extra'] ?? ''))) ?: [] as $token) {
			if ($token !== '' && preg_match('~^https://[a-z0-9*][a-z0-9.*-]*(:\d{1,5})?$~i', $token)) {
				$extra .= ' ' . $token;
			}
		}
		if ($extra !== '') {
			$script .= $extra;
			$img .= $extra;
			$connect .= $extra;
			$frame .= $extra;
		}
	}

	return "default-src 'self'; script-src {$script}; "
		. "script-src-attr 'none'; "
		. "style-src 'self' 'unsafe-inline'; img-src {$img}; connect-src {$connect}; "
		. "font-src 'self'; frame-src {$frame}; object-src 'none'; base-uri 'self'; "
		. "form-action 'self'; frame-ancestors 'self'";
}
