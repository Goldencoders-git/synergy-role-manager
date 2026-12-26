/**
 * License state as published by the server (src/Admin/AdminMenu.php writes it
 * into ARM_CONFIG from LicenseManager, which reads the official RTL Gate's
 * constants).
 *
 * FAIL-CLOSED by design: only a literal `true` counts as an active license.
 * A missing, undefined or malformed configuration is treated as licensed-off,
 * so a stripped/partial ARM_CONFIG can never unlock a protected screen.
 *
 * This is a presentation hint only. Every License-Protected operation is
 * refused server-side (HTTP 403 `arm_license_required`) regardless of what the
 * bundle believes.
 */

const VALID_STATES = ['active', 'inactive', 'unverified'];

/**
 * wp_localize_script casts every SCALAR value to a string before JSON
 * encoding, so a PHP `true` arrives as "1" - never as a JS boolean. The
 * server therefore also publishes `license` as an OBJECT (non-scalar values
 * pass through untouched), and that object carries the real booleans.
 *
 * The reader is still FAIL-CLOSED: only a literal `true` counts. The legacy
 * scalar flag is accepted only when it is a real boolean (component tests and
 * older bundles set it that way), so a string "1" never unlocks a screen.
 */
export function readLicenseState() {
	const config = (typeof window !== 'undefined' && window.ARM_CONFIG) || {};
	const nested = config.license && typeof config.license === 'object' ? config.license : null;

	const rawStatus = nested ? nested.status : config.licenseStatus;
	const status = VALID_STATES.includes(rawStatus) ? rawStatus : 'unverified';

	const rawActive = nested ? nested.active : config.licenseActive;

	return {
		active: rawActive === true,
		status,
	};
}

export default readLicenseState;
