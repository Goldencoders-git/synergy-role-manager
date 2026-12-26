<?php
/**
 * REST endpoints for the Audit Log view and Rollback action.
 *
 * GET  /audit                 - paginated audit log entries (with filters)
 * GET  /audit/{id}            - single audit entry detail
 * POST /audit/{id}/rollback   - rolls back a single audit entry
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Audit\RollbackService;
use SynergyRoleManager\Licensing\LicenseManager;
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
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		$page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ?: 20 ) );

		$filters = array();
		if ( $request->get_param( 'object_type' ) ) {
			$filters['object_type'] = sanitize_key( $request->get_param( 'object_type' ) );
		}
		if ( $request->get_param( 'user_id' ) ) {
			$filters['user_id'] = (int) $request->get_param( 'user_id' );
		}

		// DATA-015: the documented-but-unreachable is_rolled_back filter is
		// now part of the REST contract. Both states are accepted: 1 = only
		// already-rolled-back entries, 0 = only entries whose rollback is
		// still pending. Any other value is a client error, not a silent
		// "filter ignored" — the previous truthiness guard made the 0 case
		// impossible to express at all.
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

		// DATA-010: null means the audit storage failed — this is never a
		// valid empty page. A 200 with { items: [], total: 0 } on a broken
		// table would present a failed read to the operator as "the audit
		// log is empty", erasing the exact record trail the plugin exists
		// to keep. A server-side 500 with a diagnosable message keeps the
		// failure honest.
		if ( null === $result ) {
			return new WP_Error(
				'arm_audit_storage_failed',
				__( 'خواندن لاگ تغییرات ممکن نشد؛ جدول مربوطه در پایگاه داده در دسترس نیست. دوباره تلاش کنید و وضعیت لاگ خطای سرور را بررسی کنید.', 'synergy-role-manager' ),
				array( 'status' => 500 )
			);
		}

		// DATA-005: underline which entries actually support rollback, so
		// the UI can stop offering actions the service will always refuse:
		// only role/capability mutations recorded by this plugin are
		// rollbackable ('rollback' entries and rule-builder events are never
		// rollback targets).
		foreach ( $result['items'] as &$item ) {
			$item['rollbackable'] = AuditLogger::is_rollbackable_action( (string) ( $item['action_type'] ?? '' ) );
		}
		unset( $item );

		return new WP_REST_Response( $result, 200 );
	}

	public static function get_entry( WP_REST_Request $request ) {
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		$id    = (int) $request->get_param( 'id' );
		$found = AuditLogger::get_entry_status( $id );

		// DATA-010: missing (404) and storage-failed (500) are distinct
		// outcomes — a genuine "record not found" must not cover a broken
		// audit table, and a broken table must not read as "no such record".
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
		// DATA-005: mirrors the list contract on the single-entry endpoint.
		$entry['rollbackable'] = AuditLogger::is_rollbackable_action( (string) ( $entry['action_type'] ?? '' ) );

		return new WP_REST_Response( $entry, 200 );
	}

	/**
	 * AUD-05: the rollback response carries a machine-readable failure kind;
	 * map it to the status that actually describes the outcome. A storage
	 * failure is a server problem (503) and must never be reported as a 400
	 * client error; a missing entry is 404; an already-rolled-back entry is
	 * a 409 conflict; a refused protected/foreign role is 403.
	 *
	 * @param string $failure Failure kind from RollbackService.
	 * @return int
	 */
	private static function rollback_status( string $failure ): int {
		switch ( $failure ) {
			case 'license':
				return 403;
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
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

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

		// AUD-06: the primary outcome is preserved. A failed audit write is
		// reported truthfully via audit_logged = false (the rollback itself
		// succeeded and is NOT turned into an error).
		return new WP_REST_Response( $result, 200 );
	}
}
