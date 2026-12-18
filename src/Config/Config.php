<?php

declare(strict_types=1);

namespace gullevek\AmazonIncentives\Config;

use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

class Config implements ConfigInterface
{
	/** @var string Default scheme used for all endpoints */
	public const DEFAULT_SCHEME = 'https';
	/** @var string Region used for custom (non Amazon) endpoints */
	public const DEFAULT_REGION = 'us-east-1';
	/**
	 * Amazon Incentives API hosts (live and sandbox/gamma) and their region
	 *
	 * @var array<string,string>
	 */
	public const HOST_REGIONS = [
		// North America (US, CA, MX)
		'agcod-v2.amazon.com' => 'us-east-1',
		'agcod-v2-gamma.amazon.com' => 'us-east-1',
		// Europe and Asia (IT, ES, DE, FR, UK, TR, UAE, KSA, PL, NL, SE)
		'agcod-v2-eu.amazon.com' => 'eu-west-1',
		'agcod-v2-eu-gamma.amazon.com' => 'eu-west-1',
		// Far East (JP, AU, SG)
		'agcod-v2-fe.amazon.com' => 'us-west-2',
		'agcod-v2-fe-gamma.amazon.com' => 'us-west-2',
	];
	/**
	 * Valid currencies per region
	 *
	 * @var array<string,array<int,string>>
	 */
	public const REGION_CURRENCIES = [
		'us-east-1' => ['USD', 'CAD', 'MXN'],
		'eu-west-1' => ['EUR', 'GBP', 'TRY', 'AED', 'SAR', 'PLN', 'SEK'],
		'us-west-2' => ['JPY', 'AUD', 'SGD'],
	];
	/** @var string Error code for invalid configuration */
	public const ERROR_CODE = 'C003';
	/** @var string Error type for invalid configuration */
	public const ERROR_TYPE = 'InvalidConfig';
	/** @var float Default total request timeout in seconds */
	public const DEFAULT_TIMEOUT = 30.0;
	/** @var float Default connect timeout in seconds */
	public const DEFAULT_CONNECT_TIMEOUT = 5.0;

	/** @var string Endpoint host (with :port if a non default port was given), without scheme */
	private $endpoint = '';
	/** @var string Endpoint host name only, without port and scheme */
	private $endpoint_host = '';
	/** @var string Scheme as given in the endpoint url (http or https) */
	private $endpoint_scheme = self::DEFAULT_SCHEME;
	/** @var bool If true plain http endpoints are allowed (local mock servers only) */
	private $allow_insecure = false;
	/** @var bool If true non Amazon endpoint hosts are allowed (mock servers, proxies) */
	private $allow_custom_endpoint = false;
	/** @var string Access Key */
	private $access_key = '';
	/** @var string Secret Key */
	private $secret_key = '';
	/** @var string Partner ID */
	private $partner_id = '';
	/** @var string Currency type as USD, JPY, etc */
	private $currency = '';
	/** @var bool Debug flag on or off */
	private $debug = false;
	/** @var float Total request timeout in seconds */
	private $timeout = self::DEFAULT_TIMEOUT;
	/** @var float Connect timeout in seconds */
	private $connect_timeout = self::DEFAULT_CONNECT_TIMEOUT;

	/**
	 * @param string|null $key      Access key
	 * @param string|null $secret   Secret Key
	 * @param string|null $partner  Partner ID
	 * @param string|null $endpoint Endpoing URL including https://
	 *                              Can include a port, eg http://localhost:8080
	 * @param string|null $currency Currency to use, see valid list on AWS documentation.
	 *                              valid names are like USD, JPY, etc
	 * @param bool|null   $debug    Debug flag
	 * @param bool|null   $allow_insecure Allow http:// endpoints, for local mock servers only.
	 *                              Never applied to *.amazon.com hosts
	 *
	 * Timeouts are read from _ENV AWS_GIFT_CARD_TIMEOUT and AWS_GIFT_CARD_CONNECT_TIMEOUT
	 * (seconds), or set with setTimeout()
	 *
	 * @throws \InvalidArgumentException if a timeout in _ENV is not a number larger than 0
	 */
	public function __construct(
		?string $key,
		?string $secret,
		?string $partner,
		?string $endpoint,
		?string $currency,
		?bool $debug,
		?bool $allow_insecure = null
	) {
		$this->setAccessKey($key ?: $this->envString('AWS_GIFT_CARD_KEY'));
		$this->setSecret($secret ?: $this->envString('AWS_GIFT_CARD_SECRET'));
		$this->setPartner($partner ?: $this->envString('AWS_GIFT_CARD_PARTNER_ID'));
		$this->setEndpoint($endpoint ?: $this->envString('AWS_GIFT_CARD_ENDPOINT'));
		$this->setCurrency($currency ?: $this->envString('AWS_GIFT_CARD_CURRENCY'));
		$this->setDebug($debug ?: $this->envBool('AWS_DEBUG'));
		$this->setAllowInsecure($allow_insecure ?: $this->envBool('AWS_GIFT_CARD_ALLOW_INSECURE'));
		$this->setAllowCustomEndpoint($this->envBool('AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT'));
		$this->setTimeout(
			$this->envFloat('AWS_GIFT_CARD_TIMEOUT') ?? self::DEFAULT_TIMEOUT,
			$this->envFloat('AWS_GIFT_CARD_CONNECT_TIMEOUT') ?? self::DEFAULT_CONNECT_TIMEOUT
		);
	}

	/**
	 * Read a number from _ENV
	 *
	 * @param  string     $key Key to read from _ENV
	 * @return float|null      Value as float, null if not set or empty
	 *
	 * @throws \InvalidArgumentException if set but not numeric
	 */
	private function envFloat(string $key): ?float
	{
		$value = $_ENV[$key] ?? null;
		if ($value === null || $value === '') {
			return null;
		}
		if (!\is_numeric($value)) {
			throw new \InvalidArgumentException($key . ' must be a number in seconds');
		}
		return (float)$value;
	}

	/**
	 * Read a string value from _ENV
	 *
	 * @param  string $key Key to read from _ENV
	 * @return string      Value if set and a non empty string, else empty string
	 */
	private function envString(string $key): string
	{
		return !empty($_ENV[$key]) && \is_string($_ENV[$key]) ? $_ENV[$key] : '';
	}

	/**
	 * Read a flag from _ENV
	 *
	 * @param  string $key Key to read from _ENV
	 * @return bool        True if set and not empty (not '', '0', 0, false)
	 */
	private function envBool(string $key): bool
	{
		return !empty($_ENV[$key]);
	}

	/**
	 * @return string Returns current set endpoint, without https://
	 *                If a non default port was set, it is included as host:port
	 *                This is also the value used for the signed host header
	 */
	public function getEndpoint(): string
	{
		return $this->endpoint;
	}

	/**
	 * @return string Endpoint host name only, without port and scheme
	 */
	public function getEndpointHost(): string
	{
		return $this->endpoint_host;
	}

	/**
	 * Full base url for requests, without trailing slash.
	 * Always https, unless insecure was allowed, the endpoint was given as http://
	 * and the host is not an amazon.com host
	 *
	 * @return string Base url, eg https://agcod-v2-gamma.amazon.com
	 */
	public function getEndpointUrl(): string
	{
		if ($this->endpoint === '') {
			return '';
		}
		$scheme = self::DEFAULT_SCHEME;
		if (
			$this->allow_insecure === true &&
			$this->endpoint_scheme === 'http' &&
			!$this->isAmazonHost($this->endpoint_host)
		) {
			$scheme = 'http';
		}
		return $scheme . '://' . $this->endpoint;
	}

	/**
	 * @param  string          $endpoint Full endpoint url with https://
	 *                                   A port can be set, eg http://localhost:8080
	 * @return ConfigInterface           Class interface (self)
	 */
	public function setEndpoint(string $endpoint): ConfigInterface
	{
		$url = \parse_url($endpoint);
		$host = \is_array($url) && !empty($url['host']) ? \strtolower($url['host']) : '';
		$scheme = \is_array($url) && !empty($url['scheme']) ? \strtolower($url['scheme']) : self::DEFAULT_SCHEME;
		$port = \is_array($url) && !empty($url['port']) ? (int)$url['port'] : null;
		$this->endpoint_host = $host;
		$this->endpoint_scheme = $scheme;
		$this->endpoint = $host;
		// only add the port if it is not the default one for the given scheme
		if (
			$host !== '' && $port !== null &&
			!($scheme === 'https' && $port === 443) &&
			!($scheme === 'http' && $port === 80)
		) {
			$this->endpoint .= ':' . $port;
		}

		return $this;
	}

	/**
	 * @return bool True if plain http endpoints are allowed
	 */
	public function getAllowInsecure(): bool
	{
		return $this->allow_insecure;
	}

	/**
	 * @return bool True if non Amazon endpoint hosts are allowed.
	 *              Also true if insecure (http) endpoints are allowed
	 */
	public function getAllowCustomEndpoint(): bool
	{
		return $this->allow_custom_endpoint || $this->allow_insecure;
	}

	/**
	 * Allow endpoint hosts that are not Amazon Incentives API hosts,
	 * eg https mock servers or proxies. No currency/region check is done for them
	 *
	 * @param  bool            $allow_custom_endpoint Allow custom hosts
	 * @return ConfigInterface                        Class interface (self)
	 */
	public function setAllowCustomEndpoint(bool $allow_custom_endpoint): ConfigInterface
	{
		$this->allow_custom_endpoint = $allow_custom_endpoint;

		return $this;
	}

	/**
	 * @return bool True if the endpoint is one of the Amazon Incentives API hosts
	 */
	public function isAmazonEndpoint(): bool
	{
		return isset(self::HOST_REGIONS[$this->endpoint_host]);
	}

	/**
	 * Region for the endpoint, used for request signing.
	 * Custom endpoints use DEFAULT_REGION
	 *
	 * @return string Region, eg us-east-1
	 */
	public function getRegion(): string
	{
		return self::HOST_REGIONS[$this->endpoint_host] ?? self::DEFAULT_REGION;
	}

	/**
	 * Check the config before a request is sent
	 * - endpoint must be set
	 * - endpoint must be an Amazon host, unless custom endpoints are allowed
	 * - if a currency is needed: must be set, 3 upper case letters and
	 *   for Amazon hosts valid for the region
	 *
	 * @param  bool $needs_currency True for requests that send the currency (create gift card)
	 * @return void
	 *
	 * @throws AmazonErrors C003/FAILURE/InvalidConfig
	 */
	public function validate(bool $needs_currency = false): void
	{
		if ($this->endpoint === '') {
			throw self::configError('Endpoint is not set (AWS_GIFT_CARD_ENDPOINT)');
		}
		if (!$this->isAmazonEndpoint() && !$this->getAllowCustomEndpoint()) {
			throw self::configError(
				'Endpoint host \'' . $this->endpoint_host . '\' is not an Amazon Incentives API host, '
				. 'allow custom endpoints to use it (AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT)'
			);
		}
		if (!$needs_currency) {
			return;
		}
		if ($this->currency === '') {
			throw self::configError('Currency is not set (AWS_GIFT_CARD_CURRENCY)');
		}
		if (!\preg_match('/^[A-Z]{3}\z/', $this->currency)) {
			throw self::configError(
				'Currency \'' . $this->currency . '\' is not a valid currency code (3 upper case letters, eg USD)'
			);
		}
		if (!$this->isAmazonEndpoint()) {
			return;
		}
		$currencies = self::REGION_CURRENCIES[$this->getRegion()] ?? [];
		if (!\in_array($this->currency, $currencies, true)) {
			throw self::configError(
				'Currency \'' . $this->currency . '\' is not valid for endpoint ' . $this->endpoint_host
				. ' (' . $this->getRegion() . '), valid: ' . \implode(', ', $currencies)
			);
		}
	}

	/**
	 * @param  string       $message
	 * @return AmazonErrors
	 */
	private static function configError(string $message): AmazonErrors
	{
		return AmazonErrors::getError('FAILURE', self::ERROR_CODE, self::ERROR_TYPE, $message, 0);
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
	 * Set the request timeouts. On a timeout an AmazonErrors exception with
	 * T002/RESEND/Timeout is thrown
	 *
	 * @param  float           $timeout         Total request timeout in seconds, must be > 0
	 * @param  float|null      $connect_timeout Connect timeout in seconds, must be > 0,
	 *                                          if null the current value is kept
	 * @return ConfigInterface                  Class interface (self)
	 *
	 * @throws \InvalidArgumentException if a timeout is not larger than 0
	 */
	public function setTimeout(float $timeout, ?float $connect_timeout = null): ConfigInterface
	{
		if ($timeout <= 0 || ($connect_timeout !== null && $connect_timeout <= 0)) {
			throw new \InvalidArgumentException('Timeouts must be larger than 0 seconds');
		}
		$this->timeout = $timeout;
		if ($connect_timeout !== null) {
			$this->connect_timeout = $connect_timeout;
		}

		return $this;
	}

	/**
	 * Allow http:// endpoints. Only for testing against local mock servers.
	 * Is ignored for amazon.com hosts, those are always https
	 *
	 * @param  bool            $allow_insecure Allow http endpoints
	 * @return ConfigInterface                 Class interface (self)
	 */
	public function setAllowInsecure(bool $allow_insecure): ConfigInterface
	{
		$this->allow_insecure = $allow_insecure;

		return $this;
	}

	/**
	 * check if a host is an amazon.com host
	 *
	 * @param  string $host Host name to check
	 * @return bool         True for amazon.com or any sub domain of it
	 */
	private function isAmazonHost(string $host): bool
	{
		// fully qualified: avoids the namespace fallback branch for frameless functions (PHP 8.4+)
		return $host === 'amazon.com' ||
			\substr($host, -\strlen('.amazon.com')) === '.amazon.com';
	}

	/**
	 * @return string Current access key
	 */
	public function getAccessKey(): string
	{
		return $this->access_key;
	}

	/**
	 * @param  string          $key Access Key to set
	 * @return ConfigInterface      Class interface (self)
	 */
	public function setAccessKey(string $key): ConfigInterface
	{
		$this->access_key = $key;

		return $this;
	}

	/**
	 * @return string Current secret key
	 */
	public function getSecret(): string
	{
		return $this->secret_key;
	}

	/**
	 * @param  string          $secret Secret key to set
	 * @return ConfigInterface         Class interface (self)
	 */
	public function setSecret(string $secret): ConfigInterface
	{
		$this->secret_key = $secret;

		return $this;
	}

	/**
	 * @return string Current set currency
	 */
	public function getCurrency(): string
	{
		return $this->currency;
	}

	/**
	 * @param  string          $currency Currency to set (eg USD, JPY, etc)
	 *                                   Checked against the endpoint region in validate()
	 * @return ConfigInterface           Class interface (self)
	 */
	public function setCurrency(string $currency): ConfigInterface
	{
		$this->currency = $currency;

		return $this;
	}

	/**
	 * @return string Current set partner id
	 */
	public function getPartner(): string
	{
		return $this->partner_id;
	}

	/**
	 * @param  string          $partner Partner id to set
	 * @return ConfigInterface          Class interface (self)
	 */
	public function setPartner(string $partner): ConfigInterface
	{
		$this->partner_id = $partner;

		return $this;
	}

	/**
	 * @return bool Current set debug flag as bool
	 */
	public function getDebug(): bool
	{
		return $this->debug;
	}

	/**
	 * @param  bool            $debug Set debug flag as bool
	 * @return ConfigInterface        Class interface (self)
	 */
	public function setDebug(bool $debug): ConfigInterface
	{
		$this->debug = $debug;

		return $this;
	}
}

// __END__
