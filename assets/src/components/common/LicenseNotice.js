import React from 'react';
import { Alert, AlertTitle } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { readLicenseState } from '../../licensing';

/**
 * License-Protected Feature notice.
 *
 * Renders nothing while the license is active. While unlicensed it explains
 * what is locked and states that no data was removed - the same guarantee the
 * server enforces by refusing the operation instead of touching stored rows.
 *
 * `messageKey` selects the feature-specific sentence; the title and the
 * inactive/unverified wording come from the shared `license.*` keys.
 */
export default function LicenseNotice({ messageKey = 'license.lockedGeneric' }) {
	const { t } = useTranslation();
	const { active, status } = readLicenseState();

	if (active) {
		return null;
	}

	return (
		<Alert
			severity={status === 'unverified' ? 'error' : 'info'}
			sx={{ mb: 2 }}
			data-testid="license-locked-notice"
			data-license-status={status}
		>
			<AlertTitle>{t('license.lockedTitle')}</AlertTitle>
			{t(messageKey)}
		</Alert>
	);
}

export { readLicenseState };
