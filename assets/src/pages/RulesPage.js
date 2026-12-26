import React, { useEffect, useState } from 'react';
import {
	Box,
	Paper,
	Stack,
	Card,
	CardContent,
	CardActions,
	Button,
	IconButton,
	Chip,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	DialogContentText,
	Typography,
	Tooltip,
	ToggleButtonGroup,
	ToggleButton,
	TextField,
	MenuItem,
} from '@mui/material';
import { Add, Edit, Delete, ContentCopy, ArrowUpward, ArrowDownward } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import { LoadingState, EmptyState, ErrorState } from '../components/common/StateViews';
import RuleFormDialog from '../components/rules/RuleFormDialog';
import LicenseNotice from '../components/common/LicenseNotice';
import { readLicenseState } from '../licensing';
import { ruleSummary, targetText } from '../utils/ruleSummary';

const restrictively = (action) => ['deny', 'redirect', 'message'].includes(action);

/**
 * Rule list as readable cards (v1.1.6).
 *
 * Each card states what the rule means, not just its raw fields, and offers
 * the full lifecycle: create, edit, duplicate, enable/disable, reorder by
 * priority and delete. Priorities are renumbered as whole numbers when
 * moved, so the stored order stays deterministic.
 */
export default function RulesPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();

	const rules = useStoreState((s) => s.rules.items);
	const loading = useStoreState((s) => s.rules.loading);
	const error = useStoreState((s) => s.rules.error);
	const saving = useStoreState((s) => s.rules.saving);
	const fetchAll = useStoreActions((a) => a.rules.fetchAll);
	const createRule = useStoreActions((a) => a.rules.createRule);
	const updateRule = useStoreActions((a) => a.rules.updateRule);
	const deleteRule = useStoreActions((a) => a.rules.deleteRule);

	const capabilities = useStoreState((s) => s.capabilities.items);
	const fetchCapabilities = useStoreActions((a) => a.capabilities.fetchAll);

	const roles = useStoreState((s) => s.roles.items);
	const fetchRoles = useStoreActions((a) => a.roles.fetchAll);

	const [formOpen, setFormOpen] = useState(false);
	const [editTarget, setEditTarget] = useState(null);
	const [deleteTarget, setDeleteTarget] = useState(null);
	const [deleting, setDeleting] = useState(false);
	const [reordering, setReordering] = useState(false);
	const [query, setQuery] = useState('');
	const [targetFilter, setTargetFilter] = useState('all');
	// License-Protected Feature: rules are still ENFORCED while unlicensed,
	// only their management is locked (server returns 403 regardless).
	const { active: licenseActive } = readLicenseState();

	// SRM-1115-015: every mutating control shares one busy gate so concurrent
	// actions (move + toggle, double move, delete during save) cannot race.
	const busy = saving || reordering || deleting;

	useEffect(() => {
		// Rules listing itself is license-gated server-side (403); do not fire
		// doomed management fetches while unlicensed.
		if (!licenseActive) {
			return;
		}
		fetchAll();
		fetchCapabilities();
		fetchRoles();
	}, [licenseActive]);

	const capabilityOptions = capabilities.map((c) => c.capability_key);

	const handleSubmit = async (values, helpers) => {
		try {
			if (editTarget) {
				await updateRule({ id: editTarget.id, payload: values });
			} else {
				await createRule(values);
			}
			enqueueSnackbar(t('rules.ruleSaved'), { variant: 'success' });
			setFormOpen(false);
			setEditTarget(null);
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		} finally {
			helpers.setSubmitting(false);
		}
	};

	const handleDelete = async () => {
		if (!deleteTarget || deleting || busy) {
			return;
		}
		setDeleting(true);
		try {
			await deleteRule(deleteTarget.id);
			enqueueSnackbar(t('rules.ruleDeleted'), { variant: 'success' });
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		} finally {
			setDeleting(false);
			setDeleteTarget(null);
		}
	};

	const payloadOf = (rule) => ({
		rule_name: rule.rule_name,
		description: rule.description || '',
		target_type: rule.target_type || 'capability',
		target_value: rule.target_value || '',
		capability_key: rule.capability_key || '',
		role_key: rule.role_key || '',
		match_logic: rule.match_logic || 'AND',
		rule_action: rule.rule_action || 'deny',
		// The REST row carries action_config as a JSON string. A malformed
		// value must not break every action on the card, so parsing is
		// guarded and falls back to an empty configuration.
		action_config: (() => {
			if (typeof rule.action_config === 'string' && rule.action_config) {
				try {
					return JSON.parse(rule.action_config);
				} catch (parseError) {
					return {};
				}
			}
			return rule.action_config || {};
		})(),
		priority: rule.priority ?? 10,
		is_active: Number(rule.is_active) === 1,
		conditions: rule.conditions || [],
	});

	const handleDuplicate = async (rule) => {
		if (busy) {
			return;
		}
		try {
			await createRule({ ...payloadOf(rule), rule_name: `${rule.rule_name} (${t('contentAccess.duplicate')})`, is_active: false });
			enqueueSnackbar(t('rules.ruleSaved'), { variant: 'success' });
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		}
	};

	const handleToggle = async (rule) => {
		if (busy) {
			return;
		}
		try {
			await updateRule({ id: rule.id, payload: { ...payloadOf(rule), is_active: Number(rule.is_active) !== 1 } });
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		}
	};

	const filtered = rules.filter((rule) => {
		const type = rule.target_type || 'capability';
		if (targetFilter !== 'all' && type !== targetFilter) {
			return false;
		}
		if (!query.trim()) {
			return true;
		}
		return [rule.rule_name, rule.capability_key, rule.target_value, rule.role_key]
			.filter(Boolean)
			.join(' ')
			.toLowerCase()
			.includes(query.trim().toLowerCase());
	});

	// SRM-1115-015: reorder operates on the VISIBLE list. `visibleIndex` is
	// the card's index in `filtered`, so the swap partner is always the
	// neighbouring card the user actually sees — never a hidden rule that
	// happens to sit next to it in the unfiltered array. The two priority
	// writes are applied in order and the first is compensated if the second
	// fails; either way the list is refetched so the UI reflects the stored
	// state and the failure is reported explicitly.
	const handleMove = async (visibleIndex, offset) => {
		if (!licenseActive || busy) {
			return;
		}
		const targetVisible = visibleIndex + offset;
		if (targetVisible < 0 || targetVisible >= filtered.length) {
			return;
		}
		const a = filtered[visibleIndex];
		const b = filtered[targetVisible];
		if (!a || !b) {
			return;
		}
		const priorityA = a.priority ?? 10;
		const priorityB = b.priority ?? 10;

		setReordering(true);
		let firstApplied = false;
		try {
			await updateRule({ id: a.id, payload: { ...payloadOf(a), priority: priorityB } });
			firstApplied = true;
			await updateRule({ id: b.id, payload: { ...payloadOf(b), priority: priorityA } });
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
			if (firstApplied) {
				try {
					await updateRule({ id: a.id, payload: { ...payloadOf(a), priority: priorityA } });
					enqueueSnackbar(t('rules.reorderRolledBack'), { variant: 'warning' });
				} catch (rollbackErr) {
					enqueueSnackbar(t('rules.reorderRollbackFailed'), { variant: 'error' });
				}
			}
			// Reconcile the visible list with the server after any failure.
			await fetchAll();
		} finally {
			setReordering(false);
		}
	};

	if (loading && rules.length === 0 && !error) {
		return <LoadingState />;
	}

	return (
		<Box>
			<PageHeader
				title={t('rules.title')}
				description={t('rules.description')}
				actions={
					licenseActive ? (
						<Button
							variant="contained"
							startIcon={<Add />}
							disabled={busy}
							onClick={() => {
								setEditTarget(null);
								setFormOpen(true);
							}}
							data-testid="add-rule-button"
						>
							{t('rules.createRule')}
						</Button>
					) : null
				}
			/>

			<LicenseNotice messageKey="license.lockedRules" />

			{rules.length > 0 ? (
				<Stack
					direction={{ xs: 'column', sm: 'row' }}
					spacing={2}
					sx={{ mb: 2, minWidth: 0 }}
					alignItems={{ xs: 'stretch', sm: 'center' }}
				>
					<TextField
						size="small"
						label={t('common.search')}
						value={query}
						onChange={(e) => setQuery(e.target.value)}
						sx={{ width: { xs: '100%', sm: 'auto' }, minWidth: { xs: 0, sm: 240 } }}
						inputProps={{ 'data-testid': 'rules-search' }}
					/>
					<TextField
						select
						size="small"
						label={t('contentAccess.targetType')}
						value={targetFilter}
						onChange={(e) => setTargetFilter(e.target.value)}
						sx={{ width: { xs: '100%', sm: 'auto' }, minWidth: { xs: 0, sm: 200 } }}
						SelectProps={{ 'data-testid': 'rules-target-filter-root' }}
					>
						<MenuItem value="all">—</MenuItem>
						<MenuItem value="capability">{t('contentAccess.targetTypes.capability')}</MenuItem>
						<MenuItem value="post_type">{t('contentAccess.targetTypes.post_type')}</MenuItem>
						<MenuItem value="post">{t('contentAccess.targetTypes.post')}</MenuItem>
						<MenuItem value="taxonomy">{t('contentAccess.targetTypes.taxonomy')}</MenuItem>
						<MenuItem value="media">{t('contentAccess.targetTypes.media')}</MenuItem>
					</TextField>
				</Stack>
			) : null}

			<Paper variant="outlined" data-testid="rules-table">
				{error && rules.length === 0 ? (
					<ErrorState message={error} onRetry={fetchAll} />
				) : rules.length === 0 ? (
					<EmptyState message={t('rules.empty')} />
				) : (
					<Box sx={{ p: 2 }}>
						<Stack spacing={2} data-testid="rules-list">
							{filtered.map((rule, visibleIndex) => {
								const active = Number(rule.is_active) === 1;
								return (
									<Card key={rule.id} variant="outlined" data-testid={`rule-row-${rule.id}`}>
										<CardContent>
											<Stack direction={{ xs: 'column', md: 'row' }} justifyContent="space-between" spacing={1.5}>
												<Box sx={{ minWidth: 0 }}>
													<Typography variant="subtitle1" fontWeight={700}>
														{rule.rule_name}
													</Typography>
													<Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>
														{ruleSummary({ ...rule, conditions: rule.conditions || [] }, t)}
													</Typography>
													<Typography variant="caption" color="text.secondary">
														{targetText(rule, t)}
														{rule.role_key ? ` • ${rule.role_key}` : ''}
													</Typography>
												</Box>
												<Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
													<Chip
														size="small"
														color={restrictively(rule.rule_action) ? 'error' : 'success'}
														label={t(`contentAccess.actions.${rule.rule_action || 'deny'}`)}
														data-testid={`rule-action-chip-${rule.id}`}
													/>
													<Chip
														size="small"
														color={active ? 'primary' : 'default'}
														label={active ? t('common.active') : t('common.inactive')}
														data-testid={`rule-active-chip-${rule.id}`}
													/>
													<Chip size="small" variant="outlined" label={`${t('rules.priority')}: ${rule.priority}`} />
												</Stack>
											</Stack>
										</CardContent>
										<CardActions
											sx={{
												justifyContent: 'space-between',
												alignItems: 'center',
												flexWrap: 'wrap',
												rowGap: 1,
												columnGap: 1,
												px: 2,
												pb: 2,
												pt: 0,
											}}
										>
											<Tooltip title={t('rules.isActive')}>
												<span>
													{/* Toggle keeps the stored payload intact. */}
													<Button
														size="small"
														variant="outlined"
														disabled={!licenseActive || busy}
														onClick={() => handleToggle(rule)}
														data-testid={`toggle-rule-button-${rule.id}`}
													>
														{active ? t('common.inactive') : t('common.active')}
													</Button>
												</span>
											</Tooltip>
											<Stack
												direction="row"
												spacing={0.5}
												flexWrap="wrap"
												useFlexGap
												sx={{ minWidth: 0, '& .MuiIconButton-root': { flexShrink: 0 } }}
											>
												<Tooltip title={t('contentAccess.moveUp')}>
													<span>
														<IconButton
															size="small"
															disabled={!licenseActive || busy || visibleIndex === 0}
															onClick={() => handleMove(visibleIndex, -1)}
															aria-label={t('contentAccess.moveUp')}
															data-testid={`rule-move-up-${rule.id}`}
														>
															<ArrowUpward fontSize="small" />
														</IconButton>
													</span>
												</Tooltip>
												<Tooltip title={t('contentAccess.moveDown')}>
													<span>
														<IconButton
															size="small"
															disabled={!licenseActive || busy || visibleIndex === filtered.length - 1}
															onClick={() => handleMove(visibleIndex, 1)}
															aria-label={t('contentAccess.moveDown')}
															data-testid={`rule-move-down-${rule.id}`}
														>
															<ArrowDownward fontSize="small" />
														</IconButton>
													</span>
												</Tooltip>
												<Tooltip title={t('contentAccess.duplicate')}>
													<span>
														<IconButton
															size="small"
															disabled={!licenseActive || busy}
															onClick={() => handleDuplicate(rule)}
															aria-label={t('contentAccess.duplicate')}
															data-testid={`duplicate-rule-button-${rule.id}`}
														>
															<ContentCopy fontSize="small" />
														</IconButton>
													</span>
												</Tooltip>
												<IconButton
													size="small"
													aria-label={t('common.edit')}
													disabled={!licenseActive || busy}
													onClick={() => {
														setEditTarget(rule);
														setFormOpen(true);
													}}
													data-testid={`edit-rule-button-${rule.id}`}
												>
													<Edit fontSize="small" />
												</IconButton>
												<IconButton
													size="small"
													color="error"
													aria-label={t('common.delete')}
													disabled={!licenseActive || busy}
													onClick={() => setDeleteTarget(rule)}
													data-testid={`delete-rule-button-${rule.id}`}
												>
													<Delete fontSize="small" />
												</IconButton>
											</Stack>
										</CardActions>
									</Card>
								);
							})}
							{filtered.length === 0 ? <EmptyState message={t('common.noData')} /> : null}
						</Stack>
					</Box>
				)}
			</Paper>

			<RuleFormDialog
				open={formOpen && licenseActive}
				onClose={() => {
					setFormOpen(false);
					setEditTarget(null);
				}}
				onSubmit={handleSubmit}
				initialRule={editTarget}
				capabilityOptions={capabilityOptions}
				roleOptions={roles}
			/>

			<Dialog
				open={Boolean(deleteTarget)}
				onClose={() => (deleting ? null : setDeleteTarget(null))}
				data-testid="delete-rule-dialog"
			>
				<DialogTitle>{t('common.confirm')}</DialogTitle>
				<DialogContent>
					<DialogContentText>
						{deleteTarget && t('rules.deleteConfirm', { name: deleteTarget.rule_name })}
					</DialogContentText>
				</DialogContent>
				<DialogActions>
					<Button onClick={() => setDeleteTarget(null)} disabled={deleting}>
						{t('common.cancel')}
					</Button>
					<Button
						color="error"
						variant="contained"
						onClick={handleDelete}
						disabled={deleting || busy}
						data-testid="confirm-delete-rule-button"
					>
						{t('common.delete')}
					</Button>
				</DialogActions>
			</Dialog>
		</Box>
	);
}
