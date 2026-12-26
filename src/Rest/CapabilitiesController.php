<?php
/**
 * REST endpoints for capability discovery (read-only listing). Capabilities
 * in WordPress don't exist as standalone entities - they only exist as keys
 * within roles - so this controller aggregates the distinct set of all
 * capability keys currently in use across every role, merged with our
 * source attribution data.
 *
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

		// AUD-07: a missing/unreadable role registry is an honest EMPTY
		// state, never an uncontrolled iteration over null (which raises a
		// warning and, worse, would answer 200 as if the site had no
		// capabilities). Mirrors MatrixController::get_matrix().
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

		// AUD-07: a null here is a STORAGE FAILURE (missing/unreadable
		// attribution table), not "no attributions". Iterating null would
		// raise a warning and answer 200 with the roles-only view, which
		// presents a broken store as an empty, authoritative list. A
		// genuinely empty table returns array(), which still renders the
		// honest empty state below.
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
			// SRM-1115-021: the attribution lookup was built and then thrown
			// away, leaving capability discovery without origin evidence even
			// though the query had already been paid for. Expose it as an
			// additive, per-role map (existing fields keep their exact shape).
			$attribution_by_role = array();
			foreach ( $assigned_roles as $assigned_role ) {
				$lookup_key = $cap_key . '|' . $assigned_role;
				if ( ! isset( $attribution_lookup[ $lookup_key ] ) ) {
					continue;
				}
				$row = $attribution_lookup[ $lookup_key ];
				$attribution_by_role[ $assigned_role ] = array(
					'source_type'            => (string) ( $row['source_type'] ?? '' ),
					'source_name'            => (string) ( $row['source_name'] ?? '' ),
					'confidence'             => (string) ( $row['confidence'] ?? '' ),
					'resolved_by_layer'      => (string) ( $row['resolved_by_layer'] ?? '' ),
					'is_manually_overridden' => (int) ( $row['is_manually_overridden'] ?? 0 ),
					'origin_is_manual'       => (int) ( $row['origin_is_manual'] ?? 0 ),
				);
			}

			$result[] = array(
				'capability_key'      => $cap_key,
				'assigned_roles'      => $assigned_roles,
				'role_count'          => count( $assigned_roles ),
				'attribution_by_role' => $attribution_by_role,
			);
		}

		usort( $result, fn( $a, $b ) => strcmp( $a['capability_key'], $b['capability_key'] ) );

		return new WP_REST_Response( $result, 200 );
	}
}
