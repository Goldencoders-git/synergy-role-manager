import React, { useEffect, useMemo, useState } from 'react';
import {
	Box,
	Paper,
	Button,
	Checkbox,
	Stack,
	TextField,
	MenuItem,
	Chip,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	DialogContentText,
} from '@mui/material';
import { DataGrid } from '@mui/x-data-grid';
import { faIR, enUS } from '@mui/x-data-grid/locales';
import { Save, Undo } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import { useLanguage } from '../contexts/LanguageContext';
// WP-6B (UI-001): a failed matrix fetch must be renderable as an ErrorState
// instead of a silent all-empty grid.
import { LoadingState, ErrorState } from '../components/common/StateViews';
import SourceChip from '../components/common/SourceChip';

// The bundled MUI fa_IR pack leaves a few strings untranslated (pagination
// range and aria labels, column menu, header filter clear). DataGrid merges
// localeText over the English defaults key by key, so any omitted Persian key
// would still render in English. Supply the missing built-in strings here so
// the Persian grid has no English chrome (F-15).
const PERSIAN_GRID_EXTRA_TEXT = {
	noColumnsOverlayLabel: 'بدون ستون',
	noColumnsOverlayManageColumns: 'مدیریت ستون‌ها',
	headerFilterClear: 'پاک کردن فیلتر',
	columnMenuAriaLabel: (columnName) => `منوی ستون ${columnName}`,
	paginationDisplayedRows: ({ from, to, count, estimated }) => {
		if (!estimated) {
			return `${from}–${to} از ${count !== -1 ? count : `بیش از ${to}`}`;
		}
		const estimatedLabel = estimated > to ? `حدود ${estimated}` : `بیش از ${to}`;
		return `${from}–${to} از ${count !== -1 ? count : estimatedLabel}`;
	},
	paginationItemAriaLabel: (type) => {
		if (type === 'first') {
			return 'صفحهٔ اول';
		}
		if (type === 'last') {
			return 'صفحهٔ آخر';
		}
		if (type === 'next') {
			return 'صفحهٔ بعدی';
		}
		return 'صفحهٔ قبلی';
	},
	aggregationFunctionLabelNone: 'هیچ',
};

const PERSIAN_GRID_LOCALE_TEXT = {
	...faIR.components.MuiDataGrid.defaultProps.localeText,
	...PERSIAN_GRID_EXTRA_TEXT,
};

const ENGLISH_GRID_LOCALE_TEXT = enUS.components.MuiDataGrid.defaultProps.localeText;

export default function MatrixPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();
	const { language } = useLanguage();

	const { roles, capabilities, grid, attribution, loading, saving, pendingChanges, error } = useStoreState(
		(s) => s.matrix
	);
	const fetchMatrix = useStoreActions((a) => a.matrix.fetchMatrix);
	const toggleCell = useStoreActions((a) => a.matrix.toggleCell);
	const saveBulkChanges = useStoreActions((a) => a.matrix.saveBulkChanges);
	const discardChanges = useStoreActions((a) => a.matrix.discardChanges);

	const [roleFilter, setRoleFilter] = useState('all');
	const [capabilitySearch, setCapabilitySearch] = useState('');
	const [confirmOpen, setConfirmOpen] = useState(false);

	useEffect(() => {
		fetchMatrix();
	}, []);

	const pendingCount = Object.keys(pendingChanges).length;

	const filteredCapabilities = useMemo(() => {
		return capabilities.filter((cap) =>
			cap.toLowerCase().includes(capabilitySearch.toLowerCase())
		);
	}, [capabilities, capabilitySearch]);

	const visibleRoles = useMemo(() => {
		if (roleFilter === 'all') return roles;
		return roles.filter((r) => r.role_key === roleFilter);
	}, [roles, roleFilter]);

	const columns = useMemo(() => {
		const baseColumns = [
			{
				field: 'capability',
				headerName: t('matrix.capability'),
				width: 260,
				renderCell: (params) => (
					<Box sx={{ fontFamily: 'monospace', fontSize: 13 }}>{params.value}</Box>
				),
			},
		];

		const roleColumns = visibleRoles.map((role) => ({
			field: role.role_key,
			headerName: role.display_name,
			width: 150,
			align: 'center',
			headerAlign: 'center',
			// IMPORTANT: read the granted state from the row itself (params.row),
			// not from an outer closure variable. DataGrid only re-renders a
			// cell when the underlying row data changes - reading from `grid`
			// directly here would silently go stale because toggling a
			// checkbox doesn't change `rows` at all, so DataGrid has no signal
			// to re-render that cell.
			renderCell: (params) => {
				const capability = params.row.capability;
				const granted = params.row[role.role_key] ?? false;
				const attrKey = `${role.role_key}|${capability}`;
				const attr = params.row.__attribution?.[attrKey];

				const handleToggle = (e) => {
					e.stopPropagation();
					toggleCell({ role: role.role_key, capability });
				};

				return (
					<Stack
						direction="row"
						alignItems="center"
						spacing={0.5}
						sx={{ width: '100%', height: '100%' }}
						// CRITICAL: DataGrid attaches its own mousedown/click
						// handlers at the cell level for focus & selection
						// management. Without stopping propagation here, those
						// handlers can intercept the click before the
						// Checkbox's own onChange ever fires, so nothing
						// visibly happens - no toggle, no error, just a
						// swallowed click. This is a long-standing, documented
						// MUI X DataGrid behaviour with interactive controls
						// inside renderCell.
						onMouseDown={(e) => e.stopPropagation()}
						onClick={(e) => e.stopPropagation()}
					>
						<Checkbox
							size="small"
							checked={granted}
							onClick={handleToggle}
							// Intentionally no onChange handler here: native
							// checkboxes fire both onClick and onChange on a
							// single user click, and having both call
							// toggleCell would fire it twice per click
							// (toggling the value off then immediately back
							// on), which looks identical to "nothing
							// happening". onClick alone is sufficient and is
							// also the documented reliable workaround for
							// MUI X DataGrid swallowing onChange inside
							// renderCell.
							onChange={(e) => e.stopPropagation()}
							inputProps={{
								'data-testid': `matrix-checkbox-${role.role_key}-${capability}`,
							}}
						/>
						{attr && (
							<SourceChip
								sourceType={attr.source_type}
								sourceName={attr.source_name}
								confidence={attr.confidence}
								isManuallyRegistered={Number(attr.origin_is_manual) === 1}
							/>
						)}
					</Stack>
				);
			},
		}));

		return [...baseColumns, ...roleColumns];
	}, [visibleRoles, t, toggleCell]);

	// Build each row with the current granted state for every visible role
	// embedded directly on the row object (see comment on renderCell above
	// for why this is necessary), so DataGrid's internal diffing correctly
	// detects the change and re-renders the affected cell whenever `grid`
	// updates after a toggle.
	const rows = useMemo(
		() =>
			filteredCapabilities.map((cap, idx) => {
				const row = { id: idx, capability: cap, __attribution: attribution };
				visibleRoles.forEach((role) => {
					row[role.role_key] = grid[role.role_key]?.[cap] ?? false;
				});
				return row;
			}),
		[filteredCapabilities, visibleRoles, grid, attribution]
	);

	const handleSave = async () => {
		setConfirmOpen(false);
		try {
			const result = await saveBulkChanges();
			const applied = result?.applied ?? 0;
			const skipped = result?.skipped ?? 0;
			const errors = result?.errors ?? [];
			// WP-6B (UI-004): unknown roles / malformed rows are NAMED by the
			// server (skipped_items) so mixed operations are explainable.
			const skippedItems = result?.skipped_items ?? [];

			if (errors.length > 0) {
				// Partial failure: protected-role revocations were refused
				// server-side. Tell the user explicitly instead of showing a
				// blanket success, and let the post-save refetch restore the
				// authoritative backend state.
				enqueueSnackbar(
					t('matrix.partialSave', { applied, refused: errors.length }),
					{ variant: 'warning' }
				);
			} else if (applied === 0 && skipped > 0) {
				enqueueSnackbar(t('matrix.nothingApplied', { skipped }), { variant: 'warning' });
			} else {
				enqueueSnackbar(t('common.success'), { variant: 'success' });
			}

			if (skippedItems.length > 0) {
				const rows = skippedItems
					.map((si) => `${si.role || '—'}: ${si.capability || '—'} (${si.code})`)
					.join(', ');
				enqueueSnackbar(t('matrix.skippedRows', { count: skippedItems.length, rows }), {
					variant: 'info',
				});
			}
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
			// On total failure, refetch so the grid reflects real backend state.
			fetchMatrix();
		}
	};

	if (loading && roles.length === 0) {
		return <LoadingState />;
	}

	// WP-6B (UI-001): a failed matrix fetch is no longer silently rendered as
	// an all-empty grid — the diagnosable error is surfaced with the retry
	// affordance used across the app (matrixModel already stored it).
	if (error && roles.length === 0) {
		return <ErrorState message={error} onRetry={() => fetchMatrix()} />;
	}

	return (
		<Box>
			<PageHeader
				title={t('matrix.title')}
				description={t('matrix.description')}
				actions={
					pendingCount > 0 && (
						<Stack direction="row" spacing={1}>
							<Chip
								color="warning"
								label={t('matrix.pendingChanges', { count: pendingCount })}
								sx={{ alignSelf: 'center' }}
								data-testid="matrix-pending-count"
							/>
							<Button
								variant="outlined"
								startIcon={<Undo />}
								disabled={saving}
								onClick={() => {
									if (saving) {
										return;
									}
									discardChanges();
									fetchMatrix();
								}}
								data-testid="matrix-discard-button"
							>
								{t('matrix.discardChanges')}
							</Button>
							<Button
								variant="contained"
								startIcon={<Save />}
								disabled={saving}
								onClick={() => setConfirmOpen(true)}
								data-testid="matrix-save-button"
							>
								{t('matrix.saveBulk')}
							</Button>
						</Stack>
					)
				}
			/>

			<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ mb: 2 }}>
				<TextField
					select
					size="small"
					label={t('matrix.filterByRole')}
					value={roleFilter}
					onChange={(e) => setRoleFilter(e.target.value)}
					sx={{ minWidth: 200 }}
					inputProps={{ 'data-testid': 'matrix-role-filter' }}
				>
					<MenuItem value="all">{t('matrix.allRoles')}</MenuItem>
					{roles.map((r) => (
						<MenuItem key={r.role_key} value={r.role_key}>
							{r.display_name}
						</MenuItem>
					))}
				</TextField>
				<TextField
					size="small"
					label={t('matrix.filterByCapability')}
					value={capabilitySearch}
					onChange={(e) => setCapabilitySearch(e.target.value)}
					sx={{ minWidth: 240 }}
					inputProps={{ 'data-testid': 'matrix-capability-filter' }}
				/>
			</Stack>

			<Paper variant="outlined" sx={{ height: 600 }} data-testid="matrix-grid">
				<DataGrid
					rows={rows}
					columns={columns}
					density="compact"
					disableRowSelectionOnClick
					rowHeight={44}
					localeText={language === 'fa' ? PERSIAN_GRID_LOCALE_TEXT : ENGLISH_GRID_LOCALE_TEXT}
					initialState={{
						pagination: { paginationModel: { pageSize: 25 } },
					}}
					pageSizeOptions={[25, 50, 100]}
				/>
			</Paper>

			<Dialog open={confirmOpen} onClose={() => setConfirmOpen(false)} data-testid="matrix-confirm-dialog">
				<DialogTitle>{t('common.confirm')}</DialogTitle>
				<DialogContent>
					<DialogContentText>
						{t('matrix.confirmBulkSave', { count: pendingCount })}
					</DialogContentText>
				</DialogContent>
				<DialogActions>
					<Button onClick={() => setConfirmOpen(false)}>{t('common.cancel')}</Button>
					<Button
						variant="contained"
						onClick={handleSave}
						disabled={saving}
						data-testid="matrix-confirm-save-button"
					>
						{t('common.confirm')}
					</Button>
				</DialogActions>
			</Dialog>
		</Box>
	);
}
