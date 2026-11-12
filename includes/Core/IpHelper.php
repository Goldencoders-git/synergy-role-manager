<?php
/**
 * Centralized client IP resolution.
 *
 * SECURITY MODEL:
 * By default ONLY the connection-level REMOTE_ADDR is trusted. Spoofable
 * forwarding headers (X-Forwarded-For, Client-IP, ...) are ignored unless the
 * immediate peer (REMOTE_ADDR) is an explicitly trusted reverse proxy,
 * configured via the ARM_TRUSTED_PROXIES constant (comma-separated IPs or
 * CIDR ranges) or the `arm_trusted_proxies` filter.
 *
 * When the peer IS a trusted proxy, X-Forwarded-For is walked from RIGHT to
 * LEFT (nearest to the server first): every hop from the right is consumed
 * while it is itself a trusted proxy, and the first NON-trusted address is
 * returned. This prevents clients from spoofing the decision by injecting
 * fake leftmost entries, and correctly handles multi-hop proxy chains.
 *
 * Used by IP-based rule conditions AND audit logging so that every component
 * resolves the client identically.
 *
 * @package AdvancedRoleManager\Core
 */

namespace AdvancedRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IpHelper {

	/**
	 * DATA-002: "malformed trusted-proxy config" is reported once per
	 * request lifetime, not once per IP resolution (get_client_ip() runs
	 * several times per request; log-once keeps diagnostics readable
	 * without flooding the PHP error log).
	 */
	private static $malformed_proxies_reported = false;

	/**
	 * Resolves the trustworthy client IP for the current request.
	 *
	 * @return string Validated IP address, or '' when unknown.
	 */
	public static function get_client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$remote = self::normalize_ip( $remote );

		if ( '' === $remote ) {
			return '';
		}

		$proxies = self::get_trusted_proxies();

		if ( empty( $proxies ) || ! self::ip_in_list( $remote, $proxies ) ) {
			// Peer is not a trusted proxy: ignore all forwarding headers.
			return $remote;
		}

		// Peer is a trusted proxy: walk X-Forwarded-For from right to left.
		$xff = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		if ( '' === $xff ) {
			return $remote;
		}

		$hops = array_map( 'trim', explode( ',', $xff ) );
		$hops = array_reverse( $hops ); // nearest-to-server first.

		$client = $remote;
		foreach ( $hops as $hop ) {
			$ip = self::normalize_ip( $hop );
			if ( '' === $ip ) {
				// Malformed hop: the chain beyond it is untrustworthy, and
				// trusting even the hops we already walked would mean trusting
				// data we cannot verify. Fail closed - no decision may be made
				// on a spoofed/malformed header.
				return '';
			}
			if ( self::ip_in_list( $ip, $proxies ) ) {
				// Another trusted proxy hop; keep walking.
				$client = $ip;
				continue;
			}
			// First non-trusted address in the chain = the client (as seen
			// by the trusted proxy nearest to it). This is as far as trust
			// extends; anything further left was client-supplied.
			return $ip;
		}

		// Chain was entirely trusted proxies; fall back to the last trusted hop.
		return $client;
	}

	/**
	 * Trusted proxies: ARM_TRUSTED_PROXIES constant (comma-separated IPs or
	 * CIDR ranges), overridable via the `arm_trusted_proxies` filter.
	 *
	 * DATA-002: entries are normalized through normalize_proxy_entry(), which
	 * accepts BOTH plain IPs and CIDR ranges (ip/bits) — the previous
	 * implementation ran every entry through normalize_ip(), which rejects
	 * anything containing "/". A configured range such as 10.0.0.0/8 was
	 * therefore silently dropped from the trusted list, while ip_matches()
	 * fully supports CIDR: the documented capability did not work. Mixed
	 * entries kept only their plain-IP part, which could even change trust
	 * decisions depending on which line a range appeared on.
	 *
	 * Malformed entries are dropped (fail closed: an entry we cannot parse is
	 * never trusted) and reported exactly once per request lifetime so a
	 * config typo is diagnosable instead of silently reducing trust.
	 *
	 * @return string[]
	 */
	public static function get_trusted_proxies(): array {
		$raw = defined( 'ARM_TRUSTED_PROXIES' ) && ARM_TRUSTED_PROXIES ? (string) ARM_TRUSTED_PROXIES : '';

		/**
		 * Filters the list of trusted reverse-proxy IPs/CIDRs.
		 *
		 * @param string[] $proxies Empty by default (no forwarding header is trusted).
		 */
		$proxies = (array) apply_filters( 'arm_trusted_proxies', array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );

		$normalized = array();
		$malformed  = array();
		foreach ( $proxies as $entry ) {
			$entry = is_scalar( $entry ) ? (string) $entry : '';
			if ( '' === $entry ) {
				continue;
			}
			$canonical = self::normalize_proxy_entry( $entry );
			if ( '' === $canonical ) {
				$malformed[] = $entry;
				continue;
			}
			if ( ! in_array( $canonical, $normalized, true ) ) {
				$normalized[] = $canonical;
			}
		}

		if ( ! empty( $malformed ) && ! self::$malformed_proxies_reported ) {
			self::$malformed_proxies_reported = true;
			error_log(
				sprintf(
					'[advanced-role-manager] IpHelper: malformed trusted-proxy configuration entries were dropped (never trusted): %s',
					implode( ', ', $malformed )
				)
			);
		}

		return $normalized;
	}

	/**
	 * Validates and canonicalizes a single IP string (v4 or v6). Returns ''
	 * when the value is not a valid IP.
	 */
	public static function normalize_ip( string $ip ): string {
		$ip = trim( $ip );
		if ( '' === $ip ) {
			return '';
		}
		// Reject bracketed IPv6 and port suffixes outright.
		if ( false !== strpos( $ip, '/' ) ) {
			return '';
		}
		$validated = filter_var( $ip, FILTER_VALIDATE_IP );
		return false === $validated ? '' : $validated;
	}

	/**
	 * Validates and canonicalizes a single TRUSTED-PROXY configuration
	 * entry: a plain IP (validated through normalize_ip()) or a CIDR range
	 * ("subnet/bits"). Returns the canonical form, or '' when the entry is
	 * malformed (dropped from the trusted list — an unparsable entry is
	 * never treated as trusted).
	 *
	 * Strict rules (DATA-002 regression contract):
	 *  - exactly one "/" separator when a prefix is given;
	 *  - the prefix length must be digits only (no sign, whitespace or
	 *    empty) and within range: 0-32 for IPv4 subnets, 0-128 for IPv6;
	 *  - the subnet must be a valid IP of the SAME family the prefix range
	 *    applies to; the canonical form keeps the normalized subnet text.
	 */
	public static function normalize_proxy_entry( string $entry ): string {
		$entry = trim( $entry );
		if ( '' === $entry ) {
			return '';
		}

		if ( false === strpos( $entry, '/' ) ) {
			return self::normalize_ip( $entry );
		}

		// More than one separator (e.g. "10.0.0.0/8/24") is malformed — no
		// implicit re-splitting: explode() limits can hide config typos.
		if ( substr_count( $entry, '/' ) !== 1 ) {
			return '';
		}

		list( $subnet, $bits ) = explode( '/', $entry, 2 );

		// The prefix must be pure digits: "+8", " 8", "-1", "" and "0x8" are
		// all rejected before any cast can silently reinterpret them.
		if ( '' === $bits || ! preg_match( '/^\d+$/', $bits ) ) {
			return '';
		}
		$bits = (int) $bits;

		$subnet_norm = self::normalize_ip( $subnet );
		if ( '' === $subnet_norm ) {
			return '';
		}

		$is_v4_subnet = false !== strpos( $subnet_norm, '.' );
		if ( $is_v4_subnet && $bits > 32 ) {
			return '';
		}
		if ( ! $is_v4_subnet && $bits > 128 ) {
			return '';
		}

		return $subnet_norm . '/' . $bits;
	}

	/**
	 * Test support: resets the log-once guards this class uses so hermetic
	 * tests observe identical behavior in a fresh request simulation.
	 */
	public static function reset_request_state(): void {
		self::$malformed_proxies_reported = false;
	}

	/**
	 * Checks whether $ip matches any entry in $list (plain IPs or CIDR for
	 * IPv4; exact match only for IPv6).
	 */
	public static function ip_in_list( string $ip, array $list ): bool {
		foreach ( $list as $entry ) {
			if ( self::ip_matches( $ip, (string) $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Single-entry match: exact IP or IPv4 CIDR range.
	 */
	public static function ip_matches( string $ip, string $pattern ): bool {
		$pattern = trim( $pattern );
		if ( '' === $pattern ) {
			return false;
		}

		if ( false === strpos( $pattern, '/' ) ) {
			$norm = self::normalize_ip( $pattern );
			return '' !== $norm && $norm === $ip;
		}

		// CIDR: IPv4 only (IPv6 CIDR handled natively where supported).
		list( $subnet, $bits ) = explode( '/', $pattern, 2 );
		$bits = (int) $bits;

		$subnet_norm = self::normalize_ip( $subnet );
		if ( '' === $subnet_norm ) {
			return false;
		}

		$is_v4 = false !== strpos( $ip, '.' ) && false !== strpos( $subnet_norm, '.' );
		if ( $is_v4 ) {
			if ( $bits < 0 || $bits > 32 ) {
				return false;
			}
			$ip_long     = ip2long( $ip );
			$subnet_long = ip2long( $subnet_norm );
			if ( false === $ip_long || false === $subnet_long ) {
				return false;
			}
			$mask = -1 << ( 32 - $bits );
			return ( $ip_long & $mask ) === ( $subnet_long & $mask );
		}

		// IPv6: compare network prefixes natively where the platform allows it.
		if ( $bits < 0 || $bits > 128 || false !== strpos( $ip, '.' ) ) {
			return false;
		}
		$ip_bin     = @inet_pton( $ip );
		$subnet_bin = @inet_pton( $subnet_norm );
		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}
		$max_bits = strlen( $ip_bin ) * 8;
		if ( $bits >= $max_bits ) {
			return $ip_bin === $subnet_bin;
		}
		$full_bytes    = intdiv( $bits, 8 );
		$remaining_bit = $bits % 8;

		if ( 0 !== $full_bytes && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
			return false;
		}
		if ( 0 === $remaining_bit ) {
			return true;
		}
		$mask_byte = 0xFF << ( 8 - $remaining_bit ) & 0xFF;
		return ( ord( $ip_bin[ $full_bytes ] ) & $mask_byte ) === ( ord( $subnet_bin[ $full_bytes ] ) & $mask_byte );
	}
}
