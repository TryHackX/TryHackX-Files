<?php

$folder = (string) getenv('FAKE_UPLOAD_SERVER');
file_put_contents($folder . '/asked.txt', strtok((string) $_SERVER['REQUEST_URI'], '?') . "\n", FILE_APPEND | LOCK_EX);
$state = json_decode((string) @file_get_contents($folder . '/state.json'), true) ?: ['status' => 200, 'body' => ['status' => 'ok', 'database_connected' => true]];
http_response_code($state['status']);
header('Content-Type: application/json');
echo json_encode($state['body']);
return true;
