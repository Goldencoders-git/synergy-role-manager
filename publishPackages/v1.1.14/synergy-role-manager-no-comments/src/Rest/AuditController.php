<?php
/**
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Audit\RollbackService;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AuditController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/audit',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_entries' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/audit/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_entry' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/audit/(?P<id>\d+)/rollback',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rollback' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);
	}

	public static function list_entries( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ?: 20 ) );

		$filters = array();
		if ( $request->get_param( 'object_type' ) ) {
			$filters['object_type'] = sanitize_key( $request->get_param( 'object_type' ) );
		}
		if ( $request->get_param( 'user_id' ) ) {
			$filters['user_id'] = (int) $request->get_param( 'user_id' );
		}

		$is_rolled_back = $request->get_param( 'is_rolled_back' );
		if ( null !== $is_rolled_back && '' !== $is_rolled_back ) {
			if ( ! is_numeric( (string) $is_rolled_back ) || ! in_array( (int) $is_rolled_back, array( 0, 1 ), true ) ) {
				return new WP_Error(
					'arm_invalid_params',
					__( 'مقدار is_rolled_back باید 0 یا 1 باشد.', 'synergy-role-manager' ),
					array( 'status' => 400 )
				);
			}
			$filters['is_rolled_back'] = (int) $is_rolled_back;
		}

		$result = AuditLogger::get_entries( $page, $per_page, $filters );

		if ( null === $result ) {
			return new WP_Error(
				'arm_audit_storage_failed',
				__( 'خواندن لاگ تغییرات ممکن نشد؛ جدول مربوطه در پایگاه داده در دسترس نیست. دوباره تلاش کنید و وضعیت لاگ خطای سرور را بررسی کنید.', 'synergy-role-manager' ),
				array( 'status' => 500 )
			);
		}

		foreach ( $result['items'] as &$item ) {
			$item['rollbackable'] = AuditLogger::is_rollbackable_action( (string) ( $item['action_type'] ?? '' ) );
		}
		unset( $item );

		return new WP_REST_Response( $result, 200 );
	}

	public static function get_entry( WP_REST_Request $request ) {
		$id    = (int) $request->get_param( 'id' );
		$found = AuditLogger::get_entry_status( $id );

		if ( 'error' === $found['status'] ) {
			return new WP_Error(
				'arm_audit_storage_failed',
				__( 'خواندن لاگ تغییرات ممکن نشد؛ جدول مربوطه در پایگاه داده در دسترس نیست. دوباره تلاش کنید و وضعیت لاگ خطای سرور را بررسی کنید.', 'synergy-role-manager' ),
				array( 'status' => 500 )
			);
		}
		if ( 'missing' === $found['status'] ) {
			return new WP_Error( 'arm_audit_not_found', __( 'رکورد یافت نشد.', 'synergy-role-manager' ), array( 'status' => 404 ) );
		}

		$entry = $found['entry'];

		$entry['rollbackable'] = AuditLogger::is_rollbackable_action( (string) ( $entry['action_type'] ?? '' ) );

		return new WP_REST_Response( $entry, 200 );
	}

	/**
 * @param string $failure Failure kind from RollbackService.
 * @return int
 */
	private static function rollback_status( string $failure ): int {
		switch ( $failure ) {
			case 'storage':
				return 503;
			case 'not_found':
				return 404;
			case 'conflict':
				return 409;
			case 'forbidden':
				return 403;
			default:
				return 400;
		}
	}

	public static function rollback( WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = RollbackService::rollback( $id );

		if ( empty( $result['success'] ) ) {
			$failure = (string) ( $result['failure'] ?? 'invalid_input' );

			return new WP_Error(
				'arm_rollback_failed',
				$result['message'],
				array(
					'status'  => self::rollback_status( $failure ),
					'failure' => $failure,
				)
			);
		}

		return new WP_REST_Response( $result, 200 );
	}
}
