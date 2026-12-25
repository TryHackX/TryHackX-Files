<?php

// /iconpacks/PACKAGE/FILE: the stylesheet and the fonts of an installed icon package (src/includes/IconPacks.php).
define('FILEHOST_STATELESS_REQUEST', true);
require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/includes/IconPacks.php';

$asked = [$_GET['pack'] ?? null, $_GET['file'] ?? null];
$answer = is_string($asked[0]) && is_string($asked[1]) ? IconPacks::serve($asked[0], $asked[1]) : null;
if ($answer === null) {
	http_response_code(404);
	exit;
}
$body = $answer['body'] ?? null;
header('Content-Type: ' . $answer['type']);
header('Cache-Control: public, max-age=31536000, immutable');
header('Cross-Origin-Resource-Policy: same-origin');
header('Content-Length: ' . ($body === null ? filesize($answer['file']) : strlen($body)));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
	exit;
}
if ($body === null) {
	readfile($answer['file']);
} else {
	echo $body;
}
