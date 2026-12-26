<?php
/**
 * REST endpoints for Role Lifecycle Management.
 *
 * GET  /lifecycles                     - list time-limited assignments
 * POST /lifecycles                     - assign a role for a duration/date
 * POST /lifecycles/{id}/renew          - renew or extend an assignment
 * POST /lifecycles/{id}/cancel         - cancel and remove the managed role
 * GET  /lifecycles/{id}/events         - lifecycle history
 * GET  /lifecycles/users               - user picker (id, login, name)
 * GET  /lifecycles/settings            - expiration behavior + expiring window
 * POST /lifecycles/sweep               - run the expiration sweep now
 *
 * Every route requires ARM_REQUIRED_CAPABILITY (manage_options), like every
 * other route of the plugin.
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Lifecycle\RoleLifecycleRepository;
use SynergyRoleManager\Lifecycle\RoleLifecycleService;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LifecycleController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/lifecycles/users',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_users' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'search'   => array( 'required' => false, 'type' => 'string' ),
					'page'     => array( 'required' => false, 'type' => 'integer', 'minimum' => 1 ),
					'per_page' => array( 'required' => false, 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/lifecycles/settings',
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

		register_rest_route(
			$namespace,
			'/lifecycles/sweep',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'sweep' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/lifecycles',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_assignments' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_assignment' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
					'args'                => array(
						'user_id'       => array( 'required' => true, 'type' => 'integer' ),
						'role_key'      => array( 'required' => true, 'type' => 'string' ),
						'duration_days' => array( 'required' => false, 'type' => 'integer' ),
						'expires_at'    => array( 'required' => false, 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/lifecycles/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( __CLASS__, 'cancel_assignment' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/lifecycles/(?P<id>\d+)/renew',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'renew_assignment' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'duration_days' => array( 'required' => false, 'type' => 'integer' ),
					'expires_at'    => array( 'required' => false, 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/lifecycles/(?P<id>\d+)/events',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_events' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function list_assignments( WP_REST_Request $request ): WP_REST_Response {
		$args = array();

		$user_id = $request->get_param( 'user_id' );
		if ( null !== $user_id && '' !== $user_id ) {
			$args['user_id'] = (int) $user_id;
		}

		$role_key = $request->get_param( 'role_key' );
		if ( is_string( $role_key ) && '' !== $role_key ) {
			$args['role_key'] = $role_key;
		}

		$status = $request->get_param( 'status' );
		if ( in_array( $status, array( 'active', 'cancelled' ), true ) ) {
			$args['status'] = $status;
		}

		return new WP_REST_Response(
			array(
				'items'    => RoleLifecycleService::list_assignments( $args ),
				'behavior' => RoleLifecycleService::behavior(),
				'expiring_days' => RoleLifecycleService::expiring_days(),
			),
			200
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_assignment( WP_REST_Request $request ) {
		$result = RoleLifecycleService::assign( self::payload( $request ) );

		if ( ! $result['success'] ) {
			return self::error( (string) $result['error'] );
		}

		$request_id = (int) $result['id'];

		return new WP_REST_Response(
			array(
				'id'         => $request_id,
				'expires_at' => (string) $result['expires_at'],
				'assignment' => self::present_one( $request_id ),
			),
			201
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function renew_assignment( WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = RoleLifecycleService::renew( $id, self::payload( $request ) );

		if ( ! $result['success'] ) {
			return self::error( (string) $result['error'] );
		}

		return new WP_REST_Response(
			array(
				'id'         => $id,
				'expires_at' => (string) $result['expires_at'],
				'assignment' => self::present_one( $id ),
			),
			200
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel_assignment( WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = RoleLifecycleService::cancel( $id );

		if ( ! $result['success'] ) {
			return self::error( (string) $result['error'] );
		}

		return new WP_REST_Response(
			array(
				'id'           => $id,
				'role_removed' => ! empty( $result['role_removed'] ),
				'assignment'   => self::present_one( $id ),
			),
			200
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function list_events( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );

		if ( ! RoleLifecycleRepository::find( $id ) ) {
			return new WP_Error(
				'arm_lifecycle_not_found',
				__( 'این تخصیص نقش یافت نشد.', 'synergy-role-manager' ),
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( RoleLifecycleService::events( $id ), 200 );
	}

	/**
	 * Paginated user picker search (SRM-1115-010).
	 *
	 * Response: `{items, total, page, per_page, pages, has_more}`.
	 *
	 * @return WP_REST_Response
	 */
	public static function list_users( WP_REST_Request $request ): WP_REST_Response {
		$search = $request->get_param( 'search' );

		$page_param = $request->get_param( 'page' );
		$page       = null === $page_param || '' === $page_param
			? 1
			: ( InputValidator::bounded_int( $page_param, 1, 100000 ) ?? 1 );

		$per_page_param = $request->get_param( 'per_page' );
		$per_page       = null === $per_page_param || '' === $per_page_param
			? 50
			: ( InputValidator::bounded_int( $per_page_param, 1, 100 ) ?? 50 );

		return new WP_REST_Response(
			RoleLifecycleService::search_users_page( is_string( $search ) ? $search : '', $page, $per_page ),
			200
		);
	}

	/**
	 * @return WP_REST_Response
	 */
	public static function get_settings(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'behavior'      => RoleLifecycleService::behavior(),
				'expiring_days' => RoleLifecycleService::expiring_days(),
				'behaviors'     => array( RoleLifecycleService::BEHAVIOR_REMOVE, RoleLifecycleService::BEHAVIOR_RESTORE ),
			),
			200
		);
	}

	/**
	 * Updates the expiration behavior and the "expiring soon" window.
	 *
	 * Only the two documented behavior values are accepted; anything else is
	 * rejected rather than coerced, so a typo cannot silently change what
	 * happens to a user's role.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function update_settings( WP_REST_Request $request ) {
		$behavior = $request->get_param( 'behavior' );
		$days     = $request->get_param( 'expiring_days' );

		// SRM-1115-011: validate BOTH fields before persisting anything, so an
		// invalid second field can never leave the first one half-applied.
		$validated_behavior = null;
		if ( null !== $behavior ) {
			if ( ! in_array( $behavior, array( RoleLifecycleService::BEHAVIOR_REMOVE, RoleLifecycleService::BEHAVIOR_RESTORE ), true ) ) {
				return new WP_Error(
					'arm_lifecycle_invalid_behavior',
					__( 'رفتار انقضا معتبر نیست.', 'synergy-role-manager' ),
					array( 'status' => 400 )
				);
			}
			$validated_behavior = (string) $behavior;
		}

		$validated_days = null;
		if ( null !== $days ) {
			$validated_days = InputValidator::bounded_int( $days, 0, 90 );
			if ( null === $validated_days ) {
				return new WP_Error(
					'arm_lifecycle_invalid_days',
					__( 'بازهٔ هشدار باید عددی بین ۰ و ۹۰ روز باشد.', 'synergy-role-manager' ),
					array( 'status' => 400 )
				);
			}
		}

		// Persist only values that actually change. update_option() returns
		// false both for an unchanged value and for a failed write, so compare
		// against the effective current value first and treat false as a real
		// storage failure when a change was requested.
		$writes = array();

		if ( null !== $validated_behavior && $validated_behavior !== RoleLifecycleService::behavior() ) {
			$writes[] = array(
				'option' => RoleLifecycleService::OPTION_BEHAVIOR,
				'value'  => $validated_behavior,
				'old'    => RoleLifecycleService::behavior(),
			);
		}

		if ( null !== $validated_days && (int) $validated_days !== RoleLifecycleService::expiring_days() ) {
			$writes[] = array(
				'option' => RoleLifecycleService::OPTION_EXPIRING_DAYS,
				'value'  => (int) $validated_days,
				'old'    => RoleLifecycleService::expiring_days(),
			);
		}

		$applied = array();
		foreach ( $writes as $write ) {
			$result = update_option( $write['option'], $write['value'] );
			if ( false === $result ) {
				// Compensating rollback: restore any option already changed in
				// this request so a failed pair never persists partially.
				foreach ( array_reverse( $applied ) as $previous ) {
					update_option( $previous['option'], $previous['old'] );
				}
				return new WP_Error(
					'arm_lifecycle_settings_write_failed',
					__( 'ذخیرهٔ تنظیمات چرخهٔ عمر نقش ناموفق بود.', 'synergy-role-manager' ),
					array( 'status' => 500 )
				);
			}
			$applied[] = $write;
		}

		return self::get_settings();
	}

	/**
	 * Runs the sweep immediately (administrator action).
	 *
	 * @return WP_REST_Response
	 */
	public static function sweep(): WP_REST_Response {
		return new WP_REST_Response( RoleLifecycleService::process_expired(), 200 );
	}

	// -----------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------

	/**
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private static function payload( WP_REST_Request $request ): array {
		$data = array();

		$user_id = $request->get_param( 'user_id' );
		if ( null !== $user_id ) {
			$validated = InputValidator::bounded_int( $user_id, 1, PHP_INT_MAX );
			if ( null !== $validated ) {
				$data['user_id'] = $validated;
			}
		}

		$role_key = $request->get_param( 'role_key' );
		if ( is_string( $role_key ) ) {
			$data['role_key'] = sanitize_key( $role_key ) === $role_key ? $role_key : $role_key;
			$data['role_key'] = trim( $role_key );
		}

		$duration = $request->get_param( 'duration_days' );
		if ( null !== $duration && '' !== $duration ) {
			// Keep the raw scalar here; RoleLifecycleService::resolve_expiry()
			// performs the strict whole-number 1..3650 validation (F-16).
			$data['duration_days'] = $duration;
		}

		$expires_at = $request->get_param( 'expires_at' );
		if ( is_string( $expires_at ) && '' !== trim( $expires_at ) ) {
			$data['expires_at'] = trim( $expires_at );
		}

		return $data;
	}

	/**
	 * @param int $id Assignment ID.
	 * @return array|null
	 */
	private static function present_one( int $id ): ?array {
		$row = RoleLifecycleRepository::find( $id );

		return $row ? RoleLifecycleService::present( $row ) : null;
	}

	/**
	 * @param string $code Service error code.
	 * @return WP_Error
	 */
	private static function error( string $code ): WP_Error {
		$messages = array(
			'invalid_user'       => array( __( 'کاربر انتخاب‌شده وجود ندارد.', 'synergy-role-manager' ), 400 ),
			'invalid_role'       => array( __( 'نقش انتخاب‌شده وجود ندارد.', 'synergy-role-manager' ), 400 ),
			'protected_role'     => array( __( 'این نقش محافظت‌شده است و از طریق چرخهٔ عمر قابل تخصیص یا حذف نیست.', 'synergy-role-manager' ), 403 ),
			'forbidden'          => array( __( 'شما اجازهٔ مدیریت نقش‌های کاربران را ندارید.', 'synergy-role-manager' ), 403 ),
			'invalid_expiry'     => array( __( 'مدت یا تاریخ انقضا نامعتبر است (تاریخ باید در آینده باشد).', 'synergy-role-manager' ), 400 ),
			'already_assigned'   => array( __( 'برای این کاربر یک تخصیص فعال از همین نقش وجود دارد؛ آن را تمدید کنید.', 'synergy-role-manager' ), 409 ),
			'not_found'          => array( __( 'این تخصیص نقش یافت نشد.', 'synergy-role-manager' ), 404 ),
			'not_active'         => array( __( 'این تخصیص دیگر فعال نیست.', 'synergy-role-manager' ), 409 ),
			'conflict'           => array( __( 'این تخصیص هم‌زمان توسط درخواست دیگری تغییر کرد؛ دوباره تلاش کنید.', 'synergy-role-manager' ), 409 ),
			'user_update_failed' => array( __( 'به‌روزرسانی نقش‌های کاربر ناموفق بود.', 'synergy-role-manager' ), 500 ),
			'role_remove_failed' => array( __( 'حذف نقش از کاربر ناموفق بود؛ تخصیص فعال باقی ماند و می‌توانید دوباره تلاش کنید.', 'synergy-role-manager' ), 500 ),
			'db_write'           => array( __( 'ذخیره در پایگاه داده ناموفق بود.', 'synergy-role-manager' ), 500 ),
		);

		$entry = $messages[ $code ] ?? array( __( 'درخواست نامعتبر است.', 'synergy-role-manager' ), 400 );

		return new WP_Error( 'arm_lifecycle_' . $code, $entry[0], array( 'status' => $entry[1] ) );
	}
}
