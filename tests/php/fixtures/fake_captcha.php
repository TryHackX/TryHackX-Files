<?php

header('Content-Type: application/json');
echo json_encode(($_POST['response'] ?? '') === 'solved'
	? ['success' => true]
	: ['success' => false, 'error-codes' => ['invalid-input-response']]);
return true;
