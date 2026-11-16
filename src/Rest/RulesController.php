<?php
/**
 * REST endpoints for Rule Builder (v1 - simple conditions) CRUD.
 *
 * GET    /rules        - list all rules
 * GET    /rules/{id}   - get a single rule
 * POST   /rules        - create a rule
 * PUT    /rules/{id}   - update a rule
 * DELETE /rules/{id}   - delete a rule
 * GET    /rules/meta   - returns supported condition types + operators (for building the form UI)
 *
 * All write payloads are type-validated HERE (before they reach the
 * repository) so malformed arrays/objects/strings produce a clean 400
 * response instead of a PHP TypeError / HTTP 500.
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Rules\RuleRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RulesController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/rules/meta',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_meta' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/rules',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_rules' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_rule' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
					'args'                => array(
						'rule_name'      => array( 'required' => true, 'type' => 'string' ),
						'capability_key' => array( 'required' => true, 'type' => 'string' ),
						'conditions'     => array( 'required' => true, 'type' => 'array' ),
						'is_active'      => array( 'required' => false, 'type' => 'boolean' ),
						'priority'       => array( 'required' => false, 'type' => 'integer' ),
						'match_logic'    => array( 'required' => false, 'type' => 'string', 'enum' => array( 'AND', 'OR' ) ),
						'rule_action'    => array( 'required' => false, 'type' => 'string', 'enum' => array( 'allow', 'deny' ) ),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/rules/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_rule' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( __CLASS__, 'update_rule' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
					'args'                => array(
						'rule_name'      => array( 'required' => true, 'type' => 'string' ),
						'capability_key' => array( 'required' => true, 'type' => 'string' ),
						'conditions'     => array( 'required' => true, 'type' => 'array' ),
						// EXPLICIT boolean: a JSON "0" string would otherwise be
						// truthy and silently reactivate an inactive rule.
						'is_active'      => array( 'required' => true, 'type' => 'boolean' ),
						'priority'       => array( 'required' => false, 'type' => 'integer' ),
						'match_logic'    => array( 'required' => false, 'type' => 'string', 'enum' => array( 'AND', 'OR' ) ),
						'rule_action'    => array( 'required' => false, 'type' => 'string', 'enum' => array( 'allow', 'deny' ) ),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete_rule' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
			)
		);
	}

	public static function get_meta( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'condition_types' => array(
					array(
						'type'   => 'time',
						'label'  => __( 'بازه زمانی', 'synergy-role-manager' ),
						'fields' => array( 'start_time', 'end_time', 'days' ),
					),
					array(
						'type'   => 'ip',
						'label'  => __( 'آدرس IP', 'synergy-role-manager' ),
						'fields' => array( 'mode', 'ips' ),
					),
					array(
						'type'   => 'ownership',
						'label'  => __( 'مالکیت محتوا', 'synergy-role-manager' ),
						'fields' => array( 'object_type' ),
					),
					array(
						'type'   => 'user_meta',
						'label'  => __( 'متادیتای کاربر', 'synergy-role-manager' ),
						'fields' => array( 'meta_key', 'operator', 'meta_value' ),
					),
				),
				'operators'   => array( 'equals', 'not_equals', 'contains' ),
				'match_logic' => array( 'AND', 'OR' ),
				'actions'     => array( 'allow', 'deny' ),
				// Exposed so the React form can disable/annotate protected
				// capabilities client-side; enforcement stays server-side.
				'protected_capabilities' => RuleRepository::PROTECTED_CAPABILITIES,
			),
			200
		);
	}

	public static function list_rules( WP_REST_Request $request ): WP_REST_Response {
		$rules = RuleRepository::get_all();

		foreach ( $rules as &$rule ) {
			$rule['conditions'] = json_decode( (string) $rule['conditions_json'], true );
			if ( ! is_array( $rule['conditions'] ) ) {
				$rule['conditions'] = array();
			}
			$rule['is_active'] = (int) $rule['is_active'];
			unset( $rule['conditions_json'] );
		}
		unset( $rule );

		return new WP_REST_Response( $rules, 200 );
	}

	public static function get_rule( WP_REST_Request $request ) {
		// AUD-10: a storage failure is NOT "rule not found" — 503 vs 404.
		$found = RuleRepository::find( (int) $request->get_param( 'id' ) );

		if ( 'error' === $found['status'] ) {
			return new WP_Error(
				'arm_rule_storage_unavailable',
				__( 'خواندن قانون ممکن نشد؛ جدول قوانین در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		if ( 'missing' === $found['status'] ) {
			return new WP_Error( 'arm_rule_not_found', __( 'قانون یافت نشد.', 'synergy-role-manager' ), array( 'status' => 404 ) );
		}

		$rule = $found['rule'];

		$rule['conditions'] = json_decode( (string) $rule['conditions_json'], true );
		if ( ! is_array( $rule['conditions'] ) ) {
			$rule['conditions'] = array();
		}
		$rule['is_active'] = (int) $rule['is_active'];
		unset( $rule['conditions_json'] );

		return new WP_REST_Response( $rule, 200 );
	}

	public static function create_rule( WP_REST_Request $request ) {
		$active = self::validated_is_active( $request );
		if ( $active instanceof WP_Error ) {
			return $active;
		}

		$data = self::extract_payload( $request );
		if ( null !== $active ) {
			$data['is_active'] = $active;
		}

		$result = RuleRepository::create( $data );

		if ( isset( $result['error'] ) ) {
			// PERSISTENCE CONTRACT: a database write failure on a valid request
			// is a server-side problem, not invalid client input — it must not
			// surface as a 4xx (and a genuine missing rule keeps its 404).
			// Validation failures stay 400.
			if ( ( $result['failure'] ?? '' ) === 'not_found' ) {
				return new WP_Error( 'arm_rule_not_found', $result['error'], array( 'status' => 404 ) );
			}
			if ( ( $result['failure'] ?? '' ) === 'db_write' ) {
				return new WP_Error( 'arm_rule_persistence_error', $result['error'], array( 'status' => 500 ) );
			}
			if ( ( $result['failure'] ?? '' ) === 'db_read' ) {
				return new WP_Error( 'arm_rule_storage_unavailable', $result['error'], array( 'status' => 503 ) );
			}
			return new WP_Error( 'arm_rule_invalid', $result['error'], array( 'status' => 400 ) );
		}

		return new WP_REST_Response( $result, 201 );
	}

	public static function update_rule( WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$active = self::validated_is_active( $request );
		if ( $active instanceof WP_Error ) {
			return $active;
		}

		$data = self::extract_payload( $request );
		if ( null !== $active ) {
			$data['is_active'] = $active;
		}

		$result = RuleRepository::update( $id, $data );

		if ( isset( $result['error'] ) ) {
			// NOT-FOUND CONTRACT: GET and DELETE already answer 404 for a
			// missing rule; PUT must not collapse that into a 400 "invalid
			// request" — a missing resource is not invalid request data.
			// Validation stays 400; a database-write failure on an otherwise
			// valid request is a server-side problem and answers 500.
			if ( ( $result['failure'] ?? '' ) === 'not_found' ) {
				return new WP_Error( 'arm_rule_not_found', $result['error'], array( 'status' => 404 ) );
			}
			if ( ( $result['failure'] ?? '' ) === 'db_write' ) {
				return new WP_Error( 'arm_rule_persistence_error', $result['error'], array( 'status' => 500 ) );
			}
			if ( ( $result['failure'] ?? '' ) === 'db_read' ) {
				return new WP_Error( 'arm_rule_storage_unavailable', $result['error'], array( 'status' => 503 ) );
			}
			return new WP_Error( 'arm_rule_invalid', $result['error'], array( 'status' => 400 ) );
		}

		return new WP_REST_Response( $result, 200 );
	}

	public static function delete_rule( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id    = (int) $request->get_param( 'id' );
		$found = RuleRepository::find( $id );

		// AUD-16: a missing rule is a 404 with the SAME response envelope the
		// delete endpoint has always documented ({ deleted: false }) — the
		// frontend branches on that payload, so the status is corrected while
		// the shape is preserved. Unreadable storage is a 503, never a
		// fictitious "missing".
		if ( 'error' === $found['status'] ) {
			return new WP_Error(
				'arm_rule_storage_unavailable',
				__( 'خواندن قانون ممکن نشد؛ جدول قوانین در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		if ( 'missing' === $found['status'] ) {
			return new WP_REST_Response( array( 'deleted' => false ), 404 );
		}

		$rule = $found['rule'];

		// DATA-014: the repository's array contract distinguishes a genuine
		// database failure (500 — the delete did NOT happen and saying
		// otherwise in ANY status is dishonest) from the vanished-race
		// (404, same contract as the not-found pre-check above).
		$result = RuleRepository::delete( $id );

		if ( isset( $result['error'] ) ) {
			if ( ( $result['failure'] ?? '' ) === 'db_write' ) {
				return new WP_Error(
					'arm_rule_persistence_error',
					$result['error'],
					array( 'status' => 500 )
				);
			}
			// The vanished-race keeps the same documented 404 payload.
			return new WP_REST_Response( array( 'deleted' => false ), 404 );
		}

		$rule['conditions'] = json_decode( (string) $rule['conditions_json'], true );
		unset( $rule['conditions_json'] );

		$logged = AuditLogger::log(
			'delete_rule',
			'rule',
			(string) $id,
			$rule,
			null
		);

		// OWN-004: the rule itself is deleted, but a failed audit write must
		// not be reported as if the deletion were fully traceable. The
		// mutation response stays truthful ("deleted") while explicitly
		// flagging that the audit record did not land (diagnosable in the
		// PHP error log).
		$response = array( 'deleted' => true );
		if ( 0 === $logged ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'حذف قانون اعمال شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
		}

		return new WP_REST_Response( $response, 200 );
	}

	/**
	 * AUD-02: `is_active` is validated at the REST boundary with the shared
	 * strict contract, so a form-encoded "false" is FALSE rather than truthy.
	 *
	 * @return bool|null|WP_Error Null when the field was not submitted.
	 */
	private static function validated_is_active( WP_REST_Request $request ) {
		$raw = $request->get_param( 'is_active' );
		if ( null === $raw ) {
			return null;
		}

		$bool = InputValidator::boolean( $raw );
		if ( null === $bool ) {
			return new WP_Error(
				'arm_invalid_boolean',
				__( 'مقدار is_active باید بولین معتبر باشد (true/false یا 1/0).', 'synergy-role-manager' ),
				array( 'status' => 400, 'field' => 'is_active' )
			);
		}

		return $bool;
	}

	/**
	 * Extracts and defensively type-normalizes the payload. Values that
	 * arrive with the wrong JSON type are rejected with 400 (arrays where a
	 * string is expected, objects where an array is expected, etc.) BEFORE
	 * they can reach code that expects a specific PHP type.
	 */
	private static function extract_payload( WP_REST_Request $request ): array {
		$conditions = $request->get_param( 'conditions' );
		if ( ! is_array( $conditions ) ) {
			$conditions = array(); // Repository validation will emit the proper error.
		}

		$role_key = $request->get_param( 'role_key' );
		if ( ! is_string( $role_key ) ) {
			$role_key = is_scalar( $role_key ) ? (string) $role_key : '';
		}

		$priority = $request->get_param( 'priority' );
		// DATA-013: an unsubmitted priority is passed through as null so the
		// repository can distinguish "keep the existing priority" from
		// "reset to the default of 10". Forcing 10 here silently destroyed
		// the stored priority on every partial update that omitted the field.
		$priority = is_numeric( $priority ) ? (int) $priority : null;

		$match_logic = $request->get_param( 'match_logic' );
		$match_logic = is_string( $match_logic ) ? strtoupper( $match_logic ) : 'AND';
		$match_logic = in_array( $match_logic, array( 'AND', 'OR' ), true ) ? $match_logic : 'AND';

		$rule_action = $request->get_param( 'rule_action' );
		$rule_action = is_string( $rule_action ) ? strtolower( $rule_action ) : 'deny';
		$rule_action = in_array( $rule_action, array( 'allow', 'deny' ), true ) ? $rule_action : 'deny';

		$description = $request->get_param( 'description' );
		$description = is_scalar( $description ) ? (string) $description : '';

		return array(
			'rule_name'      => is_scalar( $request->get_param( 'rule_name' ) ) ? (string) $request->get_param( 'rule_name' ) : '',
			'description'    => $description,
			'role_key'       => $role_key,
			'capability_key' => is_scalar( $request->get_param( 'capability_key' ) ) ? (string) $request->get_param( 'capability_key' ) : '',
			'conditions'     => $conditions,
			'match_logic'    => $match_logic,
			'rule_action'    => $rule_action,
			// Boolean normalization happens centrally in the repository; here
			// we pass the raw param through for it to normalize.
			'is_active'      => $request->get_param( 'is_active' ),
			'priority'       => $priority,
		);
	}
}
