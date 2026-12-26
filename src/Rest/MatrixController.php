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
		$skipped_rows  = array();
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

		// ---- Pass 1: classify and aggregate WITHOUT writing anything ------
		// SRM-1115-013: rows targeting the same (role, capability) pair are
		// aggregated before any write. Only the LAST request for a pair is
		// applied; earlier duplicates are reported as skipped so before/after
		// audit state is always computed from the ORIGINAL stored value once
		// (the old loop could overwrite before_state from an in-batch value).
		$candidates = array(); // pair => candidate transition.
		foreach ( $changes as $index => $change ) {
			if ( ! is_array( $change ) || empty( $change['role'] ) || empty( $change['capability'] ) || ! isset( $change['granted'] ) ) {
				$skipped++;
				$skipped_rows[ $index ] = array(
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
				$skipped_rows[ $index ] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'invalid_boolean',
				);
				continue;
			}

			if ( '' === $role_key || '' === $cap_key ) {
				$skipped++;
				$skipped_rows[ $index ] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'malformed_row',
				);
				continue;
			}

			$role = get_role( $role_key );
			if ( ! $role ) {
				$skipped++;
				$skipped_rows[ $index ] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'code'       => 'unknown_role',
				);
				continue;
			}

			$previous = array_key_exists( $cap_key, $role->capabilities )
				? (bool) $role->capabilities[ $cap_key ]
				: null;

			// SAFETY (AUD-15): never allow revoking capabilities from the
			// administrator role via the matrix (self-lockout path). The rule
			// itself lives in the centralized ProtectedTargets guard so no
			// other mutation path can drift from it.
			if ( ProtectedTargets::denies_matrix_transition( $role_key, $cap_key, (bool) $previous, $granted ) ) {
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

			$pair = $role_key . "\0" . $cap_key;
			if ( isset( $candidates[ $pair ] ) ) {
				$candidates[ $pair ]['superseded'][] = $candidates[ $pair ]['index'];
				$candidates[ $pair ]['index']        = $index;
				$candidates[ $pair ]['granted']      = $granted;
			} else {
				$candidates[ $pair ] = array(
					'role'       => $role_key,
					'capability' => $cap_key,
					'granted'    => $granted,
					'previous'   => $previous,
					'index'      => $index,
					'superseded' => array(),
				);
			}
		}

		// Report superseded duplicate rows (in batch order) and keep only the
		// last request per pair for application.
		$plan = array();
		foreach ( $candidates as $candidate ) {
			foreach ( $candidate['superseded'] as $superseded_index ) {
				$skipped++;
				$skipped_rows[ $superseded_index ] = array(
					'role'       => $candidate['role'],
					'capability' => $candidate['capability'],
					'code'       => 'duplicate_entry',
				);
			}

			if ( $candidate['previous'] === $candidate['granted'] ) {
				continue; // No-op: don't inflate the audit record.
			}

			$plan[] = $candidate;
		}

		ksort( $skipped_rows );
		$skipped_items = array_values( $skipped_rows );

		// ---- Pass 2: apply atomically with read-back + compensation ------
		// SRM-1115-013: every write is verified against a fresh read of the
		// role's capabilities. On ANY failure the already-attempted writes
		// are rolled back (reverse order) and verified; the response only
		// reports changes that are genuinely persisted.
		if ( ! empty( $plan ) ) {
			$outcome      = self::apply_matrix_transitions( $plan );
			$before_state = $outcome['before_state'];
			$after_state  = $outcome['after_state'];
			$applied      = $outcome['applied'];

			if ( ! $outcome['success'] ) {
				$errors = array_merge( $errors, $outcome['errors'] );

				$response = array(
					'applied'       => $applied,
					'skipped'       => $skipped,
					'errors'        => $errors,
					'skipped_items' => $skipped_items,
					'rolled_back'   => $outcome['rolled_back'],
				);
				if ( ! $outcome['rolled_back'] ) {
					$response['partial']         = true;
					$response['rollback_errors'] = $outcome['rollback_errors'];
				}
				// A partial rollback leaves real changes applied: audit the
				// changes that actually remain (never the ones compensated).
				if ( $applied > 0 ) {
					$partial_audit = AuditLogger::log( 'bulk_update_matrix', 'capability', 'bulk', $before_state, $after_state );
					if ( 0 === $partial_audit ) {
						$response['audit_logged']  = false;
						$response['audit_warning'] = __( 'بخشی از تغییرات اعمال شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
					}
				}
				return new WP_REST_Response( $response, 200 );
			}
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

	/**
	 * Applies validated matrix transitions atomically with read-back checks.
	 *
	 * Every write is verified against a fresh read of the role's capabilities.
	 * On ANY failure every attempted write is compensated in reverse order
	 * back to its original value and re-verified; the returned before/after
	 * maps describe only the transitions still persisted afterwards.
	 *
	 * @param array<int,array{role:string,capability:string,granted:bool,previous:bool|null}> $plan Ordered transitions.
	 * @return array{success:bool,applied:int,before_state:array,after_state:array,errors:array,rolled_back:bool,rollback_errors:array}
	 */
	private static function apply_matrix_transitions( array $plan ): array {
		$attempted = array();
		$failure   = null;

		foreach ( $plan as $transition ) {
			$attempted[] = array(
				'role'       => (string) $transition['role'],
				'capability' => (string) $transition['capability'],
				'granted'    => (bool) $transition['granted'],
				'previous'   => $transition['previous'],
			);

			$role = get_role( (string) $transition['role'] );
			$ok   = false;
			if ( $role ) {
				$role->add_cap( (string) $transition['capability'], (bool) $transition['granted'] );
				$ok = self::role_cap_matches(
					(string) $transition['role'],
					(string) $transition['capability'],
					(bool) $transition['granted']
				);
			}

			if ( ! $ok ) {
				$failure = $transition;
				break;
			}
		}

		if ( null === $failure ) {
			$before_state = array();
			$after_state  = array();
			foreach ( $attempted as $item ) {
				$before_state[ $item['role'] ][ $item['capability'] ] = $item['previous'];
				$after_state[ $item['role'] ][ $item['capability'] ]  = $item['granted'];
			}

			return array(
				'success'         => true,
				'applied'         => count( $attempted ),
				'before_state'    => $before_state,
				'after_state'     => $after_state,
				'errors'          => array(),
				'rolled_back'     => false,
				'rollback_errors' => array(),
			);
		}

		// Compensate every attempted write in reverse order; the failing write
		// is included because its read-back failed and its state is unknown.
		$rollback_errors = array();
		foreach ( array_reverse( $attempted ) as $item ) {
			if ( ! self::restore_role_cap( $item['role'], $item['capability'], $item['previous'] ) ) {
				$rollback_errors[] = array(
					'role'       => $item['role'],
					'capability' => $item['capability'],
					'code'       => 'rollback_failed',
				);
			}
		}

		// State the outcome from actual live values, not from assumptions.
		$remaining_before = array();
		$remaining_after  = array();
		$remaining_count  = 0;
		foreach ( $attempted as $item ) {
			$role = get_role( $item['role'] );
			if ( ! $role ) {
				continue;
			}
			$current = array_key_exists( $item['capability'], $role->capabilities )
				? (bool) $role->capabilities[ $item['capability'] ]
				: null;

			if ( $current !== $item['previous'] ) {
				$remaining_before[ $item['role'] ][ $item['capability'] ] = $item['previous'];
				$remaining_after[ $item['role'] ][ $item['capability'] ]  = $current;
				++$remaining_count;
			}
		}

		return array(
			'success'         => false,
			'applied'         => $remaining_count,
			'before_state'    => $remaining_before,
			'after_state'     => $remaining_after,
			'errors'          => array(
				array(
					'role'       => (string) $failure['role'],
					'capability' => (string) $failure['capability'],
					'code'       => 'capability_write_failed',
				),
			),
			'rolled_back'     => empty( $rollback_errors ),
			'rollback_errors' => $rollback_errors,
		);
	}

	/**
	 * Restores one role capability to its captured previous value and verifies
	 * the write by read-back.
	 *
	 * @param string      $role_key Role key.
	 * @param string      $cap_key  Capability key.
	 * @param bool|null   $previous Previous value; null = capability was absent.
	 * @return bool True when read-back matches the requested previous state.
	 */
	private static function restore_role_cap( string $role_key, string $cap_key, $previous ): bool {
		$role = get_role( $role_key );
		if ( ! $role ) {
			return false;
		}

		if ( null === $previous ) {
			$role->remove_cap( $cap_key );
			return self::role_cap_absent( $role_key, $cap_key );
		}

		$role->add_cap( $cap_key, (bool) $previous );
		return self::role_cap_matches( $role_key, $cap_key, (bool) $previous );
	}

	/**
	 * @param string $role_key Role key.
	 * @param string $cap_key  Capability key.
	 * @param bool   $expected Expected grant value.
	 * @return bool
	 */
	private static function role_cap_matches( string $role_key, string $cap_key, bool $expected ): bool {
		$role = get_role( $role_key );
		return $role
			&& array_key_exists( $cap_key, $role->capabilities )
			&& (bool) $role->capabilities[ $cap_key ] === $expected;
	}

	/**
	 * @param string $role_key Role key.
	 * @param string $cap_key  Capability key.
	 * @return bool
	 */
	private static function role_cap_absent( string $role_key, string $cap_key ): bool {
		$role = get_role( $role_key );
		return $role && ! array_key_exists( $cap_key, $role->capabilities );
	}
}
