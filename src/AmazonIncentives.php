<?php

/*
 * Amazon Incentive Code
 * Amazon Gift Code on Demand
 */

namespace gullevek\AmazonIncentives;

use gullevek\AmazonIncentives\AWS\AWS;
use gullevek\AmazonIncentives\Client\ClientInterface;
use gullevek\AmazonIncentives\Config\Config;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;
use gullevek\AmazonIncentives\Debug\AmazonDebug;
use gullevek\AmazonIncentives\Response\ResponseValue;

final class AmazonIncentives
{
	/**
	 * @var Config
	 */
	private $config;
	/**
	 * @var ClientInterface|null Optional client to use for all requests
	 */
	private $client = null;
	/** @var int Attempts per request, 1: no retry */
	private $retry_attempts = 1;
	/** @var float Seconds to wait before the first retry */
	private $retry_wait = 10.0;
	/** @var float Factor for the wait time of each further retry */
	private $retry_backoff = 2.0;
	/** @var (callable(float): void)|null Waits the given seconds, null: usleep */
	private $retry_sleep = null;

	/**
	 * AmazonGiftCode constructor.
	 *
	 * @param string|null $key      Account key
	 * @param string|null $secret   Secret key
	 * @param string|null $partner  Partner ID
	 * @param string|null $endpoint Endpoint URL including https://
	 * @param string|null $currency Currency type. Eg USD, JPY, etc
	 * @param bool|null $debug      Debug flag
	 * @param bool|null $allow_insecure Allow http:// endpoints (local mock servers only)
	 */
	public function __construct(
		?string $key = null,
		?string $secret = null,
		?string $partner = null,
		?string $endpoint = null,
		?string $currency = null,
		?bool $debug = null,
		?bool $allow_insecure = null
	) {
		// load AWS settings
		// fail here if settings missing
		$this->config = new Config($key, $secret, $partner, $endpoint, $currency, $debug, $allow_insecure);
		// init debug
		AmazonDebug::setDebug($this->config->getDebug());
	}

	// *********************************************************************
	// PRIVATE HELPER METHODS
	// *********************************************************************

	/**
	 * Run a request, retry it on errors with status RESEND (T001 throttling, T002 timeout,
	 * F400 temporarily unavailable) if retries are set with setRetry().
	 * Other errors and the error of the last attempt are thrown
	 *
	 * @template T
	 * @param  callable(): T $request
	 * @param  int           $attempt Current attempt, starts with 1
	 * @param  float|null    $wait    Seconds to wait before the next attempt, null: the retry wait
	 * @return T
	 *
	 * @throws AmazonErrors
	 */
	private function withRetry(callable $request, int $attempt = 1, ?float $wait = null)
	{
		$wait = $wait ?? $this->retry_wait;
		try {
			return $request();
		} catch (AmazonErrors $e) {
			$error = AmazonErrors::decodeExceptionMessage($e->getMessage());
			if ($attempt >= $this->retry_attempts || $error['status'] !== ResponseValue::STATUS_RESEND) {
				throw $e;
			}
			AmazonDebug::writeLog(['retry' => ['attempt' => $attempt, 'code' => $error['code'], 'wait' => $wait]]);
			if ($this->retry_sleep !== null) {
				($this->retry_sleep)($wait);
			} else {
				\usleep((int)\round($wait * 1000000));
			}
			return $this->withRetry($request, $attempt + 1, $wait * $this->retry_backoff);
		}
	}
	// *********************************************************************
	// PUBLIC METHODS
	// *********************************************************************

	/**
	 * Buy a gift card
	 *
	 * @param  float       $value               Amount to purchase a gift card
	 *                                          in currency value
	 * @param  string|null $creation_request_id Override automatically created request id
	 *                                          If not set will create a new one, or
	 *                                          return data for created one.
	 *                                          Retries (setRetry) use the same id
	 * @return Response\CreateResponse Returns new created response object or
	 *                                 previous created if creation_request_id was used
	 *
	 * @throws AmazonErrors
	 */
	public function buyGiftCard(float $value, ?string $creation_request_id = null): Response\CreateResponse
	{
		// created once here: a retry with the same id returns the same gift card instead of a new one
		$creation_request_id = $creation_request_id ?: \uniqid($this->config->getPartner() . '_');
		return $this->withRetry(fn() => $this->newAWS()->getCode($value, $creation_request_id));
	}


	/**
	 * Cancel a previous created gift card, if within the time frame
	 *
	 * @param string $creation_request_id Previous created request id from buyGiftCard
	 * @param string $gift_card_id        Previous gift card id from buyGiftCard (gcId)
	 * @return Response\CancelResponse Returns the cancled request object
	 *
	 * @throws AmazonErrors
	 */
	public function cancelGiftCard(string $creation_request_id, string $gift_card_id): Response\CancelResponse
	{
		return $this->withRetry(fn() => $this->newAWS()->cancelCode($creation_request_id, $gift_card_id));
	}

	/**
	 * Gets the current funds in this account
	 *
	 * @return Response\CreateBalanceResponse Returns the account funds object
	 *
	 * @throws AmazonErrors
	 */
	public function getAvailableFunds(): Response\CreateBalanceResponse
	{
		return $this->withRetry(fn() => $this->newAWS()->getBalance());
	}

	/**
	 * AmazonIncentives creates own client and returns it as static object
	 *
	 * @param string|null $key      Account key
	 * @param string|null $secret   Secret key
	 * @param string|null $partner  Partner ID
	 * @param string|null $endpoint Endpoint URL including https://
	 * @param string|null $currency Currency type. Eg USD, JPY, etc
	 * @param bool|null $debug      Debug flag
	 * @param bool|null $allow_insecure Allow http:// endpoints (local mock servers only)
	 * @return AmazonIncentives     self class
	 */
	public static function make(
		?string $key = null,
		?string $secret = null,
		?string $partner = null,
		?string $endpoint = null,
		?string $currency = null,
		?bool $debug = null,
		?bool $allow_insecure = null
	): AmazonIncentives {
		return new static($key, $secret, $partner, $endpoint, $currency, $debug, $allow_insecure);
	}

	/**
	 * Set a client to use for all requests instead of the default curl Client.
	 * Use this to inject a fake client in tests. Set to null to reset.
	 *
	 * @param  ClientInterface|null $client Client to use
	 * @return AmazonIncentives             self class
	 */
	public function setClient(?ClientInterface $client): AmazonIncentives
	{
		$this->client = $client;
		return $this;
	}

	/**
	 * Set request timeouts, overrides AWS_GIFT_CARD_TIMEOUT and AWS_GIFT_CARD_CONNECT_TIMEOUT.
	 * Defaults: 30 seconds total, 5 seconds connect.
	 * On a timeout an AmazonErrors exception with T002/RESEND/Timeout is thrown,
	 * resend with the same creation request id.
	 *
	 * @param  float            $timeout         Total request timeout in seconds, must be > 0
	 * @param  float|null       $connect_timeout Connect timeout in seconds, must be > 0,
	 *                                           if null the current value is kept
	 * @return AmazonIncentives                  self class
	 *
	 * @throws \InvalidArgumentException if a timeout is not larger than 0
	 */
	public function setTimeout(float $timeout, ?float $connect_timeout = null): AmazonIncentives
	{
		$this->config->setTimeout($timeout, $connect_timeout);
		return $this;
	}

	/**
	 * Allow endpoint hosts that are not Amazon Incentives API hosts, eg https mock
	 * servers or proxies. Overrides AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT.
	 * Not needed for http endpoints, allow insecure implies custom endpoints.
	 * Without this, requests to unknown hosts throw C003/FAILURE/InvalidConfig
	 *
	 * @param  bool             $allow_custom_endpoint Allow custom hosts
	 * @return AmazonIncentives                        self class
	 */
	public function setAllowCustomEndpoint(bool $allow_custom_endpoint): AmazonIncentives
	{
		$this->config->setAllowCustomEndpoint($allow_custom_endpoint);
		return $this;
	}

	/**
	 * Retry requests that fail with status RESEND: T001 (throttling), T002 (timeout),
	 * F400 (temporarily unavailable). Default: no retry.
	 * buyGiftCard and cancelGiftCard retry with the same creation request id, so a retry
	 * returns the same gift card instead of creating a new one. Other errors are thrown
	 * at once, the error of the last attempt is thrown.
	 * Waits $wait seconds before the first retry, then $wait * $backoff, $wait * $backoff^2, ...
	 * (defaults: 10, 20, 40, ... seconds)
	 *
	 * @param  int                         $attempts Attempts per request including the first one,
	 *                                               1 turns retries off
	 * @param  float                       $wait     Seconds to wait before the first retry
	 * @param  float                       $backoff  Factor for each further wait, 1 for a constant wait
	 * @param  (callable(float): void)|null $sleep   Waits the given seconds, default usleep;
	 *                                               for tests or own wait handling
	 * @return AmazonIncentives                      self class
	 *
	 * @throws \InvalidArgumentException if attempts < 1, wait < 0 or backoff < 1
	 */
	public function setRetry(
		int $attempts,
		float $wait = 10.0,
		float $backoff = 2.0,
		?callable $sleep = null
	): AmazonIncentives {
		if ($attempts < 1) {
			throw new \InvalidArgumentException('Retry attempts must be at least 1');
		}
		if ($wait < 0) {
			throw new \InvalidArgumentException('Retry wait must not be negative');
		}
		if ($backoff < 1) {
			throw new \InvalidArgumentException('Retry backoff must be at least 1');
		}
		$this->retry_attempts = $attempts;
		$this->retry_wait = $wait;
		$this->retry_backoff = $backoff;
		$this->retry_sleep = $sleep;
		return $this;
	}

	/**
	 * wrapper to create new AWS class.
	 * used in all buy/cancel/get calss
	 *
	 * @return AWS Main AWS worker class
	 */
	public function newAWS(): AWS
	{
		return new AWS($this->config, $this->client);
	}

	/**
	 * Decodes the Exception message body
	 * Returns an array with code (Amazon error codes), type (Amazon error info)
	 * message (Amazon returned error message string)
	 *
	 * @param  string $message Exception message json string
	 * @return array<mixed>    Decoded with code, type, message fields
	 *
	 * @deprecated use \gullevek\AmazonIncentives\Exceptions\AmazonErrors::decodeExceptionMessage()
	 */
	public static function decodeExceptionMessage(string $message): array
	{
		\trigger_error(
			'Method decodeExceptionMessage(string $message) is deprecated, use '
			. '\gullevek\AmazonIncentives\Exceptions\AmazonErrors::decodeExceptionMessage()',
			E_USER_DEPRECATED
		);
		return AmazonErrors::decodeExceptionMessage($message);
	}

	// *********************************************************************
	// PUBLIC TEST METHODS
	// *********************************************************************

	/**
	 * Prints out ENV, CONFIG and KEY data
	 * This is for debug only, this will print out secrets.
	 * Use with care
	 *
	 * @return array<mixed>
	 */
	public function checkMe(): array
	{
		$data = [];

		$data['ENV'] = $_ENV;
		$data['CONFIG'] = $this->config;
		$data['KEY'] = $this->config->getAccessKey();

		return $data;
	}
}

// __END__
