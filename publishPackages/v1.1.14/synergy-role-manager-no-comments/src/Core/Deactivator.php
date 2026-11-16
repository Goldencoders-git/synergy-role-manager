<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Deactivator {

	public static function deactivate(): void {

		$timestamp = wp_next_scheduled( 'arm_daily_cleanup' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'arm_daily_cleanup' );
		}

		$pending = wp_next_scheduled( 'arm_post_upgrade_reconcile' );
		if ( $pending ) {
			wp_unschedule_event( $pending, 'arm_post_upgrade_reconcile' );
		}

		flush_rewrite_rules();
	}
}
