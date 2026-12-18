<?php

declare(strict_types=1);

namespace gullevek\AmazonIncentives\Response;

use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

/**
 * Typed and validated access to decoded AGCOD response data.
 * All required* methods fail loudly: missing keys or wrong types throw an
 * AmazonErrors exception with code E001/InvalidResponse
 */
final class ResponseValue
{
	/** @var string Error code for invalid response data */
	public const ERROR_CODE = 'E001';
	/** @var string Error type for invalid response data */
	public const ERROR_TYPE = 'InvalidResponse';
	/** @var string Request was successful */
	public const STATUS_SUCCESS = 'SUCCESS';
	/** @var string Request failed */
	public const STATUS_FAILURE = 'FAILURE';
	/** @var string Request should be resent */
	public const STATUS_RESEND = 'RESEND';
	/** @var array<int,string> All valid AGCOD status values */
	public const STATUS_VALUES = [self::STATUS_SUCCESS, self::STATUS_FAILURE, self::STATUS_RESEND];

	/**
	 * Get a required string value that must be one of the allowed values
	 *
	 * @param  array<mixed>      $data    Data block to read from
	 * @param  string            $key     Key to read
	 * @param  array<int,string> $allowed Allowed values, compared case sensitive
	 * @param  string            $path    Path of the data block for error messages
	 * @return string
	 *
	 * @throws AmazonErrors
	 */
	public static function requireOneOf(array $data, string $key, array $allowed, string $path = ''): string
	{
		$value = self::requireString($data, $key, $path);
		if (!\in_array($value, $allowed, true)) {
			throw self::error(
				'Invalid response: \'' . self::fieldName($path, $key) . '\' must be one of '
				. \implode(', ', $allowed) . ', got \'' . $value . '\''
			);
		}
		return $value;
	}

	/**
	 * Get the required AGCOD status: SUCCESS, FAILURE or RESEND
	 *
	 * @param  array<mixed> $data Data block to read from
	 * @param  string       $key  Key to read, default status
	 * @param  string       $path Path of the data block for error messages
	 * @return string
	 *
	 * @throws AmazonErrors
	 */
	public static function requireStatus(array $data, string $key = 'status', string $path = ''): string
	{
		return self::requireOneOf($data, $key, self::STATUS_VALUES, $path);
	}

	/**
	 * Get a required array (JSON object) value
	 *
	 * @param  array<mixed> $data Data block to read from
	 * @param  string       $key  Key to read
	 * @param  string       $path Path of the data block for error messages, eg cardInfo
	 * @return array<mixed>
	 *
	 * @throws AmazonErrors
	 */
	public static function requireArray(array $data, string $key, string $path = ''): array
	{
		$value = self::requireKey($data, $key, $path);
		if (!\is_array($value)) {
			throw self::invalid($path, $key, 'object', $value);
		}
		return $value;
	}

	/**
	 * Get a required string value
	 *
	 * @param  array<mixed> $data Data block to read from
	 * @param  string       $key  Key to read
	 * @param  string       $path Path of the data block for error messages
	 * @return string
	 *
	 * @throws AmazonErrors
	 */
	public static function requireString(array $data, string $key, string $path = ''): string
	{
		$value = self::requireKey($data, $key, $path);
		if (!\is_string($value)) {
			throw self::invalid($path, $key, 'string', $value);
		}
		return $value;
	}

	/**
	 * Get an optional string value. Missing or null returns the default.
	 * Any other non string type throws
	 *
	 * @param  array<mixed> $data    Data block to read from
	 * @param  string       $key     Key to read
	 * @param  string       $path    Path of the data block for error messages
	 * @param  string       $default Returned if key is missing or null
	 * @return string
	 *
	 * @throws AmazonErrors
	 */
	public static function optionalString(
		array $data,
		string $key,
		string $path = '',
		string $default = ''
	): string {
		$value = $data[$key] ?? null;
		if ($value === null) {
			return $default;
		}
		if (!\is_string($value)) {
			throw self::invalid($path, $key, 'string or null', $value);
		}
		return $value;
	}

	/**
	 * Get a required number (JSON int or float) as float.
	 * Numeric strings are not accepted, AGCOD sends numbers
	 *
	 * @param  array<mixed> $data Data block to read from
	 * @param  string       $key  Key to read
	 * @param  string       $path Path of the data block for error messages
	 * @return float
	 *
	 * @throws AmazonErrors
	 */
	public static function requireFloat(array $data, string $key, string $path = ''): float
	{
		$value = self::requireKey($data, $key, $path);
		if (!\is_int($value) && !\is_float($value)) {
			throw self::invalid($path, $key, 'number', $value);
		}
		return (float)$value;
	}

	/**
	 * Build the exception for invalid response data
	 *
	 * @param  string $message Error message
	 * @return AmazonErrors
	 */
	public static function error(string $message): AmazonErrors
	{
		return AmazonErrors::getError('FAILURE', self::ERROR_CODE, self::ERROR_TYPE, $message, 0);
	}

	/**
	 * @param  array<mixed> $data
	 * @param  string       $key
	 * @param  string       $path
	 * @return mixed
	 *
	 * @throws AmazonErrors
	 */
	private static function requireKey(array $data, string $key, string $path)
	{
		if (!\array_key_exists($key, $data)) {
			throw self::error('Invalid response: \'' . self::fieldName($path, $key) . '\' is missing');
		}
		return $data[$key];
	}

	/**
	 * @param  string $path
	 * @param  string $key
	 * @param  string $expected
	 * @param  mixed  $value
	 * @return AmazonErrors
	 */
	private static function invalid(string $path, string $key, string $expected, $value): AmazonErrors
	{
		return self::error(
			'Invalid response: \'' . self::fieldName($path, $key) . '\' must be ' . $expected
			. ', got ' . \gettype($value)
		);
	}

	/**
	 * @param  string $path
	 * @param  string $key
	 * @return string path.key or key
	 */
	private static function fieldName(string $path, string $key): string
	{
		return $path === '' ? $key : $path . '.' . $key;
	}
}

// __END__
