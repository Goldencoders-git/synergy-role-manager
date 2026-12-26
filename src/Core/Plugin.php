<?php
/**
 * Main plugin orchestrator. Boots all subsystems once WordPress core and all
 * other plugins have loaded (`plugins_loaded`).
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

use SynergyRoleManager\Tracking\BacktraceTracker;
use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Rules\RuleEngine;
use SynergyRoleManager\Rest\RestServer;
use SynergyRoleManager\Admin\AdminMenu;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {

	/**
	 * @var Plugin|null
	 */
	private static $instance = null;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	private function __construct() {}

	private function init(): void {
		// Load translations.
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Make sure schema is current (handles version upgrades on update).
		Database::maybe_upgrade();

		// ----- Tracking subsystem (Layers 1, 2, 3 + resolver) -----
		BacktraceTracker::init();
		AttributionResolver::init();

		// ----- Rule engine (conditional access enforcement) -----
		RuleEngine::init();

		// ----- Content access enforcement (v1.1.6) -----
		// Front-end, REST and Media Library enforcement for the same rule
		// store. One evaluator (ContentAccessEvaluator) serves enforcement,
		// the Access Inspector and the Permission Simulator.
		\SynergyRoleManager\Access\ContentAccessService::init();

		// ----- Audit logging hooks for admin-made changes -----
		AuditLogger::init();

		// ----- REST API -----
		add_action( 'rest_api_init', array( RestServer::class, 'register_routes' ) );

		// ----- Admin UI (menu page + asset enqueue) -----
		if ( is_admin() ) {
			AdminMenu::init();
		}

		// ----- Role Lifecycle: scheduled expiration of time-limited roles -----
		// The sweep runs from WP-Cron, not from a visitor's request, so an
		// expiration does not depend on anyone opening the site at that moment.
		\SynergyRoleManager\Lifecycle\RoleLifecycleService::init();

		// ----- Scheduled cleanup of large/aging log tables -----
		add_action( 'arm_daily_cleanup', array( '\SynergyRoleManager\Core\Cleanup', 'run' ) );
		if ( ! wp_next_scheduled( 'arm_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'arm_daily_cleanup' );
		}

		// ----- AF-03 (Phase 3): reconcile AFTER plugin/theme updates -------
		// A plugin/theme update changes exactly the environment whose roles
		// and capabilities this plugin attributes; without this trigger the
		// stored attribution stayed stale until the daily cron (or somebody
		// visiting a specific admin page).
		//
		// Design: one-shot scheduled event, not inline execution — the
		// upgrader request must not pay for a full reconciliation, a
		// multi-update request fires the hook repeatedly (guard below keeps
		// exactly one pending event), and the eventual run lands in a cron
		// context where Database::maybe_upgrade() is allowed to guard schema
		// freshness first. No admin-page visit is required.
		add_action( 'upgrader_process_complete', array( '\SynergyRoleManager\Core\Plugin', 'after_upgrade' ), 10, 2 );
		add_action( 'arm_post_upgrade_reconcile', array( '\SynergyRoleManager\Core\Plugin', 'post_upgrade_reconcile' ) );
	}

	/**
	 * AF-03: schedules the one-shot post-upgrade reconciliation.
	 *
	 * Filters on the package TYPE only: plugin and theme updates schedule
	 * the reconciliation, while core/language updates do not (they cannot
	 * alter attributed role/capability state). The upgrader ACTION is
	 * deliberately not filtered — a fresh installation also schedules a
	 * reconcile pass, which is idempotent and self-healing by design, so
	 * "install" and "update" are both safe to handle through this hook.
	 *
	 * What is honoured is only what the hook actually tells us: which
	 * package TYPE changed — never which exact plugin or theme, and never
	 * an attribution guess.
	 *
	 * @param object $upgrader   WP_Upgrader instance (unused by design).
	 * @param array  $hook_extra Update context from the WordPress upgrader.
	 * @return void
	 */
	public static function after_upgrade( $upgrader, $hook_extra ): void {
		$type = is_array( $hook_extra ) ? ( $hook_extra['type'] ?? '' ) : '';
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return; // Core/language/core-theme updates do not change role state.
		}

		// Idempotent scheduling: several chained updates in one request (or
		// a quick successive pair of requests) keep exactly one pending
		// event, so no duplicate reconciliation runs are queued.
		if ( false === wp_next_scheduled( 'arm_post_upgrade_reconcile' ) ) {
			wp_schedule_single_event( time() + 10, 'arm_post_upgrade_reconcile' );
		}
	}

	/**
	 * AF-03: the scheduled reconciliation itself. Cron-context only, schema
	 * guarded, and errors surfaced in the PHP error log rather than
	 * silently corrupting attribution. Reconciliation is verification-driven
	 * and idempotent, so running after any update is always safe.
	 *
	 * WP-2 (P3.1-03): a thrown exception from the reconciliation must not
	 * escape the cron request as an uncontrolled fatal. The one-shot event
	 * nonetheless performs NO automatic retry — if reconciliation throws,
	 * the attempt is logged and left to the next scheduled trigger: the
	 * daily reconciliation (arm_daily_cleanup) or the next upgrade pass.
	 *
	 * @return void
	 */
	public static function post_upgrade_reconcile(): void {
		if ( ! wp_doing_cron() ) {
			// The event is not remotely triggerable by page requests.
			return;
		}

		// LICENSE GATE: post-upgrade attribution reconciliation is a
		// License-Protected Feature. The upgrader itself is untouched - only
		// this derived-data maintenance is refused while unlicensed.
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			return;
		}

		// WP-2 (P3.1-03): the WARN-AND-CONTAIN boundary for the scheduled
		// operation as a whole — schema verification and the reconciliation
		// alike — so no thrown exception from this lifecycle entry point can
		// escape the cron request as an uncontrolled fatal. Schema-health
		// guards below keep their existing semantics (skip + report);
		// containment never claims success.
		try {
			// The reconciliation persists only into verified storage; a schema
			// defect here means "report, don't guess" until the recovery pass
			// (run right below through the standard lifecycle entry point).
			Database::maybe_upgrade();

			if ( array() !== Database::missing_tables() || array() !== Database::missing_required_columns() ) {
				error_log(
					'[synergy-role-manager] Post-upgrade reconciliation SKIPPED: schema recovery did not verify cleanly (see arm_schema_error / error log).'
				);
				return;
			}

			\SynergyRoleManager\Tracking\AttributionResolver::reconcile_all();
		} catch ( \Throwable $e ) {
			// WP-2 (P3.1-03): containment only — no success is reported and no
			// retry machinery is invented; the diagnostic is deliberately free
			// of credentials or user data (class + message of the failure).
			error_log(
				sprintf(
					'[synergy-role-manager] Post-upgrade reconciliation FAILED: %s: %s — the next daily reconciliation or upgrade will attempt it again.',
					get_class( $e ),
					(string) $e->getMessage()
				)
			);
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain(
			'synergy-role-manager',
			false,
			dirname( ARM_PLUGIN_BASENAME ) . '/languages'
		);
	}
}
