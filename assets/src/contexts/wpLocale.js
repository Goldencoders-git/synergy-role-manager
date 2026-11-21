/**
 * WordPress is the single source of truth for the plugin's interface language
 * and writing direction.
 *
 * `AdminMenu.php` localizes `ARM_CONFIG` with the values WordPress resolved
 * for the current user: `locale` (get_user_locale()) and `isRtl` (is_rtl()).
 * The panel deliberately owns no language preference of its own - no
 * localStorage key, no in-app switch - so the WordPress admin language and
 * the plugin language can never disagree.
 *
 * Resolution happens on every call (not at module load) so a component or a
 * test can mount the app with a different WordPress context, and so a future
 * in-place locale change is picked up on the next mount.
 */

export const FALLBACK_LANGUAGE = 'fa';

/** The bootstrap WordPress handed the bundle, if any. */
export function getWpConfig() {
	if (typeof window === 'undefined') {
		return null;
	}
	return window.ARM_CONFIG || null;
}

/**
 * Only English and Persian are translated (see ./i18n). Everything else
 * falls back to Persian, the product's primary language, exactly as the
 * original bootstrap did.
 */
export function resolveLanguage(config = getWpConfig()) {
	const locale = String((config && config.locale) || '').toLowerCase();
	if (!locale) {
		return FALLBACK_LANGUAGE;
	}
	return locale.startsWith('en') ? 'en' : 'fa';
}

/**
 * Direction comes from WordPress' own `is_rtl()` answer, not from the
 * language name: a locale can be translated while still being LTR, and
 * WordPress is the authority on how its admin page is laid out.
 */
export function resolveDirection(config = getWpConfig()) {
	if (config && config.isRtl !== undefined && config.isRtl !== null) {
		const flag = config.isRtl;
		const isRtl = flag === true || flag === 1 || flag === '1' || flag === 'true';
		return isRtl ? 'rtl' : 'ltr';
	}
	return resolveLanguage(config) === 'fa' ? 'rtl' : 'ltr';
}

/** `{ language, direction }` for the current WordPress admin context. */
export function resolveWpLocale(config = getWpConfig()) {
	return {
		language: resolveLanguage(config),
		direction: resolveDirection(config),
	};
}

export default resolveWpLocale;
