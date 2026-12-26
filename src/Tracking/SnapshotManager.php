<?php
/**
 * LAYER 1 of the Multi-Layer Tracking System: Snapshot Diffing.
 *
 * Captures the complete roles/capabilities state immediately BEFORE and
 * immediately AFTER every plugin activation/deactivation event. The diff
 * between the two snapshots tells us exactly which roles/caps were
 * added or removed by that specific plugin.
 *
 * IMPORTANT: the "before" snapshot for plugin activation must be hooked
 * as early as possible (`activate_plugin` action, priority 1, BEFORE the
 * target plugin's own activation hook runs). We use `activated_plugin`
 * for the "after" snapshot, which fires once the plugin's own activation
 * routine has completed.
 *
 * @package SynergyRoleManager\Tracking
 */

namespace SynergyRoleManager\Tracking;

use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SnapshotManager {

	/**
	 * Transient key used to pass the "before" snapshot between the
	 * pre-activation hook and the post-activation hook within the same
	 * request lifecycle.
	 */
	const PENDING_SNAPSHOT_TRANSIENT = 'arm_pending_snapshot_';

	/**
	 * Hooked as early as possible from the main plugin file (NOT from
	 * `plugins_loaded`), since `activate_plugin` can fire very early in
	 * the WordPress admin-ajax / admin-post lifecycle.
	 */
	public static function boot_early_hooks(): void {
		// Fires right before a plugin's activation hook runs.
		add_action( 'activate_plugin', array( __CLASS__, 'before_plugin_activate' ), 1, 2 );

		// Fires right after a plugin has been activated.
		add_action( 'activated_plugin', array( __CLASS__, 'after_plugin_activate' ), 999, 2 );

		// Fires right before/after a plugin is deactivated.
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

	/**
	 * Captures current roles state and stashes it in a short-lived transient
	 * keyed by plugin + event so the "after" hook can retrieve it later in
	 * the same request.
	 */
	private static function store_pending_snapshot( string $plugin, string $event ): void {
		// Avoid snapshotting our own plugin's activation, no useful signal there.
		if ( false !== strpos( $plugin, 'synergy-role-manager' ) ) {
			return;
		}

		// LICENSE GATE: Layer 1 tracking is a License-Protected Feature. These
		// hooks are registered at plugin-file scope (before `plugins_loaded`),
		// so they stay registered and refuse here. No snapshot row and no
		// pending transient is written while unlicensed.
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			return;
		}

		$state = self::capture_current_state();

		set_transient(
			self::PENDING_SNAPSHOT_TRANSIENT . md5( $plugin . $event ),
			$state,
			60 // seconds - this only needs to survive within the same request/redirect.
		);

		// Also persist the raw "before" snapshot permanently for audit purposes.
		self::persist_snapshot( 'before', $event, $plugin, $state );
	}

	/**
	 * Retrieves the stashed "before" state, captures the "after" state, computes
	 * the diff, persists the "after" snapshot, and forwards the diff result to
	 * the AttributionResolver so it can update source_attribution records.
	 */
	private static function finalize_snapshot( string $plugin, string $event ): void {
		if ( false !== strpos( $plugin, 'synergy-role-manager' ) ) {
			return;
		}

		// LICENSE GATE: mirror of store_pending_snapshot() - see there.
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			return;
		}

		$transient_key = self::PENDING_SNAPSHOT_TRANSIENT . md5( $plugin . $event );
		$before_state   = get_transient( $transient_key );

		$after_state = self::capture_current_state();

		if ( ! self::persist_snapshot( 'after', $event, $plugin, $after_state ) ) {
			// DATA-008: the "after" snapshot write result is no longer
			// discarded. Snapshot history feeds the diff/attribution
			// evidence chain; a silently lost insert would let later
			// passive layers treat an unrecorded state as a known state.
			// The failure is diagnosable; nothing is claimed in its place.
			return;
		}

		if ( false === $before_state ) {
			// We couldn't capture a "before" state (e.g. plugin activated via WP-CLI
			// in a way that skipped our early hook). Nothing to diff against.
			// DATA-008: this stays fail-open BY DESIGN (no before-snapshot
			// exists to compare against), but it is no longer SILENT: a
			// diagnosed gap in the diff history is the only way the
			// "no diff persisted" outcome stays honest.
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
		// Note: on deactivate we don't reassign attribution (the caps may
		// simply have been removed); the diff is still stored for audit
		// visibility via the snapshots table.
	}

	/**
	 * Captures a serializable representation of the complete current
	 * roles/capabilities state.
	 *
	 * @return array<string, array<string, bool>> role_key => [cap_key => bool]
	 */
	public static function capture_current_state(): array {
		// Always re-read fresh from the database, bypassing any in-memory cache,
		// since plugin activation can change roles via direct option updates.
		global $wp_roles;
		$wp_roles = null; // force re-init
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
	 * Computes added/removed roles and capabilities between two state captures.
	 *
	 * @return array{
	 *   added_roles: string[],
	 *   removed_roles: string[],
	 *   added_caps: array<int, array{role: string, cap: string}>,
	 *   removed_caps: array<int, array{role: string, cap: string}>
	 * }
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

		// SRM-1115-020: compare capability VALUES, not key presence alone.
		//  - absent -> false is not a grant (no added_caps);
		//  - false -> true is an added_caps entry;
		//  - true -> false is a removed_caps entry;
		//  - true -> absent is a removal; false -> absent is not.
		foreach ( $after as $role_key => $caps ) {
			if ( ! is_array( $caps ) ) {
				continue;
			}
			$before_caps = isset( $before[ $role_key ] ) && is_array( $before[ $role_key ] ) ? $before[ $role_key ] : array();

			foreach ( $caps as $cap_key => $granted ) {
				$after_granted = (bool) $granted;
				if ( ! array_key_exists( $cap_key, $before_caps ) ) {
					if ( $after_granted ) {
						$diff['added_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					}
				} elseif ( (bool) $before_caps[ $cap_key ] !== $after_granted ) {
					if ( $after_granted ) {
						$diff['added_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					} else {
						$diff['removed_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					}
				}
			}
		}

		foreach ( $before as $role_key => $caps ) {
			if ( ! is_array( $caps ) ) {
				continue;
			}
			$after_caps = isset( $after[ $role_key ] ) && is_array( $after[ $role_key ] ) ? $after[ $role_key ] : array();

			foreach ( $caps as $cap_key => $granted ) {
				if ( ! array_key_exists( $cap_key, $after_caps ) && (bool) $granted ) {
					$diff['removed_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
				}
			}
		}

		return $diff;
	}

	/**
	 * Persists a snapshot row permanently in the database for historical/audit purposes.
	 *
	 * DATA-008: returns whether the insert actually landed; a false result
	 * is reported to the caller (which logs it) instead of the previous
	 * silent discard. A transient failure model means snapshot history —
	 * the audit evidence for role/capability changes — can no longer have
	 * unrecorded gaps pretending to be complete.
	 */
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

	/**
	 * Converts a plugin basename (e.g. "woocommerce/woocommerce.php") into a
	 * human-friendly label (e.g. "woocommerce").
	 */
	public static function plugin_label( string $plugin_basename ): string {
		$parts = explode( '/', $plugin_basename );
		return $parts[0] ?? $plugin_basename;
	}
}
