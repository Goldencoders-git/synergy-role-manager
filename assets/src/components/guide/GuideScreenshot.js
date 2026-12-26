import React from 'react';
import { Box, Typography } from '@mui/material';
import { ImageOutlined } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useLanguage } from '../../contexts/LanguageContext';
import { FALLBACK_LANGUAGE } from '../../contexts/wpLocale';

// ---------------------------------------------------------------------
// Screenshot folders (one independent set per language)
// ---------------------------------------------------------------------
// Every instructional screenshot exists twice, once per language, in
// `assets/guide/en/` and `assets/guide/fa/`, with the SAME file names in
// both directories (e.g. `matrix.png`). The file name comes from the guide
// content (`guide.sections.*.screenshots[].file` in each locale file), so
// captions, alt text, section structure and screenshot assignments stay
// identical across languages - only the picture changes.
//
// The two folders are INDEPENDENT sources, deliberately modelled as two
// separate webpack contexts: whatever the owner currently stores in them, one
// language can never satisfy a figure from the other language's folder (and
// no flat, language-neutral set exists to fall back to). Identical file
// contents today do not make them one source: webpack only deduplicates the
// emitted bytes by content hash, while each language still resolves its own
// source module.
//
// The language is NOT a plugin setting: it is the WordPress admin language,
// resolved once per page load from `ARM_CONFIG.locale`/`is_rtl()`
// (contexts/wpLocale.js) and published through LanguageContext. There is no
// switch, no stored preference and no fallback chain here, by design.
const imageContexts = {
	en: require.context('../../../guide/en', false, /\.(png|jpe?g|webp|gif)$/i),
	fa: require.context('../../../guide/fa', false, /\.(png|jpe?g|webp|gif)$/i),
};

function indexContext(context) {
	const images = {};
	context.keys().forEach((key) => {
		const base = key.replace(/^\.\//, '').replace(/\.[^./]+$/, '');
		images[base] = context(key);
	});
	return images;
}

const imagesByLanguage = {
	en: indexContext(imageContexts.en),
	fa: indexContext(imageContexts.fa),
};

/** The languages the guide ships pictures for, each its own folder. */
export const GUIDE_LANGUAGES = Object.keys(imagesByLanguage)
	.filter((language) => Object.keys(imagesByLanguage[language]).length > 0)
	.sort();

/** Normalizes an i18n language tag (`en`, `en_US`, `fa-IR`) to a folder. */
function normalizeLanguage(language) {
	return String(language || FALLBACK_LANGUAGE)
		.toLowerCase()
		.split(/[-_]/)[0];
}

/**
 * The canonical file for a screenshot name in a given language - the path the
 * owner provides and the path the tests assert against.
 *
 * @param {string} name Screenshot name as declared in the guide content.
 * @param {string} [language] Panel language (`en`, `fa`); defaults to Persian.
 * @returns {string} Workspace-relative path of the expected image.
 */
export function guideScreenshotPath(name, language = FALLBACK_LANGUAGE) {
	return `assets/guide/${normalizeLanguage(language)}/${name}.png`;
}

/**
 * Resolves a screenshot from the language's OWN folder.
 *
 * There is intentionally no fallback: not to the other language's folder, not
 * to a shared directory. A screenshot that has not been provided for this
 * language renders the labelled placeholder (which names the exact expected
 * path) instead of silently showing a picture of the other language.
 *
 * @param {string} name Screenshot name.
 * @param {string} language Panel language.
 * @returns {string|null} Bundled image URL, or null when this language has no
 *   such file.
 */
export function guideScreenshotImage(name, language) {
	const images = imagesByLanguage[normalizeLanguage(language)];
	return images && images[name] ? images[name] : null;
}

// Intrinsic dimensions of the bundled guide screenshots, per language folder.
// They are declared here so every figure reserves its final aspect ratio before
// a lazy image loads: the guide's scroll-spy and table-of-contents scrolling
// rely on section positions staying stable while images arrive (F-04).
// Unknown future files simply render without a reserved ratio until loaded.
export const GUIDE_IMAGE_DIMENSIONS = {
	'attribution-baseline': { width: 1757, height: 1062 },
	attribution: { width: 1744, height: 2496 },
	audit: { width: 1755, height: 783 },
	dashboard: { width: 1775, height: 853 },
	'matrix-save': { width: 1763, height: 755 },
	matrix: { width: 1751, height: 755 },
	overview: { width: 1771, height: 840 },
	'roles-create': { width: 1757, height: 795 },
	roles: { width: 1764, height: 919 },
	'rules-form': { width: 1754, height: 835 },
	rules: { width: 1764, height: 640 },
	settings: { width: 817, height: 667 },
};

export default function GuideScreenshot({ name, caption }) {
	const { t } = useTranslation();
	// The WordPress admin language - the same value that drives the panel's
	// text and its writing direction.
	const { language } = useLanguage();
	const image = guideScreenshotImage(name, language);
	const path = guideScreenshotPath(name, language);
	const alt = caption || t('guide.title');
	const dimensions = image ? GUIDE_IMAGE_DIMENSIONS[name] : null;

	return (
		<Box
			component="figure"
			sx={{ m: 0, mt: 2, mb: 1 }}
			data-testid={`guide-screenshot-${name}`}
			data-screenshot-name={name}
			data-screenshot-language={normalizeLanguage(language)}
			data-screenshot-path={path}
		>
			{image ? (
				<Box
					component="img"
					src={image}
					alt={alt}
					loading="lazy"
					sx={{
						display: 'block',
						width: '100%',
						height: 'auto',
						// Reserve the final height before the lazy image loads so
						// sections below never jump while the user is navigating.
						aspectRatio: dimensions ? `${dimensions.width} / ${dimensions.height}` : undefined,
						maxWidth: 960,
						borderRadius: 1,
						border: '1px solid',
						borderColor: 'divider',
						backgroundColor: 'background.paper',
					}}
				/>
			) : (
				<Box
					data-testid={`guide-screenshot-placeholder-${name}`}
					sx={{
						display: 'flex',
						flexDirection: 'column',
						alignItems: 'center',
						justifyContent: 'center',
						gap: 1,
						py: { xs: 4, md: 6 },
						px: 2,
						width: '100%',
						maxWidth: 960,
						textAlign: 'center',
						color: 'text.secondary',
						border: '1px dashed',
						borderColor: 'divider',
						borderRadius: 1,
						backgroundColor: (theme) => theme.palette.action.hover,
					}}
				>
					<ImageOutlined sx={{ fontSize: 32, opacity: 0.6 }} />
					<Typography variant="body2" sx={{ fontWeight: 600, color: 'text.primary' }}>
						{t('guide.screenshotPending')}
					</Typography>
					<Typography variant="caption" component="code" sx={{ fontFamily: 'monospace', wordBreak: 'break-all' }}>
						{path}
					</Typography>
					<Typography variant="caption" sx={{ maxWidth: 420 }}>
						{t('guide.screenshotHint')}
					</Typography>
				</Box>
			)}
			{caption && (
				<Typography
					component="figcaption"
					variant="caption"
					color="text.secondary"
					sx={{ display: 'block', mt: 1 }}
				>
					{caption}
				</Typography>
			)}
		</Box>
	);
}
