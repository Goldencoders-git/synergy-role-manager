<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InputValidator {

	const TRUE_STRINGS = array( '1', 'true' );

	const FALSE_STRINGS = array( '0', 'false' );

	const MAX_RETENTION_DAYS = 3650;

	const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_.\-]{1,191}$/';

	/**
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
 * @param mixed $value Raw input.
 * @return bool
 */
	public static function is_identifier( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::IDENTIFIER_PATTERN, $value );
	}
}
