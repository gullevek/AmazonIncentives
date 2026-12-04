<?php

declare(strict_types=1);

namespace test\phpUnit\Support;

use gullevek\AmazonIncentives\Client\Client;
use test\mockServer\AgcodMockServer;

/**
 * In process fake client: no network, no curl.
 * Sends the fully built and signed request to the AgcodMockServer and runs the
 * answer through the same response/error handling as the real curl Client.
 *
 * Usage:
 *   $fake = new FakeClient();
 *   $agcod = AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'https://agcod-v2-gamma.amazon.com', 'JPY')
 *     ->setClient($fake);
 */
class FakeClient extends Client
{
	/** @var AgcodMockServer */
	private $server;
	/** @var array<int,array{url:string,headers:array<string,string>,body:string,status:int,response:string}> */
	public $requests = [];

	/**
	 * @param AgcodMockServer|null $server Mock to use, default mock-key/mock-secret/JPY
	 */
	public function __construct(?AgcodMockServer $server = null)
	{
		$this->server = $server ?? new AgcodMockServer();
	}

	/**
	 * @param  string              $url
	 * @param  array<int,string>   $headers
	 * @param  array<mixed>|string $params
	 * @return string
	 */
	public function request(string $url, array $headers, $params): string
	{
		$body = is_string($params) ? $params : http_build_query($params);
		$header_list = [];
		foreach ($headers as $header) {
			[$name, $value] = array_pad(explode(':', $header, 2), 2, '');
			$header_list[strtolower(trim($name))] = trim($value);
		}
		// curl sets the host header from the url (host + non default port)
		$host = (string)parse_url($url, PHP_URL_HOST);
		$port = parse_url($url, PHP_URL_PORT);
		$header_list['host'] = $host . ($port ? ':' . $port : '');

		$response = $this->server->handle('POST', (string)parse_url($url, PHP_URL_PATH), $header_list, $body);
		$this->requests[] = [
			'url' => $url,
			'headers' => $header_list,
			'body' => $body,
			'status' => $response['status'],
			'response' => $response['body'],
		];
		return $this->processResponse($response['body'], $response['status']);
	}
}

// __END__
