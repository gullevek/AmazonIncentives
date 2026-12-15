<?php

declare(strict_types=1);

namespace test\phpUnit\Support;

use gullevek\AmazonIncentives\Client\ClientInterface;

/**
 * Client stub: returns a fixed JSON response for every request and records
 * the requests. For tests that need an exact response payload
 * (FakeClient builds responses with the AgcodMockServer instead).
 */
final class StubClient implements ClientInterface
{
	/** @var string */
	private $response;
	/** @var array<int,array{url:string,headers:array<mixed>,params:array<mixed>|string}> */
	public $requests = [];

	/**
	 * @param array<mixed> $response Response data, returned JSON encoded
	 */
	public function __construct(array $response)
	{
		$this->response = (string)json_encode($response);
	}

	/**
	 * @param  string              $url
	 * @param  array<mixed>        $headers
	 * @param  array<mixed>|string $params
	 * @return string
	 */
	public function request(string $url, array $headers, $params): string
	{
		$this->requests[] = ['url' => $url, 'headers' => $headers, 'params' => $params];
		return $this->response;
	}
}

// __END__
