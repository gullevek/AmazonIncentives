<?php

declare(strict_types=1);

namespace test\phpUnit\Support;

/**
 * Local TCP socket that accepts connections (kernel backlog) but never answers.
 * Requests against it run into the curl timeout, used for timeout tests
 * without network or sleeping mock servers.
 */
final class SilentServer
{
	/** @var resource */
	private $socket;
	/** @var string host:port */
	private $address;

	/**
	 * @throws \RuntimeException if no local socket can be opened
	 */
	public function __construct()
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		if ($socket === false) {
			throw new \RuntimeException('Cannot open local socket: ' . $errstr);
		}
		$this->socket = $socket;
		$this->address = (string)stream_socket_get_name($socket, false);
	}

	/**
	 * @return string host:port, eg 127.0.0.1:45678
	 */
	public function getAddress(): string
	{
		return $this->address;
	}

	/**
	 * close the socket
	 *
	 * @return void
	 */
	public function close(): void
	{
		if (is_resource($this->socket)) {
			fclose($this->socket);
		}
	}

	public function __destruct()
	{
		$this->close();
	}
}

// __END__
