<?php
/**
 * Runs when the plugin is deactivated. We intentionally do NOT drop any
 * tables here (data preservation) - only flush rewrite rules and clear
 * transient scheduling. Table/data removal, if ever desired, belongs in
 * an uninstall.php with an explicit user opt-in, not here.
 *
 * @package AdvancedRoleManager\Core
 */

namespace AdvancedRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Deactivator {

	public static function deactivate(): void {
		// Clear any scheduled cleanup cron events owned by this plugin.
		$timestamp = wp_next_scheduled( 'arm_daily_cleanup' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'arm_daily_cleanup' );
		}

		// Phase 3 (AF-03): the one-shot post-upgrade reconciliation event is
		// plugin-owned scheduling too; leaving it pending after deactivation
		// would fire the reconcile hook with the plugin inactive.
		$pending = wp_next_scheduled( 'arm_post_upgrade_reconcile' );
		if ( $pending ) {
			wp_unschedule_event( $pending, 'arm_post_upgrade_reconcile' );
		}

		flush_rewrite_rules();
	}
}
