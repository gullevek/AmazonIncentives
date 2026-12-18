<?php

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use gullevek\AmazonIncentives\Response\ResponseValue;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

#[CoversClass(ResponseValue::class)]
#[TestDox("\gullevek\AmazonIncentives\Response\ResponseValue typed response access")]
final class ResponseValueTest extends TestCase
{
	/** @var array<string,mixed> */
	private const DATA = [
		'string' => 'abc',
		'empty' => '',
		'int' => 1000,
		'float' => 12.5,
		'numeric_string' => '12.5',
		'null' => null,
		'array' => ['a' => 1],
		'empty_array' => [],
		'bool' => true,
	];

	#[Test]
	#[TestDox('Valid values are returned typed')]
	public function testValidValues(): void
	{
		$this->assertSame('abc', ResponseValue::requireString(self::DATA, 'string'));
		$this->assertSame('', ResponseValue::requireString(self::DATA, 'empty'));
		$this->assertSame(1000.0, ResponseValue::requireFloat(self::DATA, 'int'));
		$this->assertSame(12.5, ResponseValue::requireFloat(self::DATA, 'float'));
		$this->assertSame(['a' => 1], ResponseValue::requireArray(self::DATA, 'array'));
		$this->assertSame([], ResponseValue::requireArray(self::DATA, 'empty_array'));
		$this->assertSame('abc', ResponseValue::optionalString(self::DATA, 'string'));
		$this->assertSame('', ResponseValue::optionalString(self::DATA, 'null'));
		$this->assertSame('', ResponseValue::optionalString(self::DATA, 'missing'));
		$this->assertSame('n/a', ResponseValue::optionalString(self::DATA, 'missing', '', 'n/a'));
	}

	#[Test]
	#[TestDox('Status and one of values are accepted')]
	public function testOneOfValid(): void
	{
		foreach (['SUCCESS', 'FAILURE', 'RESEND'] as $status) {
			$this->assertSame($status, ResponseValue::requireStatus(['status' => $status]));
			$this->assertSame($status, ResponseValue::requireStatus(['s' => $status], 's', 'agcodResponse'));
		}
		$this->assertSame(['SUCCESS', 'FAILURE', 'RESEND'], ResponseValue::STATUS_VALUES);
		$this->assertSame('b', ResponseValue::requireOneOf(['k' => 'b'], 'k', ['a', 'b']));
	}

	/**
	 * @return array<string,array{0:array<mixed>,1:string}>
	 */
	public static function statusInvalidProvider(): array
	{
		// data, expected message
		return [
			'unknown value' => [['status' => 'PENDING'], "'status' must be one of SUCCESS, FAILURE, RESEND, got 'PENDING'"],
			'lower case' => [['status' => 'success'], "'status' must be one of SUCCESS, FAILURE, RESEND, got 'success'"],
			'empty' => [['status' => ''], "'status' must be one of SUCCESS, FAILURE, RESEND, got ''"],
			'missing' => [[], "'status' is missing"],
			'wrong type' => [['status' => 1], "'status' must be string, got integer"],
		];
	}

	/**
	 * @param array<mixed> $data
	 */
	#[Test]
	#[TestDox('Invalid status fails loudly [$_dataName]')]
	#[DataProvider('statusInvalidProvider')]
	public function testStatusInvalid(array $data, string $message): void
	{
		try {
			ResponseValue::requireStatus($data);
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(0, $e->getCode(), 'exception code');
			$this->assertSame(
				['FAILURE', 'E001', 'InvalidResponse', 'Invalid response: ' . $message],
				[$error['status'], $error['code'], $error['type'], $error['message']]
			);
		}
	}

	#[Test]
	#[TestDox('One of with path in message')]
	public function testOneOfInvalidWithPath(): void
	{
		try {
			ResponseValue::requireOneOf(['k' => 'c'], 'k', ['a', 'b'], 'block');
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(0, $e->getCode(), 'exception code');
			$this->assertSame("Invalid response: 'block.k' must be one of a, b, got 'c'", $error['message']);
		}
	}

	/**
	 * @return array<string,array{0:string,1:string,2:string,3:string}>
	 */
	public static function invalidProvider(): array
	{
		// method, key, path, expected message
		return [
			'string missing' => ['requireString', 'missing', '', "'missing' is missing"],
			'string with path missing' => ['requireString', 'missing', 'cardInfo', "'cardInfo.missing' is missing"],
			'string is null' => ['requireString', 'null', '', "'null' must be string, got NULL"],
			'string is int' => ['requireString', 'int', 'a.b', "'a.b.int' must be string, got integer"],
			'string is array' => ['requireString', 'array', '', "'array' must be string, got array"],
			'float missing' => ['requireFloat', 'missing', '', "'missing' is missing"],
			'float is numeric string' => ['requireFloat', 'numeric_string', '', "'numeric_string' must be number, got string"],
			'float is null' => ['requireFloat', 'null', '', "'null' must be number, got NULL"],
			'float is bool' => ['requireFloat', 'bool', '', "'bool' must be number, got boolean"],
			'array missing' => ['requireArray', 'missing', 'x', "'x.missing' is missing"],
			'array is null' => ['requireArray', 'null', '', "'null' must be object, got NULL"],
			'array is string' => ['requireArray', 'string', '', "'string' must be object, got string"],
			'optional string is int' => ['optionalString', 'int', '', "'int' must be string or null, got integer"],
			'optional string is array' => ['optionalString', 'array', 'p', "'p.array' must be string or null, got array"],
		];
	}

	#[Test]
	#[TestDox('Invalid value fails loudly [$_dataName]')]
	#[DataProvider('invalidProvider')]
	public function testInvalidValues(string $method, string $key, string $path, string $message): void
	{
		try {
			ResponseValue::$method(self::DATA, $key, $path);
			$this->fail('Expected AmazonErrors exception');
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			$this->assertSame(0, $e->getCode(), 'exception code');
			$this->assertSame('FAILURE', $error['status']);
			$this->assertSame(ResponseValue::ERROR_CODE, $error['code']);
			$this->assertSame(ResponseValue::ERROR_TYPE, $error['type']);
			$this->assertSame('Invalid response: ' . $message, $error['message']);
		}
	}

	#[Test]
	#[TestDox('Error builder returns E001 InvalidResponse exception')]
	public function testError(): void
	{
		$this->assertSame(0, ResponseValue::error('test message')->getCode());
		$error = AmazonErrors::decodeExceptionMessage(ResponseValue::error('test message')->getMessage());
		$this->assertSame(
			['FAILURE', 'E001', 'InvalidResponse', 'test message'],
			[$error['status'], $error['code'], $error['type'], $error['message']]
		);
	}
}

// __END__
