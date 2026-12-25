<?php

define('FILEHOST_STATELESS_REQUEST', true);
require_once __DIR__ . '/../src/config.php';

$contact = SiteOptions::text('contact_email');
header('Content-Type: text/plain; charset=utf-8');
if ($contact === '') {
	http_response_code(404);
	exit;
}
header('Cache-Control: public, max-age=86400');
echo 'Contact: mailto:' . $contact . "\n"
	. 'Expires: ' . gmdate('Y-m-d\T00:00:00\Z', strtotime('+180 days')) . "\n"
	. 'Preferred-Languages: ' . implode(', ', array_unique([(string) Database::getSetting('default_language', 'pl'), 'en'])) . "\n"
	. 'Canonical: ' . APP_URL . "/.well-known/security.txt\n"
	. (in_array('contact', SitePages::shown(), true) ? 'Policy: ' . SitePages::url('contact') . "\n" : '');
