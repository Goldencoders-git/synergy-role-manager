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
 * @package SynergyRoleManager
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
	$table_prefix . 'role_lifecycles',
	$table_prefix . 'role_lifecycle_events',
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
// AUD-20 (corrected): the ownership/adoption ledger is deliberately
// PRESERVED. Roles and capabilities survive an uninstall (WordPress keeps
// them), so the ledger that distinguishes "created by this plugin" from
// "adopted" and "externally managed" is the only record of that
// distinction. Deleting it would silently destroy evidence that cannot be
// reconstructed and would leave the surviving roles unattributable on a
// later reinstall. The ledger carries no site-breaking state: a fresh
// installation that never created a role still owns nothing.
//
// (The previous policy deleted `arm_owned_roles` here; that contradicted
// the owner requirement to preserve ownership/adoption evidence.)

// AF-08 diagnostic state: transient, per-request repair state — safe to
// remove.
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
		// AUD-20: ownership/adoption evidence is preserved on every network
		// site as well (see the single-site note above) — only transient
		// diagnostic state is removed.
		delete_option( 'arm_schema_error' );

	// Role Lifecycle preferences (assignments themselves live in the dropped
	// tables above; user roles are handled by the expiration sweep).
	delete_option( 'arm_lifecycle_expiration_behavior' );
	delete_option( 'arm_lifecycle_expiring_days' );

		restore_current_blog();
	}
}
