<?php
/**
 * Periodic cleanup of fast-growing tables (backtrace_log, snapshots) based
 * on retention settings. The audit_log table is intentionally NEVER
 * auto-pruned here, since it underpins rollback and accountability.
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cleanup {

	/**
	 * Scheduled callback for arm_daily_cleanup (Plugin::init) — the guard
	 * below IS the scheduled-callback boundary: run() has no synchronous
	 * callers, so a thrown exception must not escape the cron request as
	 * an uncontrolled fatal. Deletion results are never fabricated: after
	 * a failure nothing claims the retention run succeeded, the failure is
	 * logged, and the next daily run retries naturally (retain-on-fail is
	 * the safe direction — nothing is deleted MORE than intended).
	 */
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
						"DELETE FROM {$table} WHERE created_at < %s", // table name is from trusted internal source, not user input
						gmdate( 'Y-m-d H:i:s', strtotime( "-{$backtrace_days} days" ) )
					)
				);

				// AUD-12: the DELETE result is CHECKED. false is a real storage
				// failure (never "0 rows deleted"); 0 is a legitimate no-op.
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
			// WP-2: containment only — no user data or credentials in the
			// diagnostic (class + message of the failure).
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
