<?php
/**
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Core\ProtectedTargets;
use SynergyRoleManager\Tracking\AttributionResolver;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RolesController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/roles',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_roles' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_role' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
					'args'                => array(
						'role_key'     => array( 'required' => true, 'type' => 'string' ),
						'display_name' => array( 'required' => true, 'type' => 'string' ),
						'capabilities' => array( 'required' => false, 'type' => 'object' ),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/roles/(?P<role_key>[a-zA-Z0-9_\-]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_role' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( __CLASS__, 'update_role' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete_role' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
			)
		);
	}

	public static function list_roles( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wp_roles;
		$wp_roles = null;
		$roles    = wp_roles();

		$role_rows = isset( $roles->roles ) && is_array( $roles->roles ) ? $roles->roles : array();
		$counts    = self::user_counts_by_role();

		$data = array();
		foreach ( $role_rows as $key => $role ) {
			$data[] = array(
				'role_key'      => $key,
				'display_name'  => $role['name'],
				'capability_count' => isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? count( array_filter( $role['capabilities'] ) ) : 0,
				'user_count'    => (int) ( $counts[ $key ] ?? 0 ),
			);
		}

		$per_page = $request->get_param( 'per_page' );
		if ( null !== $per_page && '' !== $per_page ) {
			if ( ! is_numeric( (string) $per_page ) || (int) $per_page < 1 ) {
				return new WP_Error(
					'arm_invalid_params',
					__( 'مقدار per_page باید عددی مثبت باشد.', 'synergy-role-manager' ),
					array( 'status' => 400 )
				);
			}
			$per_page = min( 100, (int) $per_page );
			$page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
			$data     = array_slice( $data, ( $page - 1 ) * $per_page, $per_page );
		}

		return new WP_REST_Response( $data, 200 );
	}

	/**
 * @return array<string,int>
 */
	private static function user_counts_by_role(): array {
		$counts = array();

		$total = function_exists( 'count_users' ) ? count_users() : null;
		if ( is_array( $total ) && isset( $total['avail_roles'] ) && is_array( $total['avail_roles'] ) ) {
			foreach ( $total['avail_roles'] as $role_key => $count ) {
				$counts[ (string) $role_key ] = (int) $count;
			}
			return $counts;
		}

		$roles = isset( wp_roles()->roles ) && is_array( wp_roles()->roles ) ? wp_roles()->roles : array();
		foreach ( array_keys( $roles ) as $role_key ) {
			$query = new \WP_User_Query(
				array(
					'role'   => $role_key,
					'fields' => 'ID',
					'number' => 1,
				)
			);
			$counts[ (string) $role_key ] = (int) $query->get_total();
		}

		return $counts;
	}

	public static function get_role( WP_REST_Request $request ) {
		$role_key = $request->get_param( 'role_key' );
		$role     = get_role( $role_key );

		if ( ! $role ) {
			return new WP_Error( 'arm_role_not_found', __( 'نقش یافت نشد.', 'synergy-role-manager' ), array( 'status' => 404 ) );
		}

		global $wp_roles;
		$display_name = $wp_roles->role_names[ $role_key ] ?? $role_key;

		return new WP_REST_Response(
			array(
				'role_key'     => $role_key,
				'display_name' => $display_name,
				'capabilities' => $role->capabilities,
			),
			200
		);
	}

	public static function create_role( WP_REST_Request $request ) {
		$role_key     = $request->get_param( 'role_key' );
		$display_name = sanitize_text_field( $request->get_param( 'display_name' ) );

		$validated_caps = InputValidator::capability_map( $request->get_param( 'capabilities' ) );
		if ( ! $validated_caps['valid'] ) {
			return new WP_Error( 'arm_invalid_params', $validated_caps['error'], array( 'status' => 400 ) );
		}
		$capabilities = $validated_caps['capabilities'];

		if ( ! is_string( $role_key ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $role_key ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش نامعتبر است.', 'synergy-role-manager' ), array( 'status' => 400 ) );
		}

		if ( empty( $display_name ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش و نام نمایشی الزامی هستند.', 'synergy-role-manager' ), array( 'status' => 400 ) );
		}

		if ( get_role( $role_key ) ) {
			return new WP_Error( 'arm_role_exists', __( 'نقشی با این کلید از قبل وجود دارد.', 'synergy-role-manager' ), array( 'status' => 409 ) );
		}

		$created_role = add_role( $role_key, $display_name, $capabilities );

		if ( ! $created_role ) {
			return new WP_Error( 'arm_role_exists', __( 'نقشی با این کلید از قبل وجود دارد.', 'synergy-role-manager' ), array( 'status' => 409 ) );
		}

		OwnedRoleRegistry::register( $role_key, $display_name );

		$generation = OwnedRoleRegistry::establish_generation( $role_key );
		if ( null === $generation ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Role creation rolled back: ownership/generation evidence for "%s" could not be persisted into %s or the role entry. The newly created role was removed; nothing was adopted.',
					$role_key,
					OwnedRoleRegistry::OPTION
				)
			);
			remove_role( $role_key );

			OwnedRoleRegistry::unregister( $role_key );

			return new WP_Error(
				'arm_role_registration_failed',
				__( 'ایجاد نقش با موفقیت ثبت نشد و تغییرات بازگردانده شد. لطفاً دوباره تلاش کنید.', 'synergy-role-manager' ),
				array( 'status' => 500 )
			);
		}

		AttributionResolver::record_arm_created_role( $role_key );

		$audit_logged = AuditLogger::log(
			'create_role',
			'role',
			$role_key,
			null,
			array(
				'display_name' => $display_name,
				'capabilities' => $capabilities,

				'identity_fingerprint' => OwnedRoleRegistry::role_fingerprint( $display_name, $capabilities ),
				'generation_token'     => $generation,
			)
		);

		$response = array( 'role_key' => $role_key, 'display_name' => $display_name );
		if ( 0 === $audit_logged ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'نقش ایجاد شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
		}

		return new WP_REST_Response( $response, 201 );
	}

	public static function update_role( WP_REST_Request $request ) {
		$role_key = $request->get_param( 'role_key' );
		if ( ! is_string( $role_key ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $role_key ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش نامعتبر است.', 'synergy-role-manager' ), array( 'status' => 400 ) );
		}

		$role = get_role( $role_key );

		if ( ! $role ) {
			return new WP_Error( 'arm_role_not_found', __( 'نقش یافت نشد.', 'synergy-role-manager' ), array( 'status' => 404 ) );
		}

		if ( ! OwnedRoleRegistry::owns( $role_key ) ) {
			return new WP_Error(
				'arm_not_role_owner',
				__( 'این نقش توسط این افزونه ساخته نشده است؛ تغییر آن مجاز نیست.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		global $wp_roles;
		$before = array(
			'display_name' => $wp_roles->role_names[ $role_key ] ?? $role_key,
			'capabilities' => $role->capabilities,
		);

		$display_name_param = $request->get_param( 'display_name' );
		$renamed   = false;
		$new_name  = null;
		if ( ! empty( $display_name_param ) && is_string( $display_name_param ) ) {
			$new_name = sanitize_text_field( $display_name_param );
			if ( '' !== $new_name && $new_name !== $before['display_name'] ) {
				$renamed = true;
			}
		}

		$raw_capabilities = $request->get_param( 'capabilities' );
		$caps_submitted   = is_array( $raw_capabilities );
		$capabilities     = array();
		$caps_changed     = false;

		if ( $caps_submitted ) {
			$validated = InputValidator::capability_map( $raw_capabilities );
			if ( ! $validated['valid'] ) {
				return new WP_Error( 'arm_invalid_params', $validated['error'], array( 'status' => 400 ) );
			}
			$capabilities = $validated['capabilities'];
		}
		$caps_before  = array();
		$caps_after   = array();

		if ( $caps_submitted ) {

			foreach ( $role->capabilities as $existing_cap => $granted ) {
				if ( ! array_key_exists( $existing_cap, $capabilities ) || (bool) $capabilities[ $existing_cap ] !== (bool) $granted ) {
					$caps_before[ $existing_cap ] = (bool) $granted;
					$caps_after[ $existing_cap ]  = array_key_exists( $existing_cap, $capabilities ) ? (bool) $capabilities[ $existing_cap ] : null;
				}
			}
			foreach ( $capabilities as $cap_key => $granted ) {
				if ( ! is_string( $cap_key ) || ! preg_match( '/^[A-Za-z0-9_.\-]{1,191}$/', $cap_key ) ) {

					return new WP_Error(
						'arm_invalid_params',
						sprintf(

							__( 'کلید قابلیت نامعتبر است: %s', 'synergy-role-manager' ),
							sanitize_text_field( is_scalar( $cap_key ) ? $cap_key : '' )
						),
						array( 'status' => 400 )
					);
				}
				if ( ! array_key_exists( $cap_key, $role->capabilities ) && (bool) $granted ) {
					$caps_before[ $cap_key ] = null;
					$caps_after[ $cap_key ]  = true;
				}
			}

			if ( ! empty( $caps_before ) ) {

				if ( ProtectedTargets::is_protected_role( $role_key ) ) {
					foreach ( $caps_before as $cap => $was ) {

						// the key (WP's add_cap($cap, false) denies it), so

						if ( true === $was && ( null === $caps_after[ $cap ] || false === $caps_after[ $cap ] ) ) {

							return new WP_Error(
								'arm_protected_role',
								__( 'حذف قابلیت از نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
								array( 'status' => 403 )
							);
						}
					}
				}
				$caps_changed = true;
			}
		}

		if ( $renamed ) {
			$wp_roles->role_names[ $role_key ]    = $new_name;
			$wp_roles->roles[ $role_key ]['name'] = $new_name;

			if ( false === update_option( $wp_roles->role_key, $wp_roles->roles ) ) {
				return new WP_Error(
					'arm_rename_persistence_error',
					__( 'ثبت نام جدید نقش در پایگاه‌داده ناموفق بود؛ تغییر ذخیره نشد.', 'synergy-role-manager' ),
					array( 'status' => 500 )
				);
			}
		}

		if ( $caps_changed ) {
			foreach ( $role->capabilities as $existing_cap => $granted ) {
				if ( ! array_key_exists( $existing_cap, $capabilities ) ) {
					$role->remove_cap( $existing_cap );
				}
			}
			foreach ( $capabilities as $cap_key => $granted ) {
				$role->add_cap( $cap_key, (bool) $granted );
			}
		}

		$audit_failure = false;
		if ( $renamed ) {
			if ( 0 === AuditLogger::log(
				'rename_role',
				'role',
				$role_key,
				array( 'display_name' => $before['display_name'] ),
				array( 'display_name' => $wp_roles->role_names[ $role_key ] )
			) ) {
				$audit_failure = true;
			}
		}

		if ( $caps_changed ) {
			if ( 0 === AuditLogger::log(
				'update_role_caps',
				'role',
				$role_key,
				array( 'capabilities' => $caps_before ),
				array( 'capabilities' => $caps_after )
			) ) {
				$audit_failure = true;
			}
		} elseif ( ! $renamed ) {

				return new WP_REST_Response( array( 'role_key' => $role_key, 'changed' => false ), 200 );
			}

		$response = array( 'role_key' => $role_key, 'changed' => true );
		if ( $audit_failure ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'تغییر اعمال شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
		}
		return new WP_REST_Response( $response, 200 );
	}

	public static function delete_role( WP_REST_Request $request ) {
		$role_key = $request->get_param( 'role_key' );
		$role     = get_role( $role_key );

		if ( ! $role ) {
			return new WP_Error( 'arm_role_not_found', __( 'نقش یافت نشد.', 'synergy-role-manager' ), array( 'status' => 404 ) );
		}

		if ( ProtectedTargets::is_protected_role( (string) $role_key ) ) {
			return new WP_Error( 'arm_protected_role', __( 'نقش مدیر کل قابل حذف نیست.', 'synergy-role-manager' ), array( 'status' => 403 ) );
		}

		$user_count = self::count_users_with_role( $role_key );
		if ( $user_count > 0 ) {
			return new WP_Error(
				'arm_role_in_use',
				sprintf(

					__( 'این نقش به %d کاربر اختصاص داده شده و قابل حذف نیست. ابتدا نقش کاربران را تغییر دهید.', 'synergy-role-manager' ),
					$user_count
				),
				array( 'status' => 409 )
			);
		}

		if ( ! OwnedRoleRegistry::owns( $role_key ) ) {
			return new WP_Error(
				'arm_not_role_owner',
				__( 'این نقش توسط این افزونه ساخته نشده است؛ حذف آن مجاز نیست.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		global $wp_roles;
		$before = array(
			'display_name' => $wp_roles->role_names[ $role_key ] ?? $role_key,
			'capabilities' => $role->capabilities,
		);

		remove_role( $role_key );

		OwnedRoleRegistry::unregister( $role_key );

		$release_verified = ! OwnedRoleRegistry::owns( $role_key );
		if ( ! $release_verified ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Role "%s" was deleted but its ownership release in %s could not be verified — delete-rollback for this role may be unavailable.',
					$role_key,
					OwnedRoleRegistry::OPTION
				)
			);
		}

		$audit_logged = AuditLogger::log( 'delete_role', 'role', $role_key, $before, null );

		$response = array( 'deleted' => true );
		if ( ! $release_verified || 0 === $audit_logged ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'حذف نقش اعمال شد اما ثبت رابط اجرایی آن (مالکیت/لاگ تغییرات) ناقص بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
		}

		return new WP_REST_Response( $response, 200 );
	}

	private static function count_users_with_role( string $role_key ): int {
		$query = new \WP_User_Query(
			array(
				'role'   => $role_key,
				'fields' => 'ID',
				'number' => 1,
				'count_total' => true,
			)
		);

		return (int) $query->get_total();
	}
}
