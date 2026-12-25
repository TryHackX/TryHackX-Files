<?php

define('FILEHOST_STATELESS_REQUEST', true);
require_once __DIR__ . '/../src/config.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400');
echo "User-agent: *\nAllow: /api/thumb\nDisallow: /api\nDisallow: /panel\n";
