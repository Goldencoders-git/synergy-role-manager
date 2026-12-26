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
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OwnedRoleRegistry {

	/**
	 * Persistent option holding role_key => ownership evidence.
	 */
	const OPTION = 'arm_owned_roles';

	/**
	 * AUD-24 (Phase 3): key under which a role GENERATION token is stored
	 * INSIDE the role's own entry in the WordPress roles option
	 * (`{prefix}user_roles`, `WP_Roles::$role_key`).
	 *
	 * Why inside the role entry: WordPress has no generation counter, and a
	 * role's <code>name</code>/<code>capabilities</code> are exactly what an
	 * external re-creation reproduces. Core's WP_Roles::add_role() builds a
	 * FRESH array for the key and WP_Roles::remove_role() unsets the entry,
	 * so any re-creation of the same key necessarily discards this token
	 * while ordinary capability edits (add_cap/remove_cap) preserve it. A
	 * present, matching token is therefore positive evidence that the live
	 * entry is the same stored entry this plugin created — not merely a role
	 * with the same name and capabilities.
	 *
	 * Core ignores unknown entry keys (it only reads ['name'] and
	 * ['capabilities']), so no capability or user-facing behaviour changes.
	 */
	const GENERATION_FIELD = 'arm_generation';

	/**
	 * Shape of a generation token: 32 lowercase hex characters (128 bits).
	 */
	const GENERATION_PATTERN = '/^[0-9a-f]{32}$/';

	/**
	 * Marks a role as ARM-owned at the moment it was created by ARM.
	 *
	 * @param string $role_key     The role key exactly as created (never
	 *                             re-derived or normalized here).
	 * @param string $display_name Optional display name captured as context.
	 * @return void
	 */
	public static function register( string $role_key, string $display_name = '' ): bool {
		if ( '' === $role_key ) {
			return false;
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

		// SRM-1115-020: propagate the option-write result instead of
		// discarding it; a failed lease write must be visible to the caller
		// (which verifies ownership/generation before reporting success).
		if ( false === update_option( self::OPTION, $registry, false ) ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Ownership registry: FAILED to persist the lease for role "%s" into option %s. The role is NOT registered as ARM-owned.',
					$role_key,
					self::OPTION
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * AUD-24 (Phase 3): establishes a PROVABLE generation for a role this
	 * plugin has just created.
	 *
	 * Mints a token, writes it into the role's own stored entry (see
	 * GENERATION_FIELD), records the same token in the ownership ledger, and
	 * verifies both by re-reading them. Returns the token only when both
	 * landed and match; null otherwise (the caller must then fail closed —
	 * a role whose generation cannot be proven must never become deletable
	 * by an audit rollback).
	 *
	 * Requires an existing ownership lease (register() first): generation is
	 * evidence ABOUT a lease, never a substitute for it.
	 *
	 * @param string $role_key Role key that was just created by this plugin.
	 * @return string|null 32-hex token, or null when not provable.
	 */
	public static function establish_generation( string $role_key ): ?string {
		if ( '' === $role_key || ! self::owns( $role_key ) ) {
			return null;
		}

		$generation = self::mint_generation();

		if ( ! self::stamp_generation( $role_key, $generation ) ) {
			return null;
		}

		$registry = self::read();
		if ( ! isset( $registry[ $role_key ] ) || ! is_array( $registry[ $role_key ] ) ) {
			return null;
		}
		$registry[ $role_key ]['generation'] = $generation;

		if ( false === update_option( self::OPTION, $registry, false ) ) {
			return null;
		}

		$recorded = self::recorded_generation( $role_key );
		$live     = self::current_generation( $role_key );

		if ( null === $recorded || null === $live
			|| ! hash_equals( $generation, $recorded ) || ! hash_equals( $generation, $live ) ) {
			return null;
		}

		return $generation;
	}

	/**
	 * Mints an unguessable generation token.
	 *
	 * @return string 32 lowercase hex characters.
	 */
	public static function mint_generation(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * AUD-24: writes the generation token into the role's own entry in the
	 * roles option, then verifies it by re-reading the stored registry.
	 *
	 * The entry is only touched when the role exists and its entry is an
	 * array; nothing is created, removed or given a capability.
	 *
	 * @param string $role_key   Role key.
	 * @param string $generation Token minted by mint_generation().
	 * @return bool True only when the token is readable back afterwards.
	 */
	public static function stamp_generation( string $role_key, string $generation ): bool {
		if ( '' === $role_key || 1 !== preg_match( self::GENERATION_PATTERN, $generation ) || ! function_exists( 'wp_roles' ) ) {
			return false;
		}

		$wp_roles = wp_roles();
		if ( ! is_object( $wp_roles ) || ! isset( $wp_roles->roles ) || ! is_array( $wp_roles->roles ) ) {
			return false;
		}
		if ( ! isset( $wp_roles->roles[ $role_key ] ) || ! is_array( $wp_roles->roles[ $role_key ] ) ) {
			return false;
		}

		$wp_roles->roles[ $role_key ][ self::GENERATION_FIELD ] = $generation;

		$option = isset( $wp_roles->role_key ) && is_string( $wp_roles->role_key ) && '' !== $wp_roles->role_key
			? $wp_roles->role_key
			: 'wp_user_roles';

		if ( false === update_option( $option, $wp_roles->roles ) ) {
			return false;
		}

		$stored = self::current_generation( $role_key );

		return null !== $stored && hash_equals( $generation, $stored );
	}

	/**
	 * AUD-24: the generation token currently stored on the LIVE role entry,
	 * or null when the entry carries none (a role this plugin never stamped,
	 * or one re-created/re-registered since it was stamped).
	 *
	 * @param string $role_key Role key.
	 * @return string|null
	 */
	public static function current_generation( string $role_key ): ?string {
		if ( '' === $role_key || ! function_exists( 'wp_roles' ) ) {
			return null;
		}

		$wp_roles = wp_roles();
		if ( ! is_object( $wp_roles ) || ! isset( $wp_roles->roles ) || ! is_array( $wp_roles->roles ) ) {
			return null;
		}

		$entry = $wp_roles->roles[ $role_key ] ?? null;
		if ( ! is_array( $entry ) || ! isset( $entry[ self::GENERATION_FIELD ] ) || ! is_string( $entry[ self::GENERATION_FIELD ] ) ) {
			return null;
		}

		$generation = $entry[ self::GENERATION_FIELD ];

		return 1 === preg_match( self::GENERATION_PATTERN, $generation ) ? $generation : null;
	}

	/**
	 * AUD-24: the generation recorded in the ownership ledger for this key's
	 * current lease, or null when the ledger carries no evidence.
	 *
	 * @param string $role_key Role key.
	 * @return string|null
	 */
	public static function recorded_generation( string $role_key ): ?string {
		if ( '' === $role_key ) {
			return null;
		}

		$registry = self::read();
		$entry    = $registry[ $role_key ] ?? null;

		if ( ! is_array( $entry ) || ! isset( $entry['generation'] ) || ! is_string( $entry['generation'] ) ) {
			return null;
		}

		return 1 === preg_match( self::GENERATION_PATTERN, $entry['generation'] ) ? $entry['generation'] : null;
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
	public static function unregister( string $role_key ): bool {
		$registry = self::read();

		if ( ! array_key_exists( $role_key, $registry ) ) {
			return true;
		}

		$released        = is_array( $registry['__released'] ?? null ) ? $registry['__released'] : array();
		$entry           = is_array( $registry[ $role_key ] ) ? $registry[ $role_key ] : array();
		$released[ $role_key ] = array(
			'registered_at' => $entry['registered_at'] ?? null,
			'released_at'   => gmdate( 'Y-m-d H:i:s' ),
		);

		unset( $registry[ $role_key ] );
		$registry['__released'] = $released;

		// SRM-1115-020: propagate the release write result; a failed write
		// leaves the live lease intact and the caller/operator must know.
		if ( false === update_option( self::OPTION, $registry, false ) ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Ownership registry: FAILED to persist the release of role "%s" into option %s. The live lease was not released on disk.',
					$role_key,
					self::OPTION
				)
			);
			return false;
		}

		return true;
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
					'[synergy-role-manager] Ownership registry: malformed entry for role key "%s" — failing closed (treated as NOT owned). Inspect the %s option.',
					$role_key,
					self::OPTION
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * AUD-24: identity fingerprint of a role generation.
	 *
	 * WordPress roles carry no generation counter, so the closest honest
	 * evidence of "this is the same role ARM created" is the full content
	 * of the role: display name plus its complete capability map
	 * (granted AND denied keys, order-independent). Two different roles
	 * created under the same key by somebody else would have to reproduce
	 * all of that to collide, which is exactly the protection the owner
	 * asked for; it never claims cryptographic proof of authorship.
	 *
	 * @param string              $display_name Role display name.
	 * @param array<string,mixed> $capabilities Capability map.
	 * @return string 64-char hex.
	 */
	public static function role_fingerprint( string $display_name, array $capabilities ): string {
		$normalized = array();
		foreach ( $capabilities as $cap_key => $granted ) {
			$normalized[ (string) $cap_key ] = (bool) $granted;
		}
		ksort( $normalized, SORT_STRING );

		$parts = array();
		foreach ( $normalized as $cap_key => $granted ) {
			$parts[] = $cap_key . '=' . ( $granted ? '1' : '0' );
		}

		return hash( 'sha256', $display_name . "\0" . implode( "\n", $parts ) );
	}

	/**
	 * Fingerprint of the role as it exists RIGHT NOW, or null when the role
	 * is gone.
	 *
	 * @param string $role_key Role key.
	 * @return array{fingerprint:string,display_name:string}|null
	 */
	public static function current_role_fingerprint( string $role_key ): ?array {
		$role = function_exists( 'get_role' ) ? get_role( $role_key ) : null;
		if ( ! $role ) {
			return null;
		}

		global $wp_roles;
		$display_name = isset( $wp_roles->role_names[ $role_key ] )
			? (string) $wp_roles->role_names[ $role_key ]
			: (string) ( $role->name ?? $role_key );

		$capabilities = isset( $role->capabilities ) && is_array( $role->capabilities )
			? $role->capabilities
			: array();

		return array(
			'fingerprint'  => self::role_fingerprint( $display_name, $capabilities ),
			'display_name' => $display_name,
		);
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
					'[synergy-role-manager] Ownership registry: malformed released entry for role key "%s" — failing closed. Inspect the %s option.',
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
					'[synergy-role-manager] Ownership registry: corrupted option (%s, non-array) — treating as EMPTY and failing closed. The corrupted value is preserved; inspect and repair manually.',
					self::OPTION
				)
			);
			return array();
		}

		return $stored;
	}
}
