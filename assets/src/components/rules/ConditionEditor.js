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
} from '@mui/material';
import { Delete } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';

const WEEKDAYS = [0, 1, 2, 3, 4, 5, 6];

const ACCENT_BY_TYPE = {
	time: '#0f766e',
	ip: '#6d28d9',
	ownership: '#b45309',
	user_meta: '#0369a1',
};

export default function ConditionEditor({ condition, onChange, onRemove, testIdPrefix = 'condition' }) {
	const { t } = useTranslation();

	// IP text-area editing draft. The committed condition value is a
	// NORMALIZED list (trimmed, blank-filtered), so rendering
	// `(ips || []).join('\n')` as the controlled value swallows in-progress
	// separators while typing: a just-typed newline parses away, the
	// round-trip re-render drops it, and the next keystroke GLUES onto the
	// previous entry ("192.168.1.110.0.0.0/8"). `ipDraft` keeps the raw
	// on-screen text for the focused textarea only. Parsing, whitespace
	// trimming, blank-line filtering and the onChange payload contract are
	// unchanged; the committed value remains the single source of truth and
	// the draft is discarded on blur (the display then snaps to the
	// normalized list).
	const [ipDraft, setIpDraft] = React.useState(null);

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
					<Typography variant="subtitle2">
						{t(`rules.conditionTypes.${condition.type}`)}
					</Typography>
					<IconButton size="small" onClick={onRemove} aria-label={t('rules.removeCondition')} data-testid={`${testIdPrefix}-remove`}>
						<Delete fontSize="small" />
					</IconButton>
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
								// Keep the raw text on screen while editing (see the
								// ipDraft note above) and commit the SAME normalized
								// list as before: trim every line, drop blank lines.
								setIpDraft(e.target.value);
								updateValue({ ips: e.target.value.split('\n').map((s) => s.trim()).filter(Boolean) });
							}}
							onBlur={() => setIpDraft(null)}
							inputProps={{ 'data-testid': `${testIdPrefix}-ip-list` }}
						/>
					</Stack>
				)}

				{condition.type === 'ownership' && (
					// NOT a defect: the server contract supports exactly one
					// object type ('post') and adds no second field on top of
					// it (RuleRepository::validate_condition). The helper text
					// makes that design explicit instead of looking like a
					// missing dependent field.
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
			</CardContent>
		</Card>
	);
}
