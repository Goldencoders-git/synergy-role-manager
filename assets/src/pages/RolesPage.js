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
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	DialogContentText,
	TextField,
	Chip,
	Tooltip,
} from '@mui/material';
import { Add, Delete, Lock } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import { useFormik } from 'formik';
import * as Yup from 'yup';
import PageHeader from '../components/common/PageHeader';
import { LoadingState, EmptyState, ErrorState } from '../components/common/StateViews';
import ResponsiveTable from '../components/common/ResponsiveTable';

export default function RolesPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();

	const roles = useStoreState((s) => s.roles.items);
	const loading = useStoreState((s) => s.roles.loading);
	const error = useStoreState((s) => s.roles.error);
	const fetchAll = useStoreActions((a) => a.roles.fetchAll);
	const createRole = useStoreActions((a) => a.roles.createRole);
	const deleteRole = useStoreActions((a) => a.roles.deleteRole);

	const [createOpen, setCreateOpen] = useState(false);
	const [deleteTarget, setDeleteTarget] = useState(null);
	// Create-dialog saves must not repeat on double clicks; the delete
	// confirm must not fire its destructive request twice.
	const [savingRole, setSavingRole] = useState(false);
	const [deletingRole, setDeletingRole] = useState(false);

	useEffect(() => {
		fetchAll();
	}, []);

	const formik = useFormik({
		initialValues: { role_key: '', display_name: '' },
		validationSchema: Yup.object({
			role_key: Yup.string()
				.matches(/^[a-z0-9_]+$/, t('roles.roleKeyHint'))
				.required(t('common.required')),
			display_name: Yup.string().required(t('common.required')),
		}),
		onSubmit: async (values, { resetForm, setSubmitting }) => {
			// setSubmitting(false) must run on EVERY path: otherwise a failed
			// create left the dialog's submit button permanently disabled
			// (formik.isSubmitting stays true) and "stuck loading".
			setSavingRole(true);
			try {
				await createRole(values);
				enqueueSnackbar(t('roles.roleCreated'), { variant: 'success' });
				resetForm();
				setCreateOpen(false);
			} catch (err) {
				enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
			} finally {
				setSubmitting(false);
				setSavingRole(false);
			}
		},
	});

	const handleDelete = async () => {
		if (!deleteTarget || deletingRole) {
			return;
		}
		setDeletingRole(true);
		try {
			await deleteRole(deleteTarget.role_key);
			enqueueSnackbar(t('roles.roleDeleted'), { variant: 'success' });
		} catch (err) {
			enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
		} finally {
			setDeletingRole(false);
			setDeleteTarget(null);
		}
	};

	if (loading && roles.length === 0 && !error) {
		return <LoadingState />;
	}

	return (
		<Box>
			<PageHeader
				title={t('roles.title')}
				actions={
					<Button
						variant="contained"
						startIcon={<Add />}
						onClick={() => setCreateOpen(true)}
						data-testid="add-role-button"
					>
						{t('roles.createRole')}
					</Button>
				}
			/>

			<Paper variant="outlined">
				{error && roles.length === 0 ? (
					<ErrorState message={error} onRetry={fetchAll} />
				) : roles.length === 0 ? (
					<EmptyState message={t('roles.empty')} />
				) : (
					<ResponsiveTable
						minWidth={640}
						label={t('roles.title')}
						data-testid="roles-table-scroll"
					>
					<Table data-testid="roles-table">
						<TableHead>
							<TableRow>
								<TableCell>{t('roles.roleKey')}</TableCell>
								<TableCell>{t('roles.displayName')}</TableCell>
								<TableCell align="center">{t('roles.capabilityCount')}</TableCell>
								<TableCell align="center">{t('roles.userCount')}</TableCell>
								<TableCell align="center">{t('common.actions')}</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{roles.map((role) => (
								<TableRow key={role.role_key} hover data-testid={`role-row-${role.role_key}`}>
									<TableCell sx={{ fontFamily: 'monospace', fontSize: 13 }}>
										{role.role_key}
									</TableCell>
									<TableCell>{role.display_name}</TableCell>
									<TableCell align="center">
										<Chip size="small" label={role.capability_count} />
									</TableCell>
									<TableCell align="center">{role.user_count}</TableCell>
									<TableCell align="center">
										{role.role_key === 'administrator' ? (
											<Tooltip title={t('roles.deleteProtected')}>
												<span>
													<IconButton disabled size="small" data-testid="delete-role-button-disabled">
														<Lock fontSize="small" />
													</IconButton>
												</span>
											</Tooltip>
										) : (
											<IconButton
												size="small"
												color="error"
												aria-label={t('common.delete')}
												onClick={() => setDeleteTarget(role)}
												data-testid="delete-role-button"
											>
												<Delete fontSize="small" />
											</IconButton>
										)}
									</TableCell>
								</TableRow>
							))}
						</TableBody>
					</Table>
					</ResponsiveTable>
				)}
			</Paper>

			{/* Create role dialog */}
			<Dialog
				open={createOpen}
				onClose={() => (savingRole ? null : setCreateOpen(false))}
				fullWidth
				maxWidth="sm"
				data-testid="create-role-dialog"
			>
				<form onSubmit={formik.handleSubmit}>
					<DialogTitle>{t('roles.createRole')}</DialogTitle>
					<DialogContent>
					<TextField
						fullWidth
						margin="normal"
						required
						name="role_key"
						label={t('roles.roleKey')}
						helperText={formik.touched.role_key && formik.errors.role_key ? formik.errors.role_key : t('roles.roleKeyHint')}
						error={Boolean((formik.touched.role_key || formik.submitCount > 0) && formik.errors.role_key)}
							value={formik.values.role_key}
							onChange={formik.handleChange}
							onBlur={formik.handleBlur}
							inputProps={{ 'data-testid': 'role-key-input' }}
						/>
					<TextField
						fullWidth
						margin="normal"
						required
						name="display_name"
						label={t('roles.displayName')}
						helperText={(formik.touched.display_name || formik.submitCount > 0) && formik.errors.display_name}
						error={Boolean((formik.touched.display_name || formik.submitCount > 0) && formik.errors.display_name)}
							value={formik.values.display_name}
							onChange={formik.handleChange}
							onBlur={formik.handleBlur}
							inputProps={{ 'data-testid': 'display-name-input' }}
						/>
					</DialogContent>
					<DialogActions>
						<Button onClick={() => setCreateOpen(false)}>{t('common.cancel')}</Button>
						<Button
							type="submit"
							variant="contained"
							disabled={savingRole || formik.isSubmitting}
							data-testid="submit-create-role"
						>
							{t('common.create')}
						</Button>
					</DialogActions>
				</form>
			</Dialog>

			{/* Delete confirmation dialog */}
			<Dialog
				open={Boolean(deleteTarget)}
				onClose={() => (deletingRole ? null : setDeleteTarget(null))}
				data-testid="delete-role-dialog"
			>
				<DialogTitle>{t('common.confirm')}</DialogTitle>
				<DialogContent>
					<DialogContentText>
						{deleteTarget && t('roles.deleteConfirm', { name: deleteTarget.display_name })}
					</DialogContentText>
				</DialogContent>
				<DialogActions>
					<Button onClick={() => setDeleteTarget(null)} disabled={deletingRole}>
						{t('common.cancel')}
					</Button>
					<Button
						color="error"
						variant="contained"
						onClick={handleDelete}
						disabled={deletingRole}
						data-testid="confirm-delete-role"
					>
						{t('common.delete')}
					</Button>
				</DialogActions>
			</Dialog>
		</Box>
	);
}
