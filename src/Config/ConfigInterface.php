<?php

declare(strict_types=1);

namespace gullevek\AmazonIncentives\Config;

interface ConfigInterface
{
	/**
	 * @return string Returns current set endpoint, without https://
	 *                If a non default port was set, it is included as host:port
	 */
	public function getEndpoint(): string;

	/**
	 * @return string Endpoint host name only, without port and scheme
	 */
	public function getEndpointHost(): string;

	/**
	 * @return string Full base url for requests including scheme, without trailing slash
	 */
	public function getEndpointUrl(): string;

	/**
	 * @return bool True if plain http endpoints are allowed
	 */
	public function getAllowInsecure(): bool;

	/**
	 * @param  bool            $allow_insecure Allow http endpoints (local mock servers only)
	 * @return ConfigInterface                 Class interface (self)
	 */
	public function setAllowInsecure(bool $allow_insecure): ConfigInterface;

	/**
	 * @return bool True if non Amazon endpoint hosts are allowed (also true if insecure is allowed)
	 */
	public function getAllowCustomEndpoint(): bool;

	/**
	 * @param  bool            $allow_custom_endpoint Allow non Amazon endpoint hosts
	 * @return ConfigInterface                        Class interface (self)
	 */
	public function setAllowCustomEndpoint(bool $allow_custom_endpoint): ConfigInterface;

	/**
	 * @return bool True if the endpoint is one of the Amazon Incentives API hosts
	 */
	public function isAmazonEndpoint(): bool;

	/**
	 * @return string Region for the endpoint, eg us-east-1
	 */
	public function getRegion(): string;

	/**
	 * Check the config before a request is sent
	 *
	 * @param  bool $needs_currency True for requests that send the currency
	 * @return void
	 *
	 * @throws \gullevek\AmazonIncentives\Exceptions\AmazonErrors C003/FAILURE/InvalidConfig
	 */
	public function validate(bool $needs_currency = false): void;

	/**
	 * @return float Total request timeout in seconds
	 */
	public function getTimeout(): float;

	/**
	 * @return float Connect timeout in seconds
	 */
	public function getConnectTimeout(): float;

	/**
	 * @param  float           $timeout         Total request timeout in seconds, must be > 0
	 * @param  float|null      $connect_timeout Connect timeout in seconds, must be > 0,
	 *                                          if null the current value is kept
	 * @return ConfigInterface                  Class interface (self)
	 */
	public function setTimeout(float $timeout, ?float $connect_timeout = null): ConfigInterface;

	/**
	 * @param  string          $endpoint Full endpoint url with https://
	 * @return ConfigInterface           Class interface (self)
	 */
	public function setEndpoint(string $endpoint): ConfigInterface;

	/**
	 * @return string Current access key
	 */
	public function getAccessKey(): string;

	/**
	 * @param  string          $key Access Key to set
	 * @return ConfigInterface      Class interface (self)
	 */
	public function setAccessKey(string $key): ConfigInterface;

	/**
	 * @return string Current secret key
	 */
	public function getSecret(): string;

	/**
	 * @param  string          $secret Secret key to set
	 * @return ConfigInterface         Class interface (self)
	 */
	public function setSecret(string $secret): ConfigInterface;

	/**
	 * @return string Current set currency
	 */
	public function getCurrency(): string;

	/**
	 * @param  string          $currency Currency to set (eg USD, JPY, etc)
	 * @return ConfigInterface           Class interface (self)
	 */
	public function setCurrency(string $currency): ConfigInterface;

	/**
	 * @return string Current set partner id
	 */
	public function getPartner(): string;

	/**
	 * @param  string          $partner Partner id to set
	 * @return ConfigInterface          Class interface (self)
	 */
	public function setPartner(string $partner): ConfigInterface;

	/**
	 * @return bool Current set debug flag as bool
	 */
	public function getDebug(): bool;

	/**
	 * @param  bool            $debug Set debug flag as bool
	 * @return ConfigInterface        Class interface (self)
	 */
	public function setDebug(bool $debug): ConfigInterface;
}

// __END__
