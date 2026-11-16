<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IpHelper {

	private static $malformed_proxies_reported = false;

	/**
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

			return $remote;
		}

		$xff = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		if ( '' === $xff ) {
			return $remote;
		}

		$hops = array_map( 'trim', explode( ',', $xff ) );
		$hops = array_reverse( $hops );

		$client = $remote;
		foreach ( $hops as $hop ) {
			$ip = self::normalize_ip( $hop );
			if ( '' === $ip ) {

				return '';
			}
			if ( self::ip_in_list( $ip, $proxies ) ) {

				$client = $ip;
				continue;
			}

			return $ip;
		}

		return $client;
	}

	/**
 * @return string[]
 */
	public static function get_trusted_proxies(): array {
		$raw = defined( 'ARM_TRUSTED_PROXIES' ) && ARM_TRUSTED_PROXIES ? (string) ARM_TRUSTED_PROXIES : '';

		/**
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
					'[synergy-role-manager] IpHelper: malformed trusted-proxy configuration entries were dropped (never trusted): %s',
					implode( ', ', $malformed )
				)
			);
		}

		return $normalized;
	}

	public static function normalize_ip( string $ip ): string {
		$ip = trim( $ip );
		if ( '' === $ip ) {
			return '';
		}

		if ( false !== strpos( $ip, '/' ) ) {
			return '';
		}
		$validated = filter_var( $ip, FILTER_VALIDATE_IP );
		return false === $validated ? '' : $validated;
	}

	public static function normalize_proxy_entry( string $entry ): string {
		$entry = trim( $entry );
		if ( '' === $entry ) {
			return '';
		}

		if ( false === strpos( $entry, '/' ) ) {
			return self::normalize_ip( $entry );
		}

		if ( substr_count( $entry, '/' ) !== 1 ) {
			return '';
		}

		list( $subnet, $bits ) = explode( '/', $entry, 2 );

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

	public static function reset_request_state(): void {
		self::$malformed_proxies_reported = false;
	}

	public static function ip_in_list( string $ip, array $list ): bool {
		foreach ( $list as $entry ) {
			if ( self::ip_matches( $ip, (string) $entry ) ) {
				return true;
			}
		}
		return false;
	}

	public static function ip_matches( string $ip, string $pattern ): bool {
		$pattern = trim( $pattern );
		if ( '' === $pattern ) {
			return false;
		}

		if ( false === strpos( $pattern, '/' ) ) {
			$norm = self::normalize_ip( $pattern );
			return '' !== $norm && $norm === $ip;
		}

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
