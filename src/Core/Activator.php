<?php
/**
 * Runs once when the plugin is activated:
 *  - Creates all custom database tables.
 *  - Captures the Layer 3 "core baseline" snapshot of roles/capabilities
 *    AT THE MOMENT OF FIRST ACTIVATION (per the chosen design: this is our
 *    best-effort reference point for "what existed before this plugin
 *    started tracking", with the known caveat that if other plugins were
 *    already active at this point, their caps will be considered part of
 *    the baseline until manually corrected by the admin).
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\CoreBaselineReference;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Activator {

	/**
	 * Option flag so we only ever capture the baseline ONCE, even across
	 * multiple deactivate/reactivate cycles (re-activating should NOT wipe
	 * out a baseline that was already established and possibly manually
	 * corrected by the admin).
	 */
	const BASELINE_CAPTURED_OPTION = 'arm_baseline_captured';

	public static function activate(): void {
		// 1. Schema first - everything else depends on tables existing.
		// create_tables() now verifies its own work post-execution and returns
		// whether required storage is genuinely ready; arm_db_version is only
		// advanced after verification has passed (never on a silent failure).
		$schema_ok = Database::create_tables();
		if ( $schema_ok ) {
			update_option( Database::DB_VERSION_OPTION, Database::DB_VERSION );
		}

		// 2. Capture the one-time core baseline (Layer 3), only if it has
		//    never been captured before. (Skipped if the schema failed to
		//    verify: inserting into a table that does not exist would only
		//    produce silent write failures - and the stored "captured" flag
		//    must not be set for data that never landed.)
		//
		//    DATA-007: the captured flag is now written ONLY when the
		//    baseline is provably COMPLETE (every planned identity landed).
		//    Previously the flag claimed capture even when only a prefix of
		//    the inserts succeeded — treating partial state as complete, and
		//    permanently hiding the gap (no later activation retries while
		//    the flag stands). An incomplete capture leaves the flag unset:
		//    the next activation re-attempts (idempotent — identities
		//    already present are skipped) and the gap is logged here.
		if ( $schema_ok && ! get_option( self::BASELINE_CAPTURED_OPTION ) ) {
			$expected = count( CoreBaselineReference::baseline_plan() );
			$captured = CoreBaselineReference::capture_initial_baseline();

			// DATA-007: completeness is judged by the READ side
			// (is_baseline_complete()), not by this pass's write count.
			// A recovery activation after a partial capture legitimately
			// writes only the missing rows, so `$captured === $expected`
			// can be false on a run that leaves the baseline provably
			// complete — counting that as failure would permanently keep
			// the flag unset for recovered installs.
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

		// 3. Seed the resolved source-attribution table (Role Origins page).
		//    Guarded on $schema_ok as well: reconcile_all() itself refuses to
		//    write into storage that does not exist.
		//    Manual testing showed the Role Origins page stayed empty until the
		//    daily cron or a manual "reconcile" ran, because only reconcile_all()
		//    copies the captured baseline into the final attribution table. Run
		// it right after the baseline snapshot so a fresh install shows
		// real origins immediately. It is idempotent (bulk-loads what exists,
		// inserts only missing rows, respects confidence ranking and never
		// clobbers manual overrides), so re-running on reactivate is safe.
		// SRM-1115-024: only reconcile when the schema check proved storage is
		// ready; a failed/partial schema must not enter reconciliation.
		if ( $schema_ok ) {
			AttributionResolver::reconcile_all();
		}

		// 4. Set default plugin options.
		if ( false === get_option( 'arm_settings' ) ) {
			add_option(
				'arm_settings',
				array(
					'backtrace_log_retention_days' => 30,
					'snapshot_retention_days'      => 90,
					'enable_backtrace_tracking'    => true,
				)
			);
		}		// 5. Flush rewrite rules in case we ever register custom REST namespaces
		// that depend on it (safe to call, cheap operation).
		flush_rewrite_rules();
	}
}
