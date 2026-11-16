<?php
/**
 * @package SynergyRoleManager\Tracking
 */

namespace SynergyRoleManager\Tracking;

use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BacktraceTracker {

	public static function init(): void {
		$settings = get_option( 'arm_settings', array() );
		$enabled  = ! isset( $settings['enable_backtrace_tracking'] ) || $settings['enable_backtrace_tracking'];

		if ( ! $enabled ) {
			return;
		}

		global $wpdb;
		$role_option_key = $wpdb->get_blog_prefix() . 'user_roles';

		// `pre_update_option_{$option}` fires with ($new_value, $old_value)

		// observe the diff here and then return $new_value completely

		add_filter( "pre_update_option_{$role_option_key}", array( __CLASS__, 'observe_roles_option_write' ), 10, 2 );
	}

	/**
 * @param mixed $new_value The roles array about to be written.
 * @param mixed $old_value The roles array currently in the database.
 * @return mixed $new_value, returned completely unmodified.
 */
	public static function observe_roles_option_write( $new_value, $old_value ) {
		if ( ! is_array( $new_value ) || ! is_array( $old_value ) ) {
			return $new_value;
		}

		$diff = self::diff_roles_arrays( $old_value, $new_value );

		if ( empty( $diff['added_roles'] ) && empty( $diff['added_caps'] ) && empty( $diff['removed_caps'] ) && empty( $diff['removed_roles'] ) ) {
			return $new_value;
		}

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

		// CRITICAL: always return $new_value completely unmodified. This

		return $new_value;
	}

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

					if ( $granted ) {
						$diff['added_caps'][] = array( 'role' => $role_key, 'cap' => $cap_key );
					}

				} elseif ( (bool) $before_caps[ $cap_key ] !== (bool) $granted ) {

					// when persisted through add_cap($cap, false)), and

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

	private static function record_mutation( string $action_type, ?string $role_key, ?string $capability_key, ?string $caller_file, ?string $caller_plugin, array $trace ): bool {
		global $wpdb;
		$table = Database::table( 'backtrace_log' );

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

		if ( $caller_plugin
			&& AttributionResolver::is_recognized_source_label( $caller_plugin )
			&& in_array( $action_type, array( 'add_role', 'add_cap' ), true ) ) {
			AttributionResolver::apply_backtrace_hint( $action_type, $role_key, $capability_key, $caller_plugin );
		}

		return true;
	}

	private static function find_relevant_caller_file( array $trace ): ?string {
		$wp_includes_dir = wp_normalize_path( ABSPATH . WPINC );
		$wp_admin_dir     = wp_normalize_path( ABSPATH . 'wp-admin' );
		$arm_plugin_dir   = wp_normalize_path( ARM_PLUGIN_DIR );

		foreach ( $trace as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}

			$file = wp_normalize_path( $frame['file'] );

			// $role->add_cap() on behalf of an admin action - those changes

			if ( 0 === strpos( $file, $arm_plugin_dir ) ) {
				continue;
			}

			if ( 0 === strpos( $file, $wp_includes_dir ) || 0 === strpos( $file, $wp_admin_dir ) ) {
				continue;
			}

			return $frame['file'];
		}

		return null;
	}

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
