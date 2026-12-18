<?php

/**
 * AUTHOR: Clemens Schwaighofer
 * CREATED: 2026/4/20
 * DESCRIPTION:
 * AmazonErrors Test
*/

declare(strict_types=1);

namespace test\phpUnit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\CoversClass;
use gullevek\AmazonIncentives;

#[CoversClass(\gullevek\AmazonIncentives\Exceptions\AmazonErrors::class)]
#[TestDox("\gullevek\AmazonIncentives\Exceptions\AmazonErrors")]
final class ExceptionsAmazonErrorsTest extends TestCase
{
	/**
	 * Just basic check for error message
	 *
	 * @return void
	 */
	#[Test]
	#[TestDox("AmazonError getError() and decodeExceptionMessage()")]
	public function testAmazonErrorsDecodeExceptionMessage(): void
	{
		$error = AmazonIncentives\Exceptions\AmazonErrors::getError(
			error_status: 'ERROR',
			error_code: '999',
			error_type: 'TEST',
			message: 'Test error',
			_error_code: 1,
		);
		$error_decoded = AmazonIncentives\Exceptions\AmazonErrors::decodeExceptionMessage($error->getMessage());
		// ok, I know that in the log we will have log data, but for this test, reset them to null
		// they might be set from previous tests
		$error_decoded['log_id'] = null;
		$error_decoded['log'] = [];
		$this->assertEquals(
			[
				'status' => 'ERROR',
				'code' => '999',
				'type' => 'TEST',
				'message' => 'Test error',
				'log_id' => null,
				'log' => []
			],
			$error_decoded
		);
	}

	#[Test]
	#[TestDox("AmazonError failed decodeExceptionMessage()")]
	public function testFailedAmazonErrorsDecodeExceptionMessag(): void
	{
		$error_decoded = AmazonIncentives\Exceptions\AmazonErrors::decodeExceptionMessage('some bad message');
		$this->assertEquals(
			[
				'status' => '',
				'code' => '',
				'type' => '',
				'message' => 'some bad message',
				'log_id' => '',
				'log' => []
			],
			$error_decoded
		);
	}
	#[Test]
	#[TestDox("AmazonError message that cannot be json encoded (invalid UTF-8)")]
	public function testAmazonErrorsInvalidUtf8Message(): void
	{
		$message = "broken \xB1 message";
		$error = AmazonIncentives\Exceptions\AmazonErrors::getError('FAILURE', 'E999', 'TEST', $message, 7);
		// json_encode fails, plain text fallback with the message
		$this->assertSame('AmazonErrors: json encode problem: ' . $message, $error->getMessage());
		$this->assertSame(7, $error->getCode());
		// not json: decode returns the full text as message
		$decoded = AmazonIncentives\Exceptions\AmazonErrors::decodeExceptionMessage($error->getMessage());
		$this->assertSame(['', '', ''], [$decoded['status'], $decoded['code'], $decoded['type']]);
		$this->assertSame($error->getMessage(), $decoded['message']);
	}
}

// __END__
