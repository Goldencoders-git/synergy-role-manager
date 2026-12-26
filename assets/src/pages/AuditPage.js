import React, { useEffect, useState } from 'react';
import {
	Box,
	Paper,
	Table,
	TableHead,
	TableRow,
	TableCell,
	TableBody,
	Chip,
	IconButton,
	Tooltip,
	Pagination,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	Button,
	Stack,
} from '@mui/material';
import { Replay, Visibility, CheckCircle } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import { LoadingState, EmptyState, ErrorState } from '../components/common/StateViews';
import ResponsiveTable from '../components/common/ResponsiveTable';
import LicenseNotice from '../components/common/LicenseNotice';
import { readLicenseState } from '../licensing';

function formatDate(dateStr) {
	if (!dateStr) return '—';
	try {
		return new Date(dateStr.replace(' ', 'T') + 'Z').toLocaleString();
	} catch {
		return dateStr;
	}
}

/**
 * SRM-1115-017: audit state columns are stored text and may be legacy,
 * truncated or otherwise invalid JSON. Parsing during render must never
 * throw; fall back to the raw stored text so the detail dialog stays usable.
 */
function parseStateJson(raw) {
	if (raw === null || raw === undefined || raw === '') {
		return { text: 'null', invalid: false };
	}
	try {
		return { text: JSON.stringify(JSON.parse(raw), null, 2), invalid: false };
	} catch {
		return { text: String(raw), invalid: true };
	}
}

export default function AuditPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();

	const { items, page, totalPages, loading, rollingBackId, error } = useStoreState((s) => s.audit);
	const fetchEntries = useStoreActions((a) => a.audit.fetchEntries);
	const rollback = useStoreActions((a) => a.audit.rollback);

	const [detailEntry, setDetailEntry] = useState(null);
	const [rollbackTarget, setRollbackTarget] = useState(null);
	// License-Protected Feature: viewing the log and rolling back. Change
	// logging itself continues server-side while unlicensed.
	const { active: licenseActive } = readLicenseState();

	useEffect(() => {
		// SRM-1115-026: the audit log endpoint is license-protected; do not
		// fire a doomed 403 fetch while the license is inactive.
		if (!licenseActive) {
			return;
		}
		fetchEntries({ page: 1, per_page: 20 });
	}, [licenseActive]);

	const handlePageChange = (_, value) => {
		fetchEntries({ page: value, per_page: 20 });
	};

	// N-01: MUI Pagination defaults to English aria-labels such as
	// "Go to previous page". Resolve every control's accessible name through
	// the shared locales so screen readers get the same language as the
	// visible interface while the English defaults stay equivalent.
	const getPaginationItemAriaLabel = (type, itemPage, selected) => {
		if (type === 'page') {
			return selected
				? t('common.paginationPageCurrent', { page: itemPage })
				: t('common.paginationPage', { page: itemPage });
		}
		const key = {
			first: 'common.paginationFirst',
			previous: 'common.paginationPrevious',
			next: 'common.paginationNext',
			last: 'common.paginationLast',
		}[type];
		return key ? t(key) : t('common.paginationPage', { page: itemPage });
	};

	const handleRollback = async () => {
		try {
			await rollback(rollbackTarget.id);
			enqueueSnackbar(t('audit.rollbackSuccess'), { variant: 'success' });
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		} finally {
			setRollbackTarget(null);
		}
	};

	if (loading && items.length === 0) {
		return <LoadingState />;
	}

	const detailBefore = detailEntry ? parseStateJson(detailEntry.before_state) : null;
	const detailAfter = detailEntry ? parseStateJson(detailEntry.after_state) : null;

	return (
		<Box>
			<PageHeader title={t('audit.title')} description={t('audit.description')} />

			<LicenseNotice messageKey="license.lockedAudit" />

			<Paper variant="outlined">
				{/* AF-06 (Phase 3): a failed audit fetch is no longer silently
				    rendered as the "no entries" empty state — the error is
				    surfaced with the retry affordance used across the app. */}
				{error && items.length === 0 ? (
					<ErrorState message={error} onRetry={() => fetchEntries({ page: 1, per_page: 20 })} />
				) : items.length === 0 ? (
					<EmptyState message={t('audit.noEntries')} />
				) : (
					<ResponsiveTable
						minWidth={880}
						label={t('audit.title')}
						data-testid="audit-table-scroll"
					>
					<Table size="small" data-testid="audit-table">
						<TableHead>
							<TableRow>
								<TableCell>{t('audit.date')}</TableCell>
								<TableCell>{t('audit.actionType')}</TableCell>
								<TableCell>{t('audit.objectKey')}</TableCell>
								<TableCell>{t('audit.user')}</TableCell>
								<TableCell>{t('audit.ip')}</TableCell>
								<TableCell align="center">{t('common.actions')}</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{items.map((entry) => (
								<TableRow key={entry.id} hover data-testid={`audit-row-${entry.id}`}>
									<TableCell sx={{ whiteSpace: 'nowrap' }}>{formatDate(entry.created_at)}</TableCell>
									<TableCell>
										<Chip
											size="small"
											label={t(`audit.actions.${entry.action_type}`, entry.action_type)}
											data-testid={`audit-action-type-${entry.id}`}
											data-action-type={entry.action_type}
										/>
									</TableCell>
									<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
										{entry.object_key}
									</TableCell>
									<TableCell>{entry.user_login || '—'}</TableCell>
									<TableCell sx={{ fontFamily: 'monospace', fontSize: 12 }}>
										{entry.ip_address || '—'}
									</TableCell>
									<TableCell align="center">
										<Stack direction="row" justifyContent="center" spacing={0.5}>
											<Tooltip title={t('audit.viewDetails')}>
												<IconButton
													size="small"
													onClick={() => setDetailEntry(entry)}
													aria-label={t('audit.viewDetails')}
													data-testid={`audit-view-details-${entry.id}`}
												>
													<Visibility fontSize="small" />
												</IconButton>
											</Tooltip>
											{Number(entry.is_rolled_back) === 1 ? (
												<Tooltip title={t('audit.rolledBack')}>
													<CheckCircle
														fontSize="small"
														color="success"
														sx={{ alignSelf: 'center' }}
														data-testid={`audit-rolled-back-indicator-${entry.id}`}
													/>
												</Tooltip>
											) : entry.action_type !== 'rollback' && entry.rollbackable !== false && licenseActive ? (
												// WP-6B (DATA-005): the server annotates every
												// entry with `rollbackable` (rule-builder events,
												// lifecycle records ... are tracked but not
												// restorable). Only explicitly non-rollbackable
												// entries hide the control; a legacy payload
												// without the annotation keeps the old behavior.
												<Tooltip title={t('audit.rollback')}>
													<IconButton
														size="small"
														color="warning"
														disabled={rollingBackId === entry.id}
														onClick={() => setRollbackTarget(entry)}
														aria-label={t('audit.rollback')}
														data-testid={`audit-rollback-button-${entry.id}`}
													>
														<Replay fontSize="small" />
													</IconButton>
												</Tooltip>
											) : null}
										</Stack>
									</TableCell>
								</TableRow>
							))}
						</TableBody>
					</Table>
					</ResponsiveTable>
				)}
			</Paper>

			{totalPages > 1 && (
				<Stack direction="row" justifyContent="center" sx={{ mt: 2 }}>
					<Pagination
						count={totalPages}
						page={page}
						onChange={handlePageChange}
						color="primary"
						aria-label={t('common.paginationNavigation')}
						getItemAriaLabel={getPaginationItemAriaLabel}
						data-testid="audit-pagination"
					/>
				</Stack>
			)}

			{/* Detail dialog */}
			<Dialog
				open={Boolean(detailEntry)}
				onClose={() => setDetailEntry(null)}
				fullWidth
				maxWidth="sm"
				data-testid="audit-detail-dialog"
			>
				<DialogTitle>{t('audit.viewDetails')}</DialogTitle>
				<DialogContent>
					{detailEntry && (
						<Stack spacing={2}>
							<Box>
								<strong>{t('audit.beforeState')}:</strong>
								<pre
									data-testid="audit-before-state"
									data-invalid-json={detailBefore.invalid ? 'true' : 'false'}
									style={{ whiteSpace: 'pre-wrap', fontSize: 12, background: '#f4f6f6', padding: 8, borderRadius: 6 }}
								>
									{detailBefore.text}
								</pre>
							</Box>
							<Box>
								<strong>{t('audit.afterState')}:</strong>
								<pre
									data-testid="audit-after-state"
									data-invalid-json={detailAfter.invalid ? 'true' : 'false'}
									style={{ whiteSpace: 'pre-wrap', fontSize: 12, background: '#f4f6f6', padding: 8, borderRadius: 6 }}
								>
									{detailAfter.text}
								</pre>
							</Box>
						</Stack>
					)}
				</DialogContent>
				<DialogActions>
					<Button onClick={() => setDetailEntry(null)}>{t('common.close')}</Button>
				</DialogActions>
			</Dialog>

			{/* Rollback confirmation */}
			<Dialog open={Boolean(rollbackTarget)} onClose={() => setRollbackTarget(null)} data-testid="audit-rollback-dialog">
				<DialogTitle>{t('common.confirm')}</DialogTitle>
				<DialogContent>{t('audit.rollbackConfirm')}</DialogContent>
				<DialogActions>
					<Button onClick={() => setRollbackTarget(null)}>{t('common.cancel')}</Button>
					<Button
						variant="contained"
						color="warning"
						// WP-6B (UI-002): the confirmation must not be re-triggerable
						// while the rollback request it launched is still in flight.
						disabled={Boolean(rollingBackId)}
						onClick={handleRollback}
						data-testid="audit-confirm-rollback-button"
					>
						{t('audit.rollback')}
					</Button>
				</DialogActions>
			</Dialog>
		</Box>
	);
}
