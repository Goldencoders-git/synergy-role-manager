import React, { useEffect, useRef, useState } from 'react';
import {
	Box,
	Paper,
	Stack,
	TextField,
	Button,
	MenuItem,
	Typography,
	Alert,
	AlertTitle,
	Chip,
	Divider,
	List,
	ListItem,
	ListItemText,
	ToggleButton,
	ToggleButtonGroup,
	Autocomplete,
	FormControlLabel,
	Checkbox,
} from '@mui/material';
import { PlayArrow } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreState, useStoreActions } from 'easy-peasy';
import PageHeader from '../components/common/PageHeader';
import { EmptyState } from '../components/common/StateViews';
import { simulatorApi, lifecycleApi } from '../api/endpoints';
import { TARGET_TYPES, ACTIONS } from '../utils/ruleSummary';

const ACCESS_SEVERITY = {
	allowed: 'success',
	restricted: 'error',
	no_rule: 'info',
	inconclusive: 'warning',
};

/**
 * Permission Simulator (read-only).
 *
 * Shows the CURRENT content-access decision and the HYPOTHETICAL one for the
 * same target, using the server's shared evaluator. Nothing is saved: the
 * server answers both decisions from isolated inputs and the response states
 * that explicitly.
 */
export default function SimulatorPage() {
	const { t } = useTranslation();

	const roles = useStoreState((s) => s.roles.items);
	const fetchRoles = useStoreActions((a) => a.roles.fetchAll);
	const capabilities = useStoreState((s) => s.capabilities.items);
	const fetchCapabilities = useStoreActions((a) => a.capabilities.fetchAll);

	const [subjectType, setSubjectType] = useState('role');
	const [roleKey, setRoleKey] = useState('');
	const [user, setUser] = useState(null);
	const [users, setUsers] = useState([]);
	const [postId, setPostId] = useState('');
	const [url, setUrl] = useState('');

	const [addRoles, setAddRoles] = useState([]);
	const [removeRoles, setRemoveRoles] = useState([]);
	const [addCaps, setAddCaps] = useState([]);
	const [removeCaps, setRemoveCaps] = useState([]);
	const [useRule, setUseRule] = useState(false);
	const [ruleTargetType, setRuleTargetType] = useState('post');
	const [ruleTargetValue, setRuleTargetValue] = useState('');
	const [ruleAction, setRuleAction] = useState('deny');

	const [result, setResult] = useState(null);
	const [error, setError] = useState(null);
	const [busy, setBusy] = useState(false);

	// Monotonic request token (F-18): editing any input invalidates the
	// displayed result and any in-flight simulation, so an old evaluation is
	// never presented as the answer for the current inputs.
	const runRequestRef = useRef(0);

	const invalidateResult = () => {
		runRequestRef.current += 1;
		setResult(null);
		setError(null);
		setBusy(false);
	};

	useEffect(() => {
		fetchRoles();
		fetchCapabilities();
		lifecycleApi
			.users('')
			.then((data) => setUsers(Array.isArray(data) ? data : []))
			.catch(() => setUsers([]));
	}, []);

	const subjectKey = subjectType === 'role' ? roleKey : user ? String(user.id) : '';
	const roleKeys = roles.map((role) => role.role_key);
	const capabilityKeys = capabilities.map((capability) => capability.capability_key);

	const roleLabel = (key) => {
		const role = roles.find((item) => item.role_key === key);
		return role ? role.display_name || key : key;
	};

	const run = async () => {
		const token = ++runRequestRef.current;
		setBusy(true);
		setError(null);
		setResult(null);
		const hypotheticalRules = useRule
			? [
					{
						rule_name: t('simulator.hypotheticalRule'),
						target_type: ruleTargetType,
						target_value: ruleTargetValue,
						rule_action: ruleAction,
						conditions: [],
					},
			  ]
			: [];

		try {
			const payload = {
				subject_type: subjectType,
				subject_key: subjectKey,
				hypothetical: {
					add_roles: addRoles,
					remove_roles: removeRoles,
					add_capabilities: addCaps,
					remove_capabilities: removeCaps,
					rules: hypotheticalRules,
				},
			};
			if (postId.trim()) {
				payload.post_id = Number(postId);
			}
			if (url.trim()) {
				payload.url = url.trim();
			}
			const data = await simulatorApi.simulate(payload);
			if (runRequestRef.current !== token) {
				return;
			}
			setResult(data);
		} catch (err) {
			if (runRequestRef.current !== token) {
				return;
			}
			setResult(null);
			setError(err.message || t('common.error'));
		} finally {
			if (runRequestRef.current === token) {
				setBusy(false);
			}
		}
	};

	return (
		<Box>
			<PageHeader title={t('simulator.title')} description={t('simulator.description')} />

			<Alert severity="info" variant="outlined" sx={{ mb: 2 }} data-testid="simulator-readonly-note">
				{t('simulator.readOnlyNote')}
			</Alert>

			<Paper variant="outlined" sx={{ p: 2.5, mb: 2 }}>
				<Stack spacing={2}>
					<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }}>
						<Typography variant="subtitle2">{t('simulator.subjectType')}</Typography>
						<ToggleButtonGroup
							exclusive
							size="small"
							value={subjectType}
							onChange={(event, value) => {
								if (value) {
									setSubjectType(value);
									invalidateResult();
								}
							}}
							data-testid="simulator-subject-type"
						>
							<ToggleButton value="role">{t('simulator.role')}</ToggleButton>
							<ToggleButton value="user">{t('simulator.user')}</ToggleButton>
						</ToggleButtonGroup>

						{subjectType === 'role' ? (
							<TextField
								select
								size="small"
								label={t('simulator.role')}
								value={roleKey}
								onChange={(e) => {
									setRoleKey(e.target.value);
									invalidateResult();
								}}
								sx={{ minWidth: 220 }}
								data-testid="simulator-role-select"
							>
								{roles.map((role) => (
									<MenuItem key={role.role_key} value={role.role_key}>
										{role.display_name || role.role_key}
									</MenuItem>
								))}
							</TextField>
						) : (
							<Autocomplete
								sx={{ minWidth: 260 }}
								size="small"
								options={users}
								value={user}
								onChange={(event, value) => {
									setUser(value);
									invalidateResult();
								}}
								getOptionLabel={(option) => (option ? `${option.display_name} (${option.user_login})` : '')}
								isOptionEqualToValue={(option, value) => option.id === value.id}
								renderInput={(params) => <TextField {...params} label={t('simulator.user')} />}
							/>
						)}
					</Stack>

					<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
						<TextField
							size="small"
							type="number"
							label={t('simulator.postId')}
							value={postId}
							onChange={(e) => {
								setPostId(e.target.value);
								invalidateResult();
							}}
							inputProps={{ 'data-testid': 'simulator-post-id' }}
							sx={{ minWidth: 180 }}
						/>
						<TextField
							size="small"
							fullWidth
							label={t('simulator.url')}
							value={url}
							onChange={(e) => {
								setUrl(e.target.value);
								invalidateResult();
							}}
							inputProps={{ 'data-testid': 'simulator-url' }}
						/>
					</Stack>

					<Divider />

					<Typography variant="subtitle1">{t('simulator.hypothetical')}</Typography>

					<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
						<Autocomplete
							multiple
							size="small"
							sx={{ flex: 1 }}
							options={roleKeys}
							value={addRoles}
							onChange={(event, value) => {
								setAddRoles(value);
								invalidateResult();
							}}
							getOptionLabel={roleLabel}
							renderInput={(params) => (
								<TextField
									{...params}
									label={t('simulator.addRoles')}
									inputProps={{ ...params.inputProps, 'data-testid': 'simulator-add-roles' }}
								/>
							)}
						/>
						<Autocomplete
							multiple
							size="small"
							sx={{ flex: 1 }}
							options={roleKeys}
							value={removeRoles}
							onChange={(event, value) => {
								setRemoveRoles(value);
								invalidateResult();
							}}
							getOptionLabel={roleLabel}
							renderInput={(params) => (
								<TextField
									{...params}
									label={t('simulator.removeRoles')}
									inputProps={{ ...params.inputProps, 'data-testid': 'simulator-remove-roles' }}
								/>
							)}
						/>
					</Stack>

					<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
						<Autocomplete
							multiple
							size="small"
							sx={{ flex: 1 }}
							options={capabilityKeys}
							value={addCaps}
							onChange={(event, value) => {
								setAddCaps(value);
								invalidateResult();
							}}
							renderInput={(params) => (
								<TextField
									{...params}
									label={t('simulator.addCapabilities')}
									inputProps={{ ...params.inputProps, 'data-testid': 'simulator-add-caps' }}
								/>
							)}
						/>
						<Autocomplete
							multiple
							size="small"
							sx={{ flex: 1 }}
							options={capabilityKeys}
							value={removeCaps}
							onChange={(event, value) => {
								setRemoveCaps(value);
								invalidateResult();
							}}
							renderInput={(params) => (
								<TextField
									{...params}
									label={t('simulator.removeCapabilities')}
									inputProps={{ ...params.inputProps, 'data-testid': 'simulator-remove-caps' }}
								/>
							)}
						/>
					</Stack>

					<FormControlLabel
						control={
							<Checkbox
								checked={useRule}
								onChange={(e) => {
									setUseRule(e.target.checked);
									invalidateResult();
								}}
								inputProps={{ 'data-testid': 'simulator-use-rule' }}
							/>
						}
						label={t('simulator.hypotheticalRule')}
					/>

					{useRule && (
						<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
							<TextField
								select
								size="small"
								label={t('simulator.ruleTargetType')}
								value={ruleTargetType}
								onChange={(e) => {
									setRuleTargetType(e.target.value);
									invalidateResult();
								}}
								SelectProps={{ 'data-testid': 'simulator-rule-target-root' }}
								sx={{ minWidth: 200 }}
							>
								{TARGET_TYPES.map((type) => (
									<MenuItem key={type} value={type}>
										{t(`contentAccess.targetTypes.${type}`)}
									</MenuItem>
								))}
							</TextField>
							<TextField
								size="small"
								label={t('simulator.ruleTargetValue')}
								value={ruleTargetValue}
								onChange={(e) => {
									setRuleTargetValue(e.target.value);
									invalidateResult();
								}}
								inputProps={{ 'data-testid': 'simulator-rule-target-value' }}
								sx={{ minWidth: 160 }}
							/>
							<TextField
								select
								size="small"
								label={t('simulator.ruleAction')}
								value={ruleAction}
								onChange={(e) => {
									setRuleAction(e.target.value);
									invalidateResult();
								}}
								SelectProps={{ 'data-testid': 'simulator-rule-action-root' }}
								sx={{ minWidth: 180 }}
							>
								{ACTIONS.map((action) => (
									<MenuItem key={action} value={action}>
										{t(`contentAccess.actions.${action}`)}
									</MenuItem>
								))}
							</TextField>
						</Stack>
					)}

					<Box>
						<Button
							variant="contained"
							startIcon={<PlayArrow />}
							onClick={run}
							disabled={busy || !subjectKey || (!postId.trim() && !url.trim())}
							data-testid="simulator-run"
						>
							{t('simulator.run')}
						</Button>
					</Box>
				</Stack>
			</Paper>

			{error ? (
				<Alert severity="error" sx={{ mb: 2 }} data-testid="simulator-error">
					{error}
				</Alert>
			) : null}

			{!result && !error ? (
				<Paper variant="outlined">
					<EmptyState message={t('simulator.empty')} />
				</Paper>
			) : null}

			{result ? <SimulationResult result={result} /> : null}
		</Box>
	);
}

function DecisionCard({ title, summary, testId }) {
	const { t } = useTranslation();

	return (
		<Paper
			variant="outlined"
			sx={{
				p: { xs: 2, sm: 2.5 },
				flex: 1,
				minWidth: 0,
				maxWidth: '100%',
				boxSizing: 'border-box',
				overflowWrap: 'anywhere',
			}}
			data-testid={testId}
			// Machine-readable facts so tests and support never depend on the
			// translated label.
			data-decision={summary.access}
			data-rule-hypothetical={summary.rule && summary.rule.hypothetical ? 'true' : 'false'}
		>
			<Typography variant="subtitle2" color="text.secondary">
				{title}
			</Typography>
			<Alert severity={ACCESS_SEVERITY[summary.access] || 'info'} sx={{ mt: 1 }}>
				<AlertTitle>{t(`simulator.results.${summary.access}`)}</AlertTitle>
				<Typography variant="body2">
					{summary.rule
						? t('simulator.ruleSource', {
								name: `${summary.rule.name || '#' + summary.rule.id}${summary.rule.hypothetical ? ' (' + t('simulator.hypotheticalTag') + ')' : ''}`,
								priority: summary.rule.priority,
						  })
						: t('simulator.noRule')}
				</Typography>
			</Alert>
			{summary.runtime_conditions.length > 0 ? (
				<Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 1 }}>
					{summary.runtime_conditions.join(', ')}
				</Typography>
			) : null}
			<Stack direction="row" spacing={0.5} flexWrap="wrap" useFlexGap sx={{ mt: 1 }}>
				{summary.roles.map((role) => (
					<Chip key={role} size="small" variant="outlined" label={role} />
				))}
			</Stack>
		</Paper>
	);
}

function SimulationResult({ result }) {
	const { t } = useTranslation();

	return (
		<Stack spacing={2} data-testid="simulator-result" sx={{ minWidth: 0 }}>
			<Stack direction={{ xs: 'column', md: 'row' }} spacing={2} sx={{ minWidth: 0 }}>
				<DecisionCard title={t('simulator.current')} summary={result.current} testId="simulator-current" />
				<DecisionCard title={t('simulator.hypotheticalResult')} summary={result.hypothetical} testId="simulator-hypothetical" />
			</Stack>

			<Paper variant="outlined" sx={{ p: 2.5 }} data-testid="simulator-differences">
				<Typography variant="h6" component="h2" sx={{ mb: 1 }}>
					{t('simulator.differences')}
				</Typography>
				{result.differences.length === 0 ? (
					<Typography variant="body2" color="text.secondary">
						{t('simulator.noDifferences')}
					</Typography>
				) : (
					<Stack spacing={1}>
						{result.differences.map((difference, index) => (
							<Typography key={index} variant="body2">
								<strong>{t(`simulator.differencesKinds.${difference.kind}`)}</strong>
								{difference.value
									? `: ${Array.isArray(difference.value) ? difference.value.join(', ') : difference.value}`
									: `: ${t(`simulator.results.${difference.from}`)} → ${t(`simulator.results.${difference.to}`)}`}
							</Typography>
						))}
					</Stack>
				)}
			</Paper>

			<Paper variant="outlined" sx={{ p: 2.5 }} data-testid="simulator-limitations">
				<Typography variant="h6" component="h2">
					{t('simulator.limitations')}
				</Typography>
				<List dense>
					{result.limitations.map((limitation) => (
						<ListItem key={limitation} disableGutters>
							<ListItemText primary={limitation} primaryTypographyProps={{ variant: 'body2' }} />
						</ListItem>
					))}
				</List>
			</Paper>
		</Stack>
	);
}
