<?php
/**
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Tracking\AttributionResolver;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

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

	public static function list_capabilities( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wp_roles;
		$wp_roles = null;
		$roles    = wp_roles();

		$capability_to_roles = array();

		$role_rows = isset( $roles->roles ) && is_array( $roles->roles ) ? $roles->roles : array();

		foreach ( $role_rows as $role_key => $role_data ) {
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
		if ( null === $attributions ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'خواندن داده‌های منشأ ممکن نشد؛ جدول مربوطه در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		$attribution_lookup = array();
		foreach ( $attributions as $row ) {
			if ( isset( $row['item_type'] ) && 'capability' === $row['item_type'] ) {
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
