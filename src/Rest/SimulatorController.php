<?php
/**
 * REST endpoint for the Permission Simulator (v1.1.6).
 *
 * POST /simulator
 *
 * READ ONLY. The endpoint computes two decisions (current vs. hypothetical)
 * with the shared ContentAccessEvaluator and persists nothing. It requires
 * ARM_REQUIRED_CAPABILITY like every other route in this namespace.
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Access\PermissionSimulator;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SimulatorController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/simulator',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'simulate' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'subject_type' => array( 'required' => true, 'type' => 'string', 'enum' => array( 'role', 'user' ) ),
					'subject_key'  => array( 'required' => true, 'type' => 'string' ),
					'post_id'      => array( 'required' => false, 'type' => 'integer' ),
					'url'          => array( 'required' => false, 'type' => 'string' ),
					'hypothetical' => array( 'required' => false, 'type' => 'object' ),
				),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function simulate( WP_REST_Request $request ) {
		$result = PermissionSimulator::simulate(
			array(
				'subject_type' => (string) $request->get_param( 'subject_type' ),
				'subject_key'  => (string) $request->get_param( 'subject_key' ),
				'post_id'      => (int) $request->get_param( 'post_id' ),
				'url'          => is_scalar( $request->get_param( 'url' ) ) ? (string) $request->get_param( 'url' ) : '',
				'hypothetical' => $request->get_param( 'hypothetical' ),
			)
		);

		if ( ! $result['success'] ) {
			$messages = array(
				'invalid_subject' => __( 'نقش یا کاربر انتخاب‌شده معتبر نیست.', 'synergy-role-manager' ),
				'invalid_target'  => __( 'محتوا یا نشانی انتخاب‌شده معتبر نیست. یک شناسه محتوا یا نشانی همین سایت وارد کنید.', 'synergy-role-manager' ),
			);

			$code = (string) $result['error'];

			return new WP_Error(
				'arm_simulator_' . $code,
				$messages[ $code ] ?? __( 'درخواست نامعتبر است.', 'synergy-role-manager' ),
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response( $result['result'], 200 );
	}
}
