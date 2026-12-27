import React, { useEffect, useMemo, Fragment } from 'react';
import {
	Grid,
	Card,
	CardContent,
	Typography,
	Box,
	Stack,
	Chip,
	Button,
	Divider,
	Alert,
} from '@mui/material';
import {
	AdminPanelSettings,
	Key,
	History,
	Rule as RuleIcon,
	GridOn as MatrixIcon,
	AccountTree as AttributionIcon,
	Settings as SettingsIcon,
} from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router-dom';
import { useStoreActions, useStoreState } from 'easy-peasy';
import PageHeader from '../components/common/PageHeader';
// WP-6B (UI-003): the dashboard must render a diagnosable error state when
// every data source fails, and an explicit warning banner when only some do.
import { LoadingState, ErrorState } from '../components/common/StateViews';
// License-Protected Features are hidden from the dashboard while unlicensed;
// Core counters (roles, capabilities, users) stay available.
import LicenseNotice from '../components/common/LicenseNotice';

// Central boolean-like normalization: the REST API / database may deliver
// is_active as true, 1, "1", "0", 0 or false. String "0" is TRUTHY in JS
// (Boolean("0") === true) - the root cause of the dashboard's active-rules
// stat reading 0 (and, elsewhere, of the inactive-rule-reactivation bug).
// Everything boolean-like in the app goes through this helper.
// Kept as a named export: cypress/component/RuleFormDialog.cy.js imports it.
export function normalizeBool(value) {
	if (value === true || value === 1) return true;
	if (value === false || value === 0 || value == null) return false;
	if (typeof value === 'string') {
		const v = value.trim().toLowerCase();
		return v === '1' || v === 'true' || v === 'yes' || v === 'on' || v === 'active';
	}
	return false;
}

// ---------------------------------------------------------------------
// Stat cards
// ---------------------------------------------------------------------

function StatCard({ icon: Icon, label, description, value, testId, error, onRetry }) {
	const { t } = useTranslation();
	return (
		<Card
			variant="outlined"
			data-testid={testId}
			sx={{
				height: '100%',
				transition: 'box-shadow 150ms ease-in-out',
				'&:hover': { boxShadow: 2 },
			}}
		>
			<CardContent sx={{ p: 2, '&:last-child': { pb: 2 } }}>
				<Stack spacing={1.25}>
					<Stack direction="row" spacing={1.5} alignItems="center">
						<Box
							sx={{
								width: 44,
								height: 44,
								borderRadius: 2,
								flexShrink: 0,
								display: 'flex',
								alignItems: 'center',
								justifyContent: 'center',
								backgroundColor: (theme) => `${theme.palette.primary.main}1a`,
								color: 'primary.main',
							}}
						>
							<Icon fontSize="small" />
						</Box>
						<Typography variant="body2" sx={{ fontWeight: 600 }}>
							{label}
						</Typography>
					</Stack>
					{/* SRM-1115-030: a failed source must not masquerade as a
					    real zero. Each affected card explains the failure and
					    offers a retry scoped to that source. */}
					{error ? (
						<Alert
							severity="error"
							data-testid={`${testId}-error`}
							action={
								<Button
									color="inherit"
									size="small"
									onClick={onRetry}
									data-testid={`${testId}-retry`}
								>
									{t('common.retry')}
								</Button>
							}
						>
							{typeof error === 'string' && error.trim() ? error : t('common.error')}
						</Alert>
					) : (
						<>
							<Typography
								variant="h4"
								sx={{ fontWeight: 700, fontVariantNumeric: 'tabular-nums' }}
								data-testid={testId ? `${testId}-value` : undefined}
							>
								{value}
							</Typography>
							{/* minHeight keeps the four cards visually balanced when the
							    contextual descriptions wrap onto a different number of
							    lines at narrow widths. */}
							<Typography
								variant="caption"
								color="text.secondary"
								sx={{ display: 'block', minHeight: 28 }}
							>
								{description}
							</Typography>
						</>
					)}
				</Stack>
			</CardContent>
		</Card>
	);
}

// ---------------------------------------------------------------------
// Role distribution visualization
// ---------------------------------------------------------------------

// Horizontal bars of users currently assigned to each role. The data comes
// straight from RolesController::list_roles ("user_count" per role), which
// the page fetches anyway - no extra requests, no invented history.
// Axis-free and dependency-free on purpose: bars are divs, labels are text
// with fixed width bands, so the layout mirrors automatically in RTL.
function RoleDistributionCard({ roles, error, onRetry }) {
	const { t } = useTranslation();

	const sorted = useMemo(
		() =>
			[...roles].sort(
				(a, b) =>
					(Number(b.user_count) || 0) - (Number(a.user_count) || 0) ||
					String(a.display_name).localeCompare(String(b.display_name))
			),
		[roles]
	);
	const max = sorted.reduce((m, r) => Math.max(m, Number(r.user_count) || 0), 0);
	const covered = sorted.filter((r) => (Number(r.user_count) || 0) > 0).length;

	return (
		<Card variant="outlined" sx={{ height: '100%' }}>
			<CardContent sx={{ p: 2.5, '&:last-child': { pb: 2.5 } }}>
				<Typography variant="h5" component="h2">
					{t('dashboard.distribution.title')}
				</Typography>
				<Typography variant="body2" color="text.secondary">
					{t('dashboard.distribution.subtitle')}
				</Typography>

				{error ? (
					<Alert
						severity="error"
						sx={{ mt: 2 }}
						data-testid="dashboard-distribution-error"
						action={
							<Button color="inherit" size="small" onClick={onRetry} data-testid="dashboard-distribution-retry">
								{t('common.retry')}
							</Button>
						}
					>
						{typeof error === 'string' && error.trim() ? error : t('common.error')}
					</Alert>
				) : max === 0 ? (
					<Box sx={{ py: 6 }} data-testid="dashboard-distribution-empty">
						<Typography variant="body2" color="text.secondary" align="center">
							{t('dashboard.distribution.empty')}
						</Typography>
					</Box>
				) : (
					<>
						<Stack
							spacing={1.5}
							// Long role lists scroll inside the card instead of
							// stretching the row beyond the activity card.
							sx={{ mt: 2.5, ...(sorted.length > 8 ? { maxHeight: 432, overflowY: 'auto', pr: 1 } : {}) }}
						>
							{sorted.map((role) => {
								const count = Number(role.user_count) || 0;
								const pct = max > 0 ? Math.max((count / max) * 100, 2) : 0;
								return (
									<Box key={role.role_key} sx={{ display: 'flex', alignItems: 'center', gap: 1.5 }}>
										<Typography
											variant="body2"
											title={role.display_name}
											data-testid={`distribution-label-${role.role_key}`}
											sx={{
												width: '38%',
												flexShrink: 0,
												overflowWrap: 'anywhere',
												lineHeight: 1.3,
											}}
										>
											{role.display_name}
										</Typography>
										<Box
											sx={{
												flexGrow: 1,
												minWidth: 0,
												height: 8,
												borderRadius: 999,
												backgroundColor: count > 0 ? 'action.hover' : 'transparent',
											}}
										>
											<Box
												role="img"
												aria-label={t('dashboard.distribution.barAria', { name: role.display_name, count })}
												data-testid={`distribution-bar-${role.role_key}`}
												sx={{
													height: '100%',
													width: `${count > 0 ? pct : 0}%`,
													borderRadius: 999,
													backgroundColor: 'primary.main',
												}}
											/>
										</Box>
										<Typography
											variant="body2"
											sx={{
												width: 36,
												textAlign: 'end',
												fontVariantNumeric: 'tabular-nums',
												color: count > 0 ? 'text.primary' : 'text.disabled',
											}}
										>
											{count}
										</Typography>
									</Box>
								);
							})}
						</Stack>
						<Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 2 }}>
							{t('dashboard.distribution.summary', { covered, total: sorted.length })}
						</Typography>
					</>
				)}
			</CardContent>
		</Card>
	);
}

// ---------------------------------------------------------------------
// Recent activity
// ---------------------------------------------------------------------

function RecentActivityCard({ entries, error, onRetry }) {
	const { t } = useTranslation();
	const navigate = useNavigate();

	// Mirrors the timestamp interpretation used by AuditPage so both surfaces
	// render identical dates: audit rows store UTC ("Y-m-d H:i:s" via gmdate)
	// and are annotated with 'Z' before parsing.
	const formatDate = (dateStr) => {
		if (!dateStr) return '?';
		return new Date(String(dateStr).replace(' ', 'T') + 'Z').toLocaleString();
	};

	return (
		<Card variant="outlined" sx={{ height: '100%' }}>
			<CardContent sx={{ p: 2.5, '&:last-child': { pb: 2.5 } }}>
				<Typography variant="h5" component="h2">
					{t('dashboard.activity.title')}
				</Typography>
				<Typography variant="body2" color="text.secondary">
					{t('dashboard.activity.subtitle')}
				</Typography>

				{error ? (
					<Alert
						severity="error"
						sx={{ mt: 2 }}
						data-testid="dashboard-activity-error"
						action={
							<Button color="inherit" size="small" onClick={onRetry} data-testid="dashboard-activity-retry">
								{t('common.retry')}
							</Button>
						}
					>
						{typeof error === 'string' && error.trim() ? error : t('common.error')}
					</Alert>
				) : entries.length === 0 ? (
					<Box sx={{ py: 5 }} data-testid="dashboard-activity-empty">
						<Typography variant="body2" color="text.secondary" align="center">
							{t('audit.noEntries')}
						</Typography>
					</Box>
				) : (
					<>
						<Stack sx={{ mt: 2 }}>
							{entries.map((entry, idx) => (
								<Fragment key={entry.id}>
									{idx > 0 ? <Divider /> : null}
									<Box sx={{ py: 1.25, minWidth: 0 }} data-testid={`activity-entry-${entry.id}`}>
										<Box
											sx={{
												display: 'flex',
												alignItems: 'center',
												justifyContent: 'space-between',
												gap: 1,
												flexWrap: 'wrap',
											}}
										>
											<Chip
												size="small"
												label={t(`audit.actions.${entry.action_type}`, entry.action_type)}
												data-testid={`activity-action-${entry.id}`}
											/>
											<Typography variant="caption" color="text.secondary">
												{formatDate(entry.created_at)}
											</Typography>
										</Box>
										<Box
											sx={{
												display: 'flex',
												alignItems: 'center',
												justifyContent: 'space-between',
												gap: 1,
												mt: 0.75,
												flexWrap: 'wrap',
											}}
										>
											<Typography
												variant="body2"
												noWrap
												sx={{ fontFamily: 'monospace', fontSize: 13 }}
											>
												{entry.object_key}
											</Typography>
											<Typography variant="caption" color="text.secondary">
												{entry.user_login || '\u2014'}
											</Typography>
										</Box>
									</Box>
								</Fragment>
							))}
						</Stack>
						<Button size="small" onClick={() => navigate('/audit')} sx={{ mt: 1 }}>
							{t('dashboard.activity.viewAll')}
						</Button>
					</>
				)}
			</CardContent>
		</Card>
	);
}

// ---------------------------------------------------------------------
// Quick actions
// ---------------------------------------------------------------------

// The same SPA routes the sidebar exposes (AppLayout navItems). Clicking
// navigates with react-router's navigate(), so no URLs are invented and the
// HashRouter contract (cy.window().location.hash navigation tests) holds.
const QUICK_ACTIONS = [
	{ path: '/matrix', labelKey: 'nav.matrix', icon: MatrixIcon },
	{ path: '/roles', labelKey: 'nav.roles', icon: AdminPanelSettings },
	{ path: '/rules', labelKey: 'nav.rules', icon: RuleIcon },
	{ path: '/attribution', labelKey: 'nav.attribution', icon: AttributionIcon },
	{ path: '/audit', labelKey: 'nav.audit', icon: History },
	{ path: '/settings', labelKey: 'nav.settings', icon: SettingsIcon },
];

function QuickActionsCard() {
	const { t } = useTranslation();
	const navigate = useNavigate();

	return (
		<Card variant="outlined">
			<CardContent sx={{ p: 2.5, '&:last-child': { pb: 2.5 } }}>
				<Typography variant="h5" component="h2">
					{t('dashboard.quickActions.title')}
				</Typography>
				<Typography variant="body2" color="text.secondary">
					{t('dashboard.quickActions.subtitle')}
				</Typography>
				<Stack direction="row" flexWrap="wrap" useFlexGap spacing={1.25} sx={{ mt: 2 }}>
					{QUICK_ACTIONS.map(({ path, labelKey, icon: Icon }) => (
						<Button
							key={path}
							variant="outlined"
							startIcon={<Icon />}
							onClick={() => navigate(path)}
							data-testid={`quick-action-${path.replace(/^\//, '') || 'dashboard'}`}
						>
							{t(labelKey)}
						</Button>
					))}
				</Stack>
			</CardContent>
		</Card>
	);
}

// ---------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------

export default function DashboardPage() {
	const { t } = useTranslation();

	const roles = useStoreState((s) => s.roles.items);
	const fetchRoles = useStoreActions((a) => a.roles.fetchAll);

	const capabilities = useStoreState((s) => s.capabilities.items);
	const fetchCapabilities = useStoreActions((a) => a.capabilities.fetchAll);

	const auditPreviewItems = useStoreState((s) => s.audit.previewItems);
	const auditPreviewTotal = useStoreState((s) => s.audit.previewTotal);
	const fetchAuditPreview = useStoreActions((a) => a.audit.fetchPreview);

	const rules = useStoreState((s) => s.rules.items);
	const fetchRules = useStoreActions((a) => a.rules.fetchAll);

	const loading = useStoreState(
		(s) => s.roles.loading || s.capabilities.loading || s.audit.previewLoading || s.rules.loading
	);

	// WP-6B (UI-003): each store already records its error; the page ignored
	// them, so a failed dashboard render silently showed zeros as real data.
	const rolesError = useStoreState((s) => s.roles.error);
	const capabilitiesError = useStoreState((s) => s.capabilities.error);
	const auditError = useStoreState((s) => s.audit.previewError);
	const rulesError = useStoreState((s) => s.rules.error);
	// SRM-1115-030: every loadable source is described once so the warning,
	// all-failed condition and per-card retries cannot drift apart. Each card
	// also receives its own source's failure/retry rather than only a page-level
	// banner with a hard-coded source count.
	const dataSources = [
		{ key: 'roles', error: rolesError, retry: fetchRoles },
		{ key: 'capabilities', error: capabilitiesError, retry: fetchCapabilities },
		{
			key: 'audit',
			error: auditError,
			retry: () => fetchAuditPreview({ page: 1, per_page: 5 }),
		},
		{ key: 'rules', error: rulesError, retry: fetchRules },
	];
	const failedImports = dataSources.filter((source) => Boolean(source.error));
	const firstError = failedImports.length > 0 ? failedImports[0].error : null;
	const retryAll = () => {
		dataSources.forEach((source) => source.retry());
	};

	useEffect(() => {
		fetchRoles();
		fetchCapabilities();
		fetchAuditPreview({ page: 1, per_page: 5 });
		fetchRules();
	}, []);

	if (loading && roles.length === 0) {
		return <LoadingState />;
	}

	// WP-6B (UI-003, all sources failed): a dashboard where NOTHING loaded is
	// not "a dashboard with zero stats" — it is a diagnosable error with a
	// retry that re-runs the failed fetches.
	if (
		!loading &&
		dataSources.length > 0 &&
		failedImports.length === dataSources.length &&
		roles.length === 0 &&
		capabilities.length === 0 &&
		auditPreviewItems.length === 0 &&
		rules.length === 0
	) {
		return (
			<Box>
				<PageHeader title={t('dashboard.title')} description={t('dashboard.welcomeMessage')} />
				<LicenseNotice />
				<ErrorState message={firstError} onRetry={retryAll} />
			</Box>
		);
	}

	// Normalize "1"/1/"0"/0/true/false to a real boolean before counting -
	// fixes the stat permanently reading 0 when the API returns strings.
	const activeRulesCount = rules.filter((r) => normalizeBool(r.is_active)).length;

	// auditPreviewTotal is the paginated total from AuditController (all
	// recorded entries), not the length of the 5-entry preview shown below.
	const recentChangesValue =
		typeof auditPreviewTotal === 'number' ? auditPreviewTotal : auditPreviewItems.length;

	return (
		<Box>
			<PageHeader title={t('dashboard.title')} description={t('dashboard.welcomeMessage')} />
			<LicenseNotice />

			{/* WP-6B (UI-003, partial failure): when some data sources failed,
			    the cards that did load stay visible, but the missing pieces are
			    announced instead of quietly reading as zeros. */}
			{failedImports.length > 0 && (
				<Alert
					severity="warning"
					sx={{ mb: 2 }}
					data-testid="dashboard-partial-load-warning"
				>
					{t('dashboard.partialLoad', {
						failed: failedImports.length,
						total: dataSources.length,
					})}
				</Alert>
			)}

			{/* MUI v7 Grid: the `item` prop was removed in v7; the new API uses
			    size={{ xs, sm, md }} directly on the Grid child. */}
			<Grid container spacing={2.5}>
				<Grid size={{ xs: 12, sm: 6, md: 3 }}>
					<StatCard
						icon={AdminPanelSettings}
						label={t('dashboard.totalRoles')}
						description={t('dashboard.totalRolesDesc')}
						value={roles.length}
						error={rolesError}
						onRetry={fetchRoles}
						testId="dashboard-stat-roles"
					/>
				</Grid>
				<Grid size={{ xs: 12, sm: 6, md: 3 }}>
					<StatCard
						icon={Key}
						label={t('dashboard.totalCapabilities')}
						description={t('dashboard.totalCapabilitiesDesc')}
						value={capabilities.length}
						error={capabilitiesError}
						onRetry={fetchCapabilities}
						testId="dashboard-stat-capabilities"
					/>
				</Grid>
				<Grid size={{ xs: 12, sm: 6, md: 3 }}>
					<StatCard
						icon={History}
						label={t('dashboard.recentChanges')}
						description={t('dashboard.recentChangesDesc')}
						value={recentChangesValue}
						error={auditError}
						onRetry={() => fetchAuditPreview({ page: 1, per_page: 5 })}
						testId="dashboard-stat-recent-changes"
					/>
				</Grid>
				<Grid size={{ xs: 12, sm: 6, md: 3 }}>
					<StatCard
						icon={RuleIcon}
						label={t('dashboard.activeRules')}
						description={t('dashboard.activeRulesDesc', { total: rules.length })}
						value={activeRulesCount}
						error={rulesError}
						onRetry={fetchRules}
						testId="dashboard-stat-active-rules"
					/>
				</Grid>

				<Grid size={{ xs: 12, md: 7 }}>
					<RoleDistributionCard roles={roles} error={rolesError} onRetry={fetchRoles} />
				</Grid>
				<Grid size={{ xs: 12, md: 5 }}>
					<RecentActivityCard
						entries={auditPreviewItems}
						error={auditError}
						onRetry={() => fetchAuditPreview({ page: 1, per_page: 5 })}
					/>
				</Grid>

				<Grid size={{ xs: 12 }}>
					<QuickActionsCard />
				</Grid>
			</Grid>
		</Box>
	);
}
