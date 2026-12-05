<?php

declare(strict_types=1);

namespace Totoglu\Currency\Contract;

use Totoglu\Currency\Value\HttpResponse;

/**
 * Outbound HTTP transport seam enabling SSRF-guarded live fetches and deterministic offline test doubles.
 */
interface HttpTransportInterface
{
	/**
	 * Execute an outbound GET request and return the status code, normalized headers, and raw body.
	 *
	 * @param array<string, string> $headers
	 */
	public function get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse;
}
