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
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use test\mockServer\AgcodMockServer;
use test\phpUnit\Support\FakeClient;
use test\phpUnit\Support\SilentServer;

/**
 * Full flow tests against the local AGCOD mock, in process (no network).
 * Everything except the curl transport is real: payload, SigV4 signing,
 * response parsing and Amazon error handling.
 */
#[CoversClass(AmazonIncentives::class)]
#[CoversClass(AWS::class)]
#[CoversClass(Client::class)]
#[TestDox("\gullevek\AmazonIncentives flow tests with in process AGCOD mock")]
final class AgcodFakeClientTest extends TestCase
{
	/** @var string */
	private const ENDPOINT = 'https://agcod-v2-fe-gamma.amazon.com';

	protected function setUp(): void
	{
		$_ENV = [];
	}

	/**
	 * @param  FakeClient  $fake
	 * @param  string      $secret
	 * @param  string      $endpoint
	 * @return AmazonIncentives
	 */
	private function agcod(
		FakeClient $fake,
		string $secret = 'mock-secret',
		string $endpoint = self::ENDPOINT
	): AmazonIncentives {
		return AmazonIncentives::make('mock-key', $secret, 'Partner', $endpoint, 'JPY', false)
			->setClient($fake);
	}

	#[Test]
	#[TestDox('Get available funds')]
	public function testGetAvailableFunds(): void
	{
		$fake = new FakeClient(new AgcodMockServer('mock-key', 'mock-secret', 'JPY', 1234.0));
		$funds = $this->agcod($fake)->getAvailableFunds();
		$this->assertSame('SUCCESS', $funds->getStatus());
		$this->assertSame(1234.0, $funds->getAmount());
		$this->assertSame('JPY', $funds->getCurrency());
		// request was signed for the right region and target
		$request = $fake->requests[0];
		$this->assertSame(self::ENDPOINT . '/GetAvailableFunds', $request['url']);
		$this->assertStringContainsString('/us-west-2/AGCODService/aws4_request', $request['headers']['authorization']);
		$this->assertSame('com.amazonaws.agcod.AGCODService.GetAvailableFunds', $request['headers']['x-amz-target']);
	}

	#[Test]
	#[TestDox('Buy, buy again with same id (idempotent) and cancel gift card')]
	public function testBuyAndCancel(): void
	{
		$fake = new FakeClient();
		$agcod = $this->agcod($fake);
		$card = $agcod->buyGiftCard(500.0);
		$this->assertSame('SUCCESS', $card->getStatus());
		$this->assertSame(500.0, $card->getValue());
		$this->assertSame('JPY', $card->getCurrency());
		$this->assertMatchesRegularExpression('/^Partner_/', $card->getCreationRequestId());
		$this->assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{6}-[0-9A-F]{4}$/', $card->getClaimCode());

		$same = $agcod->buyGiftCard(500.0, $card->getCreationRequestId());
		$this->assertSame($card->getId(), $same->getId());
		$this->assertSame($card->getClaimCode(), $same->getClaimCode());

		$cancel = $agcod->cancelGiftCard($card->getCreationRequestId(), $card->getId());
		$this->assertSame('SUCCESS', $cancel->getStatus());
		$this->assertSame($card->getId(), $cancel->getId());
		$this->assertCount(3, $fake->requests);
	}

	/**
	 * @return array<string,array{0:string,1:string,2:string,3:string}>
	 */
	public static function errorProvider(): array
	{
		// creation request id, expected status, code, type
		return [
			'F1000 general' => ['F1000', 'FAILURE', 'F100', 'GeneralError'],
			'F2003 amount input' => ['F2003', 'FAILURE', 'F200', 'InvalidAmountInput'],
			'F2004 amount value' => ['F2004', 'FAILURE', 'F200', 'InvalidAmountValue'],
			'F2005 currency input' => ['F2005', 'FAILURE', 'F200', 'InvalidCurrencyCodeInput'],
			'F2010 other request id' => ['F2010', 'FAILURE', 'F200', 'CardAlreadyActivatedWithDifferentRequestId'],
			'F2015 max amount' => ['F2015', 'FAILURE', 'F200', 'MaxAmountExceeded'],
			'F2016 currency mismatch' => ['F2016', 'FAILURE', 'F200', 'CurrencyCodeMismatch'],
			'F2017 fractional' => ['F2017', 'FAILURE', 'F200', 'FractionalAmountNotAllowed'],
			'F2047 cancel too late' => ['F2047', 'FAILURE', 'F200', 'CancelRequestArrivedAfterTimeLimit'],
			'F3003 insufficient funds' => ['F3003', 'FAILURE', 'F300', 'InsufficientFunds'],
			'F3005 account problem' => ['F3005', 'FAILURE', 'F300', 'GeneralError'],
			'F3010 velocity' => ['F3010', 'FAILURE', 'F300', 'CustomerSurpassedDailyVelocityLimit'],
			'F4000 resend' => ['F4000', 'RESEND', 'F400', 'SystemTemporarilyUnavailable'],
			'F5000 unknown' => ['F5000', 'FAILURE', 'F500', 'GeneralError'],
			'T0001 throttle' => ['T0001', 'RESEND', 'T001', 'RateExceeded'],
			'M0001 malformed success' => ['M0001', 'FAILURE', 'E001', 'InvalidResponse'],
		];
	}

	#[Test]
	#[TestDox('Buy gift card error $creation_request_id gives $status/$code/$type [$_dataName]')]
	#[DataProvider('errorProvider')]
	public function testBuyErrors(string $creation_request_id, string $status, string $code, string $type): void
	{
		try {
			$this->agcod(new FakeClient())->buyGiftCard(500.0, $creation_request_id);
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(
				['status' => $status, 'code' => $code, 'type' => $type],
				['status' => $error['status'], 'code' => $error['code'], 'type' => $error['type']]
			);
		}
	}

	#[Test]
	#[TestDox('F0000 sandbox success sample')]
	public function testBuySandboxSuccess(): void
	{
		$card = $this->agcod(new FakeClient())->buyGiftCard(500.0, 'F0000');
		$this->assertSame('SUCCESS', $card->getStatus());
		$this->assertSame('ZYXW-VUTS-RQPO', $card->getClaimCode());
		$this->assertSame('ABC123ZYX987', $card->getId());
		// sandbox F0000 returns gcExpirationDate null
		$this->assertSame('', $card->getExpirationDate());
	}

	#[Test]
	#[TestDox('Wrong secret fails the signature check')]
	public function testInvalidSignature(): void
	{
		$fake = new FakeClient();
		try {
			$this->agcod($fake, 'wrong-secret')->getAvailableFunds();
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame('E999', $error['code']);
			$this->assertStringContainsString('signature', $error['message']);
			$this->assertSame(403, $fake->requests[0]['status']);
		}
	}

	#[Test]
	#[TestDox('Endpoint with port is part of url and signed host header')]
	public function testEndpointWithPortIsSigned(): void
	{
		$fake = new FakeClient();
		$funds = $this->agcod($fake, 'mock-secret', 'https://127.0.0.1:8443')
			->setAllowCustomEndpoint(true)
			->getAvailableFunds();
		$this->assertSame('SUCCESS', $funds->getStatus());
		$this->assertSame('https://127.0.0.1:8443/GetAvailableFunds', $fake->requests[0]['url']);
		$this->assertSame('127.0.0.1:8443', $fake->requests[0]['headers']['host']);
	}

	#[Test]
	#[TestDox('Client can be reset to default curl client')]
	public function testResetClient(): void
	{
		$agcod = $this->agcod(new FakeClient());
		$this->assertInstanceOf(FakeClient::class, $agcod->newAWS()->newClient());
		$agcod->setClient(null);
		$client = $agcod->newAWS()->newClient();
		$this->assertInstanceOf(Client::class, $client);
		$this->assertNotInstanceOf(FakeClient::class, $client);
	}

	#[Test]
	#[TestDox('setTimeout is passed to the curl client, invalid values are rejected')]
	public function testSetTimeout(): void
	{
		$agcod = AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', self::ENDPOINT, 'JPY', false);
		$client = $agcod->newAWS()->newClient();
		$this->assertInstanceOf(Client::class, $client);
		$this->assertSame([30.0, 5.0], [$client->getTimeout(), $client->getConnectTimeout()]);

		$this->assertSame($agcod, $agcod->setTimeout(10.0, 2.0));
		$client = $agcod->newAWS()->newClient();
		$this->assertInstanceOf(Client::class, $client);
		$this->assertSame([10.0, 2.0], [$client->getTimeout(), $client->getConnectTimeout()]);

		$this->expectException(\InvalidArgumentException::class);
		$agcod->setTimeout(0.0);
	}

	#[Test]
	#[TestDox('Timeout end to end: buy gift card against a silent server throws T002 RESEND')]
	public function testTimeoutEndToEnd(): void
	{
		$server = new SilentServer();
		try {
			AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'http://' . $server->getAddress(), 'JPY', false, true)
				->setTimeout(0.2)
				->buyGiftCard(500.0, 'Partner_timeout');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(['RESEND', 'T002', 'Timeout'], [$error['status'], $error['code'], $error['type']]);
		} finally {
			$server->close();
		}
	}
}

// __END__
