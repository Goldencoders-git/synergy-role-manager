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
	Link,
	List,
	ListItem,
	ListItemText,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableRow,
	ToggleButton,
	ToggleButtonGroup,
	Autocomplete,
} from '@mui/material';
import { Search, CompareArrows } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useStoreState, useStoreActions } from 'easy-peasy';
import PageHeader from '../components/common/PageHeader';
import { EmptyState } from '../components/common/StateViews';
import ResponsiveTable from '../components/common/ResponsiveTable';
import { inspectorApi, lifecycleApi } from '../api/endpoints';

const SOURCE_COLOR = {
	wordpress: 'primary',
	synergy: 'secondary',
};

const RESULT_COLOR = {
	allow: 'success',
	deny: 'error',
	inconclusive: 'warning',
	not_applicable: 'default',
};

const OVERALL_SEVERITY = {
	allowed: 'success',
	denied: 'error',
	inconclusive: 'warning',
};

/**
 * Access Inspector.
 *
 * Answers "why can or cannot this role/user reach this URL?". It reports only
 * what it actually checked (WordPress content visibility, capability
 * membership, Synergy rules that are decidable for the chosen subject) and
 * states plainly what it cannot see: WordPress has no central URL-permission
 * registry, so other code's restrictions are never claimed either way.
 */
export default function InspectorPage() {
	const { t } = useTranslation();

	const roles = useStoreState((s) => s.roles.items);
	const fetchRoles = useStoreActions((a) => a.roles.fetchAll);

	const [url, setUrl] = useState('');
	const [subjectType, setSubjectType] = useState('role');
	const [roleKey, setRoleKey] = useState('');
	const [user, setUser] = useState(null);
	const [users, setUsers] = useState([]);
	const [result, setResult] = useState(null);
	const [comparison, setComparison] = useState(null);
	const [error, setError] = useState(null);
	const [busy, setBusy] = useState(false);

	// Monotonic request tokens (F-18): any input change invalidates in-flight
	// evaluations, so a late response can never be shown for different inputs.
	const inspectRequestRef = useRef(0);
	const compareRequestRef = useRef(0);

	const invalidateEvaluation = () => {
		inspectRequestRef.current += 1;
		compareRequestRef.current += 1;
		setResult(null);
		setComparison(null);
		setError(null);
		setBusy(false);
	};

	useEffect(() => {
		fetchRoles();
		lifecycleApi
			.users('')
			.then((data) => setUsers(Array.isArray(data) ? data : []))
			.catch(() => setUsers([]));
	}, []);

	const subjectKey = subjectType === 'role' ? roleKey : user ? String(user.id) : '';

	const inspect = async () => {
		const token = ++inspectRequestRef.current;
		compareRequestRef.current += 1;
		setBusy(true);
		setError(null);
		setResult(null);
		setComparison(null);
		try {
			const data = await inspectorApi.inspect({
				url,
				subject_type: subjectType,
				subject_key: subjectKey,
			});
			if (inspectRequestRef.current !== token) {
				return;
			}
			setResult(data);
		} catch (err) {
			if (inspectRequestRef.current !== token) {
				return;
			}
			setResult(null);
			setComparison(null);
			setError(err.message || t('common.error'));
		} finally {
			if (inspectRequestRef.current === token) {
				setBusy(false);
			}
		}
	};

	const compare = async () => {
		const token = ++compareRequestRef.current;
		inspectRequestRef.current += 1;
		setBusy(true);
		setError(null);
		setComparison(null);
		try {
			const data = await inspectorApi.compare(url);
			if (compareRequestRef.current !== token) {
				return;
			}
			setComparison(Array.isArray(data) ? data : []);
		} catch (err) {
			if (compareRequestRef.current !== token) {
				return;
			}
			setResult(null);
			setComparison(null);
			setError(err.message || t('common.error'));
		} finally {
			if (compareRequestRef.current === token) {
				setBusy(false);
			}
		}
	};

	return (
		<Box>
			<PageHeader title={t('inspector.title')} description={t('inspector.description')} />

			<Paper variant="outlined" sx={{ p: 2.5, mb: 2 }}>
				<Stack spacing={2}>
					<TextField
						fullWidth
						label={t('inspector.url')}
						placeholder={t('inspector.urlPlaceholder')}
						value={url}
						onChange={(e) => {
							setUrl(e.target.value);
							invalidateEvaluation();
						}}
						data-testid="inspector-url"
					/>

					<Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
						<ToggleButtonGroup
							exclusive
							size="small"
							value={subjectType}
							onChange={(event, value) => {
								if (value) {
									setSubjectType(value);
									invalidateEvaluation();
								}
							}}
							data-testid="inspector-subject-type"
						>
							<ToggleButton value="role">{t('inspector.subjectRole')}</ToggleButton>
							<ToggleButton value="user">{t('inspector.subjectUser')}</ToggleButton>
						</ToggleButtonGroup>

						{subjectType === 'role' ? (
							<TextField
								select
								size="small"
								label={t('inspector.selectRole')}
								value={roleKey}
								onChange={(e) => {
									setRoleKey(e.target.value);
									invalidateEvaluation();
								}}
								sx={{ minWidth: 220 }}
								data-testid="inspector-role-select"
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
									invalidateEvaluation();
								}}
								getOptionLabel={(option) =>
									option ? `${option.display_name} (${option.user_login})` : ''
								}
								isOptionEqualToValue={(option, value) => option.id === value.id}
								renderInput={(params) => (
									<TextField {...params} label={t('inspector.selectUser')} />
								)}
								data-testid="inspector-user-select"
							/>
						)}

						<Button
							variant="contained"
							startIcon={<Search />}
							disabled={busy || !url || !subjectKey}
							onClick={inspect}
							data-testid="inspector-run"
						>
							{t('inspector.run')}
						</Button>
						<Button
							variant="outlined"
							startIcon={<CompareArrows />}
							disabled={busy || !url}
							onClick={compare}
							data-testid="inspector-compare"
						>
							{t('inspector.compareRoles')}
						</Button>
					</Stack>
				</Stack>
			</Paper>

			{error ? (
				<Alert severity="error" sx={{ mb: 2 }} data-testid="inspector-error">
					{error}
				</Alert>
			) : null}

			{!result && !comparison && !error ? (
				<Paper variant="outlined">
					<EmptyState message={t('inspector.empty')} />
				</Paper>
			) : null}

			{result ? <InspectionResult result={result} /> : null}
			{comparison ? <ComparisonTable items={comparison} /> : null}
		</Box>
	);
}

function InspectionResult({ result }) {
	const { t } = useTranslation();
	const overall = result.overall;

	return (
		<Stack spacing={2} data-testid="inspector-result">
			<Alert severity={OVERALL_SEVERITY[overall] || 'info'} data-testid={`inspector-overall-${overall}`}>
				<AlertTitle>{t(`inspector.overall.${overall}`)}</AlertTitle>
				<Typography variant="body2">{t(`inspector.overallHint.${overall}`)}</Typography>
			</Alert>

			<Paper variant="outlined" sx={{ p: 2.5 }}>
				<Stack spacing={1}>
					<Typography variant="h6" component="h2">
						{t('inspector.subjectAndTarget')}
					</Typography>
					<Typography variant="body2">
						<strong>{t('inspector.subjectLabel')}:</strong>{' '}
						{result.subject.label} ({result.subject.type})
						{result.subject.roles && result.subject.roles.length > 0
							? ` - ${result.subject.roles.join(', ')}`
							: ''}
					</Typography>
					<Typography variant="body2" sx={{ wordBreak: 'break-all' }}>
						<strong>{t('inspector.urlLabel')}:</strong> {result.url}
					</Typography>
					<Typography variant="body2">
						<strong>{t('inspector.targetLabel')}:</strong> {result.target.explanation}
					</Typography>
				</Stack>
			</Paper>

			<Paper variant="outlined" sx={{ p: 2.5 }}>
				<Typography variant="h6" component="h2" sx={{ mb: 1 }}>
					{t('inspector.checks')}
				</Typography>
				<Stack spacing={1.5} divider={<Divider />} data-testid="inspector-checks">
					{result.checks.map((check) => (
						<Box key={check.id} data-testid={`inspector-check-${check.id}`}>
							<Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
								<Chip
									size="small"
									label={check.source}
									color={SOURCE_COLOR[check.source] || 'default'}
									variant="outlined"
								/>
								<Chip
									size="small"
									label={t(`inspector.results.${check.result}`, check.result)}
									color={RESULT_COLOR[check.result] || 'default'}
								/>
								<Typography variant="subtitle2">{check.label}</Typography>
								{check.capability ? (
									<Typography variant="caption" sx={{ fontFamily: 'monospace' }}>
										{check.capability}
									</Typography>
								) : null}
							</Stack>
							<Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>
								{check.explanation}
							</Typography>
							{check.link ? (
								<Link href={check.link.url} underline="hover" variant="caption">
									{check.link.label}
								</Link>
							) : null}
						</Box>
					))}
				</Stack>
			</Paper>

			<Paper variant="outlined" sx={{ p: 2.5 }}>
				<Typography variant="h6" component="h2">
					{t('inspector.limitations')}
				</Typography>
				<List dense>
					{result.limitations.map((limitation) => (
						<ListItem key={limitation} disableGutters>
							<ListItemText primary={limitation} primaryTypographyProps={{ variant: 'body2' }} />
						</ListItem>
					))}
				</List>
			</Paper>

			<Paper variant="outlined" sx={{ p: 2.5 }}>
				<Typography variant="h6" component="h2" sx={{ mb: 1 }}>
					{t('inspector.whereToChange')}
				</Typography>
				<Stack direction="row" spacing={1.5} flexWrap="wrap" useFlexGap>
					{result.links.map((link) => (
						<Button key={link.url} size="small" variant="outlined" href={link.url}>
							{link.label}
						</Button>
					))}
				</Stack>
			</Paper>
		</Stack>
	);
}

function ComparisonTable({ items }) {
	const { t } = useTranslation();

	return (
		<Paper variant="outlined" sx={{ p: 2.5 }} data-testid="inspector-comparison">
			<Typography variant="h6" component="h2" sx={{ mb: 1 }}>
				{t('inspector.comparisonTitle')}
			</Typography>
			<Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
				{t('inspector.comparisonHint')}
			</Typography>
			<ResponsiveTable
				minWidth={320}
				label={t('inspector.comparisonTitle')}
				data-testid="inspector-comparison-scroll"
			>
				<Table size="small">
					<TableHead>
						<TableRow>
							<TableCell>{t('inspector.roleColumn')}</TableCell>
							<TableCell>{t('inspector.overallColumn')}</TableCell>
							<TableCell>{t('inspector.checksColumn')}</TableCell>
						</TableRow>
					</TableHead>
					<TableBody>
						{items.map((item) => (
							<TableRow key={item.role_key} data-testid={`inspector-compare-${item.role_key}`}>
								<TableCell>{item.role_name}</TableCell>
								<TableCell>
									<Chip
										size="small"
										color={RESULT_COLOR[item.overall === 'allowed' ? 'allow' : item.overall === 'denied' ? 'deny' : 'inconclusive'] || 'default'}
										label={t(`inspector.overall.${item.overall}`, item.overall)}
									/>
								</TableCell>
								<TableCell>
									<Typography variant="caption" color="text.secondary">
										{item.checks.filter((check) => check.result === 'deny').length} / {item.checks.length}{' '}
										{t('inspector.denyingChecks')}
									</Typography>
								</TableCell>
							</TableRow>
						))}
					</TableBody>
				</Table>
			</ResponsiveTable>
		</Paper>
	);
}
