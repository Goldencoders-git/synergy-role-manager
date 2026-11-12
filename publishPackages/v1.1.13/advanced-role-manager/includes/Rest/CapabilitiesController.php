<?php
/**
 * REST endpoints for capability discovery (read-only listing). Capabilities
 * in WordPress don't exist as standalone entities - they only exist as keys
 * within roles - so this controller aggregates the distinct set of all
 * capability keys currently in use across every role, merged with our
 * source attribution data.
 *
 * @package AdvancedRoleManager\Rest
 */

namespace AdvancedRoleManager\Rest;

use AdvancedRoleManager\Tracking\AttributionResolver;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CapabilitiesController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/capabilities',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_capabilities' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);
	}

	public static function list_capabilities( WP_REST_Request $request ): WP_REST_Response {
		global $wp_roles;
		$wp_roles = null;
		$roles    = wp_roles();

		$capability_to_roles = array();

		foreach ( $roles->roles as $role_key => $role_data ) {
			if ( empty( $role_data['capabilities'] ) ) {
				continue;
			}
			foreach ( $role_data['capabilities'] as $cap_key => $granted ) {
				if ( ! isset( $capability_to_roles[ $cap_key ] ) ) {
					$capability_to_roles[ $cap_key ] = array();
				}
				if ( $granted ) {
					$capability_to_roles[ $cap_key ][] = $role_key;
				}
			}
		}

		$attributions = AttributionResolver::get_all_attributions();
		$attribution_lookup = array();
		foreach ( $attributions as $row ) {
			if ( 'capability' === $row['item_type'] ) {
				$key = $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
				$attribution_lookup[ $key ] = $row;
			}
		}

		$result = array();
		foreach ( $capability_to_roles as $cap_key => $assigned_roles ) {
			$result[] = array(
				'capability_key' => $cap_key,
				'assigned_roles' => $assigned_roles,
				'role_count'     => count( $assigned_roles ),
			);
		}

		usort( $result, fn( $a, $b ) => strcmp( $a['capability_key'], $b['capability_key'] ) );

		return new WP_REST_Response( $result, 200 );
	}
}
