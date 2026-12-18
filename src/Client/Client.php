<?php

declare(strict_types=1);

namespace gullevek\AmazonIncentives\Client;

use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use gullevek\AmazonIncentives\Config\Config;
use gullevek\AmazonIncentives\Debug\AmazonDebug;
use gullevek\AmazonIncentives\Handle\Json;

class Client implements ClientInterface
{
	/** @var int instead of JsonResponse::HTTP_OK */
	private const HTTP_OK = 200;

	/** @var float Total request timeout in seconds */
	private $timeout = Config::DEFAULT_TIMEOUT;
	/** @var float Connect timeout in seconds */
	private $connect_timeout = Config::DEFAULT_CONNECT_TIMEOUT;

	/**
	 * @param float $timeout         Total request timeout in seconds
	 * @param float $connect_timeout Connect timeout in seconds
	 */
	public function __construct(
		float $timeout = Config::DEFAULT_TIMEOUT,
		float $connect_timeout = Config::DEFAULT_CONNECT_TIMEOUT
	) {
		$this->timeout = $timeout;
		$this->connect_timeout = $connect_timeout;
	}

	/**
	 * @return float Total request timeout in seconds
	 */
	public function getTimeout(): float
	{
		return $this->timeout;
	}

	/**
	 * @return float Connect timeout in seconds
	 */
	public function getConnectTimeout(): float
	{
		return $this->connect_timeout;
	}

	/**
	 * Makes an request to the target url via curl
	 * Returns result as string (json)
	 *
	 * @param  string              $url     The URL being requested,
	 *                                      including domain and protocol
	 * @param  array<int,string>   $headers Headers to be used in the request
	 * @param  array<mixed>|string $params  Can be nested for arrays and hashes
	 * @return string                       Result as json string
	 */
	public function request(string $url, array $headers, $params): string
	{
		$handle = \curl_init($url);
		// curl_init only returns false on internal curl failures, cannot be triggered in tests
		// @codeCoverageIgnoreStart
		if ($handle === false) {
			// throw Error here with all codes
			throw AmazonErrors::getError(
				'FAILURE',
				'C001',
				'CurlInitError',
				'Failed to init curl with url: ' . $url,
				0
			);
		}
		// @codeCoverageIgnoreEnd
		\curl_setopt($handle, CURLOPT_POST, true);
		\curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
		// curl_setopt($handle, CURLOPT_FAILONERROR, true);
		\curl_setopt($handle, CURLOPT_POSTFIELDS, $params);
		\curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
		// millisecond timeouts, NOSIGNAL is needed for timeouts below one second
		\curl_setopt($handle, CURLOPT_NOSIGNAL, true);
		\curl_setopt($handle, CURLOPT_TIMEOUT_MS, (int)\round($this->timeout * 1000));
		\curl_setopt($handle, CURLOPT_CONNECTTIMEOUT_MS, (int)\round($this->connect_timeout * 1000));
		$result = \curl_exec($handle);

		if ($result === false) {
			$err = \curl_errno($handle);
			$message = \curl_error($handle);
			$this->handleCurlError($url, $err, $message);
		}

		return $this->processResponse(
			(string)$result,
			(int)\curl_getinfo($handle, CURLINFO_HTTP_CODE),
			\curl_errno($handle)
		);
	}

	/**
	 * Check the HTTP response. On a non 200 status the Amazon error data is
	 * extracted from the body and an AmazonErrors exception is thrown
	 *
	 * @param  string $result    Response body
	 * @param  int    $http_code HTTP status code
	 * @param  int    $err       Transport error number (curl errno), 0 if none
	 * @return string            Response body on HTTP 200
	 *
	 * @throws AmazonErrors
	 */
	protected function processResponse(string $result, int $http_code, int $err = 0): string
	{
		if ($http_code !== self::HTTP_OK) {
			AmazonDebug::writeLog(['CURL_REQUEST_RESULT' => $result]);
			// extract all the error codes from Amazon
			// note we do not care about result errors here, if json decode fails, just set to empty
			try {
				$result_ar = Json::jsonDecode($result);
			} catch (AmazonErrors $e) {
				$result_ar = [];
			}
			// if message is 'Rate exceeded', set different error
			if (($result_ar['message'] ?? '') === 'Rate exceeded') {
				$error_status = 'RESEND';
				$error_code = 'T001';
				$error_type = 'RateExceeded';
				$message = 'Rate exceeded';
			} else {
				// for all other error messages
				$error_status = !\is_array($result_ar['agcodResponse'] ?? null) ?
					'FAILURE' : (
						(
						!isset($result_ar['agcodResponse']['status']) ||
						!\is_string($result_ar['agcodResponse']['status'])
					) ?
						'FAILURE' : $result_ar['agcodResponse']['status']
					);
				$error_code = (
					!isset($result_ar['errorCode']) ||
					!\is_string($result_ar['errorCode'])
				) ?
					'E999' : $result_ar['errorCode'];
				$error_type = (
					!isset($result_ar['errorType']) ||
					!\is_string($result_ar['errorType'])
				) ?
					'OtherUnknownError' : $result_ar['errorType'];
				$message = (
					!isset($result_ar['message']) ||
					!\is_string($result_ar['message'])
				) ?
					'Unknown error occured' : $result_ar['message'];
			}
			// throw Error here with all codes
			throw AmazonErrors::getError(
				$error_status,
				$error_code,
				$error_type,
				$message,
				$err
			);
		}
		return $result;
	}

	/**
	 * handles any CURL errors and throws an error with the correct
	 * error message
	 *
	 * @param  string $url     The url that was originaly used
	 * @param  int    $errno   Error number from curl handler
	 * @param  string $message The error message string from curl
	 * @return void
	 */
	private function handleCurlError(string $url, int $errno, string $message): void
	{
		// timeout: the request might have been processed by Amazon, resend with
		// the same creation request id (idempotent) to get the result
		if ($errno === CURLE_OPERATION_TIMEOUTED) {
			throw AmazonErrors::getError(
				'RESEND',
				'T002',
				'Timeout',
				'Request to AWS timed out (' . $url . '). It might have been processed, '
					. 'resend with the same creation request id. [' . $message . ']',
				$errno
			);
		}
		switch ($errno) {
			case CURLE_COULDNT_CONNECT:
			case CURLE_COULDNT_RESOLVE_HOST:
				$message = 'Could not connect to AWS (' . $url . '). Please check your '
					. 'internet connection and try again. [' . $message . ']';
				break;
			// needs a TLS server with an untrusted certificate, cannot be triggered locally
			// @codeCoverageIgnoreStart
			case CURLE_SSL_PEER_CERTIFICATE:
				$message = 'Could not verify AWS SSL certificate. Please make sure '
					. 'that your network is not intercepting certificates. '
					. '(Try going to ' . $url . 'in your browser.) '
					. '[' . $message . ']';
				break;
			// @codeCoverageIgnoreEnd
			default:
				$message = 'Unexpected error communicating with AWS: ' . $message;
		}

		// throw an error like in the normal reqeust, but set to CURL error
		throw AmazonErrors::getError(
			'FAILURE',
			'C002',
			'CurlError',
			$message,
			$errno
		);
	}
}

// __END__
