<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\AmazonIncentives;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use gullevek\dotEnv\DotEnv;
use gullevek\dotEnv\Levels\DotEnvLevel;

/**
 * Live tests against the AWS AGCOD sandbox (gamma endpoints).
 * Needs test/.env with sandbox credentials, skipped if it cannot be read.
 * Slow (waits between calls to avoid throttling), run with:
 *   composer test-sandbox
 */
#[Group('sandbox')]
#[CoversClass(AmazonIncentives::class)]
#[TestDox("\gullevek\AmazonIncentives live AWS sandbox tests")]
final class AmazonIncentivesSandboxTest extends TestCase
{
	/** @var int wait time in seconds between AWS sandbox error code calls */
	private const MOCK_WAIT = 1;

	protected function setUp(): void
	{
		$_ENV = [];
		$status = DotEnv::readEnvFile(__DIR__ . DIRECTORY_SEPARATOR . '..');
		if ($status != DotEnvLevel::SUCCESS) {
			$this->markTestSkipped('Cannot read test/.env needed for AWS sandbox tests: ' . $status->name);
		}
	}

	protected function tearDown(): void
	{
		$_ENV = [];
	}

	/**
	 * Run a sandbox call, skip the test if AWS throttles (T001)
	 *
	 * @template T
	 * @param  callable():T $call
	 * @return T
	 */
	private function call(callable $call)
	{
		try {
			return $call();
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			if ($error['code'] === 'T001') {
				$this->markTestSkipped('Skipped because of AWS throttling (T001)');
			}
			throw $e;
		}
	}

	#[Test]
	#[TestDox('Get available funds')]
	public function testGetAvailableFunds(): void
	{
		$funds = $this->call(fn() => AmazonIncentives::make()->getAvailableFunds());
		$this->assertSame('SUCCESS', $funds->getStatus());
		$this->assertSame($_ENV['AWS_GIFT_CARD_CURRENCY'] ?? '', $funds->getCurrency());
		// 20220610T085450Z
		$this->assertMatchesRegularExpression('/^\d{8}T\d{6}Z$/', $funds->getTimestamp());
	}

	#[Test]
	#[TestDox('Buy gift card')]
	public function testBuyGiftCard(): void
	{
		$agcod = AmazonIncentives::make();
		$response = $this->call(fn() => $agcod->buyGiftCard(500.0));
		$this->assertSame('SUCCESS', $response->getStatus());
		// creation request id must start with partner id
		$this->assertStringStartsWith($agcod->checkMe()['CONFIG']->getPartner(), $response->getCreationRequestId());
		$this->assertNotSame('', $response->getId());
		$this->assertNotSame('', $response->getClaimCode());
		$this->assertSame('Fulfilled', $response->getCardStatus());
		$this->assertSame(500.0, $response->getValue());
		$this->assertSame($agcod->checkMe()['CONFIG']->getCurrency(), $response->getCurrency());
		// only for requests outside US/Australia cards
		// expiration date: Thu Jun 10 14:59:59 UTC 2032
		$this->assertMatchesRegularExpression(
			'/^[A-Z][a-z]{2} [A-Z][a-z]{2} \d{1,2} \d{1,2}:\d{1,2}:\d{1,2} [A-Z]{3} \d{4}$/',
			$response->getExpirationDate()
		);
	}

	#[Test]
	#[TestDox('Buy gift card again with same creation request id returns the same card')]
	public function testBuySameCreationRequestId(): void
	{
		$agcod = AmazonIncentives::make();
		$first = $this->call(fn() => $agcod->buyGiftCard(500.0));
		$second = $this->call(fn() => $agcod->buyGiftCard(500.0, $first->getCreationRequestId()));
		$this->assertSame(
			[
				$first->getStatus(), $first->getCardStatus(), $first->getValue(), $first->getCurrency(),
				$first->getCreationRequestId(), $first->getId(), $first->getClaimCode(), $first->getExpirationDate(),
			],
			[
				$second->getStatus(), $second->getCardStatus(), $second->getValue(), $second->getCurrency(),
				$second->getCreationRequestId(), $second->getId(), $second->getClaimCode(), $second->getExpirationDate(),
			]
		);
	}

	#[Test]
	#[TestDox('Cancel gift card, buying again with the same id returns it as refunded')]
	public function testCancelGiftCard(): void
	{
		$agcod = AmazonIncentives::make();
		$purchase = $this->call(fn() => $agcod->buyGiftCard(500.0));
		$cancel = $this->call(fn() => $agcod->cancelGiftCard($purchase->getCreationRequestId(), $purchase->getId()));
		$this->assertSame('SUCCESS', $cancel->getStatus());
		$this->assertSame($purchase->getCreationRequestId(), $cancel->getCreationRequestId());
		$this->assertSame($purchase->getId(), $cancel->getId());
		// buy again with same creation request id returns the canceled card
		$again = $this->call(fn() => $agcod->buyGiftCard(500.0, $purchase->getCreationRequestId()));
		$this->assertSame('RefundedToPurchaser', $again->getCardStatus());
	}

	/**
	 * AWS sandbox error codes: the sandbox returns these results for the
	 * given creation request ids
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function sandboxCodeProvider(): array
	{
		// creation request id, expected code, expected status
		return [
			'successMock' => ['F0000', '', 'SUCCESS'],
			'SimpleAmountIsNull' => ['F1000', 'F100', 'FAILURE'],
			'InvalidAmountInput' => ['F2003', 'F200', 'FAILURE'],
			'InvalidAmountValue' => ['F2004', 'F200', 'FAILURE'],
			'InvalidCurrencyCodeInput' => ['F2005', 'F200', 'FAILURE'],
			'CardActivatedWithDifferentRequestId' => ['F2010', 'F200', 'FAILURE'],
			'MaxAmountExceeded' => ['F2015', 'F200', 'FAILURE'],
			'CurrencyCodeMismatch' => ['F2016', 'F200', 'FAILURE'],
			'FractionalAmountNotAllowed' => ['F2017', 'F200', 'FAILURE'],
			'CancelRequestArrivedAfterTimeLimit' => ['F2047', 'F200', 'FAILURE'],
			'InsufficientFunds' => ['F3003', 'F300', 'FAILURE'],
			'AccountHasProblems' => ['F3005', 'F300', 'FAILURE'],
			'CustomerSurpassedDailyVelocityLimit' => ['F3010', 'F300', 'FAILURE'],
			'SystemTemporarilyUnavailable' => ['F4000', 'F400', 'RESEND'],
			'UnknownError' => ['F5000', 'F500', 'FAILURE'],
		];
	}

	#[Test]
	#[TestDox('Sandbox code $creation_request_id returns $expected_status $expected_code [$_dataName]')]
	#[DataProvider('sandboxCodeProvider')]
	public function testSandboxCodes(string $creation_request_id, string $expected_code, string $expected_status): void
	{
		$value = (float)($_ENV['AWS_MOCK_VALUE'] ?? 500);
		try {
			$response = $this->call(fn() => AmazonIncentives::make()->buyGiftCard($value, $creation_request_id));
			$this->assertSame(['', $expected_status], [$expected_code, $response->getStatus()]);
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame([$expected_code, $expected_status], [$error['code'], $error['status']]);
		} finally {
			// do not flood the sandbox
			sleep(self::MOCK_WAIT);
		}
	}
}

// __END__
