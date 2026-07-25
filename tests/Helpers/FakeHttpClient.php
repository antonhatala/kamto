<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class FakeHttpClient implements ClientInterface
{
	private int $index = 0;

	/** @var list<RequestInterface> */
	public array $requests = [];

	/** @param list<int|Throwable|ResponseInterface> $responses */
	public function __construct(
		private readonly array $responses,
	) {
	}

	public function sendRequest(RequestInterface $request): ResponseInterface
	{
		$this->requests[] = $request;

		if (!array_key_exists($this->index, $this->responses)) {
			throw new RuntimeException('FakeHttpClient: no response configured for call #' . $this->index);
		}

		$response = $this->responses[$this->index++];

		if ($response instanceof Throwable) {
			throw $response;
		}

		return $response instanceof ResponseInterface ? $response : new Response($response);
	}
}
