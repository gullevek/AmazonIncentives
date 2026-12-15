<?php

/*
 * Local AGCOD (Amazon Gift Codes On Demand) mock.
 *
 * Pure request -> response logic, used by:
 * - test/mock-server/router.php   (php -S HTTP server)
 * - test/phpUnit/Support/FakeClient.php (in process, no network)
 *
 * Behaviour:
 * - POST /GetAvailableFunds, /CreateGiftCard, /CancelGiftCard
 * - x-amz-target must match the operation
 * - optional SigV4 signature check (independent implementation from the library)
 * - creationRequestId F0000..F5000 return the same answers as the AWS gamma
 *   sandbox mock codes (see test/agcod_http_return_samples.md)
 * - creationRequestId T0001 returns a throttle error (HTTP 429, "Rate exceeded")
 * - creationRequestId M0001 returns a malformed HTTP 200 response (cardInfo missing)
 * - any other creationRequestId returns a deterministic gift card, so the same
 *   id always returns the same card (idempotent like the real API)
 */

declare(strict_types=1);

namespace test\mockServer;

final class AgcodMockServer
{
	/** @var string */
	public const SERVICE_NAME = 'AGCODService';
	/** @var string */
	public const TARGET_PREFIX = 'com.amazonaws.agcod.AGCODService.';
	/** @var array<string,array{0:string,1:string,2:string,3:string}> request id => [code, type, message, status], from AWS gamma sandbox */
	private const ERROR_CODES = [
		'F1000' => ['F100', 'GeneralError', 'General Error', 'FAILURE'],
		'F2003' => ['F200', 'InvalidAmountInput', "Amount can't be null", 'FAILURE'],
		'F2004' => ['F200', 'InvalidAmountValue', 'Amount must be larger than 0', 'FAILURE'],
		'F2005' => ['F200', 'InvalidCurrencyCodeInput', "Currency Code can't be null or empty", 'FAILURE'],
		'F2010' => [
			'F200', 'CardAlreadyActivatedWithDifferentRequestId',
			'The card was already activated with a different request id', 'FAILURE'
		],
		'F2015' => ['F200', 'MaxAmountExceeded', 'Max Amount Exceeded', 'FAILURE'],
		'F2016' => ['F200', 'CurrencyCodeMismatch', 'Currency Code Mismatch', 'FAILURE'],
		'F2017' => ['F200', 'FractionalAmountNotAllowed', 'Fractional Amount Not Allowed', 'FAILURE'],
		'F2047' => [
			'F200', 'CancelRequestArrivedAfterTimeLimit',
			'Cancellation cannot be processed as too much time has elapsed since creation', 'FAILURE'
		],
		'F3003' => ['F300', 'InsufficientFunds', 'Insufficient Funds', 'FAILURE'],
		'F3005' => ['F300', 'GeneralError', 'General Error', 'FAILURE'],
		'F3010' => [
			'F300', 'CustomerSurpassedDailyVelocityLimit',
			'Customer has exceeded daily velocity limit', 'FAILURE'
		],
		'F4000' => ['F400', 'SystemTemporarilyUnavailable', 'System Temporarily Unavailable', 'RESEND'],
		'F5000' => ['F500', 'GeneralError', 'General Error', 'FAILURE'],
	];

	/** @var string */
	private $access_key;
	/** @var string */
	private $secret_key;
	/** @var string */
	private $currency;
	/** @var float */
	private $funds;
	/** @var bool */
	private $verify_signature;

	/**
	 * @param string $access_key       Expected access key
	 * @param string $secret_key       Secret key used for signature check
	 * @param string $currency         Currency returned in funds call
	 * @param float  $funds            Available funds returned
	 * @param bool   $verify_signature If true check the SigV4 signature
	 */
	public function __construct(
		string $access_key = 'mock-key',
		string $secret_key = 'mock-secret',
		string $currency = 'JPY',
		float $funds = 10000.0,
		bool $verify_signature = true
	) {
		$this->access_key = $access_key;
		$this->secret_key = $secret_key;
		$this->currency = $currency;
		$this->funds = $funds;
		$this->verify_signature = $verify_signature;
	}

	/**
	 * Build from environment variables (used by router.php)
	 * AGCOD_MOCK_KEY, AGCOD_MOCK_SECRET, AGCOD_MOCK_CURRENCY, AGCOD_MOCK_FUNDS,
	 * AGCOD_MOCK_VERIFY_SIGNATURE (0 to turn off)
	 *
	 * @return AgcodMockServer
	 */
	public static function fromEnv(): AgcodMockServer
	{
		$env = static function (string $key, string $default): string {
			$value = getenv($key);
			return ($value === false || $value === '') ? $default : $value;
		};
		return new self(
			$env('AGCOD_MOCK_KEY', 'mock-key'),
			$env('AGCOD_MOCK_SECRET', 'mock-secret'),
			$env('AGCOD_MOCK_CURRENCY', 'JPY'),
			(float)$env('AGCOD_MOCK_FUNDS', '10000'),
			$env('AGCOD_MOCK_VERIFY_SIGNATURE', '1') !== '0'
		);
	}

	/**
	 * Handle one request
	 *
	 * @param  string               $method  HTTP method
	 * @param  string               $path    Request path, eg /CreateGiftCard
	 * @param  array<string,string> $headers Headers, any case for names
	 * @param  string               $body    Raw request body
	 * @return array{status:int,body:string}
	 */
	public function handle(string $method, string $path, array $headers, string $body): array
	{
		$headers = array_change_key_case($headers, CASE_LOWER);
		$operation = ltrim((string)parse_url($path, PHP_URL_PATH), '/');

		if (strtoupper($method) !== 'POST') {
			return $this->plainError(405, 'Method not allowed');
		}
		if (!in_array($operation, ['GetAvailableFunds', 'CreateGiftCard', 'CancelGiftCard'], true)) {
			return $this->plainError(404, 'Unknown operation: ' . $operation);
		}
		if (($headers['x-amz-target'] ?? '') !== self::TARGET_PREFIX . $operation) {
			return $this->plainError(400, 'x-amz-target does not match operation');
		}
		if ($this->verify_signature) {
			$signature_error = $this->checkSignature($operation, $headers, $body);
			if ($signature_error !== null) {
				return $this->plainError(403, $signature_error);
			}
		}
		$payload = json_decode($body, true);
		if (!is_array($payload) || empty($payload['partnerId'])) {
			return $this->plainError(400, 'Invalid payload, partnerId missing');
		}

		switch ($operation) {
			case 'GetAvailableFunds':
				return $this->json(200, [
					'availableFunds' => ['amount' => $this->funds, 'currencyCode' => $this->currency],
					'status' => 'SUCCESS',
					'timestamp' => gmdate('Ymd\THis\Z'),
				]);
			case 'CreateGiftCard':
				return $this->createGiftCard($payload);
			case 'CancelGiftCard':
			default:
				return $this->cancelGiftCard($payload);
		}
	}

	/**
	 * @param  array<mixed> $payload
	 * @return array{status:int,body:string}
	 */
	private function createGiftCard(array $payload): array
	{
		$request_id = is_string($payload['creationRequestId'] ?? null) ? $payload['creationRequestId'] : '';
		$error = $this->agcodError('CreateGiftCardResponse', $request_id);
		if ($error !== null) {
			return $error;
		}
		$value = is_array($payload['value'] ?? null) ? $payload['value'] : [];
		$amount = (float)($value['amount'] ?? 0);
		$currency = is_string($value['currencyCode'] ?? null) ? $value['currencyCode'] : '';
		// malformed success response, cardInfo missing
		if ($request_id === 'M0001') {
			return $this->json(200, [
				'creationRequestId' => 'M0001',
				'gcClaimCode' => 'ZYXW-VUTS-RQPO',
				'gcId' => 'ABC123ZYX987',
				'status' => 'SUCCESS',
			]);
		}
		// sandbox F0000 sample has fixed data
		if ($request_id === 'F0000') {
			return $this->json(200, [
				'cardInfo' => [
					'cardNumber' => null, 'cardStatus' => 'Fulfilled', 'expirationDate' => null,
					'value' => ['amount' => $amount, 'currencyCode' => $currency],
				],
				'creationRequestId' => 'F0000',
				'gcClaimCode' => 'ZYXW-VUTS-RQPO',
				'gcExpirationDate' => null,
				'gcId' => 'ABC123ZYX987',
				'status' => 'SUCCESS',
			]);
		}
		if ($request_id === '') {
			return $this->plainError(400, 'creationRequestId missing');
		}
		$hash = strtoupper(hash('sha256', $request_id));
		return $this->json(200, [
			'cardInfo' => [
				'cardNumber' => null, 'cardStatus' => 'Fulfilled', 'expirationDate' => null,
				'value' => ['amount' => $amount, 'currencyCode' => $currency],
			],
			'creationRequestId' => $request_id,
			'gcClaimCode' => substr($hash, 0, 4) . '-' . substr($hash, 4, 6) . '-' . substr($hash, 10, 4),
			'gcExpirationDate' => gmdate('D M d H:i:s \U\T\C Y', strtotime('+10 years') ?: time()),
			'gcId' => (string)hexdec(substr($hash, 14, 13)),
			'status' => 'SUCCESS',
		]);
	}

	/**
	 * @param  array<mixed> $payload
	 * @return array{status:int,body:string}
	 */
	private function cancelGiftCard(array $payload): array
	{
		$request_id = is_string($payload['creationRequestId'] ?? null) ? $payload['creationRequestId'] : '';
		$error = $this->agcodError('CancelGiftCardResponse', $request_id);
		if ($error !== null) {
			return $error;
		}
		if ($request_id === '' || empty($payload['gcId'])) {
			return $this->plainError(400, 'creationRequestId or gcId missing');
		}
		return $this->json(200, [
			'creationRequestId' => $request_id,
			'gcId' => $payload['gcId'],
			'status' => 'SUCCESS',
		]);
	}

	/**
	 * Error response for sandbox error codes and throttle code
	 *
	 * @param  string $type       Response type name
	 * @param  string $request_id creationRequestId
	 * @return array{status:int,body:string}|null
	 */
	private function agcodError(string $type, string $request_id): ?array
	{
		if ($request_id === 'T0001') {
			return $this->json(429, ['message' => 'Rate exceeded']);
		}
		if (!isset(self::ERROR_CODES[$request_id])) {
			return null;
		}
		[$code, $error_type, $message, $status] = self::ERROR_CODES[$request_id];
		return $this->json($code === 'F500' ? 500 : 400, [
			'agcodResponse' => [
				'__type' => $type . ':http://internal.amazon.com/coral/com.amazonaws.agcod/',
				'cardInfo' => null, 'creationRequestId' => null, 'gcClaimCode' => null,
				'gcExpirationDate' => null, 'gcId' => null, 'status' => $status,
			],
			'errorCode' => $code,
			'errorType' => $error_type,
			'message' => $message,
		]);
	}

	/**
	 * Independent AWS SigV4 check for the AGCOD signed headers
	 *
	 * @param  string               $operation
	 * @param  array<string,string> $headers lower case header names
	 * @param  string               $body
	 * @return string|null          Error message or null if valid
	 */
	private function checkSignature(string $operation, array $headers, string $body): ?string
	{
		$auth = $headers['authorization'] ?? '';
		if (
			!preg_match(
				'/^AWS4-HMAC-SHA256 Credential=([^\/]+)\/(\d{8})\/([^\/]+)\/([^\/]+)\/aws4_request,'
				. '\s*SignedHeaders=([^,]+),\s*Signature=([0-9a-f]{64})$/',
				$auth,
				$match
			)
		) {
			return 'Missing or invalid Authorization header';
		}
		[, $key, $date, $region, $service, $signed_headers, $signature] = $match;
		if ($key !== $this->access_key) {
			return 'The security token included in the request is invalid';
		}
		if ($service !== self::SERVICE_NAME) {
			return 'Invalid service in credential scope';
		}
		$amz_date = $headers['x-amz-date'] ?? '';
		if (substr($amz_date, 0, 8) !== $date) {
			return 'x-amz-date does not match credential scope date';
		}
		$canonical_headers = '';
		foreach (explode(';', $signed_headers) as $name) {
			if (!isset($headers[$name])) {
				return 'Signed header missing: ' . $name;
			}
			$canonical_headers .= $name . ':' . trim($headers[$name]) . "\n";
		}
		$canonical_request = "POST\n/" . $operation . "\n\n"
			. $canonical_headers . "\n"
			. $signed_headers . "\n"
			. hash('sha256', $body);
		$scope = $date . '/' . $region . '/' . $service . '/aws4_request';
		$string_to_sign = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n"
			. hash('sha256', $canonical_request);
		$k_date = hash_hmac('sha256', $date, 'AWS4' . $this->secret_key, true);
		$k_region = hash_hmac('sha256', $region, $k_date, true);
		$k_service = hash_hmac('sha256', $service, $k_region, true);
		$k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
		if (!hash_equals(hash_hmac('sha256', $string_to_sign, $k_signing), $signature)) {
			return 'The request signature we calculated does not match the signature you provided';
		}
		return null;
	}

	/**
	 * @param  int          $status
	 * @param  array<mixed> $data
	 * @return array{status:int,body:string}
	 */
	private function json(int $status, array $data): array
	{
		return ['status' => $status, 'body' => (string)json_encode($data)];
	}

	/**
	 * AWS style plain error with only a message
	 *
	 * @param  int    $status
	 * @param  string $message
	 * @return array{status:int,body:string}
	 */
	private function plainError(int $status, string $message): array
	{
		return $this->json($status, ['message' => $message]);
	}
}

// __END__
