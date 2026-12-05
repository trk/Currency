<?php

declare(strict_types=1);

namespace Totoglu\Currency\Service;

use ProcessWire\Wire;
use ProcessWire\WireException;
use Totoglu\Currency\Value\Money;

/**
 * Resolves and persists the visitor's active display currency in session and HTTP cookie,
 * strictly validating against active currencies and `allow_visitor_override`.
 */
final class VisitorCurrencyResolver extends Wire
{
	private const string SESSION_NAMESPACE = 'Currency';
	private const string SESSION_KEY = 'visitor_currency';

	public function __construct(
		private readonly CurrencyConverter $converter,
	) {
		parent::__construct();
	}

	/**
	 * Resolve the current visitor's active display ISO 4217 currency code.
	 */
	public function activeCurrency(): string
	{
		$settings = $this->converter->settings();
		$baseCode = $this->converter->baseCurrency()->code;

		if (!$settings->allowVisitorOverride) {
			return $baseCode;
		}

		$activeCodes = $this->activeCodeMap();
		$sessionVal = strtoupper(trim((string) ($this->wire()->session->getFor(self::SESSION_NAMESPACE, self::SESSION_KEY) ?? '')));
		if ($sessionVal !== '' && isset($activeCodes[$sessionVal])) {
			return $sessionVal;
		}

		$cookieName = $settings->visitorCookieName;
		if ($cookieName !== '' && !CurrencyEntryGuard::isReservedCookieName($cookieName, CurrencyEntryGuard::reservedCookieNames($this->wire()))) {
			$rawCookie = $this->wire()->input->cookie->get($cookieName);
			$cookieVal = is_scalar($rawCookie) ? strtoupper(trim((string) $rawCookie)) : '';
			if ($cookieVal !== '' && isset($activeCodes[$cookieVal])) {
				return $cookieVal;
			}
		}

		return $baseCode;
	}

	/**
	 * Persist the visitor's selected active display currency into session and cookie.
	 */
	public function setActiveCurrency(string $code): string
	{
		$settings = $this->converter->settings();
		if (!$settings->allowVisitorOverride) {
			throw new WireException('Visitor display currency override is disabled in Currency settings.');
		}

		$cookieName = $settings->visitorCookieName;
		if ($cookieName !== '' && CurrencyEntryGuard::isReservedCookieName($cookieName, CurrencyEntryGuard::reservedCookieNames($this->wire()))) {
			throw new WireException("Visitor currency cookie name '{$cookieName}' collides with a reserved session, CSRF, or browser-prefixed cookie.");
		}

		$upper = Money::normalizeCurrencyCode($code);
		$activeCodes = $this->activeCodeMap();
		if (!isset($activeCodes[$upper])) {
			throw new \InvalidArgumentException("Currency '{$upper}' is not an active Currency option.");
		}

		$this->wire()->session->setFor(self::SESSION_NAMESPACE, self::SESSION_KEY, $upper);
		if ($cookieName !== '' && (PHP_SAPI === 'cli' || !headers_sent())) {
			$this->wire()->input->cookie->set($cookieName, $upper, [
				'age' => $settings->visitorCookieDays * 86400,
				'path' => $this->cookiePath(),
				'domain' => null,
				'secure' => (bool) $this->wire()->config->https,
				'httponly' => true,
				'samesite' => 'Lax',
				'fallback' => false,
			]);
		}

		return $upper;
	}

	public function clearActiveCurrency(): void
	{
		$settings = $this->converter->settings();
		$this->wire()->session->removeFor(self::SESSION_NAMESPACE, self::SESSION_KEY);
		$cookieName = $settings->visitorCookieName;
		if (
			$cookieName !== ''
			&& !CurrencyEntryGuard::isReservedCookieName($cookieName, CurrencyEntryGuard::reservedCookieNames($this->wire()))
			&& (PHP_SAPI === 'cli' || !headers_sent())
		) {
			$this->wire()->input->cookie->set($cookieName, null, [
				'path' => $this->cookiePath(),
				'domain' => null,
				'secure' => (bool) $this->wire()->config->https,
				'httponly' => true,
				'samesite' => 'Lax',
				'fallback' => false,
			]);
		}
	}

	private function cookiePath(): string
	{
		$root = trim((string) $this->wire()->config->urls->root);

		return $root !== '' ? $root : '/';
	}

	/**
	 * @return array<string, true>
	 */
	private function activeCodeMap(): array
	{
		$map = [];
		foreach ($this->converter->activeCurrencies() as $def) {
			$map[$def->code] = true;
		}

		return $map;
	}
}
