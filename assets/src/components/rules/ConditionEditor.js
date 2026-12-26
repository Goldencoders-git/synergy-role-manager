import React from 'react';
import {
	Box,
	Card,
	CardContent,
	IconButton,
	Stack,
	TextField,
	MenuItem,
	Chip,
	Typography,
	Tooltip,
	Autocomplete,
} from '@mui/material';
import { Delete, ArrowUpward, ArrowDownward } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';

const WEEKDAYS = [0, 1, 2, 3, 4, 5, 6];

const ACCENT_BY_TYPE = {
	time: '#0f766e',
	ip: '#6d28d9',
	ownership: '#b45309',
	user_meta: '#0369a1',
	role: '#0f766e',
	user_identity: '#0369a1',
	login_state: '#7c3aed',
	content_type: '#be123c',
	content_item: '#be123c',
	taxonomy: '#be123c',
};

/**
 * Splits a comma separated text field into a clean list. Content IDs and
 * user IDs share this helper so both stay numeric-only.
 */
const parseList = (raw) =>
	String(raw || '')
		.split(',')
		.map((part) => part.trim())
		.filter(Boolean);

const parseIds = (raw) => parseList(raw).map((part) => Number(part)).filter((n) => Number.isInteger(n) && n > 0);

/**
 * One condition card of the visual rule builder.
 *
 * The card shows a human-readable title, only the fields that belong to the
 * selected condition type, and explicit move up/down controls so the order
 * (which is also the AND/OR reading order) can be changed with the mouse or
 * the keyboard.
 */
export default function ConditionEditor({
	condition,
	onChange,
	onRemove,
	onMoveUp,
	onMoveDown,
	canMoveUp = false,
	canMoveDown = false,
	roleOptions = [],
	testIdPrefix = 'condition',
}) {
	const { t } = useTranslation();

	// IP text-area editing draft. The committed condition value is a
	// NORMALIZED list (trimmed, blank-filtered), so rendering
	// `(ips || []).join('\n')` as the controlled value swallows in-progress
	// separators while typing. `ipDraft` keeps the raw on-screen text for the
	// focused textarea only; the committed value stays the single source of
	// truth.
	const [ipDraft, setIpDraft] = React.useState(null);
	// SRM-1115-014: the remaining list fields follow the same draft pattern.
	// The committed value is parsed (normalized ID/type list), so rendering
	// its `.join(', ')` back as the controlled value would erase a trailing
	// comma/space between keystrokes and make incremental multi-ID entry
	// impossible. Each draft preserves the raw on-screen text while typing
	// and is normalized on blur; parsing still happens on every change so
	// the committed value never lags behind.
	const [userIdDraft, setUserIdDraft] = React.useState(null);
	const [postTypeDraft, setPostTypeDraft] = React.useState(null);
	const [postIdDraft, setPostIdDraft] = React.useState(null);
	const [termIdDraft, setTermIdDraft] = React.useState(null);

	const updateValue = (patch) => {
		onChange({ ...condition, value: { ...condition.value, ...patch } });
	};

	const toggleWeekday = (day) => {
		const current = condition.value?.days || [];
		const exists = current.includes(day);
		const updated = exists ? current.filter((d) => d !== day) : [...current, day];
		updateValue({ days: updated });
	};

	return (
		<Card
			variant="outlined"
			className="arm-condition-card"
			style={{ '--arm-condition-accent': ACCENT_BY_TYPE[condition.type] || '#0f766e' }}
			data-testid={testIdPrefix}
			data-condition-type={condition.type}
		>
			<CardContent>
				<Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 1.5 }}>
					<Typography variant="subtitle2">{t(`rules.conditionTypes.${condition.type}`)}</Typography>
					<Stack direction="row" spacing={0.25}>
						<Tooltip title={t('contentAccess.moveUp')}>
							<span>
								<IconButton
									size="small"
									onClick={onMoveUp}
									disabled={!canMoveUp}
									aria-label={t('contentAccess.moveUp')}
									data-testid={`${testIdPrefix}-move-up`}
								>
									<ArrowUpward fontSize="small" />
								</IconButton>
							</span>
						</Tooltip>
						<Tooltip title={t('contentAccess.moveDown')}>
							<span>
								<IconButton
									size="small"
									onClick={onMoveDown}
									disabled={!canMoveDown}
									aria-label={t('contentAccess.moveDown')}
									data-testid={`${testIdPrefix}-move-down`}
								>
									<ArrowDownward fontSize="small" />
								</IconButton>
							</span>
						</Tooltip>
						<IconButton
							size="small"
							onClick={onRemove}
							aria-label={t('rules.removeCondition')}
							data-testid={`${testIdPrefix}-remove`}
						>
							<Delete fontSize="small" />
						</IconButton>
					</Stack>
				</Stack>

				{condition.type === 'time' && (
					<Stack spacing={2}>
						<Stack direction="row" spacing={2}>
							<TextField
								type="time"
								size="small"
								label={t('rules.fields.startTime')}
								value={condition.value?.start_time || ''}
								onChange={(e) => updateValue({ start_time: e.target.value })}
								InputLabelProps={{ shrink: true }}
								fullWidth
								inputProps={{ 'data-testid': `${testIdPrefix}-start-time` }}
							/>
							<TextField
								type="time"
								size="small"
								label={t('rules.fields.endTime')}
								value={condition.value?.end_time || ''}
								onChange={(e) => updateValue({ end_time: e.target.value })}
								InputLabelProps={{ shrink: true }}
								fullWidth
								inputProps={{ 'data-testid': `${testIdPrefix}-end-time` }}
							/>
						</Stack>
						<Box>
							<Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 0.5 }}>
								{t('rules.fields.days')}
							</Typography>
							<Stack direction="row" spacing={0.5} flexWrap="wrap">
								{WEEKDAYS.map((day) => {
									const selected = (condition.value?.days || []).includes(day);
									return (
										<Chip
											key={day}
											size="small"
											label={t(`rules.weekdays.${day}`)}
											color={selected ? 'primary' : 'default'}
											onClick={() => toggleWeekday(day)}
											sx={{ cursor: 'pointer' }}
											data-testid={`${testIdPrefix}-weekday-${day}`}
										/>
									);
								})}
							</Stack>
						</Box>
					</Stack>
				)}

				{condition.type === 'ip' && (
					<Stack spacing={2}>
						<TextField
							select
							size="small"
							label={t('rules.fields.ipMode')}
							value={condition.value?.mode || 'whitelist'}
							onChange={(e) => updateValue({ mode: e.target.value })}
							SelectProps={{ 'data-testid': `${testIdPrefix}-ip-mode-root` }}
						>
							<MenuItem value="whitelist">{t('rules.fields.ipModeWhitelist')}</MenuItem>
							<MenuItem value="blacklist">{t('rules.fields.ipModeBlacklist')}</MenuItem>
						</TextField>
						<TextField
							multiline
							minRows={2}
							size="small"
							label={t('rules.fields.ipList')}
							placeholder="192.168.1.1&#10;10.0.0.0/8"
							value={ipDraft ?? (condition.value?.ips || []).join('\n')}
							onChange={(e) => {
								setIpDraft(e.target.value);
								updateValue({ ips: e.target.value.split('\n').map((s) => s.trim()).filter(Boolean) });
							}}
							onBlur={() => setIpDraft(null)}
							inputProps={{ 'data-testid': `${testIdPrefix}-ip-list` }}
						/>
					</Stack>
				)}

				{condition.type === 'ownership' && (
					<TextField
						select
						size="small"
						fullWidth
						label={t('rules.fields.objectType')}
						value={condition.value?.object_type || 'post'}
						onChange={(e) => updateValue({ object_type: e.target.value })}
						helperText={t('rules.ownershipHelper')}
						SelectProps={{ 'data-testid': `${testIdPrefix}-object-type-root` }}
					>
						<MenuItem value="post">{t('rules.fields.objectTypePost')}</MenuItem>
					</TextField>
				)}

				{condition.type === 'user_meta' && (
					<Stack spacing={2}>
						<TextField
							size="small"
							label={t('rules.fields.metaKey')}
							value={condition.value?.meta_key || ''}
							onChange={(e) => updateValue({ meta_key: e.target.value })}
							fullWidth
							inputProps={{ 'data-testid': `${testIdPrefix}-meta-key` }}
						/>
						<TextField
							select
							size="small"
							label={t('rules.fields.metaOperator')}
							value={condition.value?.operator || 'equals'}
							onChange={(e) => updateValue({ operator: e.target.value })}
							SelectProps={{ 'data-testid': `${testIdPrefix}-meta-operator-root` }}
						>
							<MenuItem value="equals">{t('rules.fields.operatorEquals')}</MenuItem>
							<MenuItem value="not_equals">{t('rules.fields.operatorNotEquals')}</MenuItem>
							<MenuItem value="contains">{t('rules.fields.operatorContains')}</MenuItem>
						</TextField>
						<TextField
							size="small"
							label={t('rules.fields.metaValue')}
							value={condition.value?.meta_value || ''}
							onChange={(e) => updateValue({ meta_value: e.target.value })}
							fullWidth
							inputProps={{ 'data-testid': `${testIdPrefix}-meta-value` }}
						/>
					</Stack>
				)}

				{condition.type === 'role' && (
					<Stack spacing={2}>
						<Autocomplete
							multiple
							size="small"
							options={(roleOptions || []).map((role) => role.role_key)}
							value={condition.value?.roles || []}
							onChange={(_, value) => updateValue({ roles: value })}
							getOptionLabel={(option) => {
								const role = (roleOptions || []).find((item) => item.role_key === option);
								return role ? role.display_name || option : option;
							}}
							renderInput={(params) => (
								<TextField
									{...params}
									label={t('rules.fields.roles')}
									inputProps={{ ...params.inputProps, 'data-testid': `${testIdPrefix}-roles` }}
								/>
							)}
						/>
						<TextField
							select
							size="small"
							label={t('rules.fields.roleMatch')}
							value={condition.value?.match || 'any'}
							onChange={(e) => updateValue({ match: e.target.value })}
							SelectProps={{ 'data-testid': `${testIdPrefix}-role-match-root` }}
						>
							<MenuItem value="any">{t('rules.fields.roleMatchAny')}</MenuItem>
							<MenuItem value="all">{t('rules.fields.roleMatchAll')}</MenuItem>
						</TextField>
					</Stack>
				)}

				{condition.type === 'user_identity' && (
					<TextField
						size="small"
						fullWidth
						label={t('rules.fields.userIds')}
						value={userIdDraft ?? (condition.value?.user_ids || []).join(', ')}
						onChange={(e) => {
							setUserIdDraft(e.target.value);
							updateValue({ user_ids: parseIds(e.target.value) });
						}}
						onBlur={() => setUserIdDraft(null)}
						inputProps={{ 'data-testid': `${testIdPrefix}-user-ids` }}
					/>
				)}

				{condition.type === 'login_state' && (
					<TextField
						select
						size="small"
						fullWidth
						label={t('rules.fields.loginState')}
						value={condition.value?.state || 'authenticated'}
						onChange={(e) => updateValue({ state: e.target.value })}
						SelectProps={{ 'data-testid': `${testIdPrefix}-login-state-root` }}
					>
						<MenuItem value="authenticated">{t('rules.fields.loginAuthenticated')}</MenuItem>
						<MenuItem value="anonymous">{t('rules.fields.loginAnonymous')}</MenuItem>
					</TextField>
				)}

				{condition.type === 'content_type' && (
					<TextField
						size="small"
						fullWidth
						label={t('rules.fields.postTypes')}
						value={postTypeDraft ?? (condition.value?.post_types || []).join(', ')}
						onChange={(e) => {
							setPostTypeDraft(e.target.value);
							updateValue({ post_types: parseList(e.target.value) });
						}}
						onBlur={() => setPostTypeDraft(null)}
						inputProps={{ 'data-testid': `${testIdPrefix}-post-types` }}
					/>
				)}

				{condition.type === 'content_item' && (
					<TextField
						size="small"
						fullWidth
						label={t('rules.fields.postIds')}
						value={postIdDraft ?? (condition.value?.post_ids || []).join(', ')}
						onChange={(e) => {
							setPostIdDraft(e.target.value);
							updateValue({ post_ids: parseIds(e.target.value) });
						}}
						onBlur={() => setPostIdDraft(null)}
						inputProps={{ 'data-testid': `${testIdPrefix}-post-ids` }}
					/>
				)}

				{condition.type === 'taxonomy' && (
					<Stack spacing={2}>
						<TextField
							size="small"
							fullWidth
							label={t('rules.fields.taxonomyName')}
							value={condition.value?.taxonomy || ''}
							onChange={(e) => updateValue({ taxonomy: e.target.value })}
							inputProps={{ 'data-testid': `${testIdPrefix}-taxonomy` }}
						/>
						<TextField
							size="small"
							fullWidth
							label={t('rules.fields.termIds')}
							value={termIdDraft ?? (condition.value?.term_ids || []).join(', ')}
							onChange={(e) => {
								setTermIdDraft(e.target.value);
								updateValue({ term_ids: parseIds(e.target.value) });
							}}
							onBlur={() => setTermIdDraft(null)}
							inputProps={{ 'data-testid': `${testIdPrefix}-term-ids` }}
						/>
					</Stack>
				)}
			</CardContent>
		</Card>
	);
}
