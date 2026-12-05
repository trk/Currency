<?php declare(strict_types=1);

namespace ProcessWire;

/**
 * Aegean Voyages — Visitor Currency Switcher Controller.
 *
 * Handles POST currency selection with CSRF validation, writes session +
 * HttpOnly SameSite=Lax cookie via VisitorCurrencyResolver, and renders an
 * accessible currency selector filtered by allowed storefront codes.
 */
$currency = Currency::requireInstance($wire);
$allowedCodes = $currency->resolveAllowedCurrencies(['EUR', 'USD', 'GBP', 'TRY'], activeOnly: true);
$options = $currency->currencyOptions($allowedCodes, activeOnly: true);

if ($input->requestMethod('POST') && $input->post->text('action') === 'switch_currency') {
	$session->CSRF->validate();
	$requested = strtoupper($input->post->text('currency_code'));
	if ($requested === 'RESET') {
		$currency->visitor()->clearActiveCurrency();
	} elseif (in_array($requested, $allowedCodes, true)) {
		$currency->setActiveCurrency($requested);
	}
	$session->location($page->url);
}

$activeCode = $currency->activeCurrency();
$weeklyPrice = $currency->money('14700.00', 'EUR');
$displayConversion = $currency->convert($weeklyPrice, $activeCode);
$displayLabel = $currency->format($displayConversion->converted);
