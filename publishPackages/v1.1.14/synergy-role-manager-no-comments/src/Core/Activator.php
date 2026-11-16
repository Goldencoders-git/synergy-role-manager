<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\CoreBaselineReference;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Activator {

	const BASELINE_CAPTURED_OPTION = 'arm_baseline_captured';

	public static function activate(): void {

		$schema_ok = Database::create_tables();
		if ( $schema_ok ) {
			update_option( Database::DB_VERSION_OPTION, Database::DB_VERSION );
		}

		if ( $schema_ok && ! get_option( self::BASELINE_CAPTURED_OPTION ) ) {
			$expected = count( CoreBaselineReference::baseline_plan() );
			$captured = CoreBaselineReference::capture_initial_baseline();

			// writes only the missing rows, so `$captured === $expected`

			if ( CoreBaselineReference::is_baseline_complete() ) {
				update_option( self::BASELINE_CAPTURED_OPTION, gmdate( 'Y-m-d H:i:s' ) );
			} else {
				error_log(
					sprintf(
						'[synergy-role-manager] Baseline capture was PARTIAL on activation: %d of %d rows landed this pass and arm_baseline_captured was NOT set. Re-activating the plugin completes the missing rows.',
						(int) $captured,
						(int) $expected
					)
				);
			}
		}

		//    Guarded on $schema_ok as well: reconcile_all() itself refuses to

		AttributionResolver::reconcile_all();

		if ( false === get_option( 'arm_settings' ) ) {
			add_option(
				'arm_settings',
				array(
					'backtrace_log_retention_days' => 30,
					'snapshot_retention_days'      => 90,
					'enable_backtrace_tracking'    => true,
				)
			);
		}

		flush_rewrite_rules();
	}
}
