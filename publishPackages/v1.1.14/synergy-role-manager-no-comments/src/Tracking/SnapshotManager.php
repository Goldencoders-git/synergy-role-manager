<?php
/**
 * @package SynergyRoleManager\Tracking
 */

namespace SynergyRoleManager\Tracking;

use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SnapshotManager {

	const PENDING_SNAPSHOT_TRANSIENT = 'arm_pending_snapshot_';

	public static function boot_early_hooks(): void {

		add_action( 'activate_plugin', array( __CLASS__, 'before_plugin_activate' ), 1, 2 );

		add_action( 'activated_plugin', array( __CLASS__, 'after_plugin_activate' ), 999, 2 );

		add_action( 'deactivate_plugin', array( __CLASS__, 'before_plugin_deactivate' ), 1, 2 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'after_plugin_deactivate' ), 999, 2 );
	}

	/**
 * @param string $plugin       Plugin basename being (de)activated.
 * @param bool   $network_wide
 */
	public static function before_plugin_activate( string $plugin, $network_wide ): void {
		self::store_pending_snapshot( $plugin, 'activate' );
	}

	public static function after_plugin_activate( string $plugin, $network_wide ): void {
		self::finalize_snapshot( $plugin, 'activate' );
	}

	public static function before_plugin_deactivate( string $plugin, $network_wide ): void {
		self::store_pending_snapshot( $plugin, 'deactivate' );
	}

	public static function after_plugin_deactivate( string $plugin, $network_wide ): void {
		self::finalize_snapshot( $plugin, 'deactivate' );
	}

	private static function store_pending_snapshot( string $plugin, string $event ): void {

		if ( false !== strpos( $plugin, 'synergy-role-manager' ) ) {
			return;
		}

		$state = self::capture_current_state();

		set_transient(
			self::PENDING_SNAPSHOT_TRANSIENT . md5( $plugin . $event ),
			$state,
			60
		);

		self::persist_snapshot( 'before', $event, $plugin, $state );
	}

	private static function finalize_snapshot( string $plugin, string $event ): void {
		if ( false !== strpos( $plugin, 'synergy-role-manager' ) ) {
			return;
		}

		$transient_key = self::PENDING_SNAPSHOT_TRANSIENT . md5( $plugin . $event );
		$before_state   = get_transient( $transient_key );

		$after_state = self::capture_current_state();

		if ( ! self::persist_snapshot( 'after', $event, $plugin, $after_state ) ) {

			return;
		}

		if ( false === $before_state ) {

			error_log(
				sprintf(
					'[synergy-role-manager] SnapshotManager: no pending "before" snapshot for %s (%s) — role/capability diff and attribution update were NOT computed for this event.',
					$plugin,
					$event
				)
			);
			return;
		}

		delete_transient( $transient_key );

		$diff = self::diff_states( $before_state, $after_state );

		if ( 'activate' === $event ) {
			AttributionResolver::apply_snapshot_diff( $diff, 'plugin:' . self::plugin_label( $plugin ) );
		}

	}

	/**
 * @return array<string, array<string, bool>> role_key => [cap_key => bool]
 */
	public static function capture_current_state(): array {

		global $wp_roles;
		$wp_roles = null;
		$roles    = wp_roles();

		$state = array();
		foreach ( $roles->roles as $role_key => $role_data ) {
			$state[ $role_key ] = isset( $role_data['capabilities'] ) && is_array( $role_data['capabilities'] )
				? $role_data['capabilities']
				: array();
		}

		return $state;
	}

	/**
 * @return array{
 * added_roles: string[],
 * removed_roles: string[],
 * added_caps: array<int, array{role: string, cap: string}>,
 * removed_caps: array<int, array{role: string, cap: string}>
 */
	public static function diff_states( array $before, array $after ): array {
		$diff = array(
			'added_roles'   => array(),
			'removed_roles' => array(),
			'added_caps'    => array(),
			'removed_caps'  => array(),
		);

		$before_roles = array_keys( $before );
		$after_roles  = array_keys( $after );

		$diff['added_roles']   = array_values( array_diff( $after_roles, $before_roles ) );
		$diff['removed_roles'] = array_values( array_diff( $before_roles, $after_roles ) );

		foreach ( $after as $role_key => $caps ) {
			$before_caps = $before[ $role_key ] ?? array();

			foreach ( $caps as $cap_key => $granted ) {
				if ( ! array_key_exists( $cap_key, $before_caps ) ) {
					$diff['added_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
				}
			}
		}

		foreach ( $before as $role_key => $caps ) {
			$after_caps = $after[ $role_key ] ?? array();

			foreach ( $caps as $cap_key => $granted ) {
				if ( ! array_key_exists( $cap_key, $after_caps ) ) {
					$diff['removed_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
				}
			}
		}

		return $diff;
	}

	private static function persist_snapshot( string $snapshot_type, string $trigger_event, string $plugin, array $state ): bool {
		global $wpdb;
		$table = Database::table( 'snapshots' );

		$ok = $wpdb->insert(
			$table,
			array(
				'snapshot_type'  => $snapshot_type,
				'trigger_event'  => $trigger_event,
				'trigger_plugin' => $plugin,
				'roles_data'     => wp_json_encode( $state ),
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $ok ) {
			error_log(
				sprintf(
					'[synergy-role-manager] SnapshotManager: failed to persist the %s snapshot row for %s (%s, wpdb: %s). The snapshot history has a gap; a later reconciliation cannot rely on this record.',
					$snapshot_type,
					$plugin,
					$trigger_event,
					(string) $wpdb->last_error
				)
			);
			return false;
		}

		return true;
	}

	public static function plugin_label( string $plugin_basename ): string {
		$parts = explode( '/', $plugin_basename );
		return $parts[0] ?? $plugin_basename;
	}
}
