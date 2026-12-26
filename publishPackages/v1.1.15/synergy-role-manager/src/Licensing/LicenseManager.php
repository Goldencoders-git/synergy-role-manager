<?php
/**
 * Read-only access to the license state established by the official RTL Gate.
 *
 * The Gate in `synergy-role-manager.php` is the SOLE validation authority: it
 * resolves the license class, verifies the file hash and asks the vendor class
 * whether the license is activated, then publishes the outcome as two
 * constants. This class only reads those constants - it never re-validates the
 * class, the file, the hash or isActive().
 *
 * @package SynergyRoleManager\Licensing
 */

namespace SynergyRoleManager\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LicenseManager {

	/**
	 * Whether the RTL license is active (License-Protected Features available).
	 *
	 * Strict comparison on purpose: the Gate publishes a real boolean, and a
	 * truthy-but-not-true value must never be treated as an active license.
	 */
	public static function is_active(): bool {
		return defined( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE' )
			&& SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE === true;
	}

	/**
	 * The Gate's diagnostic verdict for the current request.
	 *
	 * - 'active'     : authentic artifact AND an activated license.
	 * - 'inactive'   : authentic artifact, the license reports itself inactive.
	 * - 'unverified' : the licensing artifact could not be validated at all
	 *                  (missing file/class/method, hash mismatch, exception).
	 *
	 * This exists so administrative notices can distinguish "your license
	 * expired" from "your license file is missing or damaged" without a second
	 * validation pass anywhere in the codebase.
	 */
	/**
	 * The license state the administration interface must display.
	 *
	 * ONE source for every presentation surface (the WordPress admin notice
	 * and the React panel's ARM_CONFIG): the boolean can only be true when
	 * the status is 'active', so a badge, a locked menu entry and an actual
	 * feature refusal can never disagree with each other.
	 *
	 * Enforcement still uses is_active() directly - this method never grants
	 * access, it only reports.
	 *
	 * @return array{active:bool,status:string}
	 */
	public static function ui_state(): array {
		$status = self::status();

		return array(
			'active' => ( 'active' === $status ) && self::is_active(),
			'status' => $status,
		);
	}

	public static function status(): string {
		if ( ! defined( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE' ) ) {
			return 'unverified';
		}

		$state = SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE;

		return in_array( $state, array( 'active', 'inactive', 'unverified' ), true )
			? $state
			: 'unverified';
	}
}
