<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Identity {

	const HASH_ALGORITHM = 'sha256';

	const HASH_LENGTH = 64;

	const IDENTITY_FIELDS = array( 'item_type', 'item_key', 'role_key' );

	/**
 * @param string|null $value Exact value (no normalization applied).
 * @return string
 */
	public static function encode_part( ?string $value ): string {
		if ( null === $value ) {
			return 'N;';
		}

		return 'S' . strlen( $value ) . ':' . $value . ';';
	}

	/**
 * @param array<int, string|null> $parts Components in a FIXED order.
 * @return string
 */
	public static function encode( array $parts ): string {
		$encoded = '';
		foreach ( $parts as $part ) {
			$encoded .= self::encode_part( null === $part ? null : (string) $part );
		}
		return $encoded;
	}

	/**
 * @param array<int, string|null> $parts Components in a FIXED order.
 * @return string 64-char lowercase hex.
 */
	public static function hash_parts( array $parts ): string {
		return hash( self::HASH_ALGORITHM, self::encode( $parts ) );
	}

	/**
 * @param string      $item_type 'role' | 'capability'.
 * @param string      $item_key  Exact item key.
 * @param string|null $role_key  Owning role for capability rows, null for roles.
 * @return string 64-char lowercase hex.
 */
	public static function item_hash( string $item_type, string $item_key, ?string $role_key ): string {
		return self::hash_parts( array( $item_type, $item_key, $role_key ) );
	}

	/**
 * @param mixed $value Stored hash column value.
 * @return bool
 */
	public static function is_canonical_hash( $value ): bool {
		return is_string( $value )
			&& self::HASH_LENGTH === strlen( $value )
			&& 1 === preg_match( '/^[0-9a-f]{64}$/', $value );
	}

	/**
 * @param string      $item_type
 * @param string      $item_key
 * @param string|null $role_key
 * @return array{item_type:string,item_key:string,role_key:?string}
 */
	public static function fields( string $item_type, string $item_key, ?string $role_key ): array {
		return array(
			'item_type' => $item_type,
			'item_key'  => $item_key,
			'role_key'  => $role_key,
		);
	}
}
