<?php
/**
 * LAYER 2 of the Multi-Layer Tracking System: Backtrace Attribution.
 *
 * REVISED ARCHITECTURE (v1.0.1): the original implementation replaced the
 * global $wp_roles object with a decorator subclass that intercepted
 * add_cap()/remove_cap()/add_role()/remove_role(). That approach turned out
 * to be fragile: WP_Role::add_cap() and WP_Roles::add_cap() call back into
 * each other internally, and subtle differences in how the decorator's
 * internal state ($roles, $role_objects) stayed in sync with the real
 * WP_Roles instance could, in some code paths, cause capability changes to
 * stop being persisted to the database - a far worse outcome than imperfect
 * attribution data.
 *
 * This revised implementation takes a strictly OBSERVATIONAL approach that
 * never touches WP_Roles/WP_Role behaviour at all:
 *
 *   - WordPress persists ALL role/capability changes by calling
 *     update_option( $role_key, $roles_array ) - this is the single,
 *     guaranteed choke point every add_role()/add_cap()/remove_cap() call
 *     eventually passes through, regardless of which code path triggered it.
 *   - We hook `pre_update_option_{$role_key}` (fires with both the new and
 *     old value, right before the database write happens) to diff the
 *     before/after capability state and capture a debug_backtrace() at that
 *     exact moment.
 *   - Because this hook only OBSERVES the value already being written by
 *     WordPress core, and returns it completely unmodified, there is zero
 *     risk of altering persistence behaviour - the write happens exactly as
 *     WordPress core intended either way.
 *
 * @package SynergyRoleManager\Tracking
 */

namespace SynergyRoleManager\Tracking;

use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BacktraceTracker {

	/**
	 * Called from Plugin::init() during `plugins_loaded`. Unlike the
	 * previous implementation, there is no early-bootstrap timing
	 * requirement here at all: this filter can be registered at any point
	 * before the option write happens, and the role option's key is only
	 * known once $wpdb is available, which is always true by the time
	 * `plugins_loaded` fires.
	 */
	public static function init(): void {
		// LICENSE GATE: Layer 2 tracking is a License-Protected Feature. Not
		// registering the filter stops NEW evidence being collected; evidence
		// already stored is never read, rewritten or deleted here.
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			return;
		}

		$settings = get_option( 'arm_settings', array() );
		$enabled  = ! isset( $settings['enable_backtrace_tracking'] ) || $settings['enable_backtrace_tracking'];

		if ( ! $enabled ) {
			return;
		}

		global $wpdb;
		$role_option_key = $wpdb->get_blog_prefix() . 'user_roles';

		// SRM-1115-020: observe the POST-WRITE actions (`update_option_{$key}`
		// / `add_option_{$key}`). WordPress fires these only after the option
		// has actually been persisted, so a failed database write never
		// produces backtrace or attribution evidence for a change that never
		// landed. The hooks remain pure observers and never modify the write.
		add_action( "update_option_{$role_option_key}", array( __CLASS__, 'observe_roles_option_write' ), 10, 2 );
		add_action( "add_option_{$role_option_key}", array( __CLASS__, 'observe_roles_option_add' ), 10, 2 );
	}

	/**
	 * Post-write observer for updates to the roles option.
	 *
	 * WordPress passes ($old_value, $new_value, $option) to the
	 * `update_option_{$option}` action after a successful persistence.
	 *
	 * @param mixed $old_value The roles array stored before this write.
	 * @param mixed $new_value The roles array that was persisted.
	 * @return mixed $new_value returned unchanged for callers invoking it directly.
	 */
	public static function observe_roles_option_write( $old_value, $new_value ) {
		self::record_roles_transition( is_array( $old_value ) ? $old_value : array(), $new_value );
		return $new_value;
	}

	/**
	 * Post-write observer for the first write of the roles option.
	 *
	 * WordPress passes ($option, $value) to `add_option_{$option}`.
	 *
	 * @param string $option    Option name.
	 * @param mixed  $new_value The roles array that was persisted.
	 * @return void
	 */
	public static function observe_roles_option_add( $option, $new_value ): void {
		self::record_roles_transition( array(), $new_value );
	}

	/**
	 * Diffs the transition and records one mutation per real change. Only
	 * called after the roles option was persisted successfully.
	 *
	 * @param array $old_value Roles array before the write.
	 * @param mixed $new_value Roles array after the write.
	 * @return void
	 */
	private static function record_roles_transition( array $old_value, $new_value ): void {
		if ( ! is_array( $new_value ) ) {
			return;
		}

		$diff = self::diff_roles_arrays( $old_value, $new_value );

		if ( empty( $diff['added_roles'] ) && empty( $diff['added_caps'] ) && empty( $diff['removed_caps'] ) && empty( $diff['removed_roles'] ) ) {
			return;
		}

		// Capture exactly once per write, identifying the real external
		// caller (skipping this plugin's own files and generic WordPress
		// core/option-handling internals).
		$trace          = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 );
		$caller_file    = self::find_relevant_caller_file( $trace );
		$caller_plugin  = self::resolve_plugin_from_file( $caller_file );

		foreach ( $diff['added_roles'] as $role_key ) {
			self::record_mutation( 'add_role', $role_key, null, $caller_file, $caller_plugin, $trace );
		}
		foreach ( $diff['removed_roles'] as $role_key ) {
			self::record_mutation( 'remove_role', $role_key, null, $caller_file, $caller_plugin, $trace );
		}
		foreach ( $diff['added_caps'] as $entry ) {
			self::record_mutation( 'add_cap', $entry['role'], $entry['cap'], $caller_file, $caller_plugin, $trace );
		}
		foreach ( $diff['removed_caps'] as $entry ) {
			self::record_mutation( 'remove_cap', $entry['role'], $entry['cap'], $caller_file, $caller_plugin, $trace );
		}
	}

	/**
	 * Computes added/removed roles and capabilities between two raw
	 * `user_roles` option arrays (same shape as WP_Roles::$roles).
	 */
	private static function diff_roles_arrays( array $before, array $after ): array {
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

		foreach ( $after as $role_key => $role_data ) {
			$after_caps  = isset( $role_data['capabilities'] ) && is_array( $role_data['capabilities'] ) ? $role_data['capabilities'] : array();
			$before_caps = isset( $before[ $role_key ]['capabilities'] ) && is_array( $before[ $role_key ]['capabilities'] ) ? $before[ $role_key ]['capabilities'] : array();

			foreach ( $after_caps as $cap_key => $granted ) {
				if ( ! array_key_exists( $cap_key, $before_caps ) ) {
					// Cap was absent, now present.
					if ( $granted ) {
						$diff['added_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					}
					// (absent -> explicitly false is not a real grant; skip)
				} elseif ( (bool) $before_caps[ $cap_key ] !== (bool) $granted ) {
					// DIRECTION IS DERIVED FROM THE STATE TRANSITION, not from
					// which WP API was called: TRUE -> FALSE is a REVOKE (even
					// when persisted through add_cap($cap, false)), and
					// FALSE -> TRUE is a GRANT.
					if ( $granted ) {
						$diff['added_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					} else {
						$diff['removed_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					}
				}
			}

			foreach ( $before_caps as $cap_key => $granted ) {
				if ( ! array_key_exists( $cap_key, $after_caps ) ) {
					$diff['removed_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
				}
			}
		}

		return $diff;
	}

	/**
	 * Persists one observed mutation to the backtrace_log table and forwards
	 * a hint to the AttributionResolver.
	 */
	private static function record_mutation( string $action_type, ?string $role_key, ?string $capability_key, ?string $caller_file, ?string $caller_plugin, array $trace ): bool {
		global $wpdb;
		$table = Database::table( 'backtrace_log' );

		// AUD-14: the INSERT result is CHECKED. Previously a failed insert was
		// discarded and the Layer-2 hint was still emitted, so attribution
		// claimed backtrace evidence that had never been persisted.
		$inserted = $wpdb->insert(
			$table,
			array(
				'action_type'    => $action_type,
				'role_key'       => $role_key,
				'capability_key' => $capability_key,
				'caller_file'    => $caller_file,
				'caller_plugin'  => $caller_plugin,
				'backtrace_data' => wp_json_encode( self::simplify_trace( $trace ) ),
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			error_log(
				sprintf(
					'[synergy-role-manager] BacktraceTracker: %s on role "%s" (capability "%s") could NOT be persisted to %s (wpdb: %s). No Layer-2 attribution hint was emitted for this mutation; the change itself was not affected.',
					$action_type,
					(string) $role_key,
					(string) $capability_key,
					$table,
					isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? $wpdb->last_error : '(no wpdb error string)'
				)
			);
			return false;
		}

		// AF-02/AF-12 gate: a Layer-2 hint is stored only when the caller
		// resolved to RECOGNIZED provenance. Unresolved paths (null) and any
		// unrecognized label must never produce an 'unknown' + 'high' +
		// 'layer2_backtrace' row: the mutation stays diagnosable in the
		// backtrace_log row above, and provenance remains with the honest
		// reconciliation (unknown/low) instead of a protected false claim.
		if ( $caller_plugin
			&& AttributionResolver::is_recognized_source_label( $caller_plugin )
			&& in_array( $action_type, array( 'add_role', 'add_cap' ), true ) ) {
			AttributionResolver::apply_backtrace_hint( $action_type, $role_key, $capability_key, $caller_plugin );
		}

		return true;
	}

	/**
	 * Walks the backtrace to find the first frame that represents the REAL
	 * external caller - i.e. not this plugin's own tracking code, and not
	 * generic WordPress core option-handling internals (update_option,
	 * add_role, WP_Roles/WP_Role methods, etc).
	 */
	private static function find_relevant_caller_file( array $trace ): ?string {
		$wp_includes_dir = wp_normalize_path( ABSPATH . WPINC );
		$wp_admin_dir     = wp_normalize_path( ABSPATH . 'wp-admin' );
		$arm_plugin_dir   = wp_normalize_path( ARM_PLUGIN_DIR );

		foreach ( $trace as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}

			$file = wp_normalize_path( $frame['file'] );

			// Skip this plugin's own code (e.g. our REST controllers calling
			// $role->add_cap() on behalf of an admin action - those changes
			// are correctly attributed via the audit log instead, not via
			// Layer 2 plugin-origin detection).
			if ( 0 === strpos( $file, $arm_plugin_dir ) ) {
				continue;
			}

			// Skip generic WordPress core bootstrap/option-handling files
			// (capabilities.php, option.php, etc) - these are plumbing, not
			// the real caller.
			if ( 0 === strpos( $file, $wp_includes_dir ) || 0 === strpos( $file, $wp_admin_dir ) ) {
				continue;
			}

			return $frame['file'];
		}

		return null;
	}

	/**
	 * Given an absolute file path, determines which plugin (or theme) it
	 * belongs to, by checking against WP_PLUGIN_DIR / get_theme_root().
	 *
	 * AF-12: returns NULL when the file cannot be attributed (path outside
	 * the plugin/theme/mu-plugin roots, or a degenerate empty slug). The
	 * literal 'unknown' must never leave this method as a truthy value: it
	 * used to flow into apply_backtrace_hint() and was stored as an
	 * 'unknown' + 'high' + 'layer2_backtrace' row, permanently protected
	 * from later correction. NULL callers keep the mutation event logged
	 * (backtrace row) while honestly skipping the attribution write.
	 */
	public static function resolve_plugin_from_file( ?string $file ): ?string {
		if ( ! $file ) {
			return null;
		}

		$plugin_dir = wp_normalize_path( WP_PLUGIN_DIR );
		$theme_dir  = wp_normalize_path( get_theme_root() );
		$norm_file  = wp_normalize_path( $file );

		if ( false !== strpos( $norm_file, $plugin_dir ) ) {
			$relative = trim( str_replace( $plugin_dir, '', $norm_file ), '/' );
			$segments = explode( '/', $relative );

			// Degenerate path (file directly in the plugin root): no plugin
			// slug to attribute to — unresolved, not 'unknown'.
			if ( empty( $segments[0] ) ) {
				return null;
			}
			return 'plugin:' . $segments[0];
		}

		if ( false !== strpos( $norm_file, $theme_dir ) ) {
			$relative = trim( str_replace( $theme_dir, '', $norm_file ), '/' );
			$segments = explode( '/', $relative );

			if ( empty( $segments[0] ) ) {
				return null;
			}
			return 'theme:' . $segments[0];
		}

		if ( false !== strpos( $norm_file, wp_normalize_path( ABSPATH . 'wp-content/mu-plugins' ) ) ) {
			return 'mu-plugin';
		}

		return null;
	}

	/**
	 * Strips the backtrace down to file/line/function only (no args, no
	 * object references) to keep stored JSON small and safe.
	 */
	private static function simplify_trace( array $trace ): array {
		return array_map(
			function ( $frame ) {
				return array(
					'file'     => $frame['file'] ?? null,
					'line'     => $frame['line'] ?? null,
					'function' => $frame['function'] ?? null,
					'class'    => $frame['class'] ?? null,
				);
			},
			$trace
		);
	}
}
