import React from 'react';
import { Chip, Tooltip } from '@mui/material';
import {
	Verified as CoreIcon,
	Extension as PluginIcon,
	Brush as ThemeIcon,
	Person as ManualIcon,
	HelpOutline as UnknownIcon,
	SettingsApplications as MuPluginIcon,
} from '@mui/icons-material';
import { useTranslation } from 'react-i18next';

const ICONS = {
	core: CoreIcon,
	plugin: PluginIcon,
	theme: ThemeIcon,
	manual: ManualIcon,
	'mu-plugin': MuPluginIcon,
	unknown: UnknownIcon,
};

const COLORS = {
	core: 'primary',
	plugin: 'default',
	theme: 'default',
	manual: 'secondary',
	'mu-plugin': 'default',
	unknown: 'warning',
};

/**
 * @param {string} sourceType            one of: core | plugin | theme | manual | mu-plugin | unknown
 * @param {string} sourceName            raw label e.g. "plugin:woocommerce"
 * @param {string} confidence            high | medium | low
 * @param {boolean} isManuallyRegistered true when an administrator explicitly
 *   registered this origin through the manual override mechanism (server
 *   field origin_is_manual). WP-6H: origin display is manual-only — a
 *   manually registered origin renders the exact label the admin saved;
 *   anything else renders the localized "Not registered" label. Automatic,
 *   baseline-derived or weakly inferred attributions are therefore never
 *   presented as (manually confirmed) origins, and the historical 'unknown'
 *   label never appears as an origin claim. The stored evidence itself is
 *   untouched — this component only changes presentation.
 */
export default function SourceChip({ sourceType, sourceName, confidence, isManuallyRegistered }) {
	const { t } = useTranslation();
	const Icon = ICONS[sourceType] || UnknownIcon;
	const color = COLORS[sourceType] || 'default';

	if (!isManuallyRegistered) {
		const label = t('attribution.originNotRegistered');
		return (
			<Tooltip title={label}>
				<Chip
					size="small"
					icon={<UnknownIcon fontSize="small" />}
					label={label}
					variant="outlined"
					className="arm-source-chip"
					data-manual-origin="0"
				/>
			</Tooltip>
		);
	}

	// Manually registered origin: render the exact label the administrator
	// saved. The core-assertion workflow stores an empty label (the bare
	// literal 'core' is the provenance), so fall back to the localized core
	// label; a defensive "Not registered" fallback covers any legacy row
	// that somehow has neither, without ever inventing a provenance claim.
	const registered = (sourceName && String(sourceName).trim())
		|| (sourceType === 'core' ? t('source.core') : t('attribution.originNotRegistered'));

	const tooltipText = confidence
		? `${registered} · ${t(`attribution.confidence${confidence.charAt(0).toUpperCase()}${confidence.slice(1)}`, confidence)}`
		: registered;

	return (
		<Tooltip title={tooltipText}>
			<Chip
				size="small"
				icon={<Icon fontSize="small" />}
				label={registered}
				color={color}
				variant="outlined"
				className="arm-source-chip"
				data-manual-origin="1"
			/>
		</Tooltip>
	);
}
