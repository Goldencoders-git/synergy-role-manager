<?php
/**
 * REST endpoints for plugin-wide settings (retention periods, toggles).
 *
 * GET /settings
 * PUT /settings
 *
 * @package AdvancedRoleManager\Rest
 */

namespace AdvancedRoleManager\Rest;

use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsController {

	const OPTION_KEY = 'arm_settings';

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_settings' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( __CLASS__, 'update_settings' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
			)
		);
	}

	public static function get_settings( WP_REST_Request $request ): WP_REST_Response {
		$defaults = array(
			'backtrace_log_retention_days' => 30,
			'snapshot_retention_days'      => 90,
			'enable_backtrace_tracking'    => true,
		);

		$settings = wp_parse_args( get_option( self::OPTION_KEY, array() ), $defaults );

		return new WP_REST_Response( $settings, 200 );
	}

	public static function update_settings( WP_REST_Request $request ): WP_REST_Response {
		$current = get_option( self::OPTION_KEY, array() );

		$allowed_keys = array( 'backtrace_log_retention_days', 'snapshot_retention_days', 'enable_backtrace_tracking' );

		foreach ( $allowed_keys as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				if ( 'enable_backtrace_tracking' === $key ) {
					$current[ $key ] = (bool) $value;
				} else {
					$current[ $key ] = max( 0, (int) $value );
				}
			}
		}

		update_option( self::OPTION_KEY, $current );

		return new WP_REST_Response( $current, 200 );
	}
}
