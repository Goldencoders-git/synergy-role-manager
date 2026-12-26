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
	Divider,
	Chip,
} from '@mui/material';
import { Add } from '@mui/icons-material';
import { useFormik } from 'formik';
import * as Yup from 'yup';
import { readLicenseState } from '../../licensing';
import { useTranslation } from 'react-i18next';
import ConditionEditor from './ConditionEditor';
import { validateConditionShape } from '../../utils/conditionValidation';
import { normalizeBool } from '../../pages/DashboardPage';
import { CONDITION_TYPES, ACTIONS, TARGET_TYPES, ruleSummary } from '../../utils/ruleSummary';

// SRM-1115-025: each condition card owns local draft state (IP list, user
// IDs, content IDs...). Index keys caused React to reuse an instance for a
// different condition after reorder/removal, moving drafts onto the wrong
// card. A client-side _uid gives each condition a stable identity; it is
// stripped before the payload leaves the dialog.
let conditionUidSequence = 0;
const withStableConditionId = (condition) => ({
	...condition,
	_uid: `condition-${(conditionUidSequence += 1)}`,
});

const emptyConditionForType = (type) => {
	switch (type) {
		case 'role':
			return { type, value: { roles: [], match: 'any' } };
		case 'user_identity':
			return { type, value: { user_ids: [] } };
		case 'login_state':
			return { type, value: { state: 'authenticated' } };
		case 'content_type':
			return { type, value: { post_types: [] } };
		case 'content_item':
			return { type, value: { post_ids: [] } };
		case 'taxonomy':
			return { type, value: { taxonomy: '', term_ids: [] } };
		case 'ownership':
			return { type, value: { object_type: 'post' } };
		default:
			return { type, value: {} };
	}
};

/**
 * Visual rule builder.
 *
 * The dialog is organized the way a person reads a rule:
 *   1. what it controls (target),
 *   2. who it applies to (optional role),
 *   3. when it applies (conditions, AND/OR, reorderable),
 *   4. what happens (action + its configuration),
 * plus priority and the active switch, and a readable summary of the result.
 *
 * The stored rule format is unchanged; content targets and the redirect /
 * message actions are extra fields of the SAME rule model.
 */
export default function RuleFormDialog({
	open,
	onClose,
	onSubmit,
	initialRule,
	capabilityOptions,
	roleOptions,
	protectedCapabilities = ['manage_options', 'activate_plugins', 'read', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'list_users', 'remove_users'],
}) {
	const { t } = useTranslation();

	const formik = useFormik({
		initialValues: {
			rule_name: '',
			description: '',
			target_type: 'capability',
			target_value: '',
			capability_key: '',
			role_key: '',
			match_logic: 'AND',
			rule_action: 'deny',
			action_config: { redirect_url: '', message: '' },
			priority: 10,
			is_active: true,
			conditions: [],
		},
		validationSchema: Yup.object({
			rule_name: Yup.string().required(t('common.required')),
			capability_key: Yup.string().when('target_type', {
				is: 'capability',
				then: (schema) => schema.required(t('common.required')),
				otherwise: (schema) => schema,
			}),
			target_value: Yup.string().when('target_type', {
				is: (type) => ['post_type', 'post', 'taxonomy'].includes(type),
				then: (schema) => schema.required(t('common.required')),
				otherwise: (schema) => schema,
			}),
			action_config: Yup.object().test('action-config', function (config) {
				const { rule_action: action } = this.parent;
				if (action === 'redirect' && !String(config?.redirect_url || '').trim()) {
					return this.createError({ message: t('contentAccess.redirectUrl') + ': ' + t('common.required') });
				}
				if (action === 'message' && !String(config?.message || '').trim()) {
					return this.createError({ message: t('contentAccess.messageText') + ': ' + t('common.required') });
				}
				return true;
			}),
			// At least one condition is required by design (the server rejects
			// an empty array). The first failing condition is reported, so a
			// blocked submission always explains what must be fixed.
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
			const payload = {
				...values,
				conditions: (values.conditions || []).map((condition) => {
					const clean = { ...condition };
					delete clean._uid;
					return clean;
				}),
			};
			await onSubmit(payload, helpers);
		},
	});

	useEffect(() => {
		if (open) {
			if (initialRule) {
				formik.setValues({
					rule_name: initialRule.rule_name || '',
					description: initialRule.description || '',
					target_type: initialRule.target_type || 'capability',
					target_value: initialRule.target_value || '',
					capability_key: initialRule.capability_key || '',
					role_key: initialRule.role_key || '',
					match_logic: initialRule.match_logic || 'AND',
					rule_action: initialRule.rule_action || 'deny',
					action_config: {
						redirect_url: initialRule.action_config?.redirect_url || '',
						message: initialRule.action_config?.message || '',
					},
					priority: initialRule.priority ?? 10,
					// CRITICAL: never Boolean() a database value directly -
					// Boolean("0") is true in JS and silently REACTIVATED an
					// inactive rule whenever it was opened for editing.
					is_active: normalizeBool(initialRule.is_active),
					conditions: (initialRule.conditions || []).map(withStableConditionId),
				});
			} else {
				formik.resetForm();
			}
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [open, initialRule]);

	const conditions = formik.values.conditions;

	const addCondition = (type) => {
		formik.setFieldValue('conditions', [...conditions, withStableConditionId(emptyConditionForType(type))]);
	};

	const updateCondition = (index, updated) => {
		const next = [...conditions];
		next[index] = updated;
		formik.setFieldValue('conditions', next);
	};

	const removeCondition = (index) => {
		formik.setFieldValue('conditions', conditions.filter((_, i) => i !== index));
	};

	const moveCondition = (index, offset) => {
		const target = index + offset;
		if (target < 0 || target >= conditions.length) {
			return;
		}
		const next = [...conditions];
		const [item] = next.splice(index, 1);
		next.splice(target, 0, item);
		formik.setFieldValue('conditions', next);
	};

	// Errors tied to the array-level conditions validator only exist after
	// a submit attempt (or explicit touch) - before that the informational
	// "no conditions yet" state stays informative, not alarming.
	const showConditionsError = formik.submitCount > 0 || Boolean(formik.touched.conditions);
	const conditionsError = showConditionsError ? formik.errors.conditions : null;
	const nameError =
		(formik.touched.rule_name || formik.submitCount > 0) && formik.errors.rule_name ? formik.errors.rule_name : null;
	const capabilityError =
		(formik.touched.capability_key || formik.submitCount > 0) && formik.errors.capability_key
			? formik.errors.capability_key
			: null;

	// Defense in depth: RulesPage never opens this dialog while unlicensed, and
	// the server refuses every rule write regardless. If any other caller
	// opens it, it must not present a form that cannot be saved.
	if (!readLicenseState().active) {
		return (
			<Dialog open={open} onClose={onClose} fullWidth maxWidth="md" data-testid="rule-form-dialog">
				<DialogTitle>{t('license.lockedTitle')}</DialogTitle>
				<DialogContent>
					<Alert severity="info">{t('license.lockedRules')}</Alert>
				</DialogContent>
				<DialogActions>
					<Button onClick={onClose}>{t('common.close')}</Button>
				</DialogActions>
			</Dialog>
		);
	}

	const isContentTarget = formik.values.target_type !== 'capability';

	return (
		<Dialog
			open={open}
			onClose={onClose}
			fullWidth
			maxWidth="md"
			data-testid="rule-form-dialog"
			slotProps={{
				paper: {
					sx: {
						display: 'flex',
						flexDirection: 'column',
						overflow: 'hidden',
					},
				},
			}}
		>
			<Box
				component="form"
				onSubmit={formik.handleSubmit}
				noValidate
				sx={{
					display: 'flex',
					flexDirection: 'column',
					flex: '1 1 auto',
					minHeight: 0,
					overflow: 'hidden',
				}}
			>
				<DialogTitle sx={{ flexShrink: 0 }}>
					{initialRule ? t('common.edit') : t('rules.createRule')}
				</DialogTitle>
				<DialogContent sx={{ flex: '1 1 auto', minHeight: 0, overflowY: 'auto' }}>
					<Stack spacing={3} sx={{ mt: 1 }}>
						{/* ---------- Basics ---------- */}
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

						{/* ---------- 1. What is controlled ---------- */}
						<Box>
							<Typography variant="subtitle1" sx={{ mb: 1.5 }}>
								1. {t('contentAccess.whatIsControlled')}
							</Typography>
							<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems="flex-start">
								<TextField
									select
									fullWidth
									label={t('contentAccess.targetType')}
									name="target_type"
									value={formik.values.target_type}
									onChange={(event) => {
										formik.setFieldValue('target_type', event.target.value);
										formik.setFieldValue('target_value', '');
									}}
									SelectProps={{ 'data-testid': 'rule-target-type-root' }}
								>
									{TARGET_TYPES.map((type) => (
										<MenuItem key={type} value={type} data-testid={`rule-target-type-option-${type}`}>
											{t(`contentAccess.targetTypes.${type}`)}
										</MenuItem>
									))}
								</TextField>

								{formik.values.target_type === 'capability' && (
									// SEARCHABLE CAPABILITY SELECTOR: the capability list
									// can be long on real sites; a plain select is
									// effectively unsearchable. The stored value remains
									// the raw capability string.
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
											<Box component="li" {...props} key={option} data-testid={`rule-capability-option-${option}`}>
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
								)}

								{isContentTarget && (
									<TextField
										fullWidth
										label={t('contentAccess.targetValue')}
										name="target_value"
										value={formik.values.target_value}
										onChange={formik.handleChange}
										onBlur={formik.handleBlur}
										required={formik.values.target_type !== 'media'}
										error={Boolean(formik.errors.target_value && formik.submitCount > 0)}
										helperText={
											(formik.errors.target_value && formik.submitCount > 0) ||
											t(
												`contentAccess.${
													{
														post_type: 'postTypeValue',
														post: 'postIdValue',
														taxonomy: 'taxonomyValue',
														media: 'mediaValue',
													}[formik.values.target_type]
												}`
											)
										}
										inputProps={{ 'data-testid': 'rule-target-value-input' }}
									/>
								)}
							</Stack>
						</Box>

						{/* ---------- 2. Who ---------- */}
						<Box>
							<Typography variant="subtitle1" sx={{ mb: 1.5 }}>
								2. {t('contentAccess.who')}
							</Typography>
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
						</Box>

						<Divider />

						{/* ---------- 3. When ---------- */}
						<Box>
							<Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2} sx={{ mb: 1.5 }}>
								<Typography variant="subtitle1" color={conditionsError ? 'error' : 'inherit'}>
									3. {t('contentAccess.when')} *
								</Typography>
								<TextField
									select
									size="small"
									label={t('rules.matchLogic')}
									name="match_logic"
									value={formik.values.match_logic}
									onChange={formik.handleChange}
									SelectProps={{ 'data-testid': 'rule-match-logic-select-root' }}
									sx={{ width: { xs: '100%', sm: 'auto' }, minWidth: { xs: 0, sm: 240 } }}
								>
									<MenuItem value="AND">{t('rules.matchLogicAnd')}</MenuItem>
									<MenuItem value="OR">{t('rules.matchLogicOr')}</MenuItem>
								</TextField>
							</Stack>
							<Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1.5 }}>
								{t('contentAccess.matchLogicHint')}
							</Typography>

							<Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap sx={{ mb: 1.5 }}>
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

							{conditions.length === 0 ? (
								<Alert severity={conditionsError ? 'error' : 'info'} data-testid="no-conditions-alert">
									{conditionsError || t('rules.noConditions')}
								</Alert>
							) : (
								<Stack spacing={1.5} data-testid="conditions-list">
									{conditions.map((condition, idx) => (
										<ConditionEditor
											key={condition._uid || `condition-fallback-${idx}`}
											condition={condition}
											onChange={(updated) => updateCondition(idx, updated)}
											onRemove={() => removeCondition(idx)}
											onMoveUp={() => moveCondition(idx, -1)}
											onMoveDown={() => moveCondition(idx, 1)}
											canMoveUp={idx > 0}
											canMoveDown={idx < conditions.length - 1}
											roleOptions={roleOptions}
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

						<Divider />

						{/* ---------- 4. What happens ---------- */}
						<Box>
							<Typography variant="subtitle1" sx={{ mb: 1.5 }}>
								4. {t('contentAccess.then')}
							</Typography>
							<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
								<TextField
									select
									fullWidth
									label={t('rules.ruleAction')}
									name="rule_action"
									value={formik.values.rule_action}
									onChange={formik.handleChange}
									SelectProps={{ 'data-testid': 'rule-action-select-root' }}
								>
									{ACTIONS.map((action) => (
										<MenuItem key={action} value={action} data-testid={`rule-action-option-${action}`}>
											{t(`contentAccess.actions.${action}`)}
										</MenuItem>
									))}
								</TextField>

								<TextField
									type="number"
									label={t('rules.priority')}
									name="priority"
									value={formik.values.priority}
									onChange={formik.handleChange}
									helperText={t('contentAccess.priorityHint')}
									sx={{ minWidth: { xs: 0, sm: 140 } }}
									inputProps={{ 'data-testid': 'rule-priority-input' }}
								/>
							</Stack>

							{formik.values.rule_action === 'redirect' && (
								<TextField
									fullWidth
									label={t('contentAccess.redirectUrl')}
									name="action_config.redirect_url"
									value={formik.values.action_config.redirect_url}
									onChange={formik.handleChange}
									error={Boolean(formik.errors.action_config && formik.submitCount > 0)}
									helperText={
										formik.errors.action_config && formik.submitCount > 0
											? String(formik.errors.action_config)
											: 'https://example.com/members/'
									}
									sx={{ mt: 2 }}
									inputProps={{ 'data-testid': 'rule-redirect-url-input' }}
								/>
							)}

							{formik.values.rule_action === 'message' && (
								<TextField
									fullWidth
									multiline
									minRows={2}
									label={t('contentAccess.messageText')}
									name="action_config.message"
									value={formik.values.action_config.message}
									onChange={formik.handleChange}
									error={Boolean(formik.errors.action_config && formik.submitCount > 0)}
									helperText={formik.errors.action_config && formik.submitCount > 0 ? String(formik.errors.action_config) : ''}
									sx={{ mt: 2 }}
									inputProps={{ 'data-testid': 'rule-message-input' }}
								/>
							)}

							{formik.values.rule_action === 'allow' && !isContentTarget && (
								<Alert severity="info" variant="outlined" sx={{ mt: 2 }}>
									{t('contentAccess.matchLogicHint')}
								</Alert>
							)}
						</Box>

						<FormControlLabel
							control={
								<Switch
									checked={formik.values.is_active}
									onChange={(e) => formik.setFieldValue('is_active', e.target.checked)}
									// MUI 7: slotProps.input is the supported API
									// that applies attributes to the checkbox input.
									slotProps={{ input: { 'data-testid': 'rule-is-active-switch' } }}
								/>
							}
							label={t('rules.isActive')}
						/>

						{/* ---------- Readable summary ---------- */}
						<Box data-testid="rule-summary">
							<Typography variant="subtitle2" sx={{ mb: 0.5 }}>
								{t('contentAccess.summary')}
							</Typography>
							{formik.values.rule_name || formik.values.capability_key || formik.values.target_value ? (
								<Typography variant="body2" color="text.secondary">
									{ruleSummary(formik.values, t)}
								</Typography>
							) : (
								<Typography variant="body2" color="text.secondary">
									{t('contentAccess.summaryEmpty')}
								</Typography>
							)}
							<Stack direction="row" spacing={1} sx={{ mt: 1 }} flexWrap="wrap" useFlexGap>
								<Chip size="small" label={t(`contentAccess.targetTypes.${formik.values.target_type}`)} />
								<Chip size="small" color={['deny', 'redirect', 'message'].includes(formik.values.rule_action) ? 'error' : 'success'} label={t(`contentAccess.actions.${formik.values.rule_action}`)} />
								<Chip size="small" label={`${t('rules.priority')}: ${formik.values.priority}`} />
							</Stack>
						</Box>

						<Alert severity="warning" variant="outlined" data-testid="lockout-guard-alert">
							{t('rules.lockoutGuardWarning')}
						</Alert>

						<Alert severity="info" variant="outlined">
							{t('contentAccess.serverNote')}
						</Alert>
					</Stack>
				</DialogContent>
				<DialogActions
					data-testid="rule-form-actions"
					sx={{
						flexShrink: 0,
						flexWrap: 'wrap',
						gap: 1,
						borderTop: 1,
						borderColor: 'divider',
						backgroundColor: 'background.paper',
					}}
				>
					<Button onClick={onClose} data-testid="cancel-rule-form">
						{t('common.cancel')}
					</Button>
					<Button type="submit" variant="contained" disabled={formik.isSubmitting} data-testid="submit-rule-form">
						{t('common.save')}
					</Button>
				</DialogActions>
			</Box>
		</Dialog>
	);
}
