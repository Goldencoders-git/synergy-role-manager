import React from 'react';
import { Box, CircularProgress, Typography, Button } from '@mui/material';
import { InboxOutlined, ErrorOutline } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';

export function LoadingState() {
	const { t } = useTranslation();
	return (
		<Box
			data-testid="loading-state"
			sx={{
				display: 'flex',
				flexDirection: 'column',
				alignItems: 'center',
				justifyContent: 'center',
				py: 8,
				gap: 2,
			}}
		>
			<CircularProgress size={32} />
			<Typography variant="body2" color="text.secondary">
				{t('common.loading')}
			</Typography>
		</Box>
	);
}

export function EmptyState({ message }) {
	const { t } = useTranslation();
	return (
		<Box
			data-testid="empty-state"
			sx={{
				display: 'flex',
				flexDirection: 'column',
				alignItems: 'center',
				justifyContent: 'center',
				py: 8,
				gap: 1.5,
				color: 'text.secondary',
			}}
		>
			<InboxOutlined sx={{ fontSize: 40, opacity: 0.5 }} />
			<Typography variant="body2">{message || t('common.noData')}</Typography>
		</Box>
	);
}

/**
 * Shared error/empty boundary for data-bearing pages: shows the actual
 * error message (never a "no data" for a failed request), plus an optional
 * retry action so loading failures are recoverable instead of a dead end.
 */
export function ErrorState({ message, onRetry }) {
	const { t } = useTranslation();
	return (
		<Box
			data-testid="error-state"
			sx={{
				display: 'flex',
				flexDirection: 'column',
				alignItems: 'center',
				justifyContent: 'center',
				py: 8,
				gap: 1.5,
				color: 'error.main',
			}}
		>
			<ErrorOutline sx={{ fontSize: 40, opacity: 0.7 }} />
			<Typography variant="body2" sx={{ color: 'text.primary' }}>
				{message || t('common.error')}
			</Typography>
			{onRetry && (
				<Button size="small" variant="outlined" onClick={onRetry} data-testid="error-state-retry">
					{t('common.retry')}
				</Button>
			)}
		</Box>
	);
}
