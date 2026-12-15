<?php

declare(strict_types=1);

namespace gullevek\AmazonIncentives\Config;

class Config implements ConfigInterface
{
	/** @var string Default scheme used for all endpoints */
	public const DEFAULT_SCHEME = 'https';

	/** @var string Endpoint host (with :port if a non default port was given), without scheme */
	private $endpoint = '';
	/** @var string Endpoint host name only, without port and scheme */
	private $endpoint_host = '';
	/** @var string Scheme as given in the endpoint url (http or https) */
	private $endpoint_scheme = self::DEFAULT_SCHEME;
	/** @var bool If true plain http endpoints are allowed (local mock servers only) */
	private $allow_insecure = false;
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
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setAccessKey(($key) ?: $this->parseEnv('AWS_GIFT_CARD_KEY'));
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setSecret(($secret) ?: $this->parseEnv('AWS_GIFT_CARD_SECRET'));
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setPartner(($partner) ?: $this->parseEnv('AWS_GIFT_CARD_PARTNER_ID'));
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setEndpoint(($endpoint) ?: $this->parseEnv('AWS_GIFT_CARD_ENDPOINT'));
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setCurrency(($currency) ?: $this->parseEnv('AWS_GIFT_CARD_CURRENCY'));
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setDebug(($debug) ?: $this->parseEnv('AWS_DEBUG'));
		/**
		 * @psalm-suppress InvalidScalarArgument
		 * @phpstan-ignore-next-line
		 */
		$this->setAllowInsecure(($allow_insecure) ?: $this->parseEnv('AWS_GIFT_CARD_ALLOW_INSECURE'));
	}

	/**
	 * string key to search, returns entry from _ENV
	 * if not matchin key, returns empty
	 *
	 * @param  string       $key To search in _ENV array
	 * @return string|bool       Returns either string or true/false (DEBUG flag)
	 */
	private function parseEnv(string $key)
	{
		$return = '';
		switch ($key) {
			case 'AWS_DEBUG':
			case 'AWS_GIFT_CARD_ALLOW_INSECURE':
				$return = !empty($_ENV[$key]) ? true : false;
				break;
			case 'AWS_GIFT_CARD_KEY':
			case 'AWS_GIFT_CARD_SECRET':
			case 'AWS_GIFT_CARD_PARTNER_ID':
			case 'AWS_GIFT_CARD_ENDPOINT':
			case 'AWS_GIFT_CARD_CURRENCY':
				$return = !empty($_ENV[$key]) && is_string($_ENV[$key]) ?
					$_ENV[$key] : '';
				break;
			// parseEnv is private and only called with the keys above
			// @codeCoverageIgnoreStart
			default:
				break;
			// @codeCoverageIgnoreEnd
		}
		return $return;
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
		// TODO: check valid endpoint + set region
		$url = parse_url($endpoint);
		$host = is_array($url) && !empty($url['host']) ? strtolower($url['host']) : '';
		$scheme = is_array($url) && !empty($url['scheme']) ? strtolower($url['scheme']) : self::DEFAULT_SCHEME;
		$port = is_array($url) && !empty($url['port']) ? (int)$url['port'] : null;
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
		return $host === 'amazon.com' ||
			substr($host, -strlen('.amazon.com')) === '.amazon.com';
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
	 * @return ConfigInterface           Class interface (self)
	 */
	public function setCurrency(string $currency): ConfigInterface
	{
		// TODO: check currency valid + currenc valid for region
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
