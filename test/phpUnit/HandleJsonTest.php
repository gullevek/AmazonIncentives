<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\Handle\Json;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

#[CoversClass(Json::class)]
#[TestDox("\gullevek\AmazonIncentives\Handle\Json decode")]
final class HandleJsonTest extends TestCase
{
	#[Test]
	#[TestDox('Valid JSON object and array decode to array')]
	public function testValid(): void
	{
		$this->assertSame(['a' => 1, 'b' => ['c' => null]], Json::jsonDecode('{"a":1,"b":{"c":null}}'));
		$this->assertSame([1, 2], Json::jsonDecode('[1,2]'));
		$this->assertSame([], Json::jsonDecode('{}'));
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function invalidProvider(): array
	{
		// json string, expected error code
		return [
			'syntax error' => ['{bad', 'J-' . JSON_ERROR_SYNTAX],
			'empty string' => ['', 'J-' . JSON_ERROR_SYNTAX],
			'html error page' => ['<html>502 Bad Gateway</html>', 'J-' . JSON_ERROR_SYNTAX],
			'null' => ['null', 'J-0'],
			'number' => ['1', 'J-0'],
			'string' => ['"text"', 'J-0'],
			'bool' => ['true', 'J-0'],
		];
	}

	#[Test]
	#[TestDox('Invalid or non array JSON throws [$_dataName]')]
	#[DataProvider('invalidProvider')]
	public function testInvalid(string $json, string $code): void
	{
		try {
			Json::jsonDecode($json);
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(0, $e->getCode(), 'exception code');
			$this->assertSame(
				['FAILURE', $code, 'jsonDecoreError', 'Failed to decode json data'],
				[$error['status'], $error['code'], $error['type'], $error['message']]
			);
		}
	}
}

// __END__
