<?php
/**
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Core\InputValidator;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsController {

	const OPTION_KEY = 'arm_settings';

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/settings',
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
	}

	public static function get_settings( WP_REST_Request $request ): WP_REST_Response {
		$stored   = get_option( self::OPTION_KEY, array() );
		$settings = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );

		return new WP_REST_Response( $settings, 200 );
	}

	/**
 * @return WP_REST_Response|WP_Error
 */
	public static function update_settings( WP_REST_Request $request ) {
		$stored = get_option( self::OPTION_KEY, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$current = wp_parse_args( $stored, self::defaults() );
		$candidate = $current;

		foreach ( array( 'backtrace_log_retention_days', 'snapshot_retention_days' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null === $value ) {
				continue;
			}
			$validated = InputValidator::bounded_int( $value, 0, InputValidator::MAX_RETENTION_DAYS );
			if ( null === $validated ) {
				return new WP_Error(
					'arm_invalid_settings',
					sprintf(

						__( 'مقدار «%1$s» باید عدد صحیح بین ۰ و %2$d باشد.', 'synergy-role-manager' ),
						$key,
						InputValidator::MAX_RETENTION_DAYS
					),
					array( 'status' => 400, 'field' => $key )
				);
			}
			$candidate[ $key ] = $validated;
		}

		$value = $request->get_param( 'enable_backtrace_tracking' );
		if ( null !== $value ) {
			$validated = InputValidator::boolean( $value );
			if ( null === $validated ) {
				return new WP_Error(
					'arm_invalid_settings',
					__( 'مقدار «فعال‌سازی ردیابی» باید بولین معتبر باشد (true/false یا 1/0).', 'synergy-role-manager' ),
					array( 'status' => 400, 'field' => 'enable_backtrace_tracking' )
				);
			}
			$candidate['enable_backtrace_tracking'] = $validated;
		}

		if ( $candidate === $current ) {
			$candidate['changed'] = false;
			return new WP_REST_Response( $candidate, 200 );
		}

		$updated = update_option( self::OPTION_KEY, $candidate );

		$persisted = get_option( self::OPTION_KEY, array() );
		$persisted = is_array( $persisted ) ? $persisted : array();
		$persisted = wp_parse_args( $persisted, self::defaults() );

		if ( $persisted !== $candidate ) {
			error_log(
				'[synergy-role-manager] Settings update did not persist (update_option returned '
				. var_export( $updated, true ) . '); the stored settings still differ from the submitted values.'
			);
			return new WP_Error(
				'arm_settings_storage_failed',
				__( 'ذخیرهٔ تنظیمات در پایگاه‌داده ناموفق بود؛ تغییرات اعمال نشد.', 'synergy-role-manager' ),
				array( 'status' => 500 )
			);
		}

		$candidate['changed'] = true;

		return new WP_REST_Response( $candidate, 200 );
	}

	/**
 * @return array
 */
	private static function defaults(): array {
		return array(
			'backtrace_log_retention_days' => 30,
			'snapshot_retention_days'      => 90,
			'enable_backtrace_tracking'    => true,
		);
	}
}
