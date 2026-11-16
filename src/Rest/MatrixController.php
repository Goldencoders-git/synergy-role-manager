<?php
/**
 * REST endpoints powering the Permission Matrix UI: a role x capability
 * grid that supports fast toggling and bulk saves.
 *
 * GET  /matrix       - returns { roles: [...], capabilities: [...], grid: { role: { cap: bool } } }
 * POST /matrix/bulk  - applies multiple grant/revoke changes atomically and audit-logs the whole batch
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Core\ProtectedTargets;
use SynergyRoleManager\Rules\RuleRepository;
use SynergyRoleManager\Tracking\AttributionResolver;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MatrixController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/matrix',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_matrix' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/matrix/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'bulk_update' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'changes' => array( 'required' => true, 'type' => 'array' ),
				),
			)
		);
	}

	public static function get_matrix( WP_REST_Request $request ) {
		global $wp_roles;
		$wp_roles = null;
		$roles    = wp_roles();

		// AUD-07: a missing role registry is an honest empty state, never an
		// uncontrolled iteration over null. Storage failures for the
		// attribution read are reported (503) below instead of being cast to
		// an empty set, so "no attribution rows" and "attribution unreadable"
		// stay distinguishable.
		$role_rows = isset( $roles->roles ) && is_array( $roles->roles ) ? $roles->roles : array();

		$all_capabilities = array();
		$grid             = array();

		foreach ( $role_rows as $role_key => $role_data ) {
			$grid[ $role_key ] = array();
			if ( ! empty( $role_data['capabilities'] ) ) {
				foreach ( $role_data['capabilities'] as $cap_key => $granted ) {
					$all_capabilities[ $cap_key ] = true;
					$grid[ $role_key ][ $cap_key ] = (bool) $granted;
				}
			}

			// CRITICAL: an empty PHP array() serializes to JSON `[]`, not
			// `{}`, since PHP cannot distinguish an empty list from an empty
			// map. Without this cast, any role with zero capabilities would
			// produce grid[role] = [] in the response - a JS ARRAY, not an
			// object - which then breaks the frontend's Immer-based state
			// update the moment a capability checkbox is toggled for that
			// role (Immer refuses to set a non-numeric key on an array).
			if ( empty( $grid[ $role_key ] ) ) {
				$grid[ $role_key ] = new \stdClass();
			}
		}

		$capabilities = array_keys( $all_capabilities );
		sort( $capabilities );

		$role_list = array();
		foreach ( $role_rows as $role_key => $role_data ) {
			$role_list[] = array(
				'role_key'     => $role_key,
				'display_name' => $role_data['name'],
			);
		}

		$attribution_map = array();
		$attribution_rows = AttributionResolver::get_all_attributions();

		// AUD-07 / DATA-010: null means the attribution storage failed. It is
		// NOT an empty map: the grid is served without attribution silently
		// losing provenance, so the read failure is surfaced explicitly.
		if ( null === $attribution_rows ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'خواندن دادهٔ منشأ ممکن نشد؛ جدول مربوطه در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		foreach ( $attribution_rows as $row ) {
			if ( 'capability' === $row['item_type'] && $row['role_key'] ) {
				$attribution_map[ $row['role_key'] . '|' . $row['item_key'] ] = array(
					'source_type'      => $row['source_type'],
					'source_name'      => $row['source_name'],
					'confidence'       => $row['confidence'],
					'origin_is_manual' => (int) ( $row['origin_is_manual'] ?? 0 ),
				);
			}
		}

		// Same JSON [] vs {} concern as $grid above: force an object shape
		// even when no attribution rows exist yet (e.g. right after a fresh
		// install, before the daily reconciliation has ever run).
		$attribution_response = empty( $attribution_map ) ? new \stdClass() : $attribution_map;

		return new WP_REST_Response(
			array(
				'roles'        => $role_list,
				'capabilities' => $capabilities,
				'grid'         => $grid,
				// AF-04 (Phase 3): emit the {}-safe prepared value. The raw
				// $attribution_map serializes an empty map as the JSON array
				// [] — exactly the JS-shape hazard documented above for $grid.
				'attribution'  => $attribution_response,
			),
			200
		);
	}

	/**
	 * @param WP_REST_Request $request Body: { changes: [ { role: string, capability: string, granted: bool }, ... ] }
	 */
	public static function bulk_update( WP_REST_Request $request ) {
		$changes = $request->get_param( 'changes' );

		if ( ! is_array( $changes ) || empty( $changes ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'هیچ تغییری ارسال نشده است.', 'synergy-role-manager' ), array( 'status' => 400 ) );
		}

		$before_state  = array();
		$after_state   = array();
		$applied       = 0;
		$skipped       = 0;
		$skipped_items = array();
		$errors        = array();

		// AF-11: validate EVERY identifier FIRST and reject the whole batch
		// with 400 if any is invalid — silently rewriting ("EditPosts" ->
		// "editposts") corrupted identities in audit/baseline/attribution
		// data, and partially applying a batch whose later rows will be
		// rejected leaves confusing mixed states. Well-formed but
		// unknown role/capability values keep their existing skip
		// semantics below.
		$invalid_identifiers = array();
		foreach ( $changes as $index => $change ) {
			if ( ! is_array( $change ) || empty( $change['role'] ) || empty( $change['capability'] ) || ! isset( $change['granted'] ) ) {
				// NOT counted here: the main loop below counts malformed
				// rows exactly once and parks them in skipped_items. (A
				// preceding count here would double-count them.)
				continue;
			}

			foreach ( array( 'role', 'capability' ) as $field ) {
				$value = (string) $change[ $field ];
				if ( 1 !== preg_match( RuleRepository::IDENTIFIER_PATTERN, $value ) ) {
					$invalid_identifiers[ $index ] = array(
						'role'       => (string) $change['role'],
						'capability' => (string) $change['capability'],
						'code'       => 'invalid_identifier',
						'field'      => $field,
					);
					break;
				}
			}

			// AUD-02: the grant/revoke direction is a BOOLEAN, never PHP
			// truthiness. A form-encoded "false" used to coerce to true and
			// silently GRANT a capability; it is now rejected with the rest of
			// the batch (400) before any write happens.
			if ( ! isset( $invalid_identifiers[ $index ] ) && null === InputValidator::boolean( $change['granted'] ) ) {
				$invalid_identifiers[ $index ] = array(
					'role'       => (string) $change['role'],
					'capability' => (string) $change['capability'],
					'code'       => 'invalid_boolean',
					'field'      => 'granted',
				);
			}
		}

		if ( ! empty( $invalid_identifiers ) ) {
			// The whole batch is rejected BEFORE any write was performed;
			// the offending rows are surfaced so the client can fix them.
			return new WP_Error(
				'arm_invalid_identifier',
				sprintf(
					/* translators: %d: number of rows with invalid identifiers */
					__( '%d ردیف شناسهٔ نقش/قابلیت نامعتبر داشت؛ هیچ تغییری اعمال نشد.', 'synergy-role-manager' ),
					count( $invalid_identifiers )
				),
				array( 'status' => 400, 'invalid' => array_values( $invalid_identifiers ) )
			);
		}

		foreach ( $changes as $index => $change ) {
			if ( ! is_array( $change ) || empty( $change['role'] ) || empty( $change['capability'] ) || ! isset( $change['granted'] ) ) {
				$skipped++;
				// UI-004: skipped rows are NAMED in the response (not just
				// counted) so mixed operations are explainable row by row.
				$skipped_items[] = array(
					'role'       => is_array( $change ) ? (string) ( $change['role'] ?? '' ) : '',
					'capability' => is_array( $change ) ? (string) ( $change['capability'] ?? '' ) : '',
					'code'       => 'malformed_row',
				);
				continue;
			}

			$role_key = (string) $change['role'];
			$cap_key  = (string) $change['capability'];
			$granted  = InputValidator::boolean( $change['granted'] );

			// Defensive: the batch-level validation above already rejected
			// invalid booleans, so this path is only reachable for malformed
			// rows arriving through a non-REST caller.
			if ( null === $granted ) {
				$skipped++;
				$skipped_items[] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'invalid_boolean',
				);
				continue;
			}

			if ( '' === $role_key || '' === $cap_key ) {
				$skipped++;
				$skipped_items[] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'malformed_row',
				);
				continue;
			}

			$role = get_role( $role_key );
			if ( ! $role ) {
				$skipped++;
				$skipped_items[] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'unknown_role',
				);
				continue;
			}

			// SAFETY (AUD-15): never allow revoking capabilities from the
			// administrator role via the matrix (self-lockout path). The rule
			// itself lives in the centralized ProtectedTargets guard so no
			// other mutation path can drift from it.
			if ( ProtectedTargets::denies_matrix_transition( $role_key, $cap_key, (bool) ( $role->capabilities[ $cap_key ] ?? false ), $granted ) ) {
				$errors[] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'protected_role',
				);
				continue;
			}

			// Phase 3 ownership policy (fail closed, per row — mirroring the
			// protected_role error pattern for authorization denials): the
			// matrix may change capabilities only on roles ARM created and
			// registered. Baseline rows, is_core values and attribution
			// labels are never ownership evidence; an unknown/unverifiable
			// owner means the change is skipped, never forced.
			if ( 'administrator' !== $role_key && ! OwnedRoleRegistry::owns( $role_key ) ) {
				$errors[] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'not_role_owner',
				);
				continue;
			}

			if ( ! isset( $before_state[ $role_key ] ) ) {
				$before_state[ $role_key ] = array();
			}
			if ( ! isset( $after_state[ $role_key ] ) ) {
				$after_state[ $role_key ] = array();
			}

			$previous = array_key_exists( $cap_key, $role->capabilities ) ? (bool) $role->capabilities[ $cap_key ] : null;

			if ( $previous === $granted ) {
				continue; // No-op: don't inflate the audit record.
			}

			$before_state[ $role_key ][ $cap_key ] = $previous;
			// TRUE -> FALSE is a REVOKE; FALSE/absent -> TRUE is a GRANT. The
			// add_cap() call below is just the persistence mechanism - the
			// semantic direction comes from the state transition, and the
			// audit record stores both values so downstream consumers can
			// compute the direction unambiguously.
			$role->add_cap( $cap_key, $granted );

			$after_state[ $role_key ][ $cap_key ] = $granted;
			$applied++;
		}

		if ( $applied > 0 ) {
			// OWN-004: a failed audit write must not be reported as a fully
			// traceable batch. The mutations DID happen, so the response
			// stays success-shaped with counts — but the operator is told
			// explicitly that the audit record for this batch did not land.
			$audit_logged = AuditLogger::log( 'bulk_update_matrix', 'capability', 'bulk', $before_state, $after_state );
		}

		$response = array(
			'applied' => $applied,
			'skipped' => $skipped,
			'errors'  => $errors,
			// UI-004: named skipped rows in batch order, so a mixed
			// operation is explainable row by row instead of just a count.
			'skipped_items' => $skipped_items,
		);
		if ( $applied > 0 && 0 === $audit_logged ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'تغییرات اعمال شدند اما ثبت این دسته در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
		}

		return new WP_REST_Response( $response, 200 );
	}
}
