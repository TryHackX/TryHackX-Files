<?php

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');
$origin = 'http://127.0.0.1:' . (int) ($_SERVER['SERVER_PORT'] ?? 0);
$directory = (string) getenv('FAKE_PAYMENTS_DIR');
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true) ?? $raw;

$answer = static function (int $status, mixed $json): bool {
	http_response_code($status);
	header('Content-Type: application/json');
	echo json_encode($json);
	return true;
};

if ($path === '/pl/standard/user/oauth/authorize') {
	return $answer(200, ['access_token' => 'fake-access-token', 'token_type' => 'bearer', 'expires_in' => 43199]);
}

if ($path === '/pay' || str_starts_with($path, '/trnRequest/')) {
	header('Content-Type: text/html; charset=utf-8');
	echo '<!DOCTYPE html><title>Fake provider</title><h1 id="fakeProvider">Fake payment page</h1>';
	return true;
}

if ($directory !== '') {
	file_put_contents($directory . '/calls.jsonl', json_encode(['method' => $method, 'path' => $path, 'body' => $body]) . "\n", FILE_APPEND);
	$planned = is_file($directory . '/answers.json')
		? (json_decode((string) file_get_contents($directory . '/answers.json'), true) ?: [])
		: [];
	foreach ($planned as $pattern => [$status, $json]) {
		[$wanted, $glob] = explode(' ', (string) $pattern, 2);
		if ($wanted === $method && fnmatch($glob, $path)) {
			return $answer((int) $status, $json);
		}
	}
}

if ($method === 'POST' && $path === '/api/v2_1/orders') {
	$orderId = 'FAKE' . strtoupper(bin2hex(random_bytes(5)));
	$extOrderId = (string) ($body['extOrderId'] ?? '');
	return $answer(302, [
		'status' => ['statusCode' => 'SUCCESS'],
		'redirectUri' => $origin . '/pay?orderId=' . $orderId . '&extOrderId=' . rawurlencode($extOrderId),
		'orderId' => $orderId,
		'extOrderId' => $extOrderId,
	]);
}

if ($method === 'POST' && $path === '/api/v1/transaction/register') {
	return $answer(200, ['data' => ['token' => 'FAKE-' . bin2hex(random_bytes(8))], 'responseCode' => 0]);
}

if ($method === 'PUT' && $path === '/api/v1/transaction/verify') {
	return $answer(200, ['data' => ['status' => 'success'], 'responseCode' => 0]);
}

return $answer(404, new stdClass());
