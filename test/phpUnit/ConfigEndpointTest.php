<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\Config\Config;
use gullevek\AmazonIncentives\AWS\AWS;

#[CoversClass(Config::class)]
#[CoversClass(AWS::class)]
#[TestDox("\gullevek\AmazonIncentives\Config endpoint parsing")]
final class ConfigEndpointTest extends TestCase
{
	/**
	 * @return array<string,array<mixed>>
	 */
	public static function endpointProvider(): array
	{
		// endpoint, allow insecure, expected endpoint (host header), host, url, region
		return [
			'amazon gamma' => [
				'https://agcod-v2-gamma.amazon.com', false,
				'agcod-v2-gamma.amazon.com', 'agcod-v2-gamma.amazon.com',
				'https://agcod-v2-gamma.amazon.com', 'us-east-1',
			],
			'amazon eu, default port dropped' => [
				'https://agcod-v2-eu.amazon.com:443', false,
				'agcod-v2-eu.amazon.com', 'agcod-v2-eu.amazon.com',
				'https://agcod-v2-eu.amazon.com', 'eu-west-1',
			],
			'amazon fe, http and insecure is still https' => [
				'http://agcod-v2-fe-gamma.amazon.com', true,
				'agcod-v2-fe-gamma.amazon.com', 'agcod-v2-fe-gamma.amazon.com',
				'https://agcod-v2-fe-gamma.amazon.com', 'us-west-2',
			],
			'bare amazon.com, http and insecure is still https' => [
				'http://amazon.com:8080', true,
				'amazon.com:8080', 'amazon.com',
				'https://amazon.com:8080', 'us-east-1',
			],
			'amazon.com look alike host can be insecure' => [
				'http://notamazon.com', true,
				'notamazon.com', 'notamazon.com',
				'http://notamazon.com', 'us-east-1',
			],
			'local http without insecure flag is forced to https' => [
				'http://127.0.0.1:8080', false,
				'127.0.0.1:8080', '127.0.0.1',
				'https://127.0.0.1:8080', 'us-east-1',
			],
			'local http with insecure flag' => [
				'http://localhost:8080', true,
				'localhost:8080', 'localhost',
				'http://localhost:8080', 'us-east-1',
			],
			'upper case scheme with insecure flag' => [
				'HTTP://localhost:8080', true,
				'localhost:8080', 'localhost',
				'http://localhost:8080', 'us-east-1',
			],
			'local http default port dropped' => [
				'http://agcod-mock:80/', true,
				'agcod-mock', 'agcod-mock',
				'http://agcod-mock', 'us-east-1',
			],
			'https with custom port' => [
				'https://mock.local:8443', false,
				'mock.local:8443', 'mock.local',
				'https://mock.local:8443', 'us-east-1',
			],
			'upper case host is lowered' => [
				'https://AGCOD-V2-EU-GAMMA.amazon.com', false,
				'agcod-v2-eu-gamma.amazon.com', 'agcod-v2-eu-gamma.amazon.com',
				'https://agcod-v2-eu-gamma.amazon.com', 'eu-west-1',
			],
			'invalid endpoint' => [
				'not an url', false,
				'', '', '', 'us-east-1',
			],
		];
	}

	#[Test]
	#[TestDox('Endpoint $endpoint [$_dataName]')]
	#[DataProvider('endpointProvider')]
	public function testEndpointParsing(
		string $endpoint,
		bool $allow_insecure,
		string $expected_endpoint,
		string $expected_host,
		string $expected_url,
		string $expected_region
	): void {
		$_ENV = [];
		$config = new Config('key', 'secret', 'partner', $endpoint, 'JPY', false, $allow_insecure);
		$this->assertSame($expected_endpoint, $config->getEndpoint(), 'endpoint');
		$this->assertSame($expected_host, $config->getEndpointHost(), 'host');
		$this->assertSame($expected_url, $config->getEndpointUrl(), 'url');
		$this->assertSame($allow_insecure, $config->getAllowInsecure(), 'insecure flag');
		$this->assertSame($expected_region, (new AWS($config))->getRegion(), 'region');
	}

	#[Test]
	#[TestDox('Allow insecure is read from _ENV')]
	public function testAllowInsecureFromEnv(): void
	{
		$_ENV = [
			'AWS_GIFT_CARD_ENDPOINT' => 'http://127.0.0.1:9000',
			'AWS_GIFT_CARD_ALLOW_INSECURE' => '1',
		];
		$config = new Config(null, null, null, null, null, null);
		$this->assertTrue($config->getAllowInsecure());
		$this->assertSame('http://127.0.0.1:9000', $config->getEndpointUrl());
		// setter order does not matter
		$config->setAllowInsecure(false);
		$this->assertSame('https://127.0.0.1:9000', $config->getEndpointUrl());
		$_ENV = [];
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:array<int,mixed>,2:array<string,mixed>}>
	 */
	public static function settingsProvider(): array
	{
		$env = [
			'AWS_GIFT_CARD_KEY' => 'env-key',
			'AWS_GIFT_CARD_SECRET' => 'env-secret',
			'AWS_GIFT_CARD_PARTNER_ID' => 'env-partner',
			'AWS_GIFT_CARD_ENDPOINT' => 'https://agcod-v2-eu-gamma.amazon.com',
			'AWS_GIFT_CARD_CURRENCY' => 'EUR',
			'AWS_DEBUG' => '1',
		];
		$parameters = ['key', 'secret', 'partner', 'https://agcod-v2-fe.amazon.com', 'JPY', true];
		// _ENV, constructor parameters, expected values
		return [
			'nothing set' => [
				[],
				[null, null, null, null, null, null],
				['key' => '', 'secret' => '', 'partner' => '', 'endpoint' => '', 'currency' => '', 'debug' => false],
			],
			'from parameters' => [
				[],
				$parameters,
				[
					'key' => 'key', 'secret' => 'secret', 'partner' => 'partner',
					'endpoint' => 'agcod-v2-fe.amazon.com', 'currency' => 'JPY', 'debug' => true
				],
			],
			'from _ENV' => [
				$env,
				[null, null, null, null, null, null],
				[
					'key' => 'env-key', 'secret' => 'env-secret', 'partner' => 'env-partner',
					'endpoint' => 'agcod-v2-eu-gamma.amazon.com', 'currency' => 'EUR', 'debug' => true
				],
			],
			'parameters override _ENV' => [
				$env,
				$parameters,
				[
					'key' => 'key', 'secret' => 'secret', 'partner' => 'partner',
					'endpoint' => 'agcod-v2-fe.amazon.com', 'currency' => 'JPY', 'debug' => true
				],
			],
			'non string _ENV values are ignored' => [
				[
					'AWS_GIFT_CARD_KEY' => ['array'],
					'AWS_GIFT_CARD_SECRET' => 123,
					'AWS_GIFT_CARD_PARTNER_ID' => true,
					'AWS_GIFT_CARD_ENDPOINT' => null,
					'AWS_GIFT_CARD_CURRENCY' => 1.5,
					'AWS_DEBUG' => '0',
				],
				[null, null, null, null, null, null],
				['key' => '', 'secret' => '', 'partner' => '', 'endpoint' => '', 'currency' => '', 'debug' => false],
			],
		];
	}

	/**
	 * @param array<string,mixed> $env
	 * @param array<int,mixed>    $parameters
	 * @param array<string,mixed> $expected
	 */
	#[Test]
	#[TestDox('Config values [$_dataName]')]
	#[DataProvider('settingsProvider')]
	public function testSettings(array $env, array $parameters, array $expected): void
	{
		$_ENV = $env;
		$config = new Config(...$parameters);
		$this->assertSame(
			$expected,
			[
				'key' => $config->getAccessKey(),
				'secret' => $config->getSecret(),
				'partner' => $config->getPartner(),
				'endpoint' => $config->getEndpoint(),
				'currency' => $config->getCurrency(),
				'debug' => $config->getDebug(),
			]
		);
		$_ENV = [];
	}

	#[Test]
	#[TestDox('Setters change values and return self')]
	public function testSetters(): void
	{
		$_ENV = [];
		$config = new Config(null, null, null, null, null, null);
		$this->assertSame($config, $config->setAccessKey('k'));
		$this->assertSame($config, $config->setSecret('s'));
		$this->assertSame($config, $config->setPartner('p'));
		$this->assertSame($config, $config->setCurrency('USD'));
		$this->assertSame($config, $config->setDebug(true));
		$this->assertSame($config, $config->setEndpoint('https://agcod-v2.amazon.com'));
		$this->assertSame($config, $config->setAllowInsecure(true));
		$this->assertSame(
			['k', 's', 'p', 'USD', true, 'agcod-v2.amazon.com', true],
			[
				$config->getAccessKey(), $config->getSecret(), $config->getPartner(),
				$config->getCurrency(), $config->getDebug(), $config->getEndpoint(), $config->getAllowInsecure(),
			]
		);
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:float,2:float}>
	 */
	public static function timeoutEnvProvider(): array
	{
		// _ENV, expected timeout, expected connect timeout
		return [
			'defaults' => [[], 30.0, 5.0],
			'empty values use defaults' => [
				['AWS_GIFT_CARD_TIMEOUT' => '', 'AWS_GIFT_CARD_CONNECT_TIMEOUT' => ''], 30.0, 5.0
			],
			'from _ENV' => [['AWS_GIFT_CARD_TIMEOUT' => '12.5', 'AWS_GIFT_CARD_CONNECT_TIMEOUT' => '2'], 12.5, 2.0],
			'only total' => [['AWS_GIFT_CARD_TIMEOUT' => '60'], 60.0, 5.0],
			'only connect, numeric type' => [['AWS_GIFT_CARD_CONNECT_TIMEOUT' => 1], 30.0, 1.0],
		];
	}

	/**
	 * @param array<string,mixed> $env
	 */
	#[Test]
	#[TestDox('Timeouts from _ENV [$_dataName]')]
	#[DataProvider('timeoutEnvProvider')]
	public function testTimeoutEnv(array $env, float $timeout, float $connect_timeout): void
	{
		$_ENV = $env;
		$config = new Config(null, null, null, null, null, null);
		$this->assertSame([$timeout, $connect_timeout], [$config->getTimeout(), $config->getConnectTimeout()]);
		$this->assertSame(Config::DEFAULT_TIMEOUT, 30.0);
		$this->assertSame(Config::DEFAULT_CONNECT_TIMEOUT, 5.0);
		$_ENV = [];
	}

	/**
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function timeoutEnvInvalidProvider(): array
	{
		return [
			'total not numeric' => [['AWS_GIFT_CARD_TIMEOUT' => '30s'], 'AWS_GIFT_CARD_TIMEOUT must be a number in seconds'],
			'connect not numeric' => [
				['AWS_GIFT_CARD_CONNECT_TIMEOUT' => 'abc'], 'AWS_GIFT_CARD_CONNECT_TIMEOUT must be a number in seconds'
			],
			'total zero' => [['AWS_GIFT_CARD_TIMEOUT' => '0'], 'Timeouts must be larger than 0 seconds'],
			'connect negative' => [['AWS_GIFT_CARD_CONNECT_TIMEOUT' => '-1'], 'Timeouts must be larger than 0 seconds'],
		];
	}

	/**
	 * @param array<string,mixed> $env
	 */
	#[Test]
	#[TestDox('Invalid timeouts in _ENV fail loudly [$_dataName]')]
	#[DataProvider('timeoutEnvInvalidProvider')]
	public function testTimeoutEnvInvalid(array $env, string $message): void
	{
		$_ENV = $env;
		try {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage($message);
			new Config(null, null, null, null, null, null);
		} finally {
			$_ENV = [];
		}
	}

	#[Test]
	#[TestDox('setTimeout sets values, keeps connect timeout if null, rejects values <= 0')]
	public function testSetTimeout(): void
	{
		$_ENV = [];
		$config = new Config(null, null, null, null, null, null);
		$this->assertSame($config, $config->setTimeout(10.0, 2.5));
		$this->assertSame([10.0, 2.5], [$config->getTimeout(), $config->getConnectTimeout()]);
		$config->setTimeout(0.2);
		$this->assertSame([0.2, 2.5], [$config->getTimeout(), $config->getConnectTimeout()]);
		foreach ([[0.0, null], [-1.0, null], [1.0, 0.0], [1.0, -0.5]] as [$timeout, $connect_timeout]) {
			try {
				$config->setTimeout($timeout, $connect_timeout);
				$this->fail('Expected InvalidArgumentException for ' . $timeout . '/' . $connect_timeout);
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('Timeouts must be larger than 0 seconds', $e->getMessage());
			}
		}
		// failed calls do not change the values
		$this->assertSame([0.2, 2.5], [$config->getTimeout(), $config->getConnectTimeout()]);
	}
}

// __END__
