<?php

declare(strict_types=1);

namespace Totoglu\Currency\Value;

/**
 * Immutable HTTP response envelope returned by `HttpTransportInterface::get()`.
 */
final readonly class HttpResponse
{
	/**
	 * @param array<string, string> $headers
	 */
	public function __construct(
		public int $statusCode,
		public array $headers,
		public string $body,
	) {
	}

	public function isSuccess(): bool
	{
		return $this->statusCode >= 200 && $this->statusCode < 300;
	}
}
