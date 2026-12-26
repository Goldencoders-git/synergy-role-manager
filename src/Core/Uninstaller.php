<?php
/**
 * Plugin uninstall cleanup (SRM-1115-023).
 *
 * Centralizes per-site table/option removal so the single-site and multisite
 * paths cannot drift again. The ownership/adoption ledger (arm_owned_roles) is
 * deliberately PRESERVED: roles and capabilities survive uninstall, and that
 * ledger is the only record distinguishing plugin-created roles from adopted
 * or externally managed ones. It must never be deleted or rewritten here.
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Uninstaller {

	/**
	 * Plugin-owned option keys removed on every site.
	 *
	 * NEVER add 'arm_owned_roles' to this list (ownership evidence is
	 * intentionally preserved across uninstall/reinstall).
	 *
	 * @var string[]
	 */
	const OPTIONS = array(
		'arm_db_version',
		'arm_settings',
		'arm_baseline_captured',
		'arm_schema_error',
		'arm_lifecycle_expiration_behavior',
		'arm_lifecycle_expiring_days',
	);

	/**
	 * Plugin-owned table suffixes (prefix + 'arm_' + suffix).
	 *
	 * @var string[]
	 */
	const TABLES = array(
		'core_baseline',
		'snapshots',
		'source_attribution',
		'backtrace_log',
		'audit_log',
		'rules',
		'role_lifecycles',
		'role_lifecycle_events',
	);

	/**
	 * Sites fetched per batch while walking a multisite network.
	 */
	const SITES_PER_BATCH = 100;

	/**
	 * Remove plugin tables and configuration/diagnostic options for the
	 * current site. Never mutates roles/capabilities and never touches the
	 * ownership/adoption ledger.
	 */
	public static function cleanup_site(): void {
		global $wpdb;

		$table_prefix = ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_' ) . 'arm_';

		foreach ( self::TABLES as $suffix ) {
			$table = $table_prefix . $suffix;
			// Table names are built from the trusted site prefix and a
			// hardcoded suffix list — never from user input.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Entry point used by uninstall.php.
	 *
	 * On multisite, walks every site in bounded batches (the WordPress
	 * default get_sites() limit is 100, so an unbounded call would silently
	 * skip sites beyond the first page). On single-site, cleans the current
	 * site only.
	 */
	public static function uninstall(): void {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$offset  = 0;
			$cleaned = 0;

			do {
				$site_ids = function_exists( 'get_sites' )
					? get_sites(
						array(
							'fields' => 'ids',
							'number' => self::SITES_PER_BATCH,
							'offset' => $offset,
						)
					)
					: array();

				$site_ids = is_array( $site_ids ) ? $site_ids : array();

				foreach ( $site_ids as $site_id ) {
					if ( function_exists( 'switch_to_blog' ) ) {
						switch_to_blog( (int) $site_id );
					}

					self::cleanup_site();
					++$cleaned;

					if ( function_exists( 'restore_current_blog' ) ) {
						restore_current_blog();
					}
				}

				$offset += self::SITES_PER_BATCH;
			} while ( count( $site_ids ) === self::SITES_PER_BATCH );

			// Defensive fallback: if enumeration returned nothing (broken
			// site query) still clean the current site rather than silently
			// leaving everything behind.
			if ( 0 === $cleaned ) {
				self::cleanup_site();
			}

			return;
		}

		self::cleanup_site();
	}
}
