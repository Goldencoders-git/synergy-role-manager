import React, { useEffect, useMemo, useState } from 'react';
import {
	Box,
	Paper,
	Table,
	TableHead,
	TableRow,
	TableCell,
	TableBody,
	TablePagination,
	Button,
	Tabs,
	Tab,
	Chip,
	Alert,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	Switch,
	FormControlLabel,
	TextField,
	MenuItem,
} from '@mui/material';
import { Refresh, Edit } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import { LoadingState, EmptyState, ErrorState } from '../components/common/StateViews';
import SourceChip from '../components/common/SourceChip';
import ResponsiveTable from '../components/common/ResponsiveTable';
import LicenseNotice from '../components/common/LicenseNotice';
import { readLicenseState } from '../licensing';

function itemTypeLabel(type, t) {
	if (type === 'role' || type === 'capability') {
		return t(`attribution.itemTypes.${type}`);
	}
	return type || '';
}

const DEFAULT_ROWS_PER_PAGE = 25;
const ROWS_PER_PAGE_OPTIONS = [10, 25, 50];

/**
 * Client-side pagination for the attribution tables (F-11). The REST
 * contract returns the full dataset (used for record counts and the
 * reconcile/override flows); pagination bounds the rendered DOM rows and the
 * page height without changing which records exist or their order.
 */
function AttributionPagination({
	count,
	page,
	rowsPerPage,
	onPageChange,
	onRowsPerPageChange,
	testId,
}) {
	const { t } = useTranslation();

	return (
		<Box
			data-testid={testId}
			sx={{ borderTop: 1, borderColor: 'divider', maxWidth: '100%', overflowX: 'auto' }}
		>
			<TablePagination
				component="div"
				count={count}
				page={page}
				rowsPerPage={rowsPerPage}
				rowsPerPageOptions={ROWS_PER_PAGE_OPTIONS}
				onPageChange={(_, nextPage) => onPageChange(nextPage)}
				onRowsPerPageChange={onRowsPerPageChange}
				labelRowsPerPage={t('attribution.paginationRowsPerPage')}
				labelDisplayedRows={({ from, to, count: total }) =>
					t('attribution.paginationRange', { from, to, total })
				}
				getItemAriaLabel={(type) => t(`attribution.pagination${type.charAt(0).toUpperCase()}${type.slice(1)}`)}
				SelectProps={{ inputProps: { 'aria-label': t('attribution.paginationRowsPerPage') } }}
				sx={{
					'& .MuiTablePagination-toolbar': {
						flexWrap: 'wrap',
						justifyContent: 'flex-end',
						rowGap: 0.5,
						px: { xs: 1, sm: 2 },
					},
					'& .MuiTablePagination-selectLabel, & .MuiTablePagination-displayedRows': {
						fontSize: 13,
					},
				}}
			/>
		</Box>
	);
}

function ConfidenceChip({ confidence }) {
	const { t } = useTranslation();
	const colorMap = { high: 'success', medium: 'warning', low: 'default' };
	return (
		<Chip
			size="small"
			color={colorMap[confidence] || 'default'}
			label={t(`attribution.confidence${confidence?.charAt(0).toUpperCase()}${confidence?.slice(1)}`, confidence)}
		/>
	);
}

function ResolvedByLabel({ layer }) {
	const { t } = useTranslation();
	const labelKey = { layer1_snapshot: 'layer1', layer2_backtrace: 'layer2', layer3_baseline: 'layer3', manual_override: 'manualOverride' }[layer];
	return <span>{labelKey ? t(`attribution.${labelKey}`) : layer}</span>;
}

/**
 * WP-6H (legacy Core display): the baseline "core" chip no longer renders
 * the stored snapshot flag as-is. Rows the administrator never manually
 * corrected are labelled from the trusted canonical classification
 * (canonical_is_core, server-derived) — a pre-v1.1.6 legacy flag of 1 on a
 * non-canonical item shows as "Core (legacy flag)" instead of a bare
 * "Yes", without ever rewriting the stored value. Manual corrections keep
 * displaying the admin's own assertion (Yes/No), and only the presentation
 * changes — the canonical gate that feeds origin classification is
 * untouched, so a stale baseline flag still cannot create a core
 * attribution.
 */
function BaselineCoreChip({ entry }) {
	const { t } = useTranslation();
	const manual = Number(entry.is_manually_overridden) === 1;
	const flag = Number(entry.is_core) === 1;
	const canonical = Number(entry.canonical_is_core) === 1;

	let labelKey;
	let color;
	if (manual) {
		// The administrator asserted exactly this value: display it as-is.
		labelKey = flag ? 'common.yes' : 'common.no';
		color = flag ? 'primary' : 'default';
	} else if (flag && canonical) {
		labelKey = 'attribution.baselineCoreCanonical';
		color = 'primary';
	} else if (flag && !canonical) {
		labelKey = 'attribution.baselineCoreLegacyFlag';
		color = 'warning';
	} else if (!flag && canonical) {
		labelKey = 'attribution.baselineCoreFlagUnset';
		color = 'warning';
	} else {
		labelKey = 'attribution.baselineNonCore';
		color = 'default';
	}

	return (
		<Chip
			size="small"
			color={color}
			label={t(labelKey)}
			data-testid={`baseline-is-core-chip-${entry.id}`}
			data-is-core={flag ? '1' : '0'}
			data-canonical-is-core={canonical ? '1' : '0'}
			data-manually-overridden={manual ? '1' : '0'}
		/>
	);
}

export default function AttributionPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();
	const [tab, setTab] = useState(0);
	const [overrideTarget, setOverrideTarget] = useState(null);
	const [resolvedPage, setResolvedPage] = useState(0);
	const [resolvedRowsPerPage, setResolvedRowsPerPage] = useState(DEFAULT_ROWS_PER_PAGE);
	const [baselinePage, setBaselinePage] = useState(0);
	const [baselineRowsPerPage, setBaselineRowsPerPage] = useState(DEFAULT_ROWS_PER_PAGE);
	const [overrideIsCore, setOverrideIsCore] = useState(false);
	const [overrideSource, setOverrideSource] = useState('');
	const [overrideSourceTouched, setOverrideSourceTouched] = useState(false);

	const items = useStoreState((s) => s.attribution.items);
	const baselineEntries = useStoreState((s) => s.attribution.baselineEntries);
	const loading = useStoreState((s) => s.attribution.loading);
	const reconciling = useStoreState((s) => s.attribution.reconciling);
	const error = useStoreState((s) => s.attribution.error);
	const baselineError = useStoreState((s) => s.attribution.baselineError);
	// Local guard so the override dialog's Save is disabled while its request
	// is in flight (prevents double submission and stuck-dialog states).
	const [savingOverride, setSavingOverride] = useState(false);

	// AF-01: "Add entry" dialog state — completes the manual provenance
	// workflow for items that never landed in the captured baseline
	// (endpoint + thunk already existed; the page simply never called it).
	const [addOpen, setAddOpen] = useState(false);
	const [addItemType, setAddItemType] = useState('role');
	const [addItemKey, setAddItemKey] = useState('');
	const [addRoleKey, setAddRoleKey] = useState('');
	const [addIsCore, setAddIsCore] = useState(false);
	const [addSource, setAddSource] = useState('');
	const [addSourceTouched, setAddSourceTouched] = useState(false);
	const [savingAdd, setSavingAdd] = useState(false);
	const [addError, setAddError] = useState(null);

	const fetchAll = useStoreActions((a) => a.attribution.fetchAll);
	const fetchBaseline = useStoreActions((a) => a.attribution.fetchBaseline);
	const reconcile = useStoreActions((a) => a.attribution.reconcile);
	const overrideBaselineEntry = useStoreActions((a) => a.attribution.overrideBaselineEntry);
	const addBaselineEntry = useStoreActions((a) => a.attribution.addBaselineEntry);
	// License-Protected Features: provenance reads, reconciliation and the
	// baseline override panel. Stored rows are never modified while locked.
	const { active: licenseActive } = readLicenseState();

	useEffect(() => {
		// SRM-1115-026: both attribution endpoints are license-protected.
		// While the license is inactive skip the mount-time fetches so the
		// locked screen shows only the license notice (no avoidable 403s).
		if (!licenseActive) {
			return;
		}
		fetchAll();
		fetchBaseline();
	}, [licenseActive]);

	// F-11: keep only the current page of rows in the DOM. The full datasets
	// stay in the store; a dataset change (reconcile, add, override) returns
	// both tables to the first page so no stale page index is reused.
	useEffect(() => {
		setResolvedPage(0);
	}, [items.length]);

	useEffect(() => {
		setBaselinePage(0);
	}, [baselineEntries.length]);

	const safeResolvedPage = Math.min(
		resolvedPage,
		Math.max(0, Math.ceil(items.length / resolvedRowsPerPage) - 1)
	);
	const safeBaselinePage = Math.min(
		baselinePage,
		Math.max(0, Math.ceil(baselineEntries.length / baselineRowsPerPage) - 1)
	);
	const visibleResolvedItems = useMemo(
		() =>
			items.slice(
				safeResolvedPage * resolvedRowsPerPage,
				safeResolvedPage * resolvedRowsPerPage + resolvedRowsPerPage
			),
		[items, safeResolvedPage, resolvedRowsPerPage]
	);
	const visibleBaselineEntries = useMemo(
		() =>
			baselineEntries.slice(
				safeBaselinePage * baselineRowsPerPage,
				safeBaselinePage * baselineRowsPerPage + baselineRowsPerPage
			),
		[baselineEntries, safeBaselinePage, baselineRowsPerPage]
	);

	const handleResolvedRowsPerPageChange = (event) => {
		setResolvedRowsPerPage(Number(event.target.value));
		setResolvedPage(0);
	};

	const handleBaselineRowsPerPageChange = (event) => {
		setBaselineRowsPerPage(Number(event.target.value));
		setBaselinePage(0);
	};

	const handleReconcile = async () => {
		try {
			await reconcile();
			enqueueSnackbar(t('attribution.reconcileSuccess'), { variant: 'success' });
		} catch (err) {
			// A failed reconcile must never announce success or fail silently.
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		}
	};

	const openOverrideDialog = (entry) => {
		setOverrideTarget(entry);
		// Phase 2.1: explicit numeric check — the string "0" (how wpdb shapes
		// this value before the REST normalization) is truthy in JS, and
		// Boolean("0") would wrongly pre-check "Mark as core" for non-core rows.
		setOverrideIsCore(Number(entry.is_core) === 1);
		setOverrideSource(entry.overridden_source || '');
		setOverrideSourceTouched(false);
		setOverrideError(null);
	};

	const [overrideError, setOverrideError] = useState(null);

	const handleOverrideSave = async () => {
		if (!overrideTarget || savingOverride) {
			return;
		}
		setOverrideSourceTouched(true);
		setSavingOverride(true);
		setOverrideError(null);
		try {
			await overrideBaselineEntry({
				id: overrideTarget.id,
				isCore: overrideIsCore,
				source: overrideSource,
			});
			enqueueSnackbar(t('attribution.overrideSuccess'), { variant: 'success' });
			setOverrideTarget(null);
		} catch (err) {
			const msg = err.message || t('common.error');
			setOverrideError(msg);
			enqueueSnackbar(msg, { variant: 'error' });
		} finally {
			setSavingOverride(false);
		}
	};

	const openAddDialog = () => {
		setAddItemType('role');
		setAddItemKey('');
		setAddRoleKey('');
		setAddIsCore(false);
		setAddSource('');
		setAddSourceTouched(false);
		setAddError(null);
		setAddOpen(true);
	};

	// Validation lives on the server (single source of truth for the label
	// and identifier grammar); the dialog surfaces the returned 400 reason
	// inline instead of guessing the same rules twice.
	const handleAddSave = async () => {
		if (savingAdd) {
			return;
		}
		setAddSourceTouched(true);
		setSavingAdd(true);
		setAddError(null);
		try {
			await addBaselineEntry({
				item_type: addItemType,
				item_key: addItemKey.trim(),
				role_key: addItemType === 'capability' ? addRoleKey.trim() : '',
				is_core: addIsCore,
				source_label: addSource.trim(),
			});
			enqueueSnackbar(t('attribution.addEntrySuccess'), { variant: 'success' });
			setAddOpen(false);
		} catch (err) {
			const msg = err.message || t('common.error');
			setAddError(msg);
			enqueueSnackbar(msg, { variant: 'error' });
		} finally {
			setSavingAdd(false);
		}
	};

	if (loading && items.length === 0 && !error && !baselineError) {
		return <LoadingState />;
	}

	return (
		<Box>
			<PageHeader
				title={t('attribution.title')}
				description={t('attribution.description')}
				actions={
					licenseActive ? (
						<Button
							variant="outlined"
							startIcon={<Refresh />}
							onClick={handleReconcile}
							disabled={reconciling}
							data-testid="reconcile-button"
						>
							{t('attribution.reconcile')}
						</Button>
					) : null
				}
			/>

			<LicenseNotice messageKey="license.lockedAttribution" />

			{licenseActive && (
			<Tabs
				value={tab}
				onChange={(_, v) => setTab(v)}
				variant="scrollable"
				scrollButtons="auto"
				allowScrollButtonsMobile
				aria-label={t('attribution.title')}
				sx={{ mb: 2, maxWidth: '100%' }}
				data-testid="attribution-tabs"
			>
				<Tab label={t('attribution.title')} data-testid="attribution-tab-resolved" />
				<Tab label={t('attribution.baselinePanel')} data-testid="attribution-tab-baseline" />
			</Tabs>
			)}

			{licenseActive && tab === 0 && (
				<Paper variant="outlined" data-testid="attribution-resolved-table">
					{error ? (
						// Failed retrieval: actionable error + retry, never a "no data".
						<ErrorState message={error} onRetry={fetchAll} />
					) : items.length === 0 ? (
						<EmptyState message={t('attribution.emptyResolved')} />
					) : (
						<ResponsiveTable
							minWidth={900}
							label={t('attribution.title')}
							data-testid="attribution-resolved-scroll"
						>
						<Table size="small">
							<TableHead>
								<TableRow>
									<TableCell>{t('attribution.type')}</TableCell>
									<TableCell>{t('attribution.item')}</TableCell>
									<TableCell>{t('matrix.role')}</TableCell>
									<TableCell>{t('matrix.source')}</TableCell>
									<TableCell>{t('attribution.confidence')}</TableCell>
									<TableCell>{t('attribution.resolvedBy')}</TableCell>
								</TableRow>
							</TableHead>
							<TableBody>
								{visibleResolvedItems.map((row) => (
									<TableRow key={row.id} hover data-testid={`attribution-row-${row.id}`}>
										<TableCell>{itemTypeLabel(row.item_type, t)}</TableCell>
										<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
											{row.item_key}
										</TableCell>
										<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
											{row.role_key || '—'}
										</TableCell>
										<TableCell>
											<SourceChip
												sourceType={row.source_type}
												sourceName={row.source_name}
												isManuallyRegistered={Number(row.origin_is_manual) === 1}
											/>
										</TableCell>
										<TableCell>
											<ConfidenceChip confidence={row.confidence} />
										</TableCell>
										<TableCell>
											<ResolvedByLabel layer={row.resolved_by_layer} />
										</TableCell>
									</TableRow>
								))}
							</TableBody>
						</Table>
						</ResponsiveTable>
					)}
					{!error && items.length > 0 && (
						<AttributionPagination
							count={items.length}
							page={safeResolvedPage}
							rowsPerPage={resolvedRowsPerPage}
							onPageChange={setResolvedPage}
							onRowsPerPageChange={handleResolvedRowsPerPageChange}
							testId="attribution-resolved-pagination"
						/>
					)}
				</Paper>
			)}

			{licenseActive && tab === 1 && (
				<Box>
					{/* AF-01: the "Add entry" affordance was half-built (endpoint,
					thunk and i18n existed, nothing called it); this is its home
					in the baseline panel it belongs next to. */}
					<Box sx={{ display: 'flex', justifyContent: 'flex-end', mb: 1 }}>
						<Button
							variant="outlined"
							onClick={openAddDialog}
							data-testid="add-baseline-entry-button"
						>
							{t('attribution.addEntry')}
						</Button>
					</Box>
					<Alert severity="info" sx={{ mb: 2 }}>
						{t('attribution.baselinePanelDescription')}
					</Alert>
					<Paper variant="outlined" data-testid="attribution-baseline-table">
						{baselineError ? (
							<ErrorState message={baselineError} onRetry={fetchBaseline} />
						) : baselineEntries.length === 0 ? (
							<EmptyState message={t('attribution.emptyBaseline')} />
						) : (
							<ResponsiveTable
								minWidth={900}
								label={t('attribution.baselinePanel')}
								data-testid="attribution-baseline-scroll"
							>
							<Table size="small">
								<TableHead>
									<TableRow>
										<TableCell>{t('attribution.type')}</TableCell>
										<TableCell>{t('attribution.item')}</TableCell>
										<TableCell>{t('matrix.role')}</TableCell>
										<TableCell align="center">{t('attribution.markAsCore')}</TableCell>
										<TableCell>{t('attribution.manuallyOverridden')}</TableCell>
										<TableCell align="center">{t('common.actions')}</TableCell>
									</TableRow>
								</TableHead>
								<TableBody>
									{visibleBaselineEntries.map((entry) => (
										<TableRow key={entry.id} hover data-testid={`baseline-row-${entry.id}`}>
											<TableCell>{itemTypeLabel(entry.item_type, t)}</TableCell>
											<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
												{entry.item_key}
											</TableCell>
											<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
												{entry.role_key || '—'}
											</TableCell>
											<TableCell align="center">
												{/* WP-6H (legacy Core display): the chip is no longer
												  the raw stored flag rendered as-is. For rows the
												  administrator never manually corrected, the label
												  is derived from the trusted canonical classification
												  (canonical_is_core) so a pre-v1.1.6 legacy "all
												  items are core" snapshot flag is clearly labelled
												  instead of silently presented as Core. The stored
												  value itself is never rewritten (data-is-core keeps
												  the raw flag), manual corrections keep displaying
												  the admin's own assertion, and only the display
												  state changes. */}
												<BaselineCoreChip entry={entry} />
											</TableCell>
											<TableCell>
												{/* Phase 2.1: explicit numeric check — "0" as a string is
											truthy in JS and must never light the manual chip. */}
											{Number(entry.is_manually_overridden) === 1 ? (
													<Chip
														size="small"
														color="warning"
														label={t('attribution.manuallyOverridden')}
														data-testid={`baseline-overridden-indicator-${entry.id}`}
													/>
												) : (
													'—'
												)}
											</TableCell>
											<TableCell align="center">
												<Button
													size="small"
													startIcon={<Edit />}
													onClick={() => openOverrideDialog(entry)}
													data-testid={`baseline-edit-button-${entry.id}`}
												>
													{t('common.edit')}
												</Button>
											</TableCell>
										</TableRow>
									))}
								</TableBody>
							</Table>
							</ResponsiveTable>
						)}
						{!baselineError && baselineEntries.length > 0 && (
							<AttributionPagination
								count={baselineEntries.length}
								page={safeBaselinePage}
								rowsPerPage={baselineRowsPerPage}
								onPageChange={setBaselinePage}
								onRowsPerPageChange={handleBaselineRowsPerPageChange}
								testId="attribution-baseline-pagination"
							/>
						)}
					</Paper>
				</Box>
			)}

			<Dialog
				open={Boolean(overrideTarget)}
				onClose={() => (savingOverride ? null : setOverrideTarget(null))}
				fullWidth
				maxWidth="sm"
				data-testid="baseline-override-dialog"
			>
				<DialogTitle>{t('attribution.baselinePanel')}</DialogTitle>
				<DialogContent>
					{overrideError && (
						<Alert severity="error" sx={{ mb: 2 }} data-testid="baseline-override-error">
							{overrideError}
						</Alert>
					)}
					<FormControlLabel
						sx={{ mt: 1, mb: 2 }}
						control={
							<Switch
								checked={overrideIsCore}
								onChange={(e) => setOverrideIsCore(e.target.checked)}
								/* MUI 7: Switch drops the deprecated `inputProps` — the
								   data-testid must go through the `input` slot. */
								slotProps={{
									input: { 'data-testid': 'baseline-override-is-core-switch' },
								}}
							/>
						}
						label={overrideIsCore ? t('attribution.markAsCore') : t('attribution.markAsNonCore')}
					/>
					<TextField
						fullWidth
						label={t('attribution.overrideSource')}
						placeholder="plugin:woocommerce"
						value={overrideSource}
						onChange={(e) => setOverrideSource(e.target.value)}
						onBlur={() => setOverrideSourceTouched(true)}
						slotProps={{ inputLabel: { shrink: true } }}
						inputProps={{ 'data-testid': 'baseline-override-source-input' }}
						error={!overrideIsCore && overrideSource.trim() === '' && overrideSourceTouched}
						/* H4 (WP-6E): the server rejects a non-core classification
						   without a recognized source label (400 arm_invalid_label).
						   This requirement is disclosed BEFORE submission, while
						   server-side validation stays authoritative. */
						helperText={
							overrideIsCore
								? t('attribution.overrideSourceCoreHint')
								: t('attribution.overrideSourceNonCoreHint')
						}
					/>
				</DialogContent>
			<DialogActions>
				<Button onClick={() => setOverrideTarget(null)} disabled={savingOverride}>
					{t('common.cancel')}
				</Button>
				<Button
					variant="contained"
					onClick={handleOverrideSave}
					disabled={savingOverride}
					data-testid="baseline-override-save-button"
				>
					{t('common.save')}
				</Button>
			</DialogActions>
			</Dialog>

			<Dialog
				open={addOpen}
				onClose={() => (savingAdd ? null : setAddOpen(false))}
				fullWidth
				maxWidth="sm"
				data-testid="add-baseline-entry-dialog"
			>
				<DialogTitle>{t('attribution.addEntry')}</DialogTitle>
				<DialogContent>
					{addError && (
						<Alert severity="error" sx={{ mb: 2 }} data-testid="add-baseline-entry-error">
							{addError}
						</Alert>
					)}
					<TextField
						select
						fullWidth
						label={t('attribution.addEntryItemType')}
						value={addItemType}
						onChange={(e) => setAddItemType(e.target.value)}
						sx={{ mt: 1, mb: 2 }}
						slotProps={{ inputLabel: { shrink: true } }}
						inputProps={{ 'data-testid': 'add-baseline-entry-item-type' }}
					>
						<MenuItem value="role">{t('attribution.itemTypes.role')}</MenuItem>
						<MenuItem value="capability">{t('attribution.itemTypes.capability')}</MenuItem>
					</TextField>
					<TextField
						fullWidth
						label={t('attribution.addEntryItemKey')}
						placeholder="vendor_manage"
						value={addItemKey}
						onChange={(e) => setAddItemKey(e.target.value)}
						sx={{ mb: 2 }}
						slotProps={{ inputLabel: { shrink: true } }}
						inputProps={{ 'data-testid': 'add-baseline-entry-item-key' }}
					/>
					{addItemType === 'capability' && (
						<TextField
							fullWidth
							label={t('attribution.addEntryRoleKey')}
							placeholder="shop_manager"
							value={addRoleKey}
							onChange={(e) => setAddRoleKey(e.target.value)}
							sx={{ mb: 2 }}
							slotProps={{ inputLabel: { shrink: true } }}
							inputProps={{ 'data-testid': 'add-baseline-entry-role-key' }}
						/>
					)}
					<FormControlLabel
						control={
							<Switch
								checked={addIsCore}
								onChange={(e) => setAddIsCore(e.target.checked)}
								/* MUI 7: Switch drops the deprecated `inputProps` — the
								   data-testid must go through the `input` slot. */
								slotProps={{
									input: { 'data-testid': 'add-baseline-entry-is-core-switch' },
								}}
							/>
						}
						label={addIsCore ? t('attribution.markAsCore') : t('attribution.markAsNonCore')}
					/>
					<TextField
						fullWidth
						label={t('attribution.overrideSource')}
						placeholder={addIsCore ? 'core' : 'plugin:woocommerce'}
						value={addSource}
						onChange={(e) => setAddSource(e.target.value)}
						onBlur={() => setAddSourceTouched(true)}
						slotProps={{ inputLabel: { shrink: true } }}
						inputProps={{ 'data-testid': 'add-baseline-entry-source-input' }}
						error={!addIsCore && addSource.trim() === '' && addSourceTouched}
						/* H4 (WP-6E): same pre-submission disclosure as the
						   override dialog — see the comment above. */
						helperText={
							addIsCore
								? t('attribution.overrideSourceCoreHint')
								: t('attribution.overrideSourceNonCoreHint')
						}
					/>
				</DialogContent>
				<DialogActions>
					<Button onClick={() => setAddOpen(false)} disabled={savingAdd}>
						{t('common.cancel')}
					</Button>
					<Button
						variant="contained"
						onClick={handleAddSave}
						disabled={savingAdd}
						data-testid="add-baseline-entry-save-button"
					>
						{t('common.save')}
					</Button>
				</DialogActions>
			</Dialog>
		</Box>
	);
}
