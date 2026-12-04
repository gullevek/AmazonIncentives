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
}

// __END__
