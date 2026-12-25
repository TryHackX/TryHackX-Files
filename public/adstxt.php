<?php

define('FILEHOST_STATELESS_REQUEST', true);
require_once __DIR__ . '/../src/config.php';

$content = trim((string) Database::getSetting('ads_txt_content', ''));
if ($content === '') {
	http_response_code(404);
	exit;
}

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400');
echo $content . "\n";
