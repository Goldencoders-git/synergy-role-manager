<?php
/**
 * Phase 3 ownership policy: the trusted, persistent registry of roles that
 * ARM itself created.
 *
 * Product policy (Phase 3 authorization, section 3):
 *   - ARM may modify capabilities only on roles it created itself, with
 *     ownership established by THIS registry.
 *   - Ownership must NEVER be inferred: not from a role-name prefix, not
 *     from a manually entered baseline row, not from an is_core flag, not
 *     from an attribution label, and not from any guessed origin. The only
 *     source consulted here is this registry's own option — written at
 *     create time by ARM's own role-creation endpoint, and that is the
 *     ONLY writer outside direct test seeding.
 *   - Unknown, missing, inconsistent or corrupted registry state fails
 *     CLOSED (owns() returns false) and is surfaced in the PHP error log
 *     so an operator can investigate.
 *
 * The registry is deliberately option-backed (wp_options), like WordPress
 * stores roles themselves: persistent, autoloaded only once, and no schema
 * migration or table creation is required. It never encodes or derives
 * anything about baselines or attribution; baseline membership is NOT
 * ownership proof, and this class makes it structurally impossible for
 * such data to leak into an ownership decision.
 *
 * @package AdvancedRoleManager\Core
 */

namespace AdvancedRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OwnedRoleRegistry {

	/**
	 * Persistent option holding role_key => ownership evidence.
	 */
	const OPTION = 'arm_owned_roles';

	/**
	 * Marks a role as ARM-owned at the moment it was created by ARM.
	 *
	 * @param string $role_key     The role key exactly as created (never
	 *                             re-derived or normalized here).
	 * @param string $display_name Optional display name captured as context.
	 * @return void
	 */
	public static function register( string $role_key, string $display_name = '' ): void {
		if ( '' === $role_key ) {
			return;
		}

		$registry = self::read();

		// A fresh ARM creation supersedes any prior release record for this
		// key: the new ownership lease is not one of them, a stale release
		// entry must never fail-close a genuinely re-created role. The new
		// register() call is the trusted writer (ARM's own creation path).
		if ( is_array( $registry['__released'] ?? null ) && array_key_exists( $role_key, $registry['__released'] ) ) {
			unset( $registry['__released'][ $role_key ] );
			if ( empty( $registry['__released'] ) ) {
				unset( $registry['__released'] );
			}
		}

		$registry[ $role_key ] = array(
			'display_name'  => $display_name,
			'registered_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		update_option( self::OPTION, $registry, false );
	}

	/**
	 * Releases ownership evidence (role deleted by ARM). The key remains in
	 * the registry's "released" list so an audit-log rollback that recreates
	 * the role can prove the role was genuinely ARM-owned before deletion,
	 * without letting arbitrary keys claim ownership.
	 *
	 * @param string $role_key
	 * @return void
	 */
	public static function unregister( string $role_key ): void {
		$registry = self::read();

		if ( ! array_key_exists( $role_key, $registry ) ) {
			return;
		}

		$released        = is_array( $registry['__released'] ?? null ) ? $registry['__released'] : array();
		$entry           = is_array( $registry[ $role_key ] ) ? $registry[ $role_key ] : array();
		$released[ $role_key ] = array(
			'registered_at' => $entry['registered_at'] ?? null,
			'released_at'   => gmdate( 'Y-m-d H:i:s' ),
		);

		unset( $registry[ $role_key ] );
		$registry['__released'] = $released;

		update_option( self::OPTION, $registry, false );
	}

	/**
	 * Ownership decision — the ONLY question every write gate asks.
	 *
	 * @param string $role_key
	 * @return bool True only when the key is currently registered with
	 *              well-formed evidence. Anything else (missing key,
	 *              corrupted option, malformed entry) is false.
	 */
	public static function owns( string $role_key ): bool {
		if ( '' === $role_key ) {
			return false;
		}

		$registry = self::read();

		// A released key is NOT owned (its role may no longer even exist);
		// claiming ownership from history would let a stale audit row defeat
		// the policy. Delete-rollback recreates ownership explicitly through
		// register().
		if ( ! array_key_exists( $role_key, $registry )
			|| array_key_exists( '__released', $registry ) && is_array( $registry['__released'] ) && array_key_exists( $role_key, $registry['__released'] ) ) {
			return false;
		}

		// Inconsistent entry: must be a well-formed array with the
		// registered_at evidence ARM writes. Anything else is corruption.
		$entry = $registry[ $role_key ];
		if ( ! is_array( $entry ) || ! isset( $entry['registered_at'] ) || ! is_string( $entry['registered_at'] ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $entry['registered_at'] ) ) {
			error_log(
				sprintf(
					'[advanced-role-manager] Ownership registry: malformed entry for role key "%s" — failing closed (treated as NOT owned). Inspect the %s option.',
					$role_key,
					self::OPTION
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Whether the key ever existed in the registry and was released
	 * (needed by RollbackService's delete-rollback: recreating a role
	 * through an old audit entry is legitimate ONLY for ARM-owned roles
	 * that ARM itself deleted).
	 *
	 * @param string $role_key
	 * @return bool
	 */
	public static function was_owned( string $role_key ): bool {
		if ( '' === $role_key ) {
			return false;
		}

		$registry = self::read();
		$released = is_array( $registry['__released'] ?? null ) ? $registry['__released'] : array();

		if ( ! array_key_exists( $role_key, $released ) ) {
			return false;
		}

		$entry = $released[ $role_key ];
		if ( ! is_array( $entry ) || ! isset( $entry['released_at'] ) || ! is_string( $entry['released_at'] ) ) {
			error_log(
				sprintf(
					'[advanced-role-manager] Ownership registry: malformed released entry for role key "%s" — failing closed. Inspect the %s option.',
					$role_key,
					self::OPTION
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Reads the registry option. A corrupted (non-array) value fails closed
	 * and is surfaced; the corrupted option value itself is preserved so an
	 * operator can inspect it — nothing is silently rewritten.
	 *
	 * @return array
	 */
	private static function read(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			error_log(
				sprintf(
					'[advanced-role-manager] Ownership registry: corrupted option (%s, non-array) — treating as EMPTY and failing closed. The corrupted value is preserved; inspect and repair manually.',
					self::OPTION
				)
			);
			return array();
		}

		return $stored;
	}
}
