<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OwnedRoleRegistry {

	const OPTION = 'arm_owned_roles';

	const GENERATION_FIELD = 'arm_generation';

	const GENERATION_PATTERN = '/^[0-9a-f]{32}$/';

	/**
 * @param string $role_key     The role key exactly as created (never
 * re-derived or normalized here).
 * @param string $display_name Optional display name captured as context.
 * @return void
 */
	public static function register( string $role_key, string $display_name = '' ): void {
		if ( '' === $role_key ) {
			return;
		}

		$registry = self::read();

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
 * @return string 32 lowercase hex characters.
 */
	public static function mint_generation(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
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
 * @param string $role_key
 * @return bool True only when the key is currently registered with
 * well-formed evidence. Anything else (missing key,
 * corrupted option, malformed entry) is false.
 */
	public static function owns( string $role_key ): bool {
		if ( '' === $role_key ) {
			return false;
		}

		$registry = self::read();

		if ( ! array_key_exists( $role_key, $registry )
			|| array_key_exists( '__released', $registry ) && is_array( $registry['__released'] ) && array_key_exists( $role_key, $registry['__released'] ) ) {
			return false;
		}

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
