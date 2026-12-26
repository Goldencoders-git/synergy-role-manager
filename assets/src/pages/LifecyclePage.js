import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
	Box,
	Paper,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableRow,
	IconButton,
	Button,
	Chip,
	Stack,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	TextField,
	MenuItem,
	Autocomplete,
	Typography,
	Divider,
	Tooltip,
	Alert,
} from '@mui/material';
import {
	Add,
	Autorenew,
	DeleteOutline,
	History,
	PlayCircleOutline,
} from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import ResponsiveTable from '../components/common/ResponsiveTable';
import { LoadingState, EmptyState, ErrorState } from '../components/common/StateViews';
import { lifecycleApi } from '../api/endpoints';

// Duration bounds shared by both the New Assignment and Renew dialogs and
// mirrored by the server contract (1..3650 days, whole numbers only).
export const MAX_DURATION_DAYS = 3650;

/**
 * Parses a duration input strictly: only whole numbers in 1..3650 are valid.
 * Returns null for empty, fractional, non-numeric, negative or out-of-range
 * values so the dialogs can disable submit and show a clear localized error
 * instead of relying on the browser's native min/max validity (F-16).
 */
export function parseDurationDays(raw) {
	const text = String(raw ?? '').trim();
	if (!/^\d+$/.test(text)) {
		return null;
	}
	const days = Number(text);
	if (!Number.isSafeInteger(days) || days < 1 || days > MAX_DURATION_DAYS) {
		return null;
	}
	return days;
}

const STATUS_COLOR = {
	active: 'success',
	expiring: 'warning',
	expired: 'error',
	cancelled: 'default',
};

/**
 * Role Lifecycle Management.
 *
 * Time-limited role assignments. Distinct from the Rule Builder: a rule says
 * when a rule applies, an assignment says how long a user keeps a role.
 * Expiration is applied by the server's scheduled sweep, not by opening this
 * page; the "process expired now" action only triggers the same safe sweep.
 */
export default function LifecyclePage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();

	const items = useStoreState((s) => s.lifecycle.items);
	const loading = useStoreState((s) => s.lifecycle.loading);
	const saving = useStoreState((s) => s.lifecycle.saving);
	const settingsSaving = useStoreState((s) => s.lifecycle.settingsSaving);
	const error = useStoreState((s) => s.lifecycle.error);
	const behavior = useStoreState((s) => s.lifecycle.behavior);
	const expiringDays = useStoreState((s) => s.lifecycle.expiringDays);

	const fetchAll = useStoreActions((a) => a.lifecycle.fetchAll);
	const assign = useStoreActions((a) => a.lifecycle.assign);
	const renew = useStoreActions((a) => a.lifecycle.renew);
	const cancel = useStoreActions((a) => a.lifecycle.cancel);
	const runSweep = useStoreActions((a) => a.lifecycle.runSweep);
	const updateSettings = useStoreActions((a) => a.lifecycle.updateSettings);

	const roles = useStoreState((s) => s.roles.items);
	const fetchRoles = useStoreActions((a) => a.roles.fetchAll);

	const [statusFilter, setStatusFilter] = useState('all');
	const [createOpen, setCreateOpen] = useState(false);
	const [renewTarget, setRenewTarget] = useState(null);
	const [historyTarget, setHistoryTarget] = useState(null);
	const [behaviorDraft, setBehaviorDraft] = useState('remove_role');
	const [daysDraft, setDaysDraft] = useState(7);

	useEffect(() => {
		fetchAll();
		fetchRoles();
	}, []);

	useEffect(() => {
		setBehaviorDraft(behavior);
		setDaysDraft(expiringDays);
	}, [behavior, expiringDays]);

	const saveSettings = async () => {
		try {
			await updateSettings({
				behavior: behaviorDraft,
				expiring_days: Number(daysDraft),
			});
			notify(t('lifecycle.settingsSaved'), 'success');
		} catch (err) {
			notify(err.message || t('common.error'), 'error');
		}
	};

	const visible = useMemo(
		() => (statusFilter === 'all' ? items : items.filter((item) => item.status === statusFilter)),
		[items, statusFilter]
	);

	const notify = (message, variant) => enqueueSnackbar(message, { variant });

	const handleSweep = async () => {
		try {
			const result = await runSweep();
			// SRM-1115-018: the summary must surface failed and lock-contention
			// results, not only the processed/skipped counters.
			const expired = Number(result.expired || 0) + Number(result.restored || 0);
			const skipped = Number(result.skipped || 0);
			const failed = Number(result.failed || 0);
			notify(
				t('lifecycle.sweepResult', { expired, skipped, failed }),
				failed > 0 ? 'warning' : 'info'
			);
			if (result.locked) {
				notify(t('lifecycle.sweepLocked'), 'warning');
			}
		} catch (err) {
			notify(err.message || t('common.error'), 'error');
		}
	};

	const handleCancel = async (item) => {
		if (!window.confirm(t('lifecycle.cancelConfirm', { user: item.display_name, role: item.role_name }))) {
			return;
		}
		try {
			await cancel(item.id);
			notify(t('lifecycle.cancelled'), 'success');
		} catch (err) {
			notify(err.message || t('common.error'), 'error');
		}
	};

	if (loading && items.length === 0) {
		return <LoadingState />;
	}

	return (
		<Box>
			<PageHeader
				title={t('lifecycle.title')}
				description={t('lifecycle.description')}
				actions={
					<Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
						<Button
							variant="outlined"
							startIcon={<PlayCircleOutline />}
							onClick={handleSweep}
							data-testid="lifecycle-run-sweep"
						>
							{t('lifecycle.runSweep')}
						</Button>
						<Button
							variant="contained"
							startIcon={<Add />}
							onClick={() => setCreateOpen(true)}
							data-testid="lifecycle-add-button"
						>
							{t('lifecycle.newAssignment')}
						</Button>
					</Stack>
				}
			/>

			<Paper variant="outlined" sx={{ p: 2, mb: 2, minWidth: 0 }}>
				<Stack spacing={2}>
					<Alert severity="info" data-testid="lifecycle-behavior-note">
						{t('lifecycle.behaviorNote')}{' '}
						{behavior === 'restore_previous'
							? t('lifecycle.behaviorRestore')
							: t('lifecycle.behaviorRemove')}{' '}
						{t('lifecycle.expiringNote', { days: expiringDays })}
					</Alert>
					<Alert severity="warning" data-testid="lifecycle-cron-note">
						{t('lifecycle.cronNote')}
					</Alert>
					<Stack
						direction={{ xs: 'column', sm: 'row' }}
						spacing={2}
						alignItems={{ xs: 'stretch', sm: 'center' }}
					>
						<TextField
							select
							size="small"
							label={t('lifecycle.behaviorLabel')}
							value={behaviorDraft}
							onChange={(e) => setBehaviorDraft(e.target.value)}
							sx={{
								width: { xs: '100%', sm: 'auto' },
								minWidth: { xs: 0, sm: 260 },
							}}
							data-testid="lifecycle-behavior-select"
						>
							<MenuItem value="remove_role">{t('lifecycle.behaviorRemoveOption')}</MenuItem>
							<MenuItem value="restore_previous">{t('lifecycle.behaviorRestoreOption')}</MenuItem>
						</TextField>
						<TextField
							type="number"
							size="small"
							label={t('lifecycle.expiringDaysLabel')}
							value={daysDraft}
							onChange={(e) => setDaysDraft(e.target.value)}
							inputProps={{ min: 0, max: 90 }}
							sx={{ width: { xs: '100%', sm: 220 }, minWidth: 0 }}
							data-testid="lifecycle-expiring-days"
						/>
						<Button
							variant="outlined"
							onClick={saveSettings}
							disabled={settingsSaving}
							sx={{ alignSelf: { xs: 'flex-start', sm: 'center' } }}
							data-testid="lifecycle-save-settings"
						>
							{t('common.save')}
						</Button>
					</Stack>
				</Stack>
			</Paper>

			<Stack
				direction={{ xs: 'column', sm: 'row' }}
				spacing={2}
				sx={{ mb: 2, minWidth: 0 }}
				alignItems={{ xs: 'stretch', sm: 'center' }}
			>
				<TextField
					select
					size="small"
					label={t('lifecycle.filterStatus')}
					value={statusFilter}
					onChange={(e) => setStatusFilter(e.target.value)}
					sx={{
						width: { xs: '100%', sm: 'auto' },
						minWidth: { xs: 0, sm: 200 },
					}}
					data-testid="lifecycle-status-filter"
				>
					<MenuItem value="all">{t('lifecycle.statusAll')}</MenuItem>
					{['active', 'expiring', 'expired', 'cancelled'].map((status) => (
						<MenuItem key={status} value={status}>
							{t(`lifecycle.status.${status}`)}
						</MenuItem>
					))}
				</TextField>
			</Stack>

			{error && items.length === 0 ? (
				<ErrorState message={error} onRetry={() => fetchAll()} />
			) : (
				<>
					{error ? (
						<Alert
							severity="error"
							data-testid="lifecycle-error-banner"
							action={
								<Button
									color="inherit"
									size="small"
									onClick={() => fetchAll()}
									data-testid="lifecycle-error-retry"
								>
									{t('common.retry')}
								</Button>
							}
							sx={{ mb: 2 }}
						>
							{error}
						</Alert>
					) : null}
					<Paper variant="outlined">
						{visible.length === 0 ? (
							<EmptyState message={t('lifecycle.empty')} />
						) : (
						<ResponsiveTable minWidth={820} label={t('lifecycle.title')}>
							<Table size="small">
								<TableHead>
									<TableRow>
										<TableCell>{t('lifecycle.user')}</TableCell>
										<TableCell>{t('lifecycle.role')}</TableCell>
										<TableCell>{t('lifecycle.expiresLocal')}</TableCell>
										<TableCell>{t('lifecycle.statusLabel')}</TableCell>
										<TableCell align="center">{t('common.actions')}</TableCell>
									</TableRow>
								</TableHead>
								<TableBody>
									{visible.map((item) => (
										<TableRow key={item.id} data-testid={`lifecycle-row-${item.id}`}>
											<TableCell>
												<Typography variant="body2">{item.display_name}</Typography>
												<Typography variant="caption" color="text.secondary">
													{item.user_login} (#{item.user_id})
												</Typography>
											</TableCell>
											<TableCell>
												<Typography variant="body2">{item.role_name}</Typography>
												<Typography variant="caption" color="text.secondary">
													{item.role_key}
												</Typography>
											</TableCell>
											<TableCell>
												{item.expires_local}
												{item.status === 'expiring' || item.status === 'active' ? (
													<Typography variant="caption" color="text.secondary" display="block">
														{t('lifecycle.daysLeft', { days: item.days_left })}
													</Typography>
												) : null}
											</TableCell>
											<TableCell>
												<Chip
													size="small"
													color={STATUS_COLOR[item.status] || 'default'}
													label={t(`lifecycle.status.${item.status}`, item.status)}
													data-testid={`lifecycle-status-${item.id}`}
												/>
											</TableCell>
											<TableCell align="center">
												{item.status === 'active' || item.status === 'expiring' ? (
													<>
														<Tooltip title={t('lifecycle.renew')}>
															<IconButton
																size="small"
																onClick={() => setRenewTarget(item)}
																data-testid={`lifecycle-renew-${item.id}`}
															>
																<Autorenew fontSize="small" />
															</IconButton>
														</Tooltip>
														<Tooltip title={t('lifecycle.cancel')}>
															<IconButton
																size="small"
																onClick={() => handleCancel(item)}
																data-testid={`lifecycle-cancel-${item.id}`}
															>
																<DeleteOutline fontSize="small" />
															</IconButton>
														</Tooltip>
													</>
												) : null}
												<Tooltip title={t('lifecycle.history')}>
													<IconButton
														size="small"
														onClick={() => setHistoryTarget(item)}
														data-testid={`lifecycle-history-${item.id}`}
													>
														<History fontSize="small" />
													</IconButton>
												</Tooltip>
											</TableCell>
										</TableRow>
									))}
								</TableBody>
							</Table>
						</ResponsiveTable>
					)}
					</Paper>
				</>
			)}

			<CreateDialog
				open={createOpen}
				roles={roles}
				saving={saving}
				onClose={() => setCreateOpen(false)}
				onSubmit={async (payload) => {
					try {
						await assign(payload);
						setCreateOpen(false);
						notify(t('lifecycle.assigned'), 'success');
					} catch (err) {
						notify(err.message || t('common.error'), 'error');
					}
				}}
			/>

			<RenewDialog
				target={renewTarget}
				saving={saving}
				onClose={() => setRenewTarget(null)}
				onSubmit={async (payload) => {
					try {
						await renew({ id: renewTarget.id, payload });
						setRenewTarget(null);
						notify(t('lifecycle.renewed'), 'success');
					} catch (err) {
						notify(err.message || t('common.error'), 'error');
					}
				}}
			/>

			<HistoryDialog target={historyTarget} onClose={() => setHistoryTarget(null)} />
		</Box>
	);
}

/**
 * SRM-1115-018: the paginated endpoint returns an object, while older
 * callers/tests may still provide a plain array. Normalize both shapes so the
 * picker always has items + pagination metadata.
 */
function normalizeUsersResponse(data, fallbackPage = 1) {
	if (Array.isArray(data)) {
		return {
			items: data,
			total: data.length,
			page: 1,
			per_page: data.length || 50,
			pages: 1,
			has_more: false,
		};
	}
	const items = Array.isArray(data?.items) ? data.items : [];
	return {
		items,
		total: Number(data?.total) || 0,
		page: Number(data?.page) || fallbackPage,
		per_page: Number(data?.per_page) || 50,
		pages: Number(data?.pages) || 0,
		has_more: Boolean(data?.has_more),
	};
}

const USERS_PER_PAGE = 50;

function CreateDialog({ open, roles, saving, onClose, onSubmit }) {
	const { t } = useTranslation();
	const [users, setUsers] = useState([]);
	const [user, setUser] = useState(null);
	const [roleKey, setRoleKey] = useState('');
	const [mode, setMode] = useState('days');
	const [days, setDays] = useState(30);
	const [date, setDate] = useState('');
	const [searchInput, setSearchInput] = useState('');
	const [searchTerm, setSearchTerm] = useState('');
	const [page, setPage] = useState(1);
	const [hasMore, setHasMore] = useState(false);
	const [usersLoading, setUsersLoading] = useState(false);
	const [usersError, setUsersError] = useState(null);
	const [reloadTick, setReloadTick] = useState(0);
	const requestSeq = useRef(0);
	const parsedDays = parseDurationDays(days);
	const durationError =
		mode === 'days' && parsedDays === null ? t('lifecycle.durationInvalid') : '';

	// SRM-1115-018: reset every field and pagination cursor when the dialog
	// closes, so reopening always starts from a clean draft instead of
	// reviving the previous user/role/expiry selection.
	useEffect(() => {
		if (open) {
			return;
		}
		requestSeq.current += 1;
		setUsers([]);
		setUser(null);
		setRoleKey('');
		setMode('days');
		setDays(30);
		setDate('');
		setSearchInput('');
		setSearchTerm('');
		setPage(1);
		setHasMore(false);
		setUsersLoading(false);
		setUsersError(null);
	}, [open]);

	// Server-side search with debounce: the full user directory is not
	// limited to the first page anymore. `reloadTick` retries a failed load.
	useEffect(() => {
		if (!open) {
			return undefined;
		}
		let cancelled = false;
		const timer = setTimeout(() => {
			const seq = ++requestSeq.current;
			setUsersLoading(true);
			setUsersError(null);
			lifecycleApi
				.users(searchTerm, 1, USERS_PER_PAGE)
				.then((data) => {
					if (cancelled || seq !== requestSeq.current) {
						return;
					}
					const normalized = normalizeUsersResponse(data, 1);
					setUsers(normalized.items);
					setPage(normalized.page);
					setHasMore(normalized.has_more);
				})
				.catch((err) => {
					if (cancelled || seq !== requestSeq.current) {
						return;
					}
					setUsersError((err && err.message) || t('common.error'));
				})
				.finally(() => {
					if (!cancelled && seq === requestSeq.current) {
						setUsersLoading(false);
					}
				});
		}, 200);
		return () => {
			cancelled = true;
			clearTimeout(timer);
		};
	}, [open, searchTerm, reloadTick]);

	const loadMoreUsers = async () => {
		if (usersLoading || !hasMore) {
			return;
		}
		const seq = ++requestSeq.current;
		setUsersLoading(true);
		setUsersError(null);
		try {
			const data = await lifecycleApi.users(searchTerm, page + 1, USERS_PER_PAGE);
			if (seq !== requestSeq.current) {
				return;
			}
			const normalized = normalizeUsersResponse(data, page + 1);
			setUsers((prev) => {
				const known = new Set(prev.map((item) => item.id));
				return [...prev, ...normalized.items.filter((item) => !known.has(item.id))];
			});
			setPage(normalized.page);
			setHasMore(normalized.has_more);
		} catch (err) {
			if (seq === requestSeq.current) {
				setUsersError((err && err.message) || t('common.error'));
			}
		} finally {
			if (seq === requestSeq.current) {
				setUsersLoading(false);
			}
		}
	};

	const submit = () => {
		if (mode === 'days' && parsedDays === null) {
			return;
		}
		const payload = { user_id: user ? user.id : 0, role_key: roleKey };
		if (mode === 'days') {
			payload.duration_days = parsedDays;
		} else {
			payload.expires_at = date;
		}
		onSubmit(payload);
	};

	return (
		<Dialog open={open} onClose={onClose} fullWidth maxWidth="sm" data-testid="lifecycle-create-dialog">
			<DialogTitle>{t('lifecycle.newAssignment')}</DialogTitle>
			<DialogContent dividers>
				<Stack spacing={2}>
					<Autocomplete
						options={users}
						value={user}
						loading={usersLoading}
						inputValue={searchInput}
						onInputChange={(event, value, reason) => {
							setSearchInput(value);
							if (reason === 'input' || reason === 'clear') {
								setSearchTerm(value);
							}
						}}
						onChange={(event, value) => setUser(value)}
						filterOptions={(options) => options}
						noOptionsText={usersError ? t('lifecycle.usersLoadError') : t('lifecycle.noUsers')}
						getOptionLabel={(option) =>
							option ? `${option.display_name} (${option.user_login})` : ''
						}
						isOptionEqualToValue={(option, value) => option.id === value.id}
						renderInput={(params) => (
							<TextField {...params} label={t('lifecycle.user')} required />
						)}
						data-testid="lifecycle-user-select"
					/>
					{usersError ? (
						<Alert
							severity="error"
							data-testid="lifecycle-users-error"
							action={
								<Button
									color="inherit"
									size="small"
									onClick={() => setReloadTick((n) => n + 1)}
									data-testid="lifecycle-users-retry"
								>
									{t('common.retry')}
								</Button>
							}
						>
							{usersError}
						</Alert>
					) : null}
					{hasMore ? (
						<Button
							variant="text"
							size="small"
							onClick={loadMoreUsers}
							disabled={usersLoading}
							sx={{ alignSelf: 'flex-start' }}
							data-testid="lifecycle-users-load-more"
						>
							{t('lifecycle.loadMoreUsers')}
						</Button>
					) : null}
					<TextField
						select
						required
						label={t('lifecycle.role')}
						value={roleKey}
						onChange={(e) => setRoleKey(e.target.value)}
						data-testid="lifecycle-role-select"
					>
						{roles.map((role) => (
							<MenuItem key={role.role_key} value={role.role_key}>
								{role.display_name || role.role_key}
							</MenuItem>
						))}
					</TextField>
					<TextField
						select
						label={t('lifecycle.expiryMode')}
						value={mode}
						onChange={(e) => setMode(e.target.value)}
						data-testid="lifecycle-mode-select"
					>
						<MenuItem value="days">{t('lifecycle.modeDuration')}</MenuItem>
						<MenuItem value="date">{t('lifecycle.modeDate')}</MenuItem>
					</TextField>
					{mode === 'days' ? (
						<TextField
							type="number"
							label={t('lifecycle.durationDays')}
							value={days}
							onChange={(e) => setDays(e.target.value)}
							inputProps={{ min: 1, max: MAX_DURATION_DAYS }}
							error={Boolean(durationError)}
							helperText={durationError || undefined}
							data-testid="lifecycle-duration-input"
						/>
					) : (
						<TextField
							type="date"
							label={t('lifecycle.expiryDate')}
							value={date}
							onChange={(e) => setDate(e.target.value)}
							InputLabelProps={{ shrink: true }}
							data-testid="lifecycle-date-input"
						/>
					)}
					<Typography variant="caption" color="text.secondary">
						{t('lifecycle.dateHint')}
					</Typography>
				</Stack>
			</DialogContent>
			<DialogActions>
				<Button onClick={onClose}>{t('common.cancel')}</Button>
				<Button
					variant="contained"
					onClick={submit}
					disabled={
						saving ||
						!user ||
						!roleKey ||
						(mode === 'days' ? parsedDays === null : !date)
					}
					data-testid="lifecycle-create-submit"
				>
					{t('lifecycle.assign')}
				</Button>
			</DialogActions>
		</Dialog>
	);
}

function RenewDialog({ target, saving, onClose, onSubmit }) {
	const { t } = useTranslation();
	const [days, setDays] = useState(30);
	const parsedDays = parseDurationDays(days);
	const durationError = parsedDays === null ? t('lifecycle.durationInvalid') : '';

	useEffect(() => {
		if (target) {
			setDays(30);
		}
	}, [target]);

	return (
		<Dialog open={Boolean(target)} onClose={onClose} maxWidth="xs" fullWidth data-testid="lifecycle-renew-dialog">
			<DialogTitle>{t('lifecycle.renew')}</DialogTitle>
			<DialogContent dividers>
				{target ? (
					<Stack spacing={2}>
						<Typography variant="body2">
							{target.display_name} - {target.role_name}
						</Typography>
						<Typography variant="caption" color="text.secondary">
							{t('lifecycle.currentExpiry', { date: target.expires_local })}
						</Typography>
						<TextField
							type="number"
							label={t('lifecycle.extendDays')}
							value={days}
							onChange={(e) => setDays(e.target.value)}
							inputProps={{ min: 1, max: MAX_DURATION_DAYS }}
							error={Boolean(durationError)}
							helperText={durationError || undefined}
							data-testid="lifecycle-renew-days"
						/>
					</Stack>
				) : null}
			</DialogContent>
			<DialogActions>
				<Button onClick={onClose}>{t('common.cancel')}</Button>
				<Button
					variant="contained"
					onClick={() => {
						if (parsedDays === null) {
							return;
						}
						onSubmit({ duration_days: parsedDays });
					}}
					disabled={saving || parsedDays === null}
					data-testid="lifecycle-renew-submit"
				>
					{t('lifecycle.renew')}
				</Button>
			</DialogActions>
		</Dialog>
	);
}

function HistoryDialog({ target, onClose }) {
	const { t } = useTranslation();
	const [events, setEvents] = useState([]);
	const [error, setError] = useState(null);

	useEffect(() => {
		if (!target) {
			setEvents([]);
			setError(null);
			return;
		}
		let cancelled = false;
		lifecycleApi
			.events(target.id)
			.then((data) => {
				if (!cancelled) {
					setEvents(Array.isArray(data) ? data : []);
				}
			})
			.catch((err) => {
				if (!cancelled) {
					setError(err.message || t('common.error'));
				}
			});
		return () => {
			cancelled = true;
		};
	}, [target]);

	return (
		<Dialog open={Boolean(target)} onClose={onClose} maxWidth="sm" fullWidth data-testid="lifecycle-history-dialog">
			<DialogTitle>{t('lifecycle.history')}</DialogTitle>
			<DialogContent dividers>
				{error ? (
					<Alert severity="error">{error}</Alert>
				) : events.length === 0 ? (
					<Typography variant="body2" color="text.secondary">
						{t('lifecycle.noEvents')}
					</Typography>
				) : (
					<Stack spacing={1.5} divider={<Divider />}>
						{events.map((event) => (
							<Box key={event.id}>
								<Stack direction="row" justifyContent="space-between" spacing={1}>
									<Typography variant="body2" sx={{ fontWeight: 600 }}>
										{t(`lifecycle.events.${event.event_type}`, event.event_type)}
									</Typography>
									<Typography variant="caption" color="text.secondary">
										{event.created_at} UTC
									</Typography>
								</Stack>
								{event.detail && typeof event.detail === 'object' ? (
									<Typography
										variant="caption"
										color="text.secondary"
										component="pre"
										sx={{ m: 0, whiteSpace: 'pre-wrap', fontFamily: 'monospace' }}
									>
										{JSON.stringify(event.detail)}
									</Typography>
								) : null}
							</Box>
						))}
					</Stack>
				)}
			</DialogContent>
			<DialogActions>
				<Button onClick={onClose}>{t('common.close')}</Button>
			</DialogActions>
		</Dialog>
	);
}
