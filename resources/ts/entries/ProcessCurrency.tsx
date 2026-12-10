import type * as ReactTypes from 'react';
import {
	Link,
	registerIslands,
	registerPages,
	router,
	sanitizeSameOriginUrl,
	useEffect,
	usePage,
	useRef,
	useState,
} from '@pw/react/core';
import { fetchGatewayJson, getCsrfToken, useTranslations } from '@pw/react/hooks';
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
} from '../lib/currencyHelpers';
import {
	AppShell,
	type AppShellNavSection,
	type AppShellRecordHeaderProps,
	type WorkspaceSharedContext,
} from '@pw/react/layout';
import {
	Alert,
	Badge,
	Button,
	buttonVariants,
	Card,
	CardContent,
	CardDescription,
	CardHeader,
	CardTitle,
	ConfirmDialog,
	Input,
	Label,
	StatCard,
	Switch,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableHeader,
	TableRow,
} from '@pw/react/ui';
import { ComboboxFieldControl, SchemaField } from '@pw/react/fields';
import { DataViewport, type DataViewportProps } from '@pw/react/viewports';

interface CurrencyTelemetry {
	baseCode?: string;
	baseSymbol?: string;
	baseTitle?: string;
	activeCount?: number;
	totalCount?: number;
	activeProvider?: string;
	autoSyncEnabled?: boolean;
	lastSyncAt?: string;
	lastSyncProvider?: string;
	lastSyncStatus?: string;
	historyCount?: number;
	currencies?: CurrencyRow[];
}

interface ConvertPreviewData {
	originalFormatted: string;
	convertedFormatted: string;
	original?: { amountMinor?: number; amountMajor?: string; currency?: string; minorUnits?: number };
	converted?: { amountMinor?: number; amountMajor?: string; currency?: string; minorUnits?: number };
	fxRate: string;
	provider: string;
	effectiveDate: string;
	spreadApplied: boolean;
}

interface CollectionMeta {
	title: string;
	addLabel?: string;
	addHref?: string;
	canSync?: boolean;
}

interface WorkspaceProps {
	workspace?: WorkspaceSharedContext;
	demoMode?: boolean;
	activeTab: string;
	baseUrl: string;
	editBaseUrl: string;
	syncUrl: string;
	convertUrl: string;
	canManage?: boolean;
	sections?: AppShellNavSection[];
	collectionMeta?: CollectionMeta | null;
	telemetry?: CurrencyTelemetry;
	viewport?: Record<string, unknown> | null;
	[key: string]: unknown;
}

interface CurrencyActionBarProps {
	itemId: string;
	code: string;
	setBaseUrl: string;
	returnUrl?: string;
}

function postSetBase(
	setBaseUrl: string,
	code: string,
	csrf: { name: string; value: string },
	fallbackReturnTo: string,
	onError: (message: string) => void,
	onFinish: () => void,
	fallbackErrorMessage: string
): boolean {
	const request = prepareSetBaseRequest(setBaseUrl, code, csrf, fallbackReturnTo);
	if (!request) {
		return false;
	}

	router.post(
		request.url,
		request.payload,
		{
			preserveScroll: true,
			onError: (errors) => {
				const first = Object.values(errors)[0];
				onError(typeof first === 'string' && first ? first : fallbackErrorMessage);
			},
			onHttpException: () => {
				onError(fallbackErrorMessage);
				return false;
			},
			onNetworkError: () => {
				onError(fallbackErrorMessage);
				return false;
			},
			onFinish,
		}
	);

	return true;
}

function CurrencyWorkspace(props: WorkspaceProps) {
	const { t } = useTranslations('ProcessCurrency');
	const sections = props.sections ?? [];
	const csrfSource = toCsrfSource(props);
	const csrf = getCsrfToken(csrfSource);
	const tel = props.telemetry ?? {};
	const currencies = tel.currencies ?? [];
	const selectableCurrencies = selectSelectableCurrencies(currencies);

	const { fromCode: defaultFrom, toCode: defaultTo } = resolveDefaultConversionPair(
		selectableCurrencies,
		tel.baseCode
	);

	const [amount, setAmount] = useState('100.00');
	const [fromCode, setFromCode] = useState(() => (selectableCurrencies.length > 0 ? defaultFrom : ''));
	const [toCode, setToCode] = useState(() => (selectableCurrencies.length > 0 ? defaultTo : ''));
	const [histDate, setHistDate] = useState('');
	const [applySpread, setApplySpread] = useState(true);
	const [converting, setConverting] = useState(false);
	const [convertError, setConvertError] = useState('');
	const [convertResult, setConvertResult] = useState<ConvertPreviewData | null>(null);
	const [syncing, setSyncing] = useState(false);
	const [actionError, setActionError] = useState('');
	const convertAbortRef = useRef<AbortController | null>(null);

	useEffect(() => {
		setActionError('');
		setConvertError('');
		if (props.activeTab !== 'overview') {
			convertAbortRef.current?.abort();
			setConverting(false);
			setConvertResult(null);
		}
	}, [props.activeTab]);

	useEffect(() => {
		return () => {
			convertAbortRef.current?.abort();
		};
	}, []);

	const { fromCode: resolvedFromCode, toCode: resolvedToCode } =
		selectableCurrencies.length > 0
			? reconcileConversionPair(selectableCurrencies, fromCode, toCode, tel.baseCode)
			: { fromCode: '', toCode: '' };

	const handleSyncNow = () => {
		const safeSyncUrl = sanitizeSameOriginUrl(props.syncUrl);
		if (!safeSyncUrl || syncing) {
			return;
		}
		convertAbortRef.current?.abort();
		setConverting(false);
		setSyncing(true);
		setActionError('');
		const returnTo = resolveReturnToUrl(props.baseUrl);
		router.post(
			safeSyncUrl,
			{
				[csrf.name]: csrf.value,
				return_to: returnTo,
			},
			{
				preserveScroll: true,
				onSuccess: () => {
					setConvertResult(null);
					setConvertError('');
				},
				onError: (errors) => {
					const first = Object.values(errors)[0];
					setActionError(
						typeof first === 'string' && first
							? first
							: t('workspace.syncFailed')
					);
				},
				onHttpException: () => {
					setActionError(t('workspace.syncFailed'));
					return false;
				},
				onNetworkError: () => {
					setActionError(t('workspace.syncFailed'));
					return false;
				},
				onFinish: () => setSyncing(false),
			}
		);
	};

	const handleConvertSubmit = async (e: ReactTypes.FormEvent<HTMLFormElement>) => {
		e.preventDefault();
		if (amount.trim() === '' || selectableCurrencies.length === 0 || !resolvedFromCode || !resolvedToCode) {
			return;
		}
		const safeConvertUrl = sanitizeSameOriginUrl(props.convertUrl);
		if (!safeConvertUrl) {
			return;
		}

		convertAbortRef.current?.abort();
		const controller = new AbortController();
		convertAbortRef.current = controller;

		setConverting(true);
		setConvertError('');

		const res = await fetchGatewayJson<{ ok?: boolean; data?: ConvertPreviewData; error?: string }>(
			safeConvertUrl,
			{
				method: 'POST',
				csrfSource,
				signal: controller.signal,
				payload: {
					amount: amount.trim(),
					from: resolvedFromCode,
					to: resolvedToCode,
					date: histDate.trim(),
					apply_spread: applySpread,
				},
			}
		);

		if (controller.signal.aborted || convertAbortRef.current !== controller) {
			return;
		}

		setConverting(false);
		if (!res.ok || !res.data?.ok || !res.data.data) {
			setConvertError(res.data?.error || res.error || t('workspace.convertFailed'));
			setConvertResult(null);
			return;
		}

		setConvertResult(res.data.data);
	};

	const handleSwap = () => {
		setFromCode(resolvedToCode);
		setToCode(resolvedFromCode);
	};

	const buildRecordHeader = (): AppShellRecordHeaderProps | undefined => {
		if (props.activeTab === 'overview') {
			const safeAddHref = props.canManage ? sanitizeSameOriginUrl(props.editBaseUrl) : '';

			return {
				title: t('workspace.title'),
				showHeadButtonsPortal: false,
				actions: (
					<div className="flex flex-wrap items-center gap-2">
						{props.canManage ? (
							<Button
								type="button"
								variant="outline"
								size="sm"
								icon="refresh"
								disabled={syncing}
								aria-busy={syncing}
								data-currency-sync-btn=""
								onClick={handleSyncNow}
							>
								{syncing ? t('workspace.syncing') : t('workspace.syncNow')}
							</Button>
						) : null}
						{safeAddHref ? (
							<Link href={safeAddHref} className={buttonVariants({ size: 'sm' })}>
								{t('workspace.addCurrency')}
							</Link>
						) : null}
					</div>
				),
			};
		}

		const meta = props.collectionMeta;
		if (!meta) {
			return undefined;
		}
		const safeAddHref = meta.addHref ? sanitizeSameOriginUrl(meta.addHref) : '';

		return {
			title: meta.title,
			showHeadButtonsPortal: false,
			actions: (
				<div className="flex flex-wrap items-center gap-2">
					{meta.canSync ? (
						<Button
							type="button"
							variant="outline"
							size="sm"
							icon="refresh"
							disabled={syncing}
							aria-busy={syncing}
							data-currency-sync-btn=""
							onClick={handleSyncNow}
						>
							{syncing ? t('workspace.syncing') : t('workspace.syncNow')}
						</Button>
					) : null}
					{safeAddHref ? (
						<Link
							href={safeAddHref}
							data-currency-add-btn=""
							className={buttonVariants({ size: 'sm' })}
						>
							{meta.addLabel || t('workspace.addCurrency')}
						</Link>
					) : null}
				</div>
			),
		};
	};

	return (
		<AppShell
			workspace={props.workspace}
			title={t('workspace.title')}
			icon="coins"
			sections={sections}
			activeNav={props.activeTab}
			recordHeader={buildRecordHeader()}
		>
			<div className="flex flex-col gap-6" data-currency-workspace-root="">
				{actionError ? (
					<Alert variant="destructive" className="mb-4">
						{actionError}
					</Alert>
				) : null}

				{props.activeTab === 'overview' ? (
					<div className="flex flex-col gap-6">
						<div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
							<StatCard
								label={t('workspace.statBaseCurrency')}
								value={
									tel.baseCode
										? `${tel.baseCode}${tel.baseSymbol ? ` (${tel.baseSymbol})` : ''}`
										: '—'
								}
								caption={t('workspace.statBaseCaption', { title: tel.baseTitle || '—' })}
								icon="star"
							/>
							<StatCard
								label={t('workspace.statActiveCurrencies')}
								value={String(tel.activeCount ?? 0)}
								caption={t('workspace.statActiveCaption', { total: tel.totalCount ?? 0 })}
								icon="coins"
							/>
							<StatCard
								label={t('workspace.statProvider')}
								value={(tel.activeProvider || 'ecb').toUpperCase()}
								caption={
									tel.autoSyncEnabled
										? t('workspace.statProviderAuto')
										: t('workspace.statProviderManual')
								}
								icon="arrows-exchange"
							/>
							{(() => {
								const lastSync = formatLastSyncDisplay(tel.lastSyncAt);
								const historyCaption = t('workspace.statHistoryCaption', { count: tel.historyCount ?? 0 });

								return (
									<StatCard
										label={t('workspace.statLastSync')}
										value={lastSync.date || t('workspace.statLastSyncNever')}
										caption={lastSync.time ? `${lastSync.time} · ${historyCaption}` : historyCaption}
										icon="clock"
									/>
								);
							})()}
						</div>

						<div className="grid gap-6 xl:grid-cols-3">
							<Card className="min-w-0 xl:col-span-2">
								<CardHeader>
									<CardTitle id="currency-active-table-title">{t('workspace.tableTitle')}</CardTitle>
								</CardHeader>
								<CardContent>
									{currencies.length === 0 ? (
										<p className="text-sm text-muted-foreground">{t('workspace.noCurrencies')}</p>
									) : (
										<Table aria-labelledby="currency-active-table-title">
											<TableHeader>
												<TableRow>
													<TableHead>{t('workspace.colCode')}</TableHead>
													<TableHead>{t('workspace.colName')}</TableHead>
													<TableHead className="text-right">{t('workspace.colRate')}</TableHead>
													<TableHead>{t('workspace.colSource')}</TableHead>
												</TableRow>
											</TableHeader>
											<TableBody>
												{currencies.map((row) => {
													const editHref = buildCurrencyEditHref(props.editBaseUrl, row.id);

													return (
														<TableRow key={row.id}>
															<TableCell className="font-mono font-semibold">
																<div className="flex flex-wrap items-center gap-1.5">
																	{editHref ? (
																		<Link
																			href={editHref}
																			className="rounded-sm font-semibold text-primary-ink underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1"
																		>
																			{row.code}
																		</Link>
																	) : (
																		<span>{row.code}</span>
																	)}
																	<span className="text-muted-foreground">{row.symbol}</span>
																	{row.isBase ? (
																		<Badge variant="primary">
																			<span aria-hidden="true">★</span> {t('workspace.badgeBase')}
																		</Badge>
																	) : null}
																</div>
															</TableCell>
															<TableCell>{row.title}</TableCell>
															<TableCell className="text-right font-mono tabular-nums">{row.exchangeRate}</TableCell>
															<TableCell>
																<Badge variant="outline">
																	{row.rateSource === 'auto'
																		? t('workspace.sourceAuto')
																		: row.rateSource === 'manual'
																			? t('workspace.sourceManual')
																			: row.rateSource.toUpperCase()}
																</Badge>
															</TableCell>
														</TableRow>
													);
												})}
											</TableBody>
										</Table>
									)}
								</CardContent>
							</Card>

							<Card className="min-w-0" data-currency-converter-card="">
								<CardHeader>
									<CardTitle>{t('workspace.converterTitle')}</CardTitle>
									<CardDescription>{t('workspace.converterDesc')}</CardDescription>
								</CardHeader>
								<CardContent>
									<form onSubmit={(e) => void handleConvertSubmit(e)} className="flex flex-col gap-4">
										<div className="flex flex-col gap-1.5">
											<Label htmlFor="currency-calc-amount">{t('workspace.converterAmount')}</Label>
											<Input
												id="currency-calc-amount"
												type="text"
												inputMode="decimal"
												value={amount}
												onChange={(e: ReactTypes.ChangeEvent<HTMLInputElement>) =>
													setAmount(e.target.value)
												}
												className="font-mono"
											/>
										</div>

										<div className="grid grid-cols-1 items-end gap-2 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)]">
											<div className="flex min-w-0 flex-col gap-1.5">
												<Label htmlFor="currency-calc-from">{t('workspace.converterFrom')}</Label>
												<ComboboxFieldControl
													id="currency-calc-from"
													name="currency_calc_from"
													controlType="combobox"
													value={resolvedFromCode}
													disabled={selectableCurrencies.length === 0}
													onValueChange={(_name: string, nextVal: unknown) => {
														setFromCode(String(nextVal ?? ''));
														if (toCode !== resolvedToCode) {
															setToCode(resolvedToCode);
														}
													}}
													options={selectableCurrencies.map((c) => ({
														value: c.code,
														label: `${c.code} (${c.symbol})`,
													}))}
												/>
											</div>

											<Button
												type="button"
												variant="outline"
												size="icon"
												icon="arrows-exchange"
												className="justify-self-center sm:justify-self-auto"
												disabled={selectableCurrencies.length < 2}
												aria-label={t('workspace.converterSwap')}
												title={t('workspace.converterSwap')}
												onClick={handleSwap}
											/>

											<div className="flex min-w-0 flex-col gap-1.5">
												<Label htmlFor="currency-calc-to">{t('workspace.converterTo')}</Label>
												<ComboboxFieldControl
													id="currency-calc-to"
													name="currency_calc_to"
													controlType="combobox"
													value={resolvedToCode}
													disabled={selectableCurrencies.length === 0}
													onValueChange={(_name: string, nextVal: unknown) => {
														setToCode(String(nextVal ?? ''));
														if (fromCode !== resolvedFromCode) {
															setFromCode(resolvedFromCode);
														}
													}}
													options={selectableCurrencies.map((c) => ({
														value: c.code,
														label: `${c.code} (${c.symbol})`,
													}))}
												/>
											</div>
										</div>

										<div className="flex flex-col gap-1.5">
											<Label htmlFor="currency-calc-date">{t('workspace.converterDate')}</Label>
											<SchemaField
												field={{
													id: 'currency-calc-date',
													name: 'currency_calc_date',
													type: 'date',
													label: '',
												}}
												value={histDate}
												suppressInlineSettings={true}
												onChange={(nextVal: unknown) => setHistDate(String(nextVal ?? ''))}
											/>
										</div>

										<Switch
											id="currency-calc-spread"
											checked={applySpread}
											onCheckedChange={setApplySpread}
											label={t('workspace.converterApplySpread')}
										/>

										<Button
											type="submit"
											size="sm"
											icon="calculator"
											disabled={Boolean(props.demoMode) || !props.convertUrl || converting || amount.trim() === '' || selectableCurrencies.length === 0}
											aria-busy={converting}
										>
											{converting ? t('workspace.converterConverting') : t('workspace.converterSubmit')}
										</Button>

										{convertError ? (
											<Alert variant="destructive">
												{convertError}
											</Alert>
										) : null}

										<div aria-live="polite" aria-atomic="true">
											{convertResult ? (
												<div
													className="rounded-lg border border-border bg-muted/40 p-3 text-sm"
													data-currency-converter-result=""
												>
													<div className="flex flex-wrap items-baseline justify-between gap-2">
														<span className="font-mono text-lg font-bold text-foreground">
															{convertResult.originalFormatted} → {convertResult.convertedFormatted}
														</span>
														<Badge variant={convertResult.spreadApplied ? 'warning' : 'secondary'}>
															{convertResult.spreadApplied
																? t('workspace.converterSpreadBadge')
																: t('workspace.converterNoSpreadBadge')}
														</Badge>
													</div>
													<p className="mt-1 font-mono text-xs text-muted-foreground">
														{t('workspace.converterResultRate', {
															from: convertResult.original?.currency || resolvedFromCode,
															rate: convertResult.fxRate,
															to: convertResult.converted?.currency || resolvedToCode,
														})}
													</p>
													<p className="mt-0.5 text-xs text-muted-foreground">
														{t('workspace.converterMeta', {
															provider: convertResult.provider.toUpperCase(),
															date: convertResult.effectiveDate,
														})}
													</p>
												</div>
											) : null}
										</div>
									</form>
								</CardContent>
							</Card>
						</div>
					</div>
				) : null}

				{(props.activeTab === 'currencies' || props.activeTab === 'history') && props.viewport ? (
					<DataViewport key={props.activeTab} {...(props.viewport as DataViewportProps)} />
				) : null}
			</div>
		</AppShell>
	);
}

function CurrencyActionBar(props: CurrencyActionBarProps) {
	const { t } = useTranslations('ProcessCurrency');
	const page = usePage<Record<string, unknown>>();
	const csrf = getCsrfToken(toCsrfSource(page?.props as Record<string, unknown> | undefined));
	const [confirmOpen, setConfirmOpen] = useState(false);
	const [busy, setBusy] = useState(false);
	const [error, setError] = useState('');

	useEffect(() => {
		setConfirmOpen(false);
		setBusy(false);
		setError('');
	}, [props.itemId, props.code]);

	const safeSetBaseUrl = sanitizeSameOriginUrl(props.setBaseUrl);
	if (!safeSetBaseUrl || !props.code) {
		return null;
	}

	const handleConfirmSetBase = () => {
		if (busy) {
			return;
		}
		setError('');
		const fallbackReturnTo = sanitizeSameOriginUrl(props.returnUrl) || safeSetBaseUrl;
		let hadError = false;
		const started = postSetBase(
			safeSetBaseUrl,
			props.code,
			csrf,
			fallbackReturnTo,
			(message) => {
				hadError = true;
				setError(message);
				setConfirmOpen(true);
			},
			() => {
				setBusy(false);
				if (!hadError) {
					setConfirmOpen(false);
				}
			},
			t('workspace.setBaseFailed', 'Failed to update base currency.')
		);
		if (started) {
			setBusy(true);
		}
	};

	return (
		<div className="inline-flex items-center gap-2" data-currency-action-bar="">
			<Button
				type="button"
				variant="outline"
				size="sm"
				icon="star"
				disabled={busy}
				aria-busy={busy}
				onClick={() => {
					setError('');
					setConfirmOpen(true);
				}}
			>
				{t('editor.setBaseButton', 'Set as Base Currency')}
			</Button>

			<ConfirmDialog
				open={confirmOpen}
				onOpenChange={setConfirmOpen}
				title={t('editor.setBaseConfirmTitle', 'Change Active Base Currency?')}
				description={t(
					'editor.setBaseConfirmDesc',
					{ code: props.code },
					'Promoting {code} to base currency sets its rate to 1.00000000 and recalculates sibling exchange rates.'
				)}
				icon="shield-check"
				variant="warning"
				confirmLabel={t('editor.setBaseButton', 'Set as Base Currency')}
				loading={busy}
				onConfirm={handleConfirmSetBase}
			>
				{error ? <Alert variant="destructive">{error}</Alert> : null}
			</ConfirmDialog>
		</div>
	);
}

registerPages({
	'Currency/Workspace': CurrencyWorkspace as unknown as ReactTypes.ComponentType<never>,
});

registerIslands({
	'Currency/CurrencyActionBar': CurrencyActionBar as unknown as ReactTypes.ComponentType<never>,
});
