import React, { useEffect } from 'react';
import {
	Autocomplete,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	TextField,
	Button,
	MenuItem,
	Stack,
	Box,
	Typography,
	FormControlLabel,
	Switch,
	Alert,
} from '@mui/material';
import { Add } from '@mui/icons-material';
import { useFormik } from 'formik';
import * as Yup from 'yup';
import { useTranslation } from 'react-i18next';
import ConditionEditor from './ConditionEditor';
import { validateConditionShape } from '../../utils/conditionValidation';
import { normalizeBool } from '../../pages/DashboardPage';

const CONDITION_TYPES = ['time', 'ip', 'ownership', 'user_meta'];

const emptyConditionForType = (type) => ({ type, value: {} });

export default function RuleFormDialog({ open, onClose, onSubmit, initialRule, capabilityOptions, roleOptions, protectedCapabilities = ['manage_options', 'activate_plugins', 'read', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'list_users', 'remove_users'] }) {
	const { t } = useTranslation();

	const formik = useFormik({
		initialValues: {
			rule_name: '',
			description: '',
			capability_key: '',
			role_key: '',
			match_logic: 'AND',
			rule_action: 'deny',
			priority: 10,
			is_active: true,
			conditions: [],
		},
		validationSchema: Yup.object({
			rule_name: Yup.string().required(t('common.required')),
			capability_key: Yup.string().required(t('common.required')),
			// VALIDATION CONTRACT: at least one condition is required BY
			// DESIGN (the Rule Engine evaluates role × capability ×
			// conditions, and the server rejects an empty conditions array
			// with a 400). The manual-testing failure ""Save"" did nothing"
			// was NOT an over-strict requirement: the requirement existed,
			// but this array-level error was never rendered anywhere, so a
			// blocked submission looked like a silent no-op. The validator
			// below mirrors the server contract field by field and the
			// first failing condition is displayed in an error alert ->
			// submitting incomplete data now explains what must be fixed.
			conditions: Yup.array()
				.min(1, t('rules.noConditions'))
				.test('conditions-valid', function (conditionList) {
					for (let i = 0; i < conditionList.length; i += 1) {
						const defect = validateConditionShape(conditionList[i]);
						if (defect) {
							return this.createError({
								message: t('rules.conditionErrorAt', { index: i + 1 }) + ' ' + t(defect.key, defect.params),
							});
						}
					}
					return true;
				}),
		}),
		onSubmit: async (values, helpers) => {
			await onSubmit(values, helpers);
		},
	});

	useEffect(() => {
		if (open) {
			if (initialRule) {
				formik.setValues({
					rule_name: initialRule.rule_name || '',
					description: initialRule.description || '',
					capability_key: initialRule.capability_key || '',
					role_key: initialRule.role_key || '',
					match_logic: initialRule.match_logic || 'AND',
					rule_action: initialRule.rule_action || 'deny',
					priority: initialRule.priority ?? 10,
					// CRITICAL: never Boolean() a database value directly -
					// Boolean("0") is true in JS and silently REACTIVATED an
					// inactive rule whenever it was opened for editing.
					is_active: normalizeBool(initialRule.is_active),
					conditions: initialRule.conditions || [],
				});
			} else {
				formik.resetForm();
			}
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [open, initialRule]);

	const addCondition = (type) => {
		formik.setFieldValue('conditions', [...formik.values.conditions, emptyConditionForType(type)]);
	};

	const updateCondition = (index, updated) => {
		const next = [...formik.values.conditions];
		next[index] = updated;
		formik.setFieldValue('conditions', next);
	};

	const removeCondition = (index) => {
		const next = formik.values.conditions.filter((_, i) => i !== index);
		formik.setFieldValue('conditions', next);
	};

	// Errors tied to the array-level conditions validator only exist after
	// a submit attempt (or explicit touch) - before that the informational
	// ""no conditions yet"" state stays informative, not alarming.
	const showConditionsError = formik.submitCount > 0 || Boolean(formik.touched.conditions);
	const conditionsError = showConditionsError ? formik.errors.conditions : null;
	const [nameError, capabilityError] = [
		(formik.touched.rule_name || formik.submitCount > 0) && formik.errors.rule_name ? formik.errors.rule_name : null,
		(formik.touched.capability_key || formik.submitCount > 0) && formik.errors.capability_key ? formik.errors.capability_key : null,
	];

	return (
		<Dialog open={open} onClose={onClose} fullWidth maxWidth="md" data-testid="rule-form-dialog">
			<form onSubmit={formik.handleSubmit} noValidate>
				<DialogTitle>{initialRule ? t('common.edit') : t('rules.createRule')}</DialogTitle>
				<DialogContent>
					<Stack spacing={2.5} sx={{ mt: 1 }}>
						<TextField
							fullWidth
							label={t('rules.ruleName')}
							name="rule_name"
							value={formik.values.rule_name}
							onChange={formik.handleChange}
							onBlur={formik.handleBlur}
							required
							error={Boolean(nameError)}
							helperText={nameError}
							inputProps={{ 'data-testid': 'rule-name-input' }}
						/>

						<TextField
							fullWidth
							multiline
							minRows={2}
							label={t('rules.ruleDescription')}
							name="description"
							value={formik.values.description}
							onChange={formik.handleChange}
							inputProps={{ 'data-testid': 'rule-description-input' }}
						/>

						<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems="flex-start">
							{/* SEARCHABLE CAPABILITY SELECTOR: the capability list
							    can be very long on real sites; a plain select is
							    effectively unsearchable. MUI Autocomplete keeps
							    the single-select semantics and the exact stored
							    value (the raw capability string), adds
							    type-to-filter with a no-results message, and
							    keeps protected capabilities disabled. */}
							<Autocomplete
								fullWidth
								openOnFocus
								autoHighlight
								options={capabilityOptions || []}
								value={formik.values.capability_key || null}
								onBlur={() => formik.setFieldTouched('capability_key', true)}
								onChange={(_, newValue) => {
									formik.setFieldValue('capability_key', newValue || '');
								}}
								getOptionLabel={(option) => option}
								isOptionEqualToValue={(option, value) => option === value}
								getOptionDisabled={(option) => protectedCapabilities.includes(option)}
								noOptionsText={t('rules.noCapabilityMatch')}
								ListboxProps={{ 'data-testid': 'rule-capability-listbox' }}
								renderOption={(props, option) => (
									<Box
										component="li"
										{...props}
										key={option}
										data-testid={`rule-capability-option-${option}`}
									>
										{option}
									</Box>
								)}
								renderInput={(params) => (
									<TextField
										{...params}
										name="capability_key"
										label={t('rules.targetCapability')}
										required
										error={Boolean(capabilityError)}
										helperText={capabilityError}
										inputProps={{ ...params.inputProps, 'data-testid': 'rule-capability-select' }}
									/>
								)}
							/>

							<TextField
								select
								fullWidth
								label={t('rules.targetRole')}
								name="role_key"
								value={formik.values.role_key}
								onChange={formik.handleChange}
								SelectProps={{ 'data-testid': 'rule-role-select-root' }}
							>
								<MenuItem value="">—</MenuItem>
								{(roleOptions || []).map((role) => (
									<MenuItem key={role.role_key} value={role.role_key} data-testid={`rule-role-option-${role.role_key}`}>
										{role.display_name}
									</MenuItem>
								))}
							</TextField>
						</Stack>

						<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
							<TextField
								select
								fullWidth
								label={t('rules.matchLogic')}
								name="match_logic"
								value={formik.values.match_logic}
								onChange={formik.handleChange}
								SelectProps={{ 'data-testid': 'rule-match-logic-select-root' }}
							>
								<MenuItem value="AND">{t('rules.matchLogicAnd')}</MenuItem>
								<MenuItem value="OR">{t('rules.matchLogicOr')}</MenuItem>
							</TextField>

							<TextField
								select
								fullWidth
								label={t('rules.ruleAction')}
								name="rule_action"
								value={formik.values.rule_action}
								onChange={formik.handleChange}
								SelectProps={{ 'data-testid': 'rule-action-select-root' }}
							>
								<MenuItem value="deny">{t('rules.actionDeny')}</MenuItem>
								<MenuItem value="allow">{t('rules.actionAllow')}</MenuItem>
							</TextField>

							<TextField
								type="number"
								label={t('rules.priority')}
								name="priority"
								value={formik.values.priority}
								onChange={formik.handleChange}
								sx={{ minWidth: 120 }}
								inputProps={{ 'data-testid': 'rule-priority-input' }}
							/>
						</Stack>

						<FormControlLabel
							control={
								<Switch
									checked={formik.values.is_active}
									onChange={(e) => formik.setFieldValue('is_active', e.target.checked)}
									// MUI 7 note: the legacy `inputProps` prop is deprecated and
									// silently DROPPED by Switch (its slot bridge overwrites it
									// with { role: 'switch' }), so the test id never reached the
									// DOM under MUI 7.x. slotProps.input is the supported API
									// that actually applies attributes to the checkbox input.
									slotProps={{ input: { 'data-testid': 'rule-is-active-switch' } }}
								/>
							}
							label={t('rules.isActive')}
						/>

						<Box>
							<Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 1.5 }}>
								<Typography variant="subtitle1" color={conditionsError ? 'error' : 'inherit'}>
									<span>
										{t('rules.conditions')} *
									</span>
								</Typography>
								<Stack direction="row" spacing={1}>
									{CONDITION_TYPES.map((type) => (
										<Button
											key={type}
											size="small"
											variant="outlined"
											startIcon={<Add />}
											onClick={() => addCondition(type)}
											data-testid={`add-condition-${type}`}
										>
											{t(`rules.conditionTypes.${type}`)}
										</Button>
									))}
								</Stack>
							</Stack>

							{formik.values.conditions.length === 0 ? (
								// Requirement surfaced exactly where it must be
								// corrected: after a blocked submit this explains
								// WHY the rule cannot be saved and HOW to fix it;
								// before any submit it stays an informational hint.
								<Alert
									severity={conditionsError ? 'error' : 'info'}
									data-testid="no-conditions-alert"
								>
									{conditionsError || t('rules.noConditions')}
								</Alert>
							) : (
								<Stack spacing={1.5} data-testid="conditions-list">
									{formik.values.conditions.map((condition, idx) => (
										<ConditionEditor
											key={idx}
											condition={condition}
											onChange={(updated) => updateCondition(idx, updated)}
											onRemove={() => removeCondition(idx)}
											testIdPrefix={`condition-${idx}`}
										/>
									))}
									{conditionsError && (
										<Alert severity="error" data-testid="conditions-error">
											{conditionsError}
										</Alert>
									)}
								</Stack>
							)}
						</Box>

						<Alert severity="warning" variant="outlined" data-testid="lockout-guard-alert">
							{t('rules.lockoutGuardWarning')}
						</Alert>

						<Alert severity="info" variant="outlined">
							{t('rules.advancedComingSoon')}
						</Alert>
					</Stack>
				</DialogContent>
				<DialogActions>
					<Button onClick={onClose} data-testid="cancel-rule-form">{t('common.cancel')}</Button>
					<Button
						type="submit"
						variant="contained"
						disabled={formik.isSubmitting}
						data-testid="submit-rule-form"
					>
						{t('common.save')}
					</Button>
				</DialogActions>
			</form>
		</Dialog>
	);
}
