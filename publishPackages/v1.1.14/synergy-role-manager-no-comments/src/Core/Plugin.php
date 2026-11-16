<?php
/**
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

		add_action( 'init', array( $this, 'load_textdomain' ) );

		Database::maybe_upgrade();

		BacktraceTracker::init();
		AttributionResolver::init();

		RuleEngine::init();

		AuditLogger::init();

		add_action( 'rest_api_init', array( RestServer::class, 'register_routes' ) );

		if ( is_admin() ) {
			AdminMenu::init();
		}

		add_action( 'arm_daily_cleanup', array( '\SynergyRoleManager\Core\Cleanup', 'run' ) );
		if ( ! wp_next_scheduled( 'arm_daily_cleanup' ) ) {
			wp_schedule_event( time(), 'daily', 'arm_daily_cleanup' );
		}

		add_action( 'upgrader_process_complete', array( '\SynergyRoleManager\Core\Plugin', 'after_upgrade' ), 10, 2 );
		add_action( 'arm_post_upgrade_reconcile', array( '\SynergyRoleManager\Core\Plugin', 'post_upgrade_reconcile' ) );
	}

	/**
 * @param object $upgrader   WP_Upgrader instance (unused by design).
 * @param array  $hook_extra Update context from the WordPress upgrader.
 * @return void
 */
	public static function after_upgrade( $upgrader, $hook_extra ): void {
		$type = is_array( $hook_extra ) ? ( $hook_extra['type'] ?? '' ) : '';
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}

		if ( false === wp_next_scheduled( 'arm_post_upgrade_reconcile' ) ) {
			wp_schedule_single_event( time() + 10, 'arm_post_upgrade_reconcile' );
		}
	}

	/**
 * @return void
 */
	public static function post_upgrade_reconcile(): void {
		if ( ! wp_doing_cron() ) {

			return;
		}

		try {

			Database::maybe_upgrade();

			if ( array() !== Database::missing_tables() || array() !== Database::missing_required_columns() ) {
				error_log(
					'[synergy-role-manager] Post-upgrade reconciliation SKIPPED: schema recovery did not verify cleanly (see arm_schema_error / error log).'
				);
				return;
			}

			\SynergyRoleManager\Tracking\AttributionResolver::reconcile_all();
		} catch ( \Throwable $e ) {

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
