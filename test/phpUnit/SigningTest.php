<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\AWS\AWS;
use gullevek\AmazonIncentives\Client\Client;
use gullevek\AmazonIncentives\Config\Config;
use gullevek\AmazonIncentives\Debug\AmazonDebug;

/**
 * Client that records the requests and returns a fixed response per operation
 */
final class SigningTestRecordingClient extends Client
{
	/** @var array<int,array{url:string,headers:array<int,string>,body:string}> */
	public $requests = [];

	/**
	 * @param  string              $url
	 * @param  array<int,string>   $headers
	 * @param  array<mixed>|string $params
	 * @return string
	 */
	public function request(string $url, array $headers, $params): string
	{
		$this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => (string)$params];
		$operation = substr($url, (int)strrpos($url, '/') + 1);
		$responses = [
			'GetAvailableFunds' => [
				'availableFunds' => ['amount' => 100, 'currencyCode' => 'JPY'],
				'status' => 'SUCCESS',
				'timestamp' => '20260101T000000Z',
			],
			'CreateGiftCard' => [
				'cardInfo' => [
					'cardNumber' => null, 'cardStatus' => 'Fulfilled', 'expirationDate' => null,
					'value' => ['amount' => 500, 'currencyCode' => 'JPY'],
				],
				'creationRequestId' => 'Partner_1', 'gcClaimCode' => 'AAAA-BBBBBB-CCCC',
				'gcExpirationDate' => 'Thu Jun 10 14:59:59 UTC 2032', 'gcId' => '123', 'status' => 'SUCCESS',
			],
			'CancelGiftCard' => ['creationRequestId' => 'Partner_1', 'gcId' => '123', 'status' => 'SUCCESS'],
		];
		return (string)json_encode($responses[$operation]);
	}
}

/**
 * Request signing: one fixed timestamp per request, no key material in the debug log
 */
#[CoversClass(AWS::class)]
#[TestDox("\gullevek\AmazonIncentives\AWS request signing")]
final class SigningTest extends TestCase
{
	/** @var string */
	private const SECRET = 'test-secret';

	protected function tearDown(): void
	{
		AmazonDebug::setDebug(false);
	}

	/**
	 * AWS with recording client, waits for the next second while the request is built
	 *
	 * @param  SigningTestRecordingClient $client
	 * @return AWS
	 */
	private static function aws(SigningTestRecordingClient $client): AWS
	{
		$config = new Config('test-key', self::SECRET, 'Partner', 'https://agcod-v2-fe-gamma.amazon.com', 'JPY', false);
		return new class ($config, $client) extends AWS {
			/** @var SigningTestRecordingClient */
			private $client;
			/** @var int */
			public $hash_calls = 0;

			public function __construct(Config $config, SigningTestRecordingClient $client)
			{
				parent::__construct($config);
				$this->client = $client;
			}

			public function newClient(): Client
			{
				return $this->client;
			}

			public function buildHash(string $data): string
			{
				$this->hash_calls++;
				// second hash (canonical request, in makeRequest): cross a second boundary between the
				// timestamp in the canonical headers and the one in the string to sign
				if ($this->hash_calls === 2) {
					usleep((int)((1 - fmod(microtime(true), 1)) * 1000000) + 10000);
				}
				return parent::buildHash($data);
			}
		};
	}

	/**
	 * Independent AWS SigV4 calculation for a recorded request, returns the expected signature
	 *
	 * @param  array{url:string,headers:array<int,string>,body:string} $request
	 * @param  string $region
	 * @return array{expected:string,actual:string}
	 */
	private static function signature(array $request, string $region): array
	{
		$headers = [];
		foreach ($request['headers'] as $header) {
			[$name, $value] = array_pad(explode(':', $header, 2), 2, '');
			$headers[strtolower(trim($name))] = trim($value);
		}
		$headers['host'] = (string)parse_url($request['url'], PHP_URL_HOST);
		preg_match('/Signature=([0-9a-f]{64})$/', $headers['authorization'], $match);
		$operation = substr($request['url'], (int)strrpos($request['url'], '/') + 1);
		$amz_date = $headers['x-amz-date'];
		$date = substr($amz_date, 0, 8);
		$canonical_request = "POST\n/" . $operation . "\n\n"
			. 'accept:' . $headers['accept'] . "\n"
			. 'host:' . $headers['host'] . "\n"
			. 'x-amz-date:' . $amz_date . "\n"
			. 'x-amz-target:' . $headers['x-amz-target'] . "\n\n"
			. "accept;host;x-amz-date;x-amz-target\n"
			. hash('sha256', $request['body']);
		$string_to_sign = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $date . '/' . $region . "/AGCODService/aws4_request\n"
			. hash('sha256', $canonical_request);
		$k_date = hash_hmac('sha256', $date, 'AWS4' . self::SECRET, true);
		$k_region = hash_hmac('sha256', $region, $k_date, true);
		$k_service = hash_hmac('sha256', 'AGCODService', $k_region, true);
		$k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
		return [
			'expected' => hash_hmac('sha256', $string_to_sign, $k_signing),
			'actual' => $match[1] ?? '',
		];
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function operationProvider(): array
	{
		return [
			'get available funds' => ['funds'],
			'create gift card' => ['buy'],
			'cancel gift card' => ['cancel'],
		];
	}

	#[Test]
	#[TestDox('One fixed timestamp per request: signature is valid across a second boundary [$_dataName]')]
	#[DataProvider('operationProvider')]
	public function testSignatureTimestampFixedPerRequest(string $operation): void
	{
		$client = new SigningTestRecordingClient();
		$aws = self::aws($client);
		switch ($operation) {
			case 'funds':
				$aws->getBalance();
				break;
			case 'buy':
				$aws->getCode(500.0);
				break;
			default:
				$aws->cancelCode('Partner_1', '123');
		}
		$this->assertSame(2, $aws->hash_calls, 'buildHash override is called');
		$this->assertCount(1, $client->requests);
		$signature = self::signature($client->requests[0], 'us-west-2');
		$this->assertSame($signature['expected'], $signature['actual'], 'signature matches x-amz-date');
	}

	#[Test]
	#[TestDox('Debug log does not contain the secret or derived signing keys')]
	public function testDebugLogHasNoKeyMaterial(): void
	{
		AmazonDebug::setDebug(true, 'signing-test');
		$client = new SigningTestRecordingClient();
		self::aws($client)->getBalance();
		$log = (string)json_encode(AmazonDebug::getLog());
		$this->assertStringContainsString('GetAvailableFunds', $log, 'debug log is written');
		$headers = implode("\n", $client->requests[0]['headers']);
		preg_match('/x-amz-date:(\d{8})/', $headers, $match);
		$k_date = hash_hmac('sha256', $match[1], 'AWS4' . self::SECRET, true);
		$k_region = hash_hmac('sha256', 'us-west-2', $k_date, true);
		$k_service = hash_hmac('sha256', 'AGCODService', $k_region, true);
		$k_signing = hash_hmac('sha256', 'aws4_request', $k_service, true);
		foreach (
			[
				'secret' => self::SECRET,
				'date key' => bin2hex($k_date),
				'region key' => bin2hex($k_region),
				'service key' => bin2hex($k_service),
				'signing key' => bin2hex($k_signing),
			] as $name => $value
		) {
			$this->assertStringNotContainsString($value, $log, 'debug log contains the ' . $name);
		}
	}
	#[Test]
	#[TestDox('Debug log entry of the AWS class has the current time with microseconds')]
	public function testDebugLogConstructTimestamp(): void
	{
		AmazonDebug::setDebug(true, 'timestamp-test');
		new AWS(new Config('test-key', self::SECRET, 'Partner', 'https://agcod-v2-fe-gamma.amazon.com', 'JPY', false));
		$entry = AmazonDebug::getLog('timestamp-test')[0] ?? [];
		$this->assertArrayHasKey(AWS::class . '::__construct', $entry);
		$logged = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $entry[AWS::class . '::__construct']);
		$this->assertInstanceOf(\DateTimeImmutable::class, $logged, 'format Y-m-d H:i:s.u');
		// minutes, not month: within a few seconds of now
		$this->assertLessThan(5, abs($logged->getTimestamp() - time()));
	}
}

// __END__
