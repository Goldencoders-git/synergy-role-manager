<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cleanup {

	public static function run(): void {
		global $wpdb;

		try {
			$settings = get_option( 'arm_settings', array() );

			$backtrace_days = isset( $settings['backtrace_log_retention_days'] )
				? (int) $settings['backtrace_log_retention_days']
				: 30;

			$snapshot_days = isset( $settings['snapshot_retention_days'] )
				? (int) $settings['snapshot_retention_days']
				: 90;

			if ( $backtrace_days > 0 ) {
				$table = Database::table( 'backtrace_log' );
				$deleted = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE created_at < %s",
						gmdate( 'Y-m-d H:i:s', strtotime( "-{$backtrace_days} days" ) )
					)
				);

				if ( false === $deleted ) {
					error_log(
						sprintf(
							'[synergy-role-manager] Cleanup: backtrace_log retention DELETE FAILED (retention %d days, wpdb: %s). Nothing was deleted from that table in this run.',
							$backtrace_days,
							isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? $wpdb->last_error : '(no wpdb error string)'
						)
					);
				}
			}

			if ( $snapshot_days > 0 ) {
				$table = Database::table( 'snapshots' );
				$deleted = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE created_at < %s",
						gmdate( 'Y-m-d H:i:s', strtotime( "-{$snapshot_days} days" ) )
					)
				);

				if ( false === $deleted ) {
					error_log(
						sprintf(
							'[synergy-role-manager] Cleanup: snapshots retention DELETE FAILED (retention %d days, wpdb: %s). Nothing was deleted from that table in this run.',
							$snapshot_days,
							isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? $wpdb->last_error : '(no wpdb error string)'
						)
					);
				}
			}
		} catch ( \Throwable $e ) {

			error_log(
				sprintf(
					'[synergy-role-manager] Scheduled cleanup FAILED: %s: %s — nothing was deleted in this run; the next daily run retries naturally.',
					get_class( $e ),
					(string) $e->getMessage()
				)
			);
		}
	}
}
