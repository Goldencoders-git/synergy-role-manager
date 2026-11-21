import React, { useEffect, useState } from 'react';
import {
	Box,
	Paper,
	Table,
	TableHead,
	TableRow,
	TableCell,
	TableBody,
	Button,
	IconButton,
	Chip,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	DialogContentText,
} from '@mui/material';
import { Add, Edit, Delete } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import { LoadingState, EmptyState, ErrorState } from '../components/common/StateViews';
import ResponsiveTable from '../components/common/ResponsiveTable';
import RuleFormDialog from '../components/rules/RuleFormDialog';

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
	// Guards the destructive confirm dialog: no double-DELETE on repeated
	// clicks, and the buttons snap back after any failure.
	const [deleting, setDeleting] = useState(false);

	useEffect(() => {
		fetchAll();
		fetchCapabilities();
		fetchRoles();
	}, []);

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
		if (!deleteTarget || deleting) {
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

	if (loading && rules.length === 0 && !error) {
		return <LoadingState />;
	}

	return (
		<Box>
			<PageHeader
				title={t('rules.title')}
				description={t('rules.description')}
				actions={
					<Button
						variant="contained"
						startIcon={<Add />}
						onClick={() => {
							setEditTarget(null);
							setFormOpen(true);
						}}
						data-testid="add-rule-button"
					>
						{t('rules.createRule')}
					</Button>
				}
			/>

			<Paper variant="outlined">
				{error && rules.length === 0 ? (
					// Retrieval failures must be actionable, never mistaken for
					// "you have no rules yet".
					<ErrorState message={error} onRetry={fetchAll} />
				) : rules.length === 0 ? (
					<EmptyState message={t('rules.empty')} />
				) : (
					<ResponsiveTable
						minWidth={820}
						label={t('rules.title')}
						data-testid="rules-table-scroll"
					>
					<Table size="small" data-testid="rules-table">
						<TableHead>
							<TableRow>
								<TableCell>{t('rules.ruleName')}</TableCell>
								<TableCell>{t('rules.targetCapability')}</TableCell>
								<TableCell>{t('rules.targetRole')}</TableCell>
								<TableCell align="center">{t('rules.ruleAction')}</TableCell>
								<TableCell align="center">{t('rules.isActive')}</TableCell>
								<TableCell align="center">{t('common.actions')}</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{rules.map((rule) => (
								<TableRow key={rule.id} hover data-testid={`rule-row-${rule.id}`}>
									<TableCell>{rule.rule_name}</TableCell>
									<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
										{rule.capability_key}
									</TableCell>
									<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
										{rule.role_key || '—'}
									</TableCell>
									<TableCell align="center">
										<Chip
											size="small"
											color={rule.rule_action === 'deny' ? 'error' : 'success'}
											label={rule.rule_action === 'deny' ? t('rules.actionDeny') : t('rules.actionAllow')}
											data-testid={`rule-action-chip-${rule.id}`}
										/>
									</TableCell>
									<TableCell align="center">
										<Chip
											size="small"
											color={Number(rule.is_active) === 1 ? 'primary' : 'default'}
											label={Number(rule.is_active) === 1 ? t('common.active') : t('common.inactive')}
											data-testid={`rule-active-chip-${rule.id}`}
										/>
									</TableCell>
									<TableCell align="center">
										<IconButton
											size="small"
											aria-label={t('common.edit')}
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
											onClick={() => setDeleteTarget(rule)}
											data-testid={`delete-rule-button-${rule.id}`}
										>
											<Delete fontSize="small" />
										</IconButton>
									</TableCell>
								</TableRow>
							))}
						</TableBody>
					</Table>
					</ResponsiveTable>
				)}
			</Paper>

			<RuleFormDialog
				open={formOpen}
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
						disabled={deleting || saving}
						data-testid="confirm-delete-rule-button"
					>
						{t('common.delete')}
					</Button>
				</DialogActions>
			</Dialog>
		</Box>
	);
}
