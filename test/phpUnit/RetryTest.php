<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\AmazonIncentives;
use gullevek\AmazonIncentives\Client\ClientInterface;
use gullevek\AmazonIncentives\Debug\AmazonDebug;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use test\phpUnit\Support\FakeClient;
use test\phpUnit\Support\SequenceClient;

/**
 * Retries with setRetry(): only status RESEND, same creation request id, wait with backoff
 */
#[CoversClass(AmazonIncentives::class)]
#[TestDox("\gullevek\AmazonIncentives retry on RESEND errors")]
final class RetryTest extends TestCase
{
	/** @var array<int,float> recorded waits */
	private $waits = [];

	protected function setUp(): void
	{
		$_ENV = [];
		$this->waits = [];
	}

	protected function tearDown(): void
	{
		$_ENV = [];
		AmazonDebug::setDebug(false);
	}

	/**
	 * records the waits instead of sleeping
	 *
	 * @return callable(float): void
	 */
	private function sleep(): callable
	{
		return function (float $seconds): void {
			$this->waits[] = $seconds;
		};
	}

	/**
	 * @param  ClientInterface $client
	 * @param  string          $endpoint
	 * @return AmazonIncentives
	 */
	private static function agcod(
		ClientInterface $client,
		string $endpoint = 'https://agcod-v2-fe-gamma.amazon.com'
	): AmazonIncentives {
		return AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', $endpoint, 'JPY')->setClient($client);
	}

	/**
	 * @param  callable $call
	 * @return array<mixed> decoded error, fails if no AmazonErrors was thrown
	 */
	private function error(callable $call): array
	{
		try {
			$call();
		} catch (AmazonErrors $e) {
			return AmazonErrors::decodeExceptionMessage($e->getMessage());
		}
		$this->fail('Expected AmazonErrors exception');
	}

	/**
	 * @param  string $code
	 * @return array{status:string,code:string,type:string}
	 */
	private static function resend(string $code = 'T002'): array
	{
		return ['status' => 'RESEND', 'code' => $code, 'type' => 'Timeout'];
	}

	#[Test]
	#[TestDox('Without setRetry a RESEND error is thrown at once')]
	public function testOffByDefault(): void
	{
		$fake = new FakeClient();
		$error = $this->error(fn() => self::agcod($fake)->buyGiftCard(500.0, 'T0001'));
		$this->assertSame(['RESEND', 'T001'], [$error['status'], $error['code']]);
		$this->assertCount(1, $fake->requests);
	}

	#[Test]
	#[TestDox('RESEND error on every attempt: all attempts, waits with backoff, last error thrown')]
	public function testAllAttemptsFail(): void
	{
		$fake = new FakeClient();
		$agcod = self::agcod($fake)->setRetry(3, 10.0, 2.0, $this->sleep());
		$error = $this->error(fn() => $agcod->buyGiftCard(500.0, 'T0001'));
		$this->assertSame(['RESEND', 'T001'], [$error['status'], $error['code']]);
		$this->assertCount(3, $fake->requests);
		$this->assertSame([10.0, 20.0], $this->waits);
	}

	#[Test]
	#[TestDox('Backoff 1 waits the same time before each retry')]
	public function testConstantWait(): void
	{
		$fake = new FakeClient();
		$agcod = self::agcod($fake)->setRetry(4, 5.0, 1.0, $this->sleep());
		$this->error(fn() => $agcod->buyGiftCard(500.0, 'T0001'));
		$this->assertCount(4, $fake->requests);
		$this->assertSame([5.0, 5.0, 5.0], $this->waits);
	}

	#[Test]
	#[TestDox('Default wait is 10 seconds, then backoff 2')]
	public function testDefaultWait(): void
	{
		$fake = new FakeClient();
		$agcod = self::agcod($fake)->setRetry(4, sleep: $this->sleep());
		$this->error(fn() => $agcod->buyGiftCard(500.0, 'T0001'));
		$this->assertSame([10.0, 20.0, 40.0], $this->waits);
	}

	#[Test]
	#[TestDox('Buy gift card: retries after timeouts with the same generated creation request id')]
	public function testBuyRetrySameCreationRequestId(): void
	{
		$client = new SequenceClient([self::resend('T002'), self::resend('T002')]);
		$response = self::agcod($client)->setRetry(3, 10.0, 2.0, $this->sleep())->buyGiftCard(500.0);
		$this->assertSame('SUCCESS', $response->getStatus());
		$this->assertCount(3, $client->requests);
		$this->assertSame([10.0, 20.0], $this->waits);
		$ids = array_map(
			fn(array $request) => (json_decode($request['body'], true) ?: [])['creationRequestId'] ?? null,
			$client->requests
		);
		$this->assertMatchesRegularExpression('/^Partner_[0-9a-f]{13}$/', (string)$ids[0]);
		$this->assertSame([$ids[0], $ids[0], $ids[0]], $ids, 'same creation request id for all attempts');
		$this->assertSame($ids[0], $response->getCreationRequestId());
	}

	#[Test]
	#[TestDox('Buy gift card: a given creation request id is used for all attempts')]
	public function testBuyRetryGivenCreationRequestId(): void
	{
		$client = new SequenceClient([self::resend('F400')]);
		$response = self::agcod($client)->setRetry(2, 10.0, 2.0, $this->sleep())->buyGiftCard(500.0, 'Partner_given');
		$this->assertSame('Partner_given', $response->getCreationRequestId());
		foreach ($client->requests as $request) {
			$this->assertSame('Partner_given', (json_decode($request['body'], true) ?: [])['creationRequestId'] ?? null);
		}
		$this->assertCount(2, $client->requests);
	}

	#[Test]
	#[TestDox('Cancel gift card and get available funds are retried too')]
	public function testCancelAndFundsRetry(): void
	{
		$client = new SequenceClient([self::resend('T001')]);
		$cancel = self::agcod($client)->setRetry(2, 3.0, 2.0, $this->sleep())->cancelGiftCard('Partner_1', '123');
		$this->assertSame(['SUCCESS', 'Partner_1'], [$cancel->getStatus(), $cancel->getCreationRequestId()]);
		$this->assertCount(2, $client->requests);

		$client = new SequenceClient([self::resend('T001')]);
		$funds = self::agcod($client)->setRetry(2, 3.0, 2.0, $this->sleep())->getAvailableFunds();
		$this->assertSame('SUCCESS', $funds->getStatus());
		$this->assertCount(2, $client->requests);
		$this->assertSame([3.0, 3.0], $this->waits);
	}

	#[Test]
	#[TestDox('F400 from the mock server is retried')]
	public function testF400Retried(): void
	{
		$fake = new FakeClient();
		$error = $this->error(fn() => self::agcod($fake)->setRetry(2, 1.0, 2.0, $this->sleep())->buyGiftCard(500.0, 'F4000'));
		$this->assertSame(['RESEND', 'F400'], [$error['status'], $error['code']]);
		$this->assertCount(2, $fake->requests);
	}

	#[Test]
	#[TestDox('FAILURE errors are not retried')]
	public function testFailureNotRetried(): void
	{
		$fake = new FakeClient();
		$error = $this->error(fn() => self::agcod($fake)->setRetry(3, 1.0, 2.0, $this->sleep())->buyGiftCard(500.0, 'F3003'));
		$this->assertSame(['FAILURE', 'F300'], [$error['status'], $error['code']]);
		$this->assertCount(1, $fake->requests);
		$this->assertSame([], $this->waits);
	}

	#[Test]
	#[TestDox('Configuration errors (C003) are not retried, nothing is sent')]
	public function testConfigErrorNotRetried(): void
	{
		$fake = new FakeClient();
		$agcod = self::agcod($fake, 'https://agcod-v2-eu-gamma.amazon.com')->setRetry(3, 1.0, 2.0, $this->sleep());
		$error = $this->error(fn() => $agcod->buyGiftCard(500.0));
		$this->assertSame(['FAILURE', 'C003'], [$error['status'], $error['code']]);
		$this->assertCount(0, $fake->requests);
		$this->assertSame([], $this->waits);
	}

	#[Test]
	#[TestDox('Without own sleep function the default really waits')]
	public function testDefaultSleepFunction(): void
	{
		$fake = new FakeClient();
		$agcod = self::agcod($fake)->setRetry(2, 0.2);
		$start = microtime(true);
		$this->error(fn() => $agcod->buyGiftCard(500.0, 'T0001'));
		$this->assertGreaterThanOrEqual(0.19, microtime(true) - $start, 'waited about 0.2 seconds');
		$this->assertCount(2, $fake->requests);
	}

	#[Test]
	#[TestDox('setRetry(1) turns retries off again')]
	public function testRetryOff(): void
	{
		$fake = new FakeClient();
		$agcod = self::agcod($fake)->setRetry(3, 1.0, 2.0, $this->sleep());
		$this->assertSame($agcod, $agcod->setRetry(1));
		$this->error(fn() => $agcod->buyGiftCard(500.0, 'T0001'));
		$this->assertCount(1, $fake->requests);
	}

	#[Test]
	#[TestDox('Retries are written to the debug log')]
	public function testRetryDebugLog(): void
	{
		$client = new SequenceClient([self::resend('T002')]);
		AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'https://agcod-v2-fe-gamma.amazon.com', 'JPY', true)
			->setClient($client)
			->setRetry(2, 10.0, 2.0, $this->sleep())
			->getAvailableFunds();
		$retries = array_values(array_filter(array_column(AmazonDebug::getLog((string)AmazonDebug::getId()), 'retry')));
		$this->assertSame([['attempt' => 1, 'code' => 'T002', 'wait' => 10.0]], $retries);
	}

	/**
	 * @return array<string,array{0:int,1:float,2:float,3:string}>
	 */
	public static function invalidProvider(): array
	{
		return [
			'no attempts' => [0, 10.0, 2.0, 'Retry attempts must be at least 1'],
			'negative wait' => [2, -0.1, 2.0, 'Retry wait must not be negative'],
			'backoff below 1' => [2, 10.0, 0.9, 'Retry backoff must be at least 1'],
		];
	}

	#[Test]
	#[TestDox('Invalid retry settings throw [$_dataName]')]
	#[DataProvider('invalidProvider')]
	public function testInvalidSettings(int $attempts, float $wait, float $backoff, string $message): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		self::agcod(new FakeClient())->setRetry($attempts, $wait, $backoff);
	}

	#[Test]
	#[TestDox('Lowest valid retry settings are accepted (1 attempt, wait 0, backoff 1)')]
	public function testLowestValidSettings(): void
	{
		$agcod = self::agcod(new FakeClient());
		$this->assertSame($agcod, $agcod->setRetry(1, 0.0, 1.0));
	}
}

// __END__
