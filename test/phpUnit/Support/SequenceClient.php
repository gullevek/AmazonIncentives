<?php

declare(strict_types=1);

namespace test\phpUnit\Support;

use gullevek\AmazonIncentives\Client\ClientInterface;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

/**
 * Client that throws the given errors for the first requests, then passes the
 * requests to a FakeClient (AgcodMockServer). Records every request.
 * For retry tests: eg first a timeout (T002), then success
 */
final class SequenceClient implements ClientInterface
{
	/** @var array<int,array{status:string,code:string,type:string}> errors still to throw */
	private $errors;
	/** @var FakeClient */
	private $fake;
	/** @var array<int,array{url:string,body:string}> */
	public $requests = [];

	/**
	 * @param array<int,array{status:string,code:string,type:string}> $errors errors for the first requests
	 * @param FakeClient|null                                         $fake   handles the requests after them
	 */
	public function __construct(array $errors, ?FakeClient $fake = null)
	{
		$this->errors = $errors;
		$this->fake = $fake ?? new FakeClient();
	}

	/**
	 * @param  string              $url
	 * @param  array<mixed>        $headers
	 * @param  array<mixed>|string $params
	 * @return string
	 */
	public function request(string $url, array $headers, $params): string
	{
		$this->requests[] = ['url' => $url, 'body' => (string)(is_string($params) ? $params : json_encode($params))];
		$error = array_shift($this->errors);
		if ($error !== null) {
			throw AmazonErrors::getError($error['status'], $error['code'], $error['type'], 'sequence error', 0);
		}
		/** @var array<int,string> $headers */
		return $this->fake->request($url, $headers, $params);
	}
}

// __END__
