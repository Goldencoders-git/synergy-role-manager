<?php
/**
 * Canonical, unambiguous composite identity encoding (AUD-09 / AUD-19).
 *
 * The previous identity construction was delimiter-based:
 *
 *     md5( $item_type . '|' . $item_key . '|' . $role_key )
 *
 * which is AMBIGUOUS: ("a|b", "c") and ("a", "b|c") produce the same byte
 * string, so two genuinely different logical identities could share one
 * hash. That is not a hypothetical: item keys come from third-party
 * plugins/themes and 191-character identifiers are accepted, so a `|` in
 * a key is reachable data.
 *
 * This implementation replaces the delimiter with a LENGTH-PREFIXED
 * encoding. Every component is written as
 *
 *     S<byte-length>:<exact bytes>;
 *
 * and NULL is written as `N;` — never as an empty string. The length
 * prefix makes the encoding self-delimiting, so distinct component
 * combinations always produce distinct canonical byte strings, including
 * when values contain `:`, `;`, `|`, newlines, or any other byte.
 *
 * Contract preserved deliberately:
 *   - exact bytes: nothing is trimmed, case-folded or normalized;
 *   - NULL and '' remain DISTINCT identities;
 *   - identical logical identities always hash identically (deterministic).
 *
 * The hash itself is SHA-256 (64 lowercase hex characters), per the
 * owner-approved F-02A decision.
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Identity {

	/**
	 * Hash algorithm for every composite identity in the plugin.
	 */
	const HASH_ALGORITHM = 'sha256';

	/**
	 * Serialized length of a hex-encoded SHA-256 digest (CHAR(64)).
	 */
	const HASH_LENGTH = 64;

	/**
	 * The three logical identity components, in canonical order. This is
	 * the FULL identity of a baseline / attribution row; mutable fields
	 * (is_core, is_manually_overridden, overridden_source, overridden_at)
	 * are deliberately NOT part of it.
	 */
	const IDENTITY_FIELDS = array( 'item_type', 'item_key', 'role_key' );

	/**
	 * Encodes one component unambiguously. NULL is a distinct token.
	 *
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
	 * Canonical byte string for an ordered component list.
	 *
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
	 * SHA-256 hex digest of the canonical encoding of the given components.
	 *
	 * @param array<int, string|null> $parts Components in a FIXED order.
	 * @return string 64-char lowercase hex.
	 */
	public static function hash_parts( array $parts ): string {
		return hash( self::HASH_ALGORITHM, self::encode( $parts ) );
	}

	/**
	 * Full logical identity hash of an item row.
	 *
	 * @param string      $item_type 'role' | 'capability'.
	 * @param string      $item_key  Exact item key.
	 * @param string|null $role_key  Owning role for capability rows, null for roles.
	 * @return string 64-char lowercase hex.
	 */
	public static function item_hash( string $item_type, string $item_key, ?string $role_key ): string {
		return self::hash_parts( array( $item_type, $item_key, $role_key ) );
	}

	/**
	 * Whether a stored value looks like a digest produced by this encoder.
	 *
	 * Used by the migrations to distinguish "computed by the current
	 * canonical encoder" from a legacy md5 (32 hex) or empty value, WITHOUT
	 * trusting the width alone: a legacy 32-char hash simply fails the
	 * length check.
	 *
	 * @param mixed $value Stored hash column value.
	 * @return bool
	 */
	public static function is_canonical_hash( $value ): bool {
		return is_string( $value )
			&& self::HASH_LENGTH === strlen( $value )
			&& 1 === preg_match( '/^[0-9a-f]{64}$/', $value );
	}

	/**
	 * Canonical display identity of a row: the ordered logical components.
	 * This intentionally does NOT change the historical audit `object_key`
	 * format (F-02B keeps that format); it exists so comparisons can always
	 * be made on the three fields instead of a concatenated string.
	 *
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
