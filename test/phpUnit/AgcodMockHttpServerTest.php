<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use gullevek\AmazonIncentives\AmazonIncentives;
use gullevek\AmazonIncentives\Client\Client;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

/**
 * Full stack tests including curl against a local AGCOD mock HTTP server
 * started with: php -S 127.0.0.1:<port> test/mock-server/router.php
 *
 * Set AGCOD_MOCK_URL to use an already running mock server instead
 * (eg http://agcod-mock:8080 in docker compose).
 */
#[CoversClass(AmazonIncentives::class)]
#[CoversClass(Client::class)]
#[TestDox("\gullevek\AmazonIncentives flow tests over HTTP with local AGCOD mock server")]
final class AgcodMockHttpServerTest extends TestCase
{
	/** @var resource|null */
	private static $process = null;
	/** @var string */
	private static $url = '';
	/** @var string */
	private static $error = '';
	/** @var float available funds the mock server returns */
	private static $funds = 5000.0;

	public static function setUpBeforeClass(): void
	{
		$external = getenv('AGCOD_MOCK_URL');
		if (is_string($external) && $external !== '') {
			self::$url = rtrim($external, '/');
			// external server (eg docker compose): its AGCOD_MOCK_FUNDS, default of the mock server
			$funds = getenv('AGCOD_MOCK_FUNDS');
			self::$funds = (float)(is_string($funds) && $funds !== '' ? $funds : '10000');
			return;
		}
		// find a free port
		$socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		if ($socket === false) {
			self::$error = 'Cannot open local socket: ' . $errstr;
			return;
		}
		$name = (string)stream_socket_get_name($socket, false);
		fclose($socket);
		$port = (int)substr($name, (int)strrpos($name, ':') + 1);
		$router = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'mock-server' . DIRECTORY_SEPARATOR . 'router.php';
		$env = array_merge(getenv(), [
			'AGCOD_MOCK_KEY' => 'mock-key',
			'AGCOD_MOCK_SECRET' => 'mock-secret',
			'AGCOD_MOCK_CURRENCY' => 'JPY',
			'AGCOD_MOCK_FUNDS' => '5000',
		]);
		// output is discarded by the shell redirect: do not open /dev/null from PHP
		// (Infection replaces the file:// stream wrapper, the descriptor then has no real
		// file descriptor and proc_open fails with "Bad file descriptor")
		// exec: the shell is replaced by php, so proc_terminate stops the server
		$process = proc_open(
			'exec ' . escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg('127.0.0.1:' . $port)
				. ' ' . escapeshellarg($router) . ' > /dev/null 2>&1',
			[],
			$pipes,
			null,
			$env
		);
		if (!is_resource($process)) {
			self::$error = 'Cannot start php built-in server';
			return;
		}
		self::$process = $process;
		// wait for the server to accept connections, max ~5s
		for ($i = 0; $i < 50; $i++) {
			$connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
			if ($connection !== false) {
				fclose($connection);
				self::$url = 'http://127.0.0.1:' . $port;
				return;
			}
			usleep(100000);
		}
		self::$error = 'php built-in server did not start on port ' . $port;
	}

	public static function tearDownAfterClass(): void
	{
		if (is_resource(self::$process)) {
			proc_terminate(self::$process);
			proc_close(self::$process);
		}
		self::$process = null;
	}

	protected function setUp(): void
	{
		if (self::$url === '') {
			$this->markTestSkipped('AGCOD mock server not available: ' . self::$error);
		}
		$_ENV = [];
	}

	/**
	 * @param  string $secret
	 * @return AmazonIncentives
	 */
	private function agcod(string $secret = 'mock-secret'): AmazonIncentives
	{
		return AmazonIncentives::make('mock-key', $secret, 'Partner', self::$url, 'JPY', false, true);
	}

	#[Test]
	#[TestDox('Get funds, buy and cancel over HTTP')]
	public function testFullFlow(): void
	{
		$agcod = $this->agcod();
		$funds = $agcod->getAvailableFunds();
		$this->assertSame('SUCCESS', $funds->getStatus());
		$this->assertSame(self::$funds, $funds->getAmount());

		$card = $agcod->buyGiftCard(1000.0);
		$this->assertSame('SUCCESS', $card->getStatus());
		$this->assertSame(1000.0, $card->getValue());

		$cancel = $agcod->cancelGiftCard($card->getCreationRequestId(), $card->getId());
		$this->assertSame('SUCCESS', $cancel->getStatus());
	}

	#[Test]
	#[TestDox('Amazon error codes over HTTP')]
	public function testErrorOverHttp(): void
	{
		try {
			$this->agcod()->buyGiftCard(500.0, 'F3003');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(
				['FAILURE', 'F300', 'InsufficientFunds'],
				[$error['status'], $error['code'], $error['type']]
			);
		}
	}

	#[Test]
	#[TestDox('Throttle error over HTTP')]
	public function testThrottleOverHttp(): void
	{
		try {
			$this->agcod()->buyGiftCard(500.0, 'T0001');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(['RESEND', 'T001'], [$error['status'], $error['code']]);
		}
	}

	#[Test]
	#[TestDox('Invalid signature over HTTP')]
	public function testInvalidSignatureOverHttp(): void
	{
		try {
			$this->agcod('wrong-secret')->getAvailableFunds();
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame('E999', $error['code']);
			$this->assertStringContainsString('signature', $error['message']);
		}
	}
}

// __END__
