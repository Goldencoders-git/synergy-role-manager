import React, { useEffect } from 'react';
import {
	Box,
	Paper,
	Stack,
	TextField,
	Switch,
	FormControlLabel,
	Button,
	Typography,
	Divider,
} from '@mui/material';
import { Save } from '@mui/icons-material';
import { useFormik } from 'formik';
import * as Yup from 'yup';
import { useTranslation } from 'react-i18next';
import { useStoreActions, useStoreState } from 'easy-peasy';
import { useSnackbar } from 'notistack';
import PageHeader from '../components/common/PageHeader';
import { LoadingState, ErrorState } from '../components/common/StateViews';
import LicenseNotice from '../components/common/LicenseNotice';
import { readLicenseState } from '../licensing';

export default function SettingsPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();

	const settings = useStoreState((s) => s.settings.data);
	const loaded = useStoreState((s) => s.settings.loaded);
	const error = useStoreState((s) => s.settings.error);
	const saving = useStoreState((s) => s.settings.saving);
	const fetchSettings = useStoreActions((a) => a.settings.fetch);
	const updateSettings = useStoreActions((a) => a.settings.update);
	// PO-4: these settings drive License-Protected subsystems, so they stay
	// VISIBLE (the operator must see what is in force) but read-only.
	const { active: licenseActive } = readLicenseState();
	// SRM-1115-012: editing/saving is only meaningful once the stored values
	// have actually been fetched. Defaults must never become editable state
	// that an administrator could save over real settings after a failed GET.
	const canEdit = Boolean(licenseActive && loaded && settings);

	useEffect(() => {
		fetchSettings();
	}, []);

	const validationSchema = Yup.object({
		backtrace_log_retention_days: Yup.number()
			.min(0, t('settings.retentionMin'))
			.required(t('common.required')),
		snapshot_retention_days: Yup.number()
			.min(0, t('settings.retentionMin'))
			.required(t('common.required')),
	});

	const formik = useFormik({
		initialValues: {
			backtrace_log_retention_days: '',
			snapshot_retention_days: '',
			enable_backtrace_tracking: false,
		},
		validationSchema,
		enableReinitialize: true,
		onSubmit: async (values) => {
			// Defense in depth: never save before real stored values have been
			// loaded (no default-overwrite), and never send out-of-range or
			// empty retention values even if a submit path bypasses Formik's
			// validation.
			if (!canEdit) {
				return;
			}
			const valid = await validationSchema.isValid(values).catch(() => false);
			if (!valid) {
				return;
			}
			try {
				await updateSettings(values);
				enqueueSnackbar(t('settings.settingsSaved'), { variant: 'success' });
			} catch (err) {
				enqueueSnackbar(err.message || t('common.error'), { variant: 'error' });
			}
		},
	});

	// Sync formik values once settings have loaded from the server.
	useEffect(() => {
		if (settings) {
			formik.setValues({
				backtrace_log_retention_days: settings.backtrace_log_retention_days,
				snapshot_retention_days: settings.snapshot_retention_days,
				enable_backtrace_tracking: Boolean(settings.enable_backtrace_tracking),
			});
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [settings]);

	return (
		<Box>
			<PageHeader title={t('settings.title')} />

			<LicenseNotice messageKey="license.lockedSettings" />

			{!loaded ? (
				error ? (
					<ErrorState message={error} onRetry={() => fetchSettings()} />
				) : (
					<LoadingState />
				)
			) : (
			<Paper variant="outlined" sx={{ p: 3, maxWidth: 560 }}>
				<form onSubmit={formik.handleSubmit} noValidate>
					<Stack spacing={3}>
						<Box>
							<FormControlLabel
								control={
									<Switch
										disabled={!canEdit}
										checked={formik.values.enable_backtrace_tracking}
										onChange={(e) =>
											formik.setFieldValue('enable_backtrace_tracking', e.target.checked)
										}
										/* MUI 7: Switch drops the deprecated `inputProps`
										   (overwritten by its internal SwitchBase props) — the
										   data-testid must go through the `input` slot. */
										slotProps={{
											input: { 'data-testid': 'settings-enable-backtrace-switch' },
										}}
									/>
								}
								label={t('settings.enableBacktrace')}
							/>
							<Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 0.5 }}>
								{t('settings.enableBacktraceHint')}
							</Typography>
						</Box>

						<Divider />

						<TextField
							type="number"
							required
							label={t('settings.backtraceRetention')}
							name="backtrace_log_retention_days"
							value={formik.values.backtrace_log_retention_days}
							onChange={formik.handleChange}
							onBlur={formik.handleBlur}
							error={
								(formik.touched.backtrace_log_retention_days || formik.submitCount > 0) &&
								Boolean(formik.errors.backtrace_log_retention_days)
							}
							helperText={
								(formik.touched.backtrace_log_retention_days || formik.submitCount > 0) &&
								formik.errors.backtrace_log_retention_days
							}
							disabled={!canEdit}
							inputProps={{ min: 0, 'data-testid': 'settings-backtrace-retention-input' }}
						/>

						<TextField
							type="number"
							required
							label={t('settings.snapshotRetention')}
							name="snapshot_retention_days"
							value={formik.values.snapshot_retention_days}
							onChange={formik.handleChange}
							onBlur={formik.handleBlur}
							error={
								(formik.touched.snapshot_retention_days || formik.submitCount > 0) &&
								Boolean(formik.errors.snapshot_retention_days)
							}
							helperText={
								(formik.touched.snapshot_retention_days || formik.submitCount > 0) &&
								formik.errors.snapshot_retention_days
							}
							disabled={!canEdit}
							inputProps={{ min: 0, 'data-testid': 'settings-snapshot-retention-input' }}
						/>

						<Box>
							<Button
								type="submit"
								variant="contained"
								startIcon={<Save />}
								disabled={saving || !canEdit}
								data-testid="settings-save-button"
							>
								{t('common.saveChanges')}
							</Button>
						</Box>
					</Stack>
				</form>
			</Paper>
			)}
		</Box>
	);
}
