<?php
/**
 * Centralized, strict input validation for REST boundaries (AUD-02/03/04/08).
 *
 * PHP truthiness is never used to interpret a boolean, and arbitrary strings
 * are never coerced into numbers. Invalid values are REJECTED (null return)
 * so callers can answer 400 instead of silently granting/revoking or
 * persisting a coerced value.
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InputValidator {

	/** Accepted string representations of TRUE (case-insensitive). */
	const TRUE_STRINGS = array( '1', 'true' );

	/** Accepted string representations of FALSE (case-insensitive). */
	const FALSE_STRINGS = array( '0', 'false' );

	/** Retained settings upper bound (days). */
	const MAX_RETENTION_DAYS = 3650;

	/**
	 * Canonical identifier charset for role/capability keys (AUD-23):
	 * letters, digits, underscore, dash, dot; 1-191 chars. This single
	 * definition replaced three private copies of the same regex, so the
	 * accepted contract cannot drift between the REST controllers, the rule
	 * repository and the capability-map validator.
	 */
	const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_.\-]{1,191}$/';

	/**
	 * Strict boolean. Returns null for anything outside the documented
	 * contract: real booleans, int 0/1, and the strings "0"/"1"/"true"/"false".
	 * Notably "false" is FALSE and "" is INVALID (never false-by-accident).
	 *
	 * @param mixed $value Raw input.
	 * @return bool|null
	 */
	public static function boolean( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 1 === $value ? true : ( 0 === $value ? false : null );
		}
		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			if ( in_array( $normalized, self::TRUE_STRINGS, true ) ) {
				return true;
			}
			if ( in_array( $normalized, self::FALSE_STRINGS, true ) ) {
				return false;
			}
		}
		return null;
	}

	/**
	 * Strict bounded integer: ints, or digit-only strings (optional sign).
	 * Floats, booleans, empty strings and text like "abc" are rejected.
	 *
	 * @param mixed $value Raw input.
	 * @param int   $min   Inclusive minimum.
	 * @param int   $max   Inclusive maximum.
	 * @return int|null
	 */
	public static function bounded_int( $value, int $min, int $max ): ?int {
		if ( is_int( $value ) ) {
			$int = $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^-?\d{1,9}$/', trim( $value ) ) ) {
			$int = (int) trim( $value );
		} else {
			return null;
		}

		return ( $int >= $min && $int <= $max ) ? $int : null;
	}

	/**
	 * Validates a capability map ({ cap_key: bool, ... }).
	 *
	 * @param mixed $capabilities Raw capability payload.
	 * @return array{valid:bool, capabilities:array<string,bool>, error:string}
	 */
	public static function capability_map( $capabilities ): array {
		$result = array( 'valid' => true, 'capabilities' => array(), 'error' => '' );

		if ( null === $capabilities ) {
			return $result;
		}
		if ( ! is_array( $capabilities ) ) {
			$result['valid'] = false;
			$result['error'] = __( 'ساختار قابلیت‌ها باید یک شیء کلید/مقدار باشد.', 'synergy-role-manager' );
			return $result;
		}

		foreach ( $capabilities as $cap_key => $granted ) {
			if ( ! self::is_identifier( $cap_key ) ) {
				$result['valid'] = false;
				$result['error'] = __( 'کلید قابلیت نامعتبر است.', 'synergy-role-manager' );
				return $result;
			}

			$bool = self::boolean( $granted );
			if ( null === $bool ) {
				$result['valid'] = false;
				$result['error'] = sprintf(
					/* translators: %s: capability key */
					__( 'مقدار قابلیت «%s» باید بولین معتبر باشد.', 'synergy-role-manager' ),
					$cap_key
				);
				return $result;
			}

			$result['capabilities'][ $cap_key ] = $bool;
		}

		return $result;
	}

	/**
	 * Whether a value is a valid role/capability identifier.
	 *
	 * @param mixed $value Raw input.
	 * @return bool
	 */
	public static function is_identifier( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::IDENTIFIER_PATTERN, $value );
	}
}
