<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\AmazonIncentives;
use gullevek\AmazonIncentives\AWS\AWS;
use gullevek\AmazonIncentives\Client\Client;
use gullevek\AmazonIncentives\Debug\AmazonDebug;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use gullevek\dotEnv\DotEnv;
use gullevek\dotEnv\Levels\DotEnvLevel;
use test\phpUnit\Support\StubClient;

/**
 * AmazonIncentives main class, offline.
 * Live tests against the AWS sandbox are in AmazonIncentivesSandboxTest (group sandbox)
 */
#[CoversClass(AmazonIncentives::class)]
#[CoversClass(AWS::class)]
#[TestDox("\gullevek\AmazonIncentives main class")]
final class AmazonIncentivesTest extends TestCase
{
	/** @var array<string,string> Settings for stubbed requests, nothing is sent */
	private const SETTINGS = [
		'key' => 'mock-key',
		'secret' => 'mock-secret',
		'partner' => 'PartnerId',
		'endpoint' => 'https://agcod-v2-fe-gamma.amazon.com',
		'currency' => 'JPY',
	];

	protected function setUp(): void
	{
		$_ENV = [];
	}

	protected function tearDown(): void
	{
		$_ENV = [];
		AmazonDebug::setDebug(false);
	}

	#[Test]
	#[TestDox('Debug flag from the config switches the debug log on and off')]
	public function testDebugFromConfig(): void
	{
		AmazonIncentives::make('k', 's', 'p', self::SETTINGS['endpoint'], 'JPY', true);
		$this->assertTrue(AmazonDebug::getDebug());
		$this->assertNotNull(AmazonDebug::getId());
		$_ENV = ['AWS_DEBUG' => '1'];
		AmazonDebug::setDebug(false);
		AmazonIncentives::make('k', 's', 'p', self::SETTINGS['endpoint'], 'JPY');
		$this->assertTrue(AmazonDebug::getDebug(), 'debug from _ENV');
		$_ENV = [];
		AmazonIncentives::make('k', 's', 'p', self::SETTINGS['endpoint'], 'JPY', false);
		$this->assertFalse(AmazonDebug::getDebug());
	}

	/**
	 * AmazonIncentives with a stub client that returns the given response
	 *
	 * @param  array<mixed>     $response
	 * @param  StubClient|null  $stub     set to the created stub client
	 * @return AmazonIncentives
	 */
	private function agcod(array $response, ?StubClient &$stub = null): AmazonIncentives
	{
		$stub = new StubClient($response);
		return AmazonIncentives::make(
			self::SETTINGS['key'],
			self::SETTINGS['secret'],
			self::SETTINGS['partner'],
			self::SETTINGS['endpoint'],
			self::SETTINGS['currency']
		)->setClient($stub);
	}

	/**
	 * @return array<mixed>
	 */
	private static function createResponse(string $card_status = 'Fulfilled'): array
	{
		return [
			'cardInfo' => [
				'cardNumber' => null,
				'cardStatus' => $card_status,
				'expirationDate' => null,
				'value' => ['amount' => 1000.0, 'currencyCode' => 'JPY'],
			],
			'creationRequestId' => 'PartnerId_62a309167e7a4',
			'gcClaimCode' => 'LJ49-AKDUV6-UYCP',
			'gcExpirationDate' => 'Thu Jun 10 14:59:59 UTC 2032',
			'gcId' => '5535125272070255',
			'status' => 'SUCCESS',
		];
	}

	#[Test]
	#[TestDox('Curl error from client is thrown as AmazonErrors')]
	public function testCurlException(): void
	{
		$this->expectException(AmazonErrors::class);
		(new Client())->request('invalid', [], '');
	}

	#[Test]
	#[TestDox('Get available funds')]
	public function testGetAvailableFunds(): void
	{
		$response = [
			'availableFunds' => ['amount' => 0.0, 'currencyCode' => 'JPY'],
			'status' => 'SUCCESS',
			'timestamp' => '20220610T085450Z',
		];
		$funds = $this->agcod($response, $stub)->getAvailableFunds();
		$this->assertSame(
			['SUCCESS', 0.0, 'JPY', '20220610T085450Z'],
			[$funds->getStatus(), $funds->getAmount(), $funds->getCurrency(), $funds->getTimestamp()]
		);
		$this->assertCount(1, $stub->requests);
		$this->assertSame(self::SETTINGS['endpoint'] . '/GetAvailableFunds', $stub->requests[0]['url']);
		$this->assertSame('{"partnerId":"PartnerId"}', $stub->requests[0]['params']);
		// sent headers: exact values, date and signature as pattern
		$headers = $stub->requests[0]['headers'];
		$this->assertCount(6, $headers);
		$this->assertSame('Content-Type:application/json', $headers[0]);
		$this->assertSame('Content-Length: ' . strlen((string)$stub->requests[0]['params']), $headers[1]);
		$this->assertMatchesRegularExpression(
			'/^Authorization:AWS4-HMAC-SHA256 Credential=mock-key\/\d{8}\/us-west-2\/AGCODService\/aws4_request,'
				. ' SignedHeaders=accept;host;x-amz-date;x-amz-target, Signature=[0-9a-f]{64}$/',
			$headers[2]
		);
		$this->assertMatchesRegularExpression('/^x-amz-date:\d{8}T\d{6}Z$/', $headers[3]);
		$this->assertSame('x-amz-target:com.amazonaws.agcod.AGCODService.GetAvailableFunds', $headers[4]);
		$this->assertSame('accept:application/json', $headers[5]);
	}

	#[Test]
	#[TestDox('Buy gift card')]
	public function testBuyGiftCard(): void
	{
		$response = $this->agcod(self::createResponse(), $stub)->buyGiftCard(1000.0);
		$this->assertSame(
			[
				'SUCCESS', 'Fulfilled', 1000.0, 'JPY', 'PartnerId_62a309167e7a4', '5535125272070255',
				'LJ49-AKDUV6-UYCP', 'Thu Jun 10 14:59:59 UTC 2032',
			],
			[
				$response->getStatus(), $response->getCardStatus(), $response->getValue(), $response->getCurrency(),
				$response->getCreationRequestId(), $response->getId(), $response->getClaimCode(),
				$response->getExpirationDate(),
			]
		);
		$this->assertSame(self::SETTINGS['endpoint'] . '/CreateGiftCard', $stub->requests[0]['url']);
		// payload: generated creation request id with partner prefix, amount and currency
		$payload = json_decode((string)$stub->requests[0]['params'], true);
		$this->assertIsArray($payload);
		$this->assertMatchesRegularExpression('/^PartnerId_[0-9a-f]{13}$/', $payload['creationRequestId']);
		$this->assertSame(['currencyCode' => 'JPY', 'amount' => 1000], $payload['value']);
	}

	#[Test]
	#[TestDox('Buy gift card with given creation request id sends it')]
	public function testBuyGiftCardWithCreationRequestId(): void
	{
		$this->agcod(self::createResponse(), $stub)->buyGiftCard(1000.0, 'PartnerId_62a309167e7a4');
		$payload = json_decode((string)$stub->requests[0]['params'], true);
		$this->assertIsArray($payload);
		$this->assertSame('PartnerId_62a309167e7a4', $payload['creationRequestId']);
	}

	#[Test]
	#[TestDox('Cancel gift card')]
	public function testCancelGiftCard(): void
	{
		$response = [
			'creationRequestId' => 'PartnerId_62a309167e7a4',
			'gcId' => '5535125272070255',
			'status' => 'SUCCESS',
		];
		$cancel = $this->agcod($response, $stub)->cancelGiftCard('PartnerId_62a309167e7a4', '5535125272070255');
		$this->assertSame(
			['SUCCESS', 'PartnerId_62a309167e7a4', '5535125272070255'],
			[$cancel->getStatus(), $cancel->getCreationRequestId(), $cancel->getId()]
		);
		$this->assertSame(self::SETTINGS['endpoint'] . '/CancelGiftCard', $stub->requests[0]['url']);
		$this->assertSame(
			'{"creationRequestId":"PartnerId_62a309167e7a4","partnerId":"PartnerId","gcId":"5535125272070255"}',
			$stub->requests[0]['params']
		);
	}

	#[Test]
	#[TestDox('Refunded gift card returns card status RefundedToPurchaser')]
	public function testRefundedGiftCard(): void
	{
		$response = $this->agcod(self::createResponse('RefundedToPurchaser'))->buyGiftCard(1000.0);
		$this->assertSame('RefundedToPurchaser', $response->getCardStatus());
	}

	#[Test]
	#[TestDox('Deprecated decodeExceptionMessage still works')]
	public function testDecodeExceptionMessage(): void
	{
		$this->expectUserDeprecationMessage(
			'Method decodeExceptionMessage(string $message) is deprecated, use '
			. '\gullevek\AmazonIncentives\Exceptions\AmazonErrors::decodeExceptionMessage()'
		);
		$error = AmazonErrors::getError(
			error_status: 'ERROR',
			error_code: '999',
			error_type: 'TEST',
			message: 'Test error',
			_error_code: 1,
		);
		AmazonIncentives::decodeExceptionMessage($error->getMessage());
	}

	/**
	 * @return array<string,array{env_folder:?string,parameters:?array<string,mixed>}>
	 */
	public static function checkMeProvider(): array
	{
		$parameters = [
			'key' => 'key',
			'secret' => 'secret',
			'partner' => 'partner id',
			'endpoint' => 'https://endpoint.test.com',
			'currency' => 'currency',
		];
		return [
			'default all empty' => ['env_folder' => null, 'parameters' => null],
			'set parameters' => ['env_folder' => null, 'parameters' => $parameters + ['debug' => true]],
			'load from env' => ['env_folder' => __DIR__ . DIRECTORY_SEPARATOR . '..', 'parameters' => null],
			'load from env, but override parameter' => [
				'env_folder' => __DIR__ . DIRECTORY_SEPARATOR . '..', 'parameters' => $parameters
			],
		];
	}

	/**
	 * checkMe works with or without settings, parameters override _ENV
	 *
	 * @param string|null              $env_folder
	 * @param array<string,mixed>|null $parameters
	 */
	#[Test]
	#[TestDox('checkMe [$_dataName]')]
	#[DataProvider('checkMeProvider')]
	public function testCheckMe(?string $env_folder, ?array $parameters): void
	{
		if ($env_folder !== null) {
			$status = DotEnv::readEnvFile($env_folder);
			if ($status != DotEnvLevel::SUCCESS) {
				$this->markTestSkipped('Cannot read test/.env: ' . $status->name);
			}
		}
		$aws = $parameters !== null ?
			new AmazonIncentives(
				$parameters['key'],
				$parameters['secret'],
				$parameters['partner'],
				$parameters['endpoint'],
				$parameters['currency'],
				$parameters['debug'] ?? null,
			) :
			new AmazonIncentives();
		$check_me = $aws->checkMe();
		$this->assertSame($_ENV, $check_me['ENV']);
		// parameter > _ENV > empty
		$this->assertSame(
			$parameters['partner'] ?? $_ENV['AWS_GIFT_CARD_PARTNER_ID'] ?? '',
			$check_me['CONFIG']->getPartner()
		);
		$this->assertSame($check_me['CONFIG']->getAccessKey(), $check_me['KEY']);
	}
}

// __END__
