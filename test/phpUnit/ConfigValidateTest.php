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
use gullevek\AmazonIncentives\Config\Config;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use test\phpUnit\Support\FakeClient;

/**
 * Endpoint and currency validation before requests are sent
 */
#[CoversClass(Config::class)]
#[CoversClass(AWS::class)]
#[CoversClass(AmazonIncentives::class)]
#[TestDox("\gullevek\AmazonIncentives\Config validation")]
final class ConfigValidateTest extends TestCase
{
	protected function setUp(): void
	{
		$_ENV = [];
	}

	protected function tearDown(): void
	{
		$_ENV = [];
	}

	/**
	 * @param  string $endpoint
	 * @param  string $currency
	 * @return Config
	 */
	private static function config(string $endpoint, string $currency = ''): Config
	{
		return new Config('key', 'secret', 'partner', $endpoint, $currency, false);
	}

	/**
	 * @param  callable $call
	 * @return string        error message, fails if no C003 error was thrown
	 */
	private function configError(callable $call): string
	{
		try {
			$call();
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(0, $e->getCode(), 'exception code');
			$this->assertSame(['FAILURE', 'C003', 'InvalidConfig'], [$error['status'], $error['code'], $error['type']]);
			return $error['message'];
		}
		$this->fail('Expected C003 InvalidConfig error');
	}

	/**
	 * every Amazon host with every currency of its region
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function validHostCurrencyProvider(): array
	{
		$data = [];
		foreach (Config::HOST_REGIONS as $host => $region) {
			foreach (Config::REGION_CURRENCIES[$region] as $currency) {
				$data[$host . ' ' . $currency] = [$host, $region, $currency];
			}
		}
		return $data;
	}

	#[Test]
	#[TestDox('Valid Amazon host and currency [$_dataName]')]
	#[DataProvider('validHostCurrencyProvider')]
	public function testValidHostCurrency(string $host, string $region, string $currency): void
	{
		$config = self::config('https://' . $host, $currency);
		$this->assertTrue($config->isAmazonEndpoint());
		$this->assertSame($region, $config->getRegion());
		$this->assertSame($region, (new AWS($config))->getRegion());
		$config->validate(true);
		$config->validate(false);
		$this->addToAssertionCount(1);
	}

	#[Test]
	#[TestDox('Every region has currencies and every host a known region')]
	public function testRegionTables(): void
	{
		foreach (Config::HOST_REGIONS as $region) {
			$this->assertNotEmpty(Config::REGION_CURRENCIES[$region]);
		}
		$this->assertSame(['us-east-1', 'eu-west-1', 'us-west-2'], array_keys(Config::REGION_CURRENCIES));
	}

	/**
	 * @return array<string,array{0:string,1:string,2:bool,3:string}>
	 */
	public static function invalidProvider(): array
	{
		// endpoint, currency, needs currency, expected message
		return [
			'no endpoint' => ['', 'JPY', false, 'Endpoint is not set (AWS_GIFT_CARD_ENDPOINT)'],
			'invalid endpoint url' => ['not an url', 'JPY', false, 'Endpoint is not set (AWS_GIFT_CARD_ENDPOINT)'],
			'custom host not allowed' => [
				'https://agcod.example.com', 'JPY', false,
				"Endpoint host 'agcod.example.com' is not an Amazon Incentives API host, "
					. 'allow custom endpoints to use it (AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT)'
			],
			'other amazon.com host not allowed' => [
				'https://www.amazon.com', 'USD', false,
				"Endpoint host 'www.amazon.com' is not an Amazon Incentives API host, "
					. 'allow custom endpoints to use it (AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT)'
			],
			'currency missing' => [
				'https://agcod-v2-fe.amazon.com', '', true, 'Currency is not set (AWS_GIFT_CARD_CURRENCY)'
			],
			'currency lower case' => [
				'https://agcod-v2-fe.amazon.com', 'jpy', true,
				"Currency 'jpy' is not a valid currency code (3 upper case letters, eg USD)"
			],
			'currency too short' => [
				'https://agcod-v2-fe.amazon.com', 'JP', true,
				"Currency 'JP' is not a valid currency code (3 upper case letters, eg USD)"
			],
			'currency too long' => [
				'https://agcod-v2-fe.amazon.com', 'JPYY', true,
				"Currency 'JPYY' is not a valid currency code (3 upper case letters, eg USD)"
			],
			'currency with newline' => [
				'https://agcod-v2-fe.amazon.com', "JPY\n", true,
				"Currency 'JPY\n' is not a valid currency code (3 upper case letters, eg USD)"
			],
			'JPY on EU endpoint' => [
				'https://agcod-v2-eu-gamma.amazon.com', 'JPY', true,
				"Currency 'JPY' is not valid for endpoint agcod-v2-eu-gamma.amazon.com (eu-west-1), "
					. 'valid: EUR, GBP, TRY, AED, SAR, PLN, SEK'
			],
			'EUR on NA endpoint' => [
				'https://agcod-v2.amazon.com', 'EUR', true,
				"Currency 'EUR' is not valid for endpoint agcod-v2.amazon.com (us-east-1), valid: USD, CAD, MXN"
			],
			'USD on FE endpoint' => [
				'https://agcod-v2-fe-gamma.amazon.com', 'USD', true,
				"Currency 'USD' is not valid for endpoint agcod-v2-fe-gamma.amazon.com (us-west-2), "
					. 'valid: JPY, AUD, SGD'
			],
		];
	}

	#[Test]
	#[TestDox('Invalid config throws C003 [$_dataName]')]
	#[DataProvider('invalidProvider')]
	public function testInvalid(string $endpoint, string $currency, bool $needs_currency, string $message): void
	{
		$config = self::config($endpoint, $currency);
		$this->assertSame($message, $this->configError(fn() => $config->validate($needs_currency)));
	}

	#[Test]
	#[TestDox('Currency is only checked for requests that need it')]
	public function testCurrencyNotNeeded(): void
	{
		foreach (['', 'jpy', 'USD'] as $currency) {
			self::config('https://agcod-v2-fe.amazon.com', $currency)->validate(false);
		}
		$this->addToAssertionCount(3);
	}

	#[Test]
	#[TestDox('Custom endpoints: allowed by flag, setter, _ENV or insecure, no region check')]
	public function testCustomEndpoint(): void
	{
		$config = self::config('https://mock.local:8443', 'XYZ');
		$this->assertFalse($config->isAmazonEndpoint());
		$this->assertSame(Config::DEFAULT_REGION, $config->getRegion());
		$this->assertFalse($config->getAllowCustomEndpoint());

		$this->assertSame($config, $config->setAllowCustomEndpoint(true));
		$this->assertTrue($config->getAllowCustomEndpoint());
		// any well formed currency is fine for custom hosts
		$config->validate(true);
		// format is still checked
		$config->setCurrency('xyz');
		$this->assertStringContainsString('not a valid currency code', $this->configError(fn() => $config->validate(true)));

		// insecure implies custom endpoint
		$config = self::config('http://127.0.0.1:8080', 'JPY');
		$this->assertFalse($config->getAllowCustomEndpoint());
		$config->setAllowInsecure(true);
		$this->assertTrue($config->getAllowCustomEndpoint());
		$config->validate(true);

		// from _ENV
		$_ENV = ['AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT' => '1'];
		$config = self::config('https://mock.local', 'JPY');
		$this->assertTrue($config->getAllowCustomEndpoint());
		$config->validate(true);
	}

	#[Test]
	#[TestDox('Invalid config fails before a request is sent, for all operations')]
	public function testValidatedBeforeRequest(): void
	{
		$fake = new FakeClient();
		$agcod = AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'https://agcod-v2-eu-gamma.amazon.com', 'JPY')
			->setClient($fake);
		// funds and cancel do not need the currency
		$this->assertSame('SUCCESS', $agcod->getAvailableFunds()->getStatus());
		$this->assertSame('SUCCESS', $agcod->cancelGiftCard('Partner_1', '123')->getStatus());
		// JPY on EU endpoint
		$this->assertStringContainsString(
			"Currency 'JPY' is not valid for endpoint agcod-v2-eu-gamma.amazon.com",
			$this->configError(fn() => $agcod->buyGiftCard(500.0))
		);
		$this->assertCount(2, $fake->requests, 'No request sent for invalid config');

		// custom host: fails for every operation until allowed
		$fake = new FakeClient();
		$agcod = AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'https://mock.local', 'JPY')
			->setClient($fake);
		foreach (
			[
				fn() => $agcod->getAvailableFunds(),
				fn() => $agcod->cancelGiftCard('Partner_1', '123'),
				fn() => $agcod->buyGiftCard(500.0),
			] as $call
		) {
			$this->assertStringContainsString("Endpoint host 'mock.local'", $this->configError($call));
		}
		$this->assertCount(0, $fake->requests);
		$this->assertSame($agcod, $agcod->setAllowCustomEndpoint(true));
		$this->assertSame('SUCCESS', $agcod->buyGiftCard(500.0)->getStatus());
		$this->assertCount(1, $fake->requests);
	}
}

// __END__
