<?php
/**
 * REST endpoints for the Access Inspector.
 *
 * POST /access-inspector          - inspect one URL for one role/user
 * POST /access-inspector/compare  - inspect one URL for every role
 *
 * Requires ARM_REQUIRED_CAPABILITY (manage_options).
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Inspector\AccessInspector;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class InspectorController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/access-inspector',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'inspect' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'url'          => array( 'required' => true, 'type' => 'string' ),
					'subject_type' => array( 'required' => true, 'type' => 'string', 'enum' => array( 'role', 'user' ) ),
					'subject_key'  => array( 'required' => true, 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/access-inspector/compare',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'compare' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'url' => array( 'required' => true, 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function inspect( WP_REST_Request $request ) {
		$result = AccessInspector::inspect(
			array(
				'url'          => (string) $request->get_param( 'url' ),
				'subject_type' => (string) $request->get_param( 'subject_type' ),
				'subject_key'  => (string) $request->get_param( 'subject_key' ),
			)
		);

		if ( ! $result['success'] ) {
			return self::error( (string) $result['error'] );
		}

		return new WP_REST_Response( $result['result'], 200 );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function compare( WP_REST_Request $request ) {
		$result = AccessInspector::compare_roles( (string) $request->get_param( 'url' ) );

		if ( ! $result['success'] ) {
			return self::error( (string) $result['error'] );
		}

		return new WP_REST_Response( $result['items'], 200 );
	}

	/**
	 * @param string $code Inspector error code.
	 * @return WP_Error
	 */
	private static function error( string $code ): WP_Error {
		$messages = array(
			'invalid_url'    => array(
				__( 'نشانی وارد‌شده معتبر نیست. یک URL کامل با http یا https وارد کنید.', 'synergy-role-manager' ),
				400,
			),
			'external_url'   => array(
				__( 'این نشانی به این سایت تعلق ندارد. فقط نشانی‌های همین سایت را می‌توان بررسی کرد.', 'synergy-role-manager' ),
				400,
			),
			'invalid_subject' => array(
				__( 'نقش یا کاربر انتخاب‌شده معتبر نیست.', 'synergy-role-manager' ),
				400,
			),
		);

		$entry = $messages[ $code ] ?? array( __( 'درخواست نامعتبر است.', 'synergy-role-manager' ), 400 );

		return new WP_Error( 'arm_inspector_' . $code, $entry[0], array( 'status' => $entry[1] ) );
	}
}
