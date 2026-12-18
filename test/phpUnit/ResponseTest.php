<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\Debug\AmazonDebug;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use gullevek\AmazonIncentives\Response\CancelResponse;
use gullevek\AmazonIncentives\Response\CreateBalanceResponse;
use gullevek\AmazonIncentives\Response\CreateResponse;
use gullevek\AmazonIncentives\Response\ResponseValue;

/**
 * Response parsing with real AGCOD sandbox payloads (see test/agcod_http_return_samples.md)
 * and malformed payloads that must fail loudly
 */
#[CoversClass(CreateResponse::class)]
#[CoversClass(CreateBalanceResponse::class)]
#[CoversClass(CancelResponse::class)]
#[CoversClass(ResponseValue::class)]
#[TestDox("\gullevek\AmazonIncentives\Response classes")]
final class ResponseTest extends TestCase
{
	/**
	 * @return array<mixed>
	 */
	private static function createPayload(): array
	{
		return [
			'cardInfo' => [
				'cardNumber' => null,
				'cardStatus' => 'Fulfilled',
				'expirationDate' => null,
				'value' => ['amount' => 1000, 'currencyCode' => 'JPY'],
			],
			'creationRequestId' => 'EG3bd_69e5d92c383d6',
			'gcClaimCode' => 'BLRV-PBL6RH-73C5',
			'gcExpirationDate' => 'Sun Apr 20 14:59:59 UTC 2036',
			'gcId' => '5504133202533274',
			'status' => 'SUCCESS',
		];
	}

	/**
	 * @return array<mixed>
	 */
	private static function balancePayload(): array
	{
		return [
			'availableFunds' => ['amount' => 0, 'currencyCode' => 'JPY'],
			'status' => 'SUCCESS',
			'timestamp' => '20260417T040650Z',
		];
	}

	/**
	 * @return array<mixed>
	 */
	private static function cancelPayload(): array
	{
		return [
			'creationRequestId' => 'EG3bd_69e5d92c383d6',
			'gcId' => '5504133202533274',
			'status' => 'SUCCESS',
		];
	}

	protected function tearDown(): void
	{
		AmazonDebug::setDebug(false);
	}

	#[Test]
	#[TestDox('CreateResponse with valid payload')]
	public function testCreateResponse(): void
	{
		$payload = self::createPayload();
		$response = new CreateResponse($payload);
		$this->assertSame('5504133202533274', $response->getId());
		$this->assertSame('EG3bd_69e5d92c383d6', $response->getCreationRequestId());
		$this->assertSame('BLRV-PBL6RH-73C5', $response->getClaimCode());
		$this->assertSame(1000.0, $response->getValue());
		$this->assertSame('JPY', $response->getCurrency());
		$this->assertSame('Sun Apr 20 14:59:59 UTC 2036', $response->getExpirationDate());
		$this->assertSame('Fulfilled', $response->getCardStatus());
		$this->assertSame('SUCCESS', $response->getStatus());
		$this->assertSame(json_encode($payload), $response->getRawJson());
	}

	#[Test]
	#[TestDox('CreateResponse expiration date null (sandbox F0000) or missing returns empty string')]
	public function testCreateResponseOptionalExpiration(): void
	{
		$payload = self::createPayload();
		$payload['gcExpirationDate'] = null;
		$this->assertSame('', (new CreateResponse($payload))->getExpirationDate());
		unset($payload['gcExpirationDate']);
		$this->assertSame('', (new CreateResponse($payload))->getExpirationDate());
	}

	#[Test]
	#[TestDox('CreateBalanceResponse with valid payload')]
	public function testCreateBalanceResponse(): void
	{
		$payload = self::balancePayload();
		$response = new CreateBalanceResponse($payload);
		$this->assertSame(0.0, $response->getAmount());
		$this->assertSame('JPY', $response->getCurrency());
		$this->assertSame('SUCCESS', $response->getStatus());
		$this->assertSame('20260417T040650Z', $response->getTimestamp());
		$this->assertSame(json_encode($payload), $response->getRawJson());
	}

	#[Test]
	#[TestDox('CancelResponse with valid payload')]
	public function testCancelResponse(): void
	{
		$payload = self::cancelPayload();
		$response = new CancelResponse($payload);
		$this->assertSame('5504133202533274', $response->getId());
		$this->assertSame('EG3bd_69e5d92c383d6', $response->getCreationRequestId());
		$this->assertSame('SUCCESS', $response->getStatus());
		$this->assertSame(json_encode($payload), $response->getRawJson());
	}

	#[Test]
	#[TestDox('All valid status values are accepted in every response')]
	public function testAllStatusValues(): void
	{
		foreach (ResponseValue::STATUS_VALUES as $status) {
			$this->assertSame($status, (new CreateResponse(['status' => $status] + self::createPayload()))->getStatus());
			$this->assertSame(
				$status,
				(new CreateBalanceResponse(['status' => $status] + self::balancePayload()))->getStatus()
			);
			$this->assertSame($status, (new CancelResponse(['status' => $status] + self::cancelPayload()))->getStatus());
		}
	}

	#[Test]
	#[TestDox('getLog returns the current debug log')]
	public function testGetLog(): void
	{
		AmazonDebug::setDebug(true, 'response-test');
		AmazonDebug::writeLog(['test' => 'entry']);
		$expected = AmazonDebug::getLog('response-test');
		$this->assertNotEmpty($expected);
		$this->assertSame($expected, (new CreateResponse(self::createPayload()))->getLog());
		$this->assertSame($expected, (new CreateBalanceResponse(self::balancePayload()))->getLog());
		$this->assertSame($expected, (new CancelResponse(self::cancelPayload()))->getLog());
	}

	/**
	 * Remove or replace a value in a payload by dot path
	 *
	 * @param  array<mixed> $payload
	 * @param  string       $path    dot path, eg cardInfo.value.amount
	 * @param  mixed        $value   value to set, if null with $unset true the key is removed
	 * @param  bool         $unset
	 * @return array<mixed>
	 */
	private static function change(array $payload, string $path, $value, bool $unset = false): array
	{
		$keys = explode('.', $path);
		$last = array_pop($keys);
		$ref = &$payload;
		foreach ($keys as $key) {
			$ref = &$ref[$key];
		}
		if ($unset) {
			unset($ref[$last]);
		} else {
			$ref[$last] = $value;
		}
		return $payload;
	}

	/**
	 * @return array<string,array{0:string,1:array<mixed>,2:string}>
	 */
	public static function malformedProvider(): array
	{
		$create = self::createPayload();
		$balance = self::balancePayload();
		$cancel = self::cancelPayload();
		// class, payload, expected message
		return [
			'create empty' => [CreateResponse::class, [], "'cardInfo' is missing"],
			'create cardInfo null' => [
				CreateResponse::class, self::change($create, 'cardInfo', null), "'cardInfo' must be object, got NULL"
			],
			'create value missing' => [
				CreateResponse::class, self::change($create, 'cardInfo.value', null, true), "'cardInfo.value' is missing"
			],
			'create gcId missing' => [CreateResponse::class, self::change($create, 'gcId', null, true), "'gcId' is missing"],
			'create gcId int' => [CreateResponse::class, self::change($create, 'gcId', 123), "'gcId' must be string, got integer"],
			'create creationRequestId missing' => [
				CreateResponse::class, self::change($create, 'creationRequestId', null, true), "'creationRequestId' is missing"
			],
			'create gcClaimCode null' => [
				CreateResponse::class, self::change($create, 'gcClaimCode', null), "'gcClaimCode' must be string, got NULL"
			],
			'create amount string' => [
				CreateResponse::class, self::change($create, 'cardInfo.value.amount', 'abc'),
				"'cardInfo.value.amount' must be number, got string"
			],
			'create currencyCode missing' => [
				CreateResponse::class, self::change($create, 'cardInfo.value.currencyCode', null, true),
				"'cardInfo.value.currencyCode' is missing"
			],
			'create gcExpirationDate int' => [
				CreateResponse::class, self::change($create, 'gcExpirationDate', 1),
				"'gcExpirationDate' must be string or null, got integer"
			],
			'create cardStatus missing' => [
				CreateResponse::class, self::change($create, 'cardInfo.cardStatus', null, true), "'cardInfo.cardStatus' is missing"
			],
			'create status missing' => [CreateResponse::class, self::change($create, 'status', null, true), "'status' is missing"],
			'create status unknown' => [
				CreateResponse::class, self::change($create, 'status', 'PENDING'),
				"'status' must be one of SUCCESS, FAILURE, RESEND, got 'PENDING'"
			],
			'balance empty' => [CreateBalanceResponse::class, [], "'availableFunds' is missing"],
			'balance availableFunds string' => [
				CreateBalanceResponse::class, self::change($balance, 'availableFunds', 'x'),
				"'availableFunds' must be object, got string"
			],
			'balance amount numeric string' => [
				CreateBalanceResponse::class, self::change($balance, 'availableFunds.amount', '10'),
				"'availableFunds.amount' must be number, got string"
			],
			'balance currencyCode missing' => [
				CreateBalanceResponse::class, self::change($balance, 'availableFunds.currencyCode', null, true),
				"'availableFunds.currencyCode' is missing"
			],
			'balance status missing' => [
				CreateBalanceResponse::class, self::change($balance, 'status', null, true), "'status' is missing"
			],
			'balance status lower case' => [
				CreateBalanceResponse::class, self::change($balance, 'status', 'success'),
				"'status' must be one of SUCCESS, FAILURE, RESEND, got 'success'"
			],
			'balance timestamp missing' => [
				CreateBalanceResponse::class, self::change($balance, 'timestamp', null, true), "'timestamp' is missing"
			],
			'cancel empty' => [CancelResponse::class, [], "'gcId' is missing"],
			'cancel creationRequestId missing' => [
				CancelResponse::class, self::change($cancel, 'creationRequestId', null, true), "'creationRequestId' is missing"
			],
			'cancel status int' => [
				CancelResponse::class, self::change($cancel, 'status', 1), "'status' must be string, got integer"
			],
			'cancel status empty' => [
				CancelResponse::class, self::change($cancel, 'status', ''),
				"'status' must be one of SUCCESS, FAILURE, RESEND, got ''"
			],
		];
	}

	/**
	 * @param class-string $class
	 * @param array<mixed> $payload
	 * @param string       $message
	 */
	#[Test]
	#[TestDox('Malformed payload fails loudly [$_dataName]')]
	#[DataProvider('malformedProvider')]
	public function testMalformedPayload(string $class, array $payload, string $message): void
	{
		try {
			new $class($payload);
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(0, $e->getCode(), 'exception code');
			$this->assertSame(
				['FAILURE', 'E001', 'InvalidResponse', 'Invalid response: ' . $message],
				[$error['status'], $error['code'], $error['type'], $error['message']]
			);
		}
	}
}

// __END__
