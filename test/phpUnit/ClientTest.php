<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\Client\Client;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use test\phpUnit\Support\SilentServer;

/**
 * Client response/error mapping without network and curl transport errors
 * against local addresses only
 */
#[CoversClass(Client::class)]
#[TestDox("\gullevek\AmazonIncentives\Client\Client")]
final class ClientTest extends TestCase
{
	/**
	 * Client with public access to processResponse
	 *
	 * @return Client
	 */
	private function client(): Client
	{
		return new class extends Client {
			public function process(string $result, int $http_code, ?int $err = null): string
			{
				// without $err the default of processResponse is used
				return $err === null ?
					$this->processResponse($result, $http_code) :
					$this->processResponse($result, $http_code, $err);
			}
		};
	}

	/**
	 * @param  string   $result
	 * @param  int      $http_code
	 * @param  int|null $err       curl error number passed on, null for the default
	 * @return array<mixed> decoded error, plus exception_code
	 */
	private function processError(string $result, int $http_code, ?int $err = null): array
	{
		try {
			$this->client()->process($result, $http_code, $err);
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			return AmazonErrors::decodeExceptionMessage($e->getMessage()) + ['exception_code' => $e->getCode()];
		}
	}

	/**
	 * Full message format of curl errors: fixed text with url and the curl message in []
	 *
	 * @param  string $prefix text before the url
	 * @param  string $url
	 * @param  string $suffix text after the url
	 * @return string         regex
	 */
	private static function curlMessage(string $prefix, string $url, string $suffix): string
	{
		return '/^' . preg_quote($prefix . ' (' . $url . ')' . $suffix . ' [', '/') . '[^\]]+\]$/';
	}

	#[Test]
	#[TestDox('HTTP 200 returns the body unchanged')]
	public function testSuccess(): void
	{
		$this->assertSame('{"status":"SUCCESS"}', $this->client()->process('{"status":"SUCCESS"}', 200));
	}

	/**
	 * @return array<string,array{0:string,1:int,2:array<string,string>}>
	 */
	public static function errorProvider(): array
	{
		$unknown = [
			'status' => 'FAILURE', 'code' => 'E999', 'type' => 'OtherUnknownError', 'message' => 'Unknown error occured'
		];
		// body, http code, expected error
		return [
			'amazon error' => [
				'{"agcodResponse":{"status":"FAILURE"},"errorCode":"F300",'
					. '"errorType":"InsufficientFunds","message":"Insufficient Funds"}',
				400,
				['status' => 'FAILURE', 'code' => 'F300', 'type' => 'InsufficientFunds', 'message' => 'Insufficient Funds'],
			],
			'amazon resend' => [
				'{"agcodResponse":{"status":"RESEND"},"errorCode":"F400",'
					. '"errorType":"SystemTemporarilyUnavailable","message":"System Temporarily Unavailable"}',
				400,
				[
					'status' => 'RESEND', 'code' => 'F400', 'type' => 'SystemTemporarilyUnavailable',
					'message' => 'System Temporarily Unavailable'
				],
			],
			'rate exceeded' => [
				'{"message":"Rate exceeded"}',
				429,
				['status' => 'RESEND', 'code' => 'T001', 'type' => 'RateExceeded', 'message' => 'Rate exceeded'],
			],
			'only message' => [
				'{"message":"Missing Authentication Token"}',
				403,
				['status' => 'FAILURE', 'code' => 'E999', 'type' => 'OtherUnknownError',
					'message' => 'Missing Authentication Token'],
			],
			'empty json object' => ['{}', 500, $unknown],
			'agcodResponse without status' => ['{"agcodResponse":{}}', 400, $unknown],
			'agcodResponse not an object' => ['{"agcodResponse":"x"}', 400, $unknown],
			'wrong types' => [
				'{"agcodResponse":{"status":1},"errorCode":2,"errorType":["a"],"message":null}',
				400,
				$unknown,
			],
			'non json body' => ['<html>502 Bad Gateway</html>', 502, $unknown],
			// strict compare: only the exact string is a throttle error
			'message true is not rate exceeded' => ['{"message":true}', 429, $unknown],
			'message other case is not rate exceeded' => [
				'{"message":"rate exceeded"}',
				429,
				['status' => 'FAILURE', 'code' => 'E999', 'type' => 'OtherUnknownError', 'message' => 'rate exceeded'],
			],
			'empty body' => ['', 0, $unknown],
		];
	}

	/**
	 * @param array<string,string> $expected
	 */
	#[Test]
	#[TestDox('Error response is mapped [$_dataName]')]
	#[DataProvider('errorProvider')]
	public function testErrorMapping(string $body, int $http_code, array $expected): void
	{
		$error = $this->processError($body, $http_code);
		$this->assertSame(
			$expected,
			[
				'status' => $error['status'],
				'code' => $error['code'],
				'type' => $error['type'],
				'message' => $error['message'],
			]
		);
		// no curl error number given: exception code 0
		$this->assertSame(0, $error['exception_code']);
	}

	#[Test]
	#[TestDox('Curl error number is passed on as exception code')]
	public function testErrorMappingExceptionCode(): void
	{
		$this->assertSame(35, $this->processError('{}', 500, 35)['exception_code']);
	}

	#[Test]
	#[TestDox('Connection refused is a C002 connect error')]
	public function testConnectionRefused(): void
	{
		// get a free port and close it again, nothing listens there
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$this->assertNotFalse($socket);
		$name = (string)stream_socket_get_name($socket, false);
		fclose($socket);
		$url = 'http://' . $name . '/GetAvailableFunds';
		try {
			(new Client())->request($url, [], '{}');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$this->assertSame(CURLE_COULDNT_CONNECT, $e->getCode());
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(['FAILURE', 'C002', 'CurlError'], [$error['status'], $error['code'], $error['type']]);
			$this->assertMatchesRegularExpression(
				self::curlMessage('Could not connect to AWS', $url, '. Please check your internet connection and try again.'),
				$error['message']
			);
		}
	}

	#[Test]
	#[TestDox('Unresolvable host is a C002 connect error')]
	public function testCouldNotResolveHost(): void
	{
		// .invalid is reserved (RFC 6761) and never resolves
		$url = 'http://agcod.nonexistent.invalid/GetAvailableFunds';
		try {
			(new Client(5.0, 5.0))->request($url, [], '{}');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$this->assertSame(CURLE_COULDNT_RESOLVE_HOST, $e->getCode());
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(['FAILURE', 'C002', 'CurlError'], [$error['status'], $error['code'], $error['type']]);
			$this->assertMatchesRegularExpression(
				self::curlMessage('Could not connect to AWS', $url, '. Please check your internet connection and try again.'),
				$error['message']
			);
		}
	}

	#[Test]
	#[TestDox('Other curl errors are C002 unexpected errors')]
	public function testUnsupportedProtocol(): void
	{
		try {
			(new Client())->request('foo://127.0.0.1/GetAvailableFunds', [], '{}');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$this->assertSame(CURLE_UNSUPPORTED_PROTOCOL, $e->getCode());
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(['FAILURE', 'C002', 'CurlError'], [$error['status'], $error['code'], $error['type']]);
			$this->assertMatchesRegularExpression(
				'/^Unexpected error communicating with AWS: [^\s].+$/',
				$error['message']
			);
		}
	}

	#[Test]
	#[TestDox('Timeouts default to config defaults or constructor values')]
	public function testTimeoutValues(): void
	{
		$client = new Client();
		$this->assertSame([30.0, 5.0], [$client->getTimeout(), $client->getConnectTimeout()]);
		$client = new Client(12.5, 1.5);
		$this->assertSame([12.5, 1.5], [$client->getTimeout(), $client->getConnectTimeout()]);
	}

	#[Test]
	#[TestDox('Request timeout is a T002 RESEND error')]
	public function testTimeout(): void
	{
		$server = new SilentServer();
		$url = 'http://' . $server->getAddress() . '/CreateGiftCard';
		$start = microtime(true);
		try {
			(new Client(0.2, 0.2))->request($url, [], '{}');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$this->assertSame(CURLE_OPERATION_TIMEOUTED, $e->getCode());
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(['RESEND', 'T002', 'Timeout'], [$error['status'], $error['code'], $error['type']]);
			$this->assertMatchesRegularExpression(
				self::curlMessage(
					'Request to AWS timed out',
					$url,
					'. It might have been processed, resend with the same creation request id.'
				),
				$error['message']
			);
		} finally {
			$server->close();
		}
		$this->assertLessThan(2.0, microtime(true) - $start, 'Timeout must stop the request early');
	}
}

// __END__
