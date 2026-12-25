<?php

require __DIR__ . '/worker_bootstrap.php';

[, $ip, $milliseconds, $readyPath, $goPath] = $argv;
require_once getenv('PROJECT_ROOT') . '/src/includes/FileStreamer.php';
workerStart($readyPath, $goPath);
$slot = FileStreamer::acquireStreamSlot($ip);
file_put_contents($goPath . '.answer', $slot['ok'] ? 'yes' : 'no');
rename($goPath . '.answer', $goPath . '.held');
usleep((int) $milliseconds * 1000);
