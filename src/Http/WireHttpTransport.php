<?php

declare(strict_types=1);

namespace Totoglu\Currency\Http;

use ProcessWire\Wire;
use ProcessWire\WireHttp;
use Totoglu\Currency\Contract\HttpTransportInterface;
use Totoglu\Currency\Value\HttpResponse;

/**
 * SSRF-guarded ProcessWire `WireHttp` transport enforcing HTTPS-only public endpoints and safe redirects.
 */
final class WireHttpTransport extends Wire implements HttpTransportInterface
{
	private const int MAX_REDIRECTS = 3;
	public const int MAX_RESPONSE_BYTES = 5_242_880;

	/**
	 * @param (\Closure(string): list<string>)|null $dnsResolver Optional DNS resolver override for deterministic SSRF tests.
	 */
	public function __construct(
		private readonly ?\Closure $dnsResolver = null,
	) {
		parent::__construct();
	}

	/**
	 * @param array<string, string> $headers
	 */
	public function get(string $url, array $headers = [], int $timeoutSeconds = 10): HttpResponse
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \RuntimeException('Outbound HTTPS requests are disabled in demo mode.');
		}
		if (!function_exists('curl_init')) {
			throw new \RuntimeException('PHP cURL extension (ext-curl) is required for IP-pinned outbound HTTPS requests.');
		}

		$currentUrl = trim($url);
		$boundedTimeout = max(1, min(60, $timeoutSeconds));
		$initialOrigin = null;
		$activeHeaders = $headers;

		for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
			$resolved = self::validateAndResolvePublicHttpsUrl($currentUrl, $this->dnsResolver, false);
			$currentOrigin = $resolved['host'] . ':' . $resolved['port'];
			if ($initialOrigin === null) {
				$initialOrigin = $currentOrigin;
			} elseif ($currentOrigin !== $initialOrigin) {
				foreach ($activeHeaders as $headerName => $_headerVal) {
					$normalizedName = strtolower(trim((string) preg_replace('/[\r\n:]/', '', (string) $headerName)));
					if (in_array($normalizedName, ['authorization', 'cookie', 'proxy-authorization'], true)) {
						unset($activeHeaders[$headerName]);
					}
				}
			}

			$http = new WireHttp();
			$this->wire($http);
			$http->setTimeout($boundedTimeout);

			foreach ($activeHeaders as $name => $value) {
				$cleanName = (string) preg_replace('/[\r\n:]/', '', $name);
				$cleanVal = (string) preg_replace('/[\r\n]/', '', $value);
				if ($cleanName !== '') {
					$http->setHeader($cleanName, $cleanVal);
				}
			}

			$writeBuffer = '';
			$exceededCap = false;
			$sendOptions = $this->buildSendOptions(
				$resolved['host'],
				$resolved['port'],
				$resolved['ips'],
				$boundedTimeout,
				$writeBuffer,
				$exceededCap
			);
			$body = $http->get($resolved['url'], [], $sendOptions);
			if ($exceededCap) {
				throw new \RuntimeException('HTTPS response exceeded maximum allowed size of 5 MiB.');
			}

			$status = (int) $http->getHttpCode();
			$rawHeaders = $http->getResponseHeaders();
			$normalizedHeaders = [];

			if (is_array($rawHeaders)) {
				foreach ($rawHeaders as $k => $v) {
					if (is_string($k) && is_scalar($v)) {
						$normalizedHeaders[strtolower($k)] = (string) $v;
					}
				}
			}

			if ($status >= 300 && $status < 400 && isset($normalizedHeaders['location'])) {
				$nextUrl = trim($normalizedHeaders['location']);
				if ($nextUrl === '') {
					throw new \RuntimeException('Received empty redirect Location header.');
				}
				if (str_starts_with($nextUrl, '//')) {
					$nextUrl = 'https:' . $nextUrl;
				} elseif (str_starts_with($nextUrl, '/')) {
					$hostPart = filter_var($resolved['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
						? "[{$resolved['host']}]"
						: $resolved['host'];
					$portPart = $resolved['port'] !== 443 ? ':' . $resolved['port'] : '';
					$nextUrl = 'https://' . $hostPart . $portPart . $nextUrl;
				} elseif (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $nextUrl) !== 1) {
					throw new \RuntimeException('Unsupported relative redirect Location header.');
				}
				$currentUrl = $nextUrl;
				continue;
			}

			if ($body === false && $status === 0) {
				$rawErr = $http->getError();
				$err = trim(is_array($rawErr) ? implode('; ', $rawErr) : (string) $rawErr);
				throw new \RuntimeException($err !== '' ? $err : "HTTPS request failed for '{$resolved['url']}'.");
			}

			$responseBody = $body === true ? $writeBuffer : (is_string($body) ? $body : '');
			if (strlen($responseBody) > self::MAX_RESPONSE_BYTES) {
				throw new \RuntimeException('HTTPS response exceeded maximum allowed size of 5 MiB.');
			}

			return new HttpResponse(
				statusCode: $status,
				headers: $normalizedHeaders,
				body: $responseBody,
			);
		}

		throw new \RuntimeException('Exceeded maximum HTTPS redirect hops.');
	}

	/**
	 * Throw when `$url` is not a valid `https://` URL resolving exclusively to public routable `A` and `AAAA` IPs.
	 *
	 * @param (\Closure(string): list<string>)|null $dnsResolver
	 */
	public static function assertSafePublicHttpsUrl(string $url, ?\Closure $dnsResolver = null): void
	{
		self::validateAndResolvePublicHttpsUrl($url, $dnsResolver, true);
	}

	/**
	 * Validate that `$url` uses `https://`, contains no embedded credentials, and resolves solely to public `A` and `AAAA` IP addresses.
	 *
	 * @param (\Closure(string): list<string>)|null $dnsResolver
	 */
	public static function isSafePublicHttpsUrl(string $url, ?\Closure $dnsResolver = null): bool
	{
		try {
			self::validateAndResolvePublicHttpsUrl($url, $dnsResolver, true);

			return true;
		} catch (\InvalidArgumentException) {
			return false;
		}
	}

	/**
	 * @param list<string> $ips
	 * @return array<string, mixed>
	 */
	private function buildSendOptions(
		string $host,
		int $port,
		array $ips,
		int $timeoutSeconds,
		string &$writeBuffer,
		bool &$exceededCap,
	): array {
		if (!function_exists('curl_init')) {
			throw new \RuntimeException('PHP cURL extension (ext-curl) is required for IP-pinned outbound HTTPS requests.');
		}

		$connectTimeoutMs = min(5, $timeoutSeconds) * 1000;
		$totalTimeoutMs = $timeoutSeconds * 1000;
		$curlOpts = [
			CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
			CURLOPT_TIMEOUT_MS => $totalTimeoutMs,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_ENCODING => '',
			CURLOPT_WRITEFUNCTION => static function (\CurlHandle $_ch, string $chunk) use (&$writeBuffer, &$exceededCap): int {
				$len = strlen($chunk);
				if (strlen($writeBuffer) + $len > self::MAX_RESPONSE_BYTES) {
					$exceededCap = true;

					return 0;
				}
				$writeBuffer .= $chunk;

				return $len;
			},
		];

		if (defined('CURLOPT_PROTOCOLS_STR')) {
			$curlOpts[(int) constant('CURLOPT_PROTOCOLS_STR')] = 'https';
		} elseif (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
			$curlOpts[(int) constant('CURLOPT_PROTOCOLS')] = (int) constant('CURLPROTO_HTTPS');
		}

		if (filter_var($host, FILTER_VALIDATE_IP) === false && $ips !== []) {
			$resolveIps = [];
			$hasV4 = false;
			$hasV6 = false;
			foreach ($ips as $ip) {
				if (str_contains($ip, ':')) {
					$hasV6 = true;
					$resolveIps[] = "[{$ip}]";
				} else {
					$hasV4 = true;
					$resolveIps[] = $ip;
				}
			}
			$curlOpts[CURLOPT_RESOLVE] = ["{$host}:{$port}:" . implode(',', $resolveIps)];
			if ($hasV4 && !$hasV6) {
				$curlOpts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
			} elseif ($hasV6 && !$hasV4) {
				$curlOpts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V6;
			}
		}

		return [
			'use' => ['curl'],
			'followRedirects' => false,
			'curl_setopt' => $curlOpts,
		];
	}

	/**
	 * @param (\Closure(string): list<string>)|null $dnsResolver
	 * @return array{url: string, host: string, port: int, ips: list<string>}
	 */
	private static function validateAndResolvePublicHttpsUrl(
		string $url,
		?\Closure $dnsResolver = null,
		bool $includeAaaa = true,
	): array {
		$trimmed = trim($url);
		if ($trimmed === '' || str_contains($trimmed, '\\') || preg_match('/[\x00-\x20\x7F]/', $trimmed) === 1) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
		}

		$parsed = parse_url($trimmed);
		if (!is_array($parsed)) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
		}

		$scheme = isset($parsed['scheme']) && is_string($parsed['scheme']) ? strtolower($parsed['scheme']) : '';
		$host = isset($parsed['host']) && is_string($parsed['host']) ? strtolower(trim($parsed['host'], "[] \t\r\n")) : '';
		if (
			$scheme !== 'https'
			|| $host === ''
			|| str_ends_with($host, '.')
			|| str_contains($host, '..')
			|| isset($parsed['user'])
			|| isset($parsed['pass'])
		) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
		}

		$port = isset($parsed['port']) ? (int) $parsed['port'] : 443;
		if ($port < 1 || $port > 65535) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request with invalid TCP port.');
		}

		if (self::isForbiddenHostname($host)) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			if (!self::isPublicRoutableIp($host)) {
				throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
			}

			return [
				'url' => $trimmed,
				'host' => $host,
				'port' => $port,
				'ips' => [$host],
			];
		}

		if (preg_match('/^(?=.{1,253}\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) !== 1) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
		}

		$ips = self::resolveHostIps($host, $dnsResolver, $includeAaaa);
		if ($ips === []) {
			throw new \InvalidArgumentException('Refusing outbound HTTP request to unresolvable host.');
		}

		foreach ($ips as $ip) {
			if (!self::isPublicRoutableIp($ip)) {
				throw new \InvalidArgumentException('Refusing outbound HTTP request to non-HTTPS or private/loopback address.');
			}
		}

		return [
			'url' => $trimmed,
			'host' => $host,
			'port' => $port,
			'ips' => $ips,
		];
	}

	private static function isForbiddenHostname(string $host): bool
	{
		if (in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost', 'ip6-loopback'], true)) {
			return true;
		}

		foreach (['.localhost', '.local', '.internal', '.localdomain', '.home.arpa', '.test', '.invalid', '.onion'] as $suffix) {
			if (str_ends_with($host, $suffix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve public candidate IPs using the OS resolver (`gethostbynamel`) first to avoid `libresolv` IPv6 UDP stalls.
	 *
	 * @param (\Closure(string): list<string>)|null $dnsResolver
	 * @return list<string>
	 */
	private static function resolveHostIps(string $host, ?\Closure $dnsResolver = null, bool $includeAaaa = true): array
	{
		if ($dnsResolver !== null) {
			$resolved = $dnsResolver($host);
			$customIps = [];
			foreach ($resolved as $ip) {
				if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
					$customIps[] = $ip;
				}
			}

			return array_values(array_unique($customIps));
		}

		$ips = [];
		if (function_exists('gethostbynamel')) {
			$v4 = @gethostbynamel($host);
			if (is_array($v4)) {
				foreach ($v4 as $addr) {
					if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
						$ips[] = $addr;
					}
				}
			}
		}

		// Always validate AAAA records on standalone safety checks or when IPv4 resolution yields none;
		// live cURL fetches with IPv4 candidates pin CURL_IPRESOLVE_V4 + CURLOPT_RESOLVE to avoid FPM AAAA stalls.
		if (($includeAaaa || $ips === []) && function_exists('dns_get_record') && defined('DNS_AAAA')) {
			$records = @dns_get_record($host, DNS_AAAA);
			if (is_array($records)) {
				foreach ($records as $record) {
					if (isset($record['ipv6']) && is_string($record['ipv6']) && filter_var($record['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}

		return array_values(array_unique($ips));
	}

	/**
	 * Enforce public-routable IPv4/IPv6 checks including CGNAT, documentation/TEST-NET blocks,
	 * multicast, ULA, 6to4, Teredo, ORCHID, benchmarking, site-local, NAT64, and link-local ranges.
	 */
	private static function isPublicRoutableIp(string $ip): bool
	{
		if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
			return false;
		}

		$packed = @inet_pton($ip);
		if ($packed === false) {
			return false;
		}

		// Unwrap IPv4-mapped IPv6 (::ffff:a.b.c.d) to canonical IPv4 before checking flags/CIDRs
		if (strlen($packed) === 16 && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
			$mappedV4 = @inet_ntop(substr($packed, 12, 4));
			if ($mappedV4 === false) {
				return false;
			}
			$ip = $mappedV4;
			$packed = substr($packed, 12, 4);
		}

		if (strlen($packed) === 4) {
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
				return false;
			}
			$unpacked = unpack('N', $packed);
			$addr = is_array($unpacked) ? (int) ($unpacked[1] ?? 0) : 0;
			// Block 0.0.0.0/8, CGNAT 100.64.0.0/10, 192.0.0.0/24, TEST-NET-1/2/3, 6to4 relay 192.88.99.0/24,
			// benchmarking 198.18.0.0/15, multicast 224.0.0.0/4, and reserved 240.0.0.0/4.
			if (
				($addr & 0xFF000000) === 0x00000000
				|| ($addr & 0xFFC00000) === 0x64400000
				|| ($addr & 0xFFFFFF00) === 0xC0000000
				|| ($addr & 0xFFFFFF00) === 0xC0000200
				|| ($addr & 0xFFFFFF00) === 0xC0586300
				|| ($addr & 0xFFFE0000) === 0xC6120000
				|| ($addr & 0xFFFFFF00) === 0xC6336400
				|| ($addr & 0xFFFFFF00) === 0xCB007100
				|| ($addr & 0xE0000000) === 0xE0000000
			) {
				return false;
			}

			return true;
		}

		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
			return false;
		}

		$firstByte = ord($packed[0]);
		// Enforce IANA Global Unicast 2000::/3 (blocks ::/96, ::ffff:0:0:0/96, 64:ff9b::/96,
		// 100::/64, fc00::/7, fe80::/10, fec0::/10, ff00::/8, and all non-global prefixes).
		if (($firstByte & 0xE0) !== 0x20) {
			return false;
		}
		$byte3 = ord($packed[3]);
		// Reject special-purpose 2000::/3 sub-ranges: 2001::/32 (Teredo), 2001:2::/48 (benchmarking),
		// 2001:10::/28 & 2001:20::/28 (ORCHID/v2), 2001:db8::/32 (doc), 2002::/16 (6to4), 3fff::/20 (doc).
		if (
			substr($packed, 0, 4) === "\x20\x01\x00\x00"
			|| substr($packed, 0, 6) === "\x20\x01\x00\x02\x00\x00"
			|| (substr($packed, 0, 3) === "\x20\x01\x00" && (($byte3 & 0xF0) === 0x10 || ($byte3 & 0xF0) === 0x20))
			|| substr($packed, 0, 4) === "\x20\x01\x0d\xb8"
			|| substr($packed, 0, 2) === "\x20\x02"
			|| (substr($packed, 0, 2) === "\x3f\xff" && (ord($packed[2]) & 0xF0) === 0x00)
		) {
			return false;
		}

		return true;
	}
}
