<?php

/*
 * Router for running the AGCOD mock as a local HTTP server:
 *
 *   php -S 127.0.0.1:8080 test/mock-server/router.php
 *
 * Then point the library to it:
 *
 *   AWS_GIFT_CARD_ENDPOINT=http://127.0.0.1:8080
 *   AWS_GIFT_CARD_ALLOW_INSECURE=1
 *   AWS_GIFT_CARD_KEY=mock-key
 *   AWS_GIFT_CARD_SECRET=mock-secret
 *
 * Optional server env: AGCOD_MOCK_KEY, AGCOD_MOCK_SECRET, AGCOD_MOCK_CURRENCY,
 * AGCOD_MOCK_FUNDS, AGCOD_MOCK_VERIFY_SIGNATURE (0 to turn off)
 */

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgcodMockServer.php';

$headers = function_exists('getallheaders') ? getallheaders() : [];
$response = \test\mockServer\AgcodMockServer::fromEnv()->handle(
	(string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
	(string)($_SERVER['REQUEST_URI'] ?? '/'),
	is_array($headers) ? $headers : [],
	(string)file_get_contents('php://input')
);

http_response_code($response['status']);
header('Content-Type: application/json');
echo $response['body'];

// __END__
