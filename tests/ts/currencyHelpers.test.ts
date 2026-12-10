import { describe, expect, it } from 'vitest';
import {
	buildCurrencyEditHref,
	type CurrencyRow,
	formatLastSyncDisplay,
	prepareSetBaseRequest,
	reconcileConversionPair,
	resolveDefaultConversionPair,
	resolveReturnToUrl,
	selectSelectableCurrencies,
	toCsrfSource,
} from '@/lib/currencyHelpers';

const makeRow = (code: string, overrides: Partial<CurrencyRow> = {}): CurrencyRow => ({
	id: `id-${code.toLowerCase()}`,
	code,
	title: code,
	symbol: code,
	minorUnits: 2,
	exchangeRate: '1.00000000',
	spreadPercent: '0.00',
	roundingIncrement: 1,
	rateSource: 'ecb',
	isBase: false,
	isActive: true,
	sortOrder: 10,
	...overrides,
});

describe('Currency workspace helpers', () => {
	it('extracts csrf and workspace objects cleanly in toCsrfSource()', () => {
		expect(toCsrfSource(undefined)).toBeUndefined();
		expect(toCsrfSource(null)).toBeUndefined();

		const extracted = toCsrfSource({
			csrf: { name: 'TOKEN123', value: 'abc' },
			workspace: { csrf: { name: 'WS', value: 'xyz' } },
		});
		expect(extracted).toEqual({
			csrf: { name: 'TOKEN123', value: 'abc' },
			workspace: { csrf: { name: 'WS', value: 'xyz' } },
		});

		const ignored = toCsrfSource({
			csrf: 'invalid-string',
			workspace: 42,
		});
		expect(ignored).toEqual({ csrf: undefined, workspace: undefined });
	});

	it('validates same-origin URL and builds POST payloads in prepareSetBaseRequest()', () => {
		const csrf = { name: 'TOKEN_XYZ', value: 'secret-value' };

		expect(prepareSetBaseRequest('https://evil.example/currency/set-base/', 'USD', csrf, '/admin/currency/')).toBeNull();
		expect(prepareSetBaseRequest('javascript:alert(1)', 'USD', csrf, '/admin/currency/')).toBeNull();
		expect(prepareSetBaseRequest('/processwire/setup/currency/set-base/', '', csrf, '/admin/currency/')).toBeNull();

		const request = prepareSetBaseRequest(
			'/processwire/setup/currency/set-base/',
			'USD',
			csrf,
			'/processwire/setup/currency/'
		);
		expect(request).toEqual({
			url: '/processwire/setup/currency/set-base/',
			payload: {
				TOKEN_XYZ: 'secret-value',
				code: 'USD',
				return_to: '/processwire/setup/currency/',
			},
		});
	});

	it('constructs encoded same-origin edit links and rejects unsafe edit bases', () => {
		expect(buildCurrencyEditHref('', 'abc')).toBe('');
		expect(buildCurrencyEditHref('/setup/currency/edit/', '')).toBe('');
		expect(buildCurrencyEditHref('https://attacker.invalid/edit/', '123')).toBe('');
		expect(buildCurrencyEditHref('/setup/currency/edit/', 'uuid 1/2')).toBe(
			'/setup/currency/edit/?id=uuid%201%2F2'
		);
	});

	it('selects active currencies with graceful fallback and resolves default conversion pairs', () => {
		const mixed = [
			makeRow('EUR', { isBase: true, isActive: true }),
			makeRow('USD', { isActive: false }),
			makeRow('TRY', { isActive: true }),
		];
		expect(selectSelectableCurrencies(mixed).map((c) => c.code)).toEqual(['EUR', 'TRY']);
		expect(resolveDefaultConversionPair(mixed, 'EUR')).toEqual({ fromCode: 'EUR', toCode: 'TRY' });

		const onlyInactive = [
			makeRow('USD', { isActive: false }),
			makeRow('GBP', { isActive: false }),
		];
		expect(selectSelectableCurrencies(onlyInactive).map((c) => c.code)).toEqual(['USD', 'GBP']);
		expect(resolveDefaultConversionPair(onlyInactive)).toEqual({ fromCode: 'USD', toCode: 'GBP' });
		expect(resolveDefaultConversionPair([], undefined)).toEqual({ fromCode: 'EUR', toCode: 'EUR' });
	});

	it('reconciles converter selections cleanly when currencies are added or deactivated', () => {
		const activeRows = [
			makeRow('EUR', { isBase: true, isActive: true }),
			makeRow('USD', { isActive: true }),
			makeRow('GBP', { isActive: true }),
		];

		expect(reconcileConversionPair(activeRows, 'USD', 'GBP', 'EUR')).toEqual({
			fromCode: 'USD',
			toCode: 'GBP',
		});

		expect(reconcileConversionPair(activeRows, 'JPY', 'CHF', 'EUR')).toEqual({
			fromCode: 'EUR',
			toCode: 'USD',
		});

		expect(reconcileConversionPair(activeRows, 'USD', 'CHF', 'EUR')).toEqual({
			fromCode: 'USD',
			toCode: 'EUR',
		});

		expect(reconcileConversionPair([], 'EUR', 'USD', 'EUR')).toEqual({
			fromCode: 'EUR',
			toCode: 'USD',
		});

		// Falls back to first selectable currency when preferredBaseCode is not in the selectable list
		expect(resolveDefaultConversionPair(activeRows, 'JPY')).toEqual({
			fromCode: 'EUR',
			toCode: 'USD',
		});
		expect(reconcileConversionPair(activeRows, 'CHF', 'NOK', 'JPY')).toEqual({
			fromCode: 'EUR',
			toCode: 'USD',
		});
	});

	it('resolves return-to URL in Node fallback and browser window.location contexts', () => {
		expect(resolveReturnToUrl('/61admin/setup/currency/')).toBe('/61admin/setup/currency/');
		expect(resolveReturnToUrl('')).toBe('');

		const origWindow = (globalThis as Record<string, unknown>).window;
		try {
			(globalThis as Record<string, unknown>).window = {
				location: { pathname: '/61admin/setup/currency/currencies/', search: '?ws=1' },
			};
			expect(resolveReturnToUrl('/61admin/setup/currency/')).toBe('/61admin/setup/currency/currencies/?ws=1');
		} finally {
			if (origWindow === undefined) {
				delete (globalThis as Record<string, unknown>).window;
			} else {
				(globalThis as Record<string, unknown>).window = origWindow;
			}
		}
	});

	it('formats last synchronization timestamps cleanly into date and time parts', () => {
		expect(formatLastSyncDisplay(undefined)).toEqual({ date: '', time: '' });
		expect(formatLastSyncDisplay('')).toEqual({ date: '', time: '' });
		expect(formatLastSyncDisplay('2026-12-10 01:30:18')).toEqual({
			date: '2026-12-10',
			time: '01:30:18',
		});
		expect(formatLastSyncDisplay('2026-12-10T01:30:18Z')).toEqual({
			date: '2026-12-10',
			time: '01:30:18',
		});
		expect(formatLastSyncDisplay('2026-12-10')).toEqual({
			date: '2026-12-10',
			time: '',
		});
	});
});
