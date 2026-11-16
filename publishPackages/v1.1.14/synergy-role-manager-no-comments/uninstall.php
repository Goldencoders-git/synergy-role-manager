<?php
/**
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
);

foreach ( $tables as $table ) {

	$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

delete_option( 'arm_db_version' );
delete_option( 'arm_settings' );
delete_option( 'arm_baseline_captured' );

delete_option( 'arm_schema_error' );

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

		delete_option( 'arm_schema_error' );

		restore_current_blog();
	}
}
