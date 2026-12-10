import { sanitizeSameOriginUrl } from '@pw/react/core';
import type { CsrfTokenSource } from '@pw/react/hooks';

export interface CurrencyRow {
	id: string;
	code: string;
	title: string;
	symbol: string;
	minorUnits: number;
	exchangeRate: string;
	spreadPercent: string;
	roundingIncrement: number;
	rateSource: string;
	isBase: boolean;
	isActive: boolean;
	sortOrder: number;
}

export interface SetBaseRequest {
	url: string;
	payload: Record<string, string>;
}

export function toCsrfSource(source?: Record<string, unknown> | null): CsrfTokenSource | undefined {
	if (!source) {
		return undefined;
	}
	const csrf = (source.csrf && typeof source.csrf === 'object')
		? (source.csrf as CsrfTokenSource['csrf'])
		: undefined;
	const workspace = (source.workspace && typeof source.workspace === 'object')
		? (source.workspace as CsrfTokenSource['workspace'])
		: undefined;

	return { csrf, workspace };
}

export function resolveReturnToUrl(fallbackReturnTo: string): string {
	return typeof window !== 'undefined'
		? window.location.pathname + window.location.search
		: fallbackReturnTo;
}

export function prepareSetBaseRequest(
	setBaseUrl: string,
	code: string,
	csrf: { name: string; value: string },
	fallbackReturnTo: string
): SetBaseRequest | null {
	const safeUrl = sanitizeSameOriginUrl(setBaseUrl);
	if (!safeUrl || !code) {
		return null;
	}

	return {
		url: safeUrl,
		payload: {
			[csrf.name]: csrf.value,
			code,
			return_to: resolveReturnToUrl(fallbackReturnTo),
		},
	};
}

export function buildCurrencyEditHref(editBaseUrl: string, itemId: string): string {
	if (!editBaseUrl || !itemId) {
		return '';
	}

	return sanitizeSameOriginUrl(`${editBaseUrl}?id=${encodeURIComponent(itemId)}`);
}

export function selectSelectableCurrencies(currencies: readonly CurrencyRow[]): CurrencyRow[] {
	const active = currencies.filter((c) => c.isActive);

	return active.length > 0 ? active : [...currencies];
}

export function resolveDefaultConversionPair(
	currencies: readonly CurrencyRow[],
	preferredBaseCode?: string
): { fromCode: string; toCode: string } {
	const selectable = selectSelectableCurrencies(currencies);
	const normalizedPreferred = preferredBaseCode ? preferredBaseCode.trim().toUpperCase() : '';
	const fromCode =
		(normalizedPreferred && selectable.some((c) => c.code === normalizedPreferred)
			? normalizedPreferred
			: selectable[0]?.code) ||
		normalizedPreferred ||
		'EUR';
	const toCode = selectable.find((c) => c.code !== fromCode)?.code || fromCode;

	return { fromCode, toCode };
}

export function reconcileConversionPair(
	currencies: readonly CurrencyRow[],
	currentFrom: string,
	currentTo: string,
	preferredBaseCode?: string
): { fromCode: string; toCode: string } {
	const selectable = selectSelectableCurrencies(currencies);
	if (selectable.length === 0) {
		return { fromCode: currentFrom, toCode: currentTo };
	}

	const validCodes = new Set(selectable.map((c) => c.code));
	const defaults = resolveDefaultConversionPair(selectable, preferredBaseCode);
	const fromCode = validCodes.has(currentFrom) ? currentFrom : defaults.fromCode;
	const toCode = validCodes.has(currentTo)
		? currentTo
		: (selectable.find((c) => c.code !== fromCode)?.code || defaults.toCode);

	return { fromCode, toCode };
}

export function formatLastSyncDisplay(lastSyncAt?: string): { date: string; time: string } {
	const trimmed = typeof lastSyncAt === 'string' ? lastSyncAt.trim() : '';
	if (!trimmed) {
		return { date: '', time: '' };
	}

	const match = /^(\d{4}-\d{2}-\d{2})[T\s](\d{2}:\d{2}(?::\d{2})?)/.exec(trimmed);
	if (match) {
		return { date: match[1] ?? trimmed, time: match[2] ?? '' };
	}

	return { date: trimmed, time: '' };
}
