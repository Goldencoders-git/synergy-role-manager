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
import { LoadingState } from '../components/common/StateViews';

export default function SettingsPage() {
	const { t } = useTranslation();
	const { enqueueSnackbar } = useSnackbar();

	const settings = useStoreState((s) => s.settings.data);
	const loading = useStoreState((s) => s.settings.loading);
	const saving = useStoreState((s) => s.settings.saving);
	const fetchSettings = useStoreActions((a) => a.settings.fetch);
	const updateSettings = useStoreActions((a) => a.settings.update);

	useEffect(() => {
		fetchSettings();
	}, []);

	const formik = useFormik({
		initialValues: {
			backtrace_log_retention_days: 30,
			snapshot_retention_days: 90,
			enable_backtrace_tracking: true,
		},
		validationSchema: Yup.object({
			backtrace_log_retention_days: Yup.number()
				.min(0, t('common.required'))
				.required(t('common.required')),
			snapshot_retention_days: Yup.number()
				.min(0, t('common.required'))
				.required(t('common.required')),
		}),
		enableReinitialize: true,
		onSubmit: async (values) => {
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

	if (loading && !settings) {
		return <LoadingState />;
	}

	return (
		<Box>
			<PageHeader title={t('settings.title')} />

			<Paper variant="outlined" sx={{ p: 3, maxWidth: 560 }}>
				<form onSubmit={formik.handleSubmit}>
					<Stack spacing={3}>
						<Box>
							<FormControlLabel
								control={
									<Switch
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
							inputProps={{ min: 0, 'data-testid': 'settings-snapshot-retention-input' }}
						/>

						<Box>
							<Button
								type="submit"
								variant="contained"
								startIcon={<Save />}
								disabled={saving}
								data-testid="settings-save-button"
							>
								{t('common.saveChanges')}
							</Button>
						</Box>
					</Stack>
				</form>
			</Paper>
		</Box>
	);
}
