<?php
/**
 * Fires only when the plugin is deleted (not deactivated) via the WordPress
 * admin "Delete" action. Removes all custom tables and options created by
 * this plugin, since at this point the site owner has explicitly chosen to
 * remove it entirely.
 *
 * WordPress requires this exact filename/location to be picked up
 * automatically - no need to register any hook for it.
 *
 * @package AdvancedRoleManager
 */

// Exit if accessed directly, or if this isn't a genuine uninstall request.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$table_prefix = $wpdb->prefix . 'arm_';

$tables = array(
	$table_prefix . 'core_baseline',
	$table_prefix . 'snapshots',
	$table_prefix . 'source_attribution',
	$table_prefix . 'backtrace_log',
	$table_prefix . 'audit_log',
	$table_prefix . 'rules',
);

foreach ( $tables as $table ) {
	// Table names are built from a trusted, hardcoded prefix - never from
	// user input - so direct interpolation here is safe.
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

// Remove plugin options.
delete_option( 'arm_db_version' );
delete_option( 'arm_settings' );
delete_option( 'arm_baseline_captured' );
// Phase 3.2 (P3.1-02): ownership evidence is plugin-owned trust state and
// must not survive uninstall. A stale registry would make roles the NEXT
// installation never created look owned-in-this-lifecycle. The roles and
// capabilities themselves are intentionally left untouched — this only
// removes ARM's trust ledger about them.
delete_option( 'arm_owned_roles' );
// AF-08 diagnostic state: equally plugin-owned, equally must not leak.
delete_option( 'arm_schema_error' );

// Clean up for multisite installs where the plugin may have been network-activated.
if ( is_multisite() ) {
	$site_ids = get_sites( array( 'fields' => 'ids' ) );
	foreach ( $site_ids as $site_id ) {
		switch_to_blog( $site_id );

		global $wpdb;
		$site_prefix = $wpdb->prefix . 'arm_';
		foreach ( $tables as $table ) {
			$site_table = str_replace( $table_prefix, $site_prefix, $table );
			$wpdb->query( "DROP TABLE IF EXISTS {$site_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		delete_option( 'arm_db_version' );
		delete_option( 'arm_settings' );
		delete_option( 'arm_baseline_captured' );
		// Phase 3.2 (P3.1-02): same ownership-evidence + diagnostic cleanup
		// on every network site (same options are per-site in wp_options).
		delete_option( 'arm_owned_roles' );
		delete_option( 'arm_schema_error' );

		restore_current_blog();
	}
}
