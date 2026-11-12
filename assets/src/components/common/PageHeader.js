import React from 'react';
import { Box, Typography, Stack } from '@mui/material';

export default function PageHeader({ title, description, actions }) {
	return (
		<Stack
			direction={{ xs: 'column', sm: 'row' }}
			justifyContent="space-between"
			alignItems={{ xs: 'flex-start', sm: 'center' }}
			spacing={2}
			sx={{ mb: 3 }}
		>
			<Box>
				<Typography variant="h4" component="h1" sx={{ mb: 0.5 }}>
					{title}
				</Typography>
				{description && (
					<Typography variant="body2" color="text.secondary">
						{description}
					</Typography>
				)}
			</Box>
			{actions && <Box>{actions}</Box>}
		</Stack>
	);
}
