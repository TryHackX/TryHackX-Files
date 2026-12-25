<?php

if (PHP_SAPI !== 'cli' || $argc < 3 || $argc > 5) {
	exit(64);
}

[$script, $portPath, $transcriptPath] = $argv;
$rcptReply = (string) ($argv[3] ?? '250 2.1.5 Ok');
$confirm = (string) ($argv[4] ?? '0');

$publish = static fn(string $path, string $content): bool =>
	file_put_contents($path . '.new', $content) === strlen($content) && rename($path . '.new', $path);

$errno = 0;
$error = '';
$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!is_resource($server)) {
	exit(65);
}
$name = (string) stream_socket_get_name($server, false);
$port = (int) substr($name, (int) strrpos($name, ':') + 1);
if ($port <= 0 || !$publish($portPath, (string) $port)) {
	exit(66);
}

$client = @stream_socket_accept($server, 15);
if (!is_resource($client)) {
	exit(67);
}
stream_set_timeout($client, 15);

$transcript = ['commands' => [], 'mail_from' => '', 'rcpt_to' => '', 'data' => ''];
fwrite($client, "220 stub.example.test ESMTP\r\n");
while (($line = fgets($client, 4096)) !== false) {
	$command = rtrim($line, "\r\n");
	$transcript['commands'][] = $command;
	$verb = strtoupper(substr($command, 0, 4));
	if ($verb === 'EHLO' || $verb === 'HELO') {
		fwrite($client, "250-stub.example.test\r\n250 8BITMIME\r\n");
		continue;
	}
	if ($verb === 'MAIL') {
		$transcript['mail_from'] = $command;
		fwrite($client, "250 2.1.0 Ok\r\n");
		continue;
	}
	if ($verb === 'RCPT') {
		$transcript['rcpt_to'] = $command;
		fwrite($client, $rcptReply . "\r\n");
		continue;
	}
	if ($verb === 'DATA') {
		fwrite($client, "354 End data with <CR><LF>.<CR><LF>\r\n");
		$body = '';
		while (($dataLine = fgets($client, 8192)) !== false) {
			if (rtrim($dataLine, "\r\n") === '.') {
				break;
			}
			if (str_starts_with($dataLine, '..')) {
				$dataLine = substr($dataLine, 1);
			}
			$body .= $dataLine;
		}
		$transcript['data'] = $body;
		if ($confirm === 'drop') {
			break;
		}
		usleep((int) ((float) $confirm * 1000000));
		fwrite($client, "250 2.0.0 Ok: queued as STUB\r\n");
		continue;
	}
	if ($verb === 'QUIT') {
		fwrite($client, "221 2.0.0 Bye\r\n");
		break;
	}
	if ($verb === 'RSET' || $verb === 'NOOP') {
		fwrite($client, "250 2.0.0 Ok\r\n");
		continue;
	}
	fwrite($client, "502 5.5.2 Not implemented\r\n");
}

fclose($client);
fclose($server);
if (!$publish($transcriptPath, (string) json_encode($transcript))) {
	exit(68);
}
exit(0);
