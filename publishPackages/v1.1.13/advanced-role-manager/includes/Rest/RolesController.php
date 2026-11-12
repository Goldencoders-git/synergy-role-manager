<?php
/**
 * REST endpoints for role CRUD operations.
 *
 * GET    /roles              - list all roles with capability counts
 * GET    /roles/{role}       - get a single role's full detail
 * POST   /roles              - create a new role
 * PUT    /roles/{role}       - rename a role (display name) and/or replace its capabilities
 * DELETE /roles/{role}       - delete a role
 *
 * @package AdvancedRoleManager\Rest
 */

namespace AdvancedRoleManager\Rest;

use AdvancedRoleManager\Audit\AuditLogger;
use AdvancedRoleManager\Core\OwnedRoleRegistry;
use AdvancedRoleManager\Tracking\AttributionResolver;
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

	public static function list_roles( WP_REST_Request $request ): WP_REST_Response {
		global $wp_roles;
		$wp_roles = null;
		$roles    = wp_roles();

		$data = array();
		foreach ( $roles->roles as $key => $role ) {
			$data[] = array(
				'role_key'      => $key,
				'display_name'  => $role['name'],
				'capability_count' => isset( $role['capabilities'] ) ? count( array_filter( $role['capabilities'] ) ) : 0,
				'user_count'    => self::count_users_with_role( $key ),
			);
		}

		return new WP_REST_Response( $data, 200 );
	}

	public static function get_role( WP_REST_Request $request ) {
		$role_key = $request->get_param( 'role_key' );
		$role     = get_role( $role_key );

		if ( ! $role ) {
			return new WP_Error( 'arm_role_not_found', __( 'نقش یافت نشد.', 'advanced-role-manager' ), array( 'status' => 404 ) );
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
		$capabilities = $request->get_param( 'capabilities' );
		$capabilities = is_array( $capabilities ) ? $capabilities : array();

		// AF-11 (WP-1): validate the RAW identifier BEFORE any normalization
		// — sanitize_key() rewriting ("EditPosts" -> "editposts") is exactly
		// the silent transform the identifier policy forbids. Role keys use
		// the charset the REST route itself accepts for /roles/{role} (see
		// register_routes above), the same pattern update_role() enforces:
		// letters, digits, underscore, dash; 1-191 chars.
		if ( ! is_string( $role_key ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $role_key ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش نامعتبر است.', 'advanced-role-manager' ), array( 'status' => 400 ) );
		}

		if ( empty( $display_name ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش و نام نمایشی الزامی هستند.', 'advanced-role-manager' ), array( 'status' => 400 ) );
		}

		if ( get_role( $role_key ) ) {
			return new WP_Error( 'arm_role_exists', __( 'نقشی با این کلید از قبل وجود دارد.', 'advanced-role-manager' ), array( 'status' => 409 ) );
		}

		// WP-1 / P3.1-07: add_role()'s return is the creation proof
		// (WP_Roles::add_role, verified from WordPress 5.8 through 7.1.3:
		// it returns the WP_Role object ONLY when this call performed the
		// write; when the role already exists — including a writer that
		// appeared between this request's pre-check and the creation call —
		// it returns null WITHOUT writing or altering anything). A null
		// return therefore proves this request did NOT create the role:
		// never adopt it, never claim ownership, never report success.
		$created_role = add_role( $role_key, $display_name, $capabilities );

		if ( ! $created_role ) {
			return new WP_Error( 'arm_role_exists', __( 'نقشی با این کلید از قبل وجود دارد.', 'advanced-role-manager' ), array( 'status' => 409 ) );
		}

		// Phase 3 ownership policy: the roles ARM creates register in the
		// trusted persistent registry at creation time — and ONLY roles
		// whose creation this request just proved. This — never a baseline
		// row, never an attribution label, never a name prefix — is the only
		// ownership evidence ARM will ever establish.
		OwnedRoleRegistry::register( $role_key, $display_name );

		// WP-1 / P3.1-05 (fail closed): register() carries no return
		// contract, so a failed registry write must be PROVEN, not assumed:
		// owns() is the database read-back through the exact same evidence
		// check every other write gate uses. If the ownership evidence did
		// not land, an ARM-created-but-unmanaged role must NOT be reported
		// as success. The just-created role is removed (this request holds
		// the creation proof above, so the rollback returns the site to the
		// pre-request state) — the role is deliberately NOT adopted and the
		// operator is pointed at the diagnostic in the PHP error log.
		if ( ! OwnedRoleRegistry::owns( $role_key ) ) {
			error_log(
				sprintf(
					'[advanced-role-manager] Role creation rolled back: ownership evidence for "%s" could not be persisted into %s. The newly created role was removed; nothing was adopted.',
					$role_key,
					OwnedRoleRegistry::OPTION
				)
			);
			remove_role( $role_key );

			return new WP_Error(
				'arm_role_registration_failed',
				__( 'ایجاد نقش با موفقیت ثبت نشد و تغییرات بازگردانده شد. لطفاً دوباره تلاش کنید.', 'advanced-role-manager' ),
				array( 'status' => 500 )
			);
		}

		// WP-6E (H3): the Role Origins page must be able to show THIS
		// provenance immediately. BacktraceTracker deliberately skips this
		// plugin's own mutations, so without this write the just-created
		// role has no attribution row at all until the next reconciliation
		// fills it with the indefinite unknown/low shape. Best-effort: a
		// failed write is logged loudly inside the resolver; the role and
		// its proven ownership above are unaffected, and no atomic rollback
		// is claimed where none exists. This row is DISPLAY provenance and
		// carries no ownership weight — the registry above remains the only
		// ownership evidence.
		AttributionResolver::record_arm_created_role( $role_key );

		// OWN-004: a failed audit write (log() returns 0) never claims a
		// complete audit trail. The role WAS created on this request's
		// proven ownership evidence — reporting 500 would lie in the
		// opposite direction — so the 201 response carries an explicit
		// audit_warning instead.
		$audit_logged = AuditLogger::log(
			'create_role',
			'role',
			$role_key,
			null,
			array( 'display_name' => $display_name, 'capabilities' => $capabilities )
		);

		$response = array( 'role_key' => $role_key, 'display_name' => $display_name );
		if ( 0 === $audit_logged ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'نقش ایجاد شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'advanced-role-manager' );
		}

		return new WP_REST_Response( $response, 201 );
	}

	public static function update_role( WP_REST_Request $request ) {
		$role_key = $request->get_param( 'role_key' );
		if ( ! is_string( $role_key ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $role_key ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش نامعتبر است.', 'advanced-role-manager' ), array( 'status' => 400 ) );
		}

		$role = get_role( $role_key );

		if ( ! $role ) {
			return new WP_Error( 'arm_role_not_found', __( 'نقش یافت نشد.', 'advanced-role-manager' ), array( 'status' => 404 ) );
		}

		// Phase 3 ownership policy (fail closed): ARM never alters a role it
		// did not create — display name or capabilities alike. The exact
		// role key is the registry question; baseline membership, is_core
		// flags and attribution labels are NOT ownership evidence.
		if ( ! OwnedRoleRegistry::owns( $role_key ) ) {
			return new WP_Error(
				'arm_not_role_owner',
				__( 'این نقش توسط این افزونه ساخته نشده است؛ تغییر آن مجاز نیست.', 'advanced-role-manager' ),
				array( 'status' => 403 )
			);
		}

		global $wp_roles;
		$before = array(
			'display_name' => $wp_roles->role_names[ $role_key ] ?? $role_key,
			'capabilities' => $role->capabilities,
		);

		// ------------------------------------------------------------------
		// OWN-005: the ENTIRE input is validated BEFORE any mutation.
		//
		// The previous flow persisted the rename FIRST and only then
		// validated the capability payload — an invalid capability key (or a
		// refused administrator revocation) returned 400/403 AFTER the
		// display name had already been written, leaving a partial MUTATION
		// that the audit log never recorded (the handler had already
		// returned early). Renames and capability applications are now
		// separated into a write-validation pass and a write pass so a 4xx
		// can never leave half of the change applied and unaudited.
		// ------------------------------------------------------------------

		// ---- Pass 1: validate everything, apply nothing -------------------
		$display_name_param = $request->get_param( 'display_name' );
		$renamed   = false;
		$new_name  = null;
		if ( ! empty( $display_name_param ) && is_string( $display_name_param ) ) {
			$new_name = sanitize_text_field( $display_name_param );
			if ( '' !== $new_name && $new_name !== $before['display_name'] ) {
				$renamed = true;
			}
		}

		$capabilities = $request->get_param( 'capabilities' );
		$caps_changed = false;
		$caps_before  = array(); // only the caps that actually changed: cap => previous value (null = was absent)
		$caps_after   = array(); // cap => new value

		if ( is_array( $capabilities ) ) {
			// Replace the full capability set for this role. Compute the
			// precise diff FIRST so the audit record describes exactly which
			// capabilities changed (not a vague rename action).
			foreach ( $role->capabilities as $existing_cap => $granted ) {
				if ( ! array_key_exists( $existing_cap, $capabilities ) || (bool) $capabilities[ $existing_cap ] !== (bool) $granted ) {
					$caps_before[ $existing_cap ] = (bool) $granted;
					$caps_after[ $existing_cap ]  = array_key_exists( $existing_cap, $capabilities ) ? (bool) $capabilities[ $existing_cap ] : null;
				}
			}
			foreach ( $capabilities as $cap_key => $granted ) {
				if ( ! is_string( $cap_key ) || ! preg_match( '/^[A-Za-z0-9_.\-]{1,191}$/', $cap_key ) ) {
					// OWN-005: this validation runs BEFORE the rename was
					// ever persisted — a 400 here must not leave a partial,
					// unaudited rename behind.
					return new WP_Error(
						'arm_invalid_params',
						sprintf(
							/* translators: %s: capability key */
							__( 'کلید قابلیت نامعتبر است: %s', 'advanced-role-manager' ),
							sanitize_text_field( is_scalar( $cap_key ) ? $cap_key : '' )
						),
						array( 'status' => 400 )
					);
				}
				if ( ! array_key_exists( $cap_key, $role->capabilities ) && (bool) $granted ) {
					$caps_before[ $cap_key ] = null; // cap did not exist on the role before
					$caps_after[ $cap_key ]  = true;
				}
			}

			if ( ! empty( $caps_before ) ) {
				// Rollback safety: never strip capabilities from the
				// administrator role - that is the classic self-lockout path.
				// OWN-005: this refusal also runs BEFORE any write now.
				if ( 'administrator' === $role_key ) {
					foreach ( $caps_before as $cap => $was ) {
						// WP-6B (self-lockout guard hardening): an explicit
						// false revokes the capability exactly like omitting
						// the key (WP's add_cap($cap, false) denies it), so
						// both must refuse. Only a GRANT of a not-
						// currently-granted cap stays allowed.
						if ( true === $was && ( null === $caps_after[ $cap ] || false === $caps_after[ $cap ] ) ) {
							// A revocation/removal was requested on the
							// administrator role: refuse entirely.
							return new WP_Error(
								'arm_protected_role',
								__( 'حذف قابلیت از نقش مدیر کل مجاز نیست.', 'advanced-role-manager' ),
								array( 'status' => 403 )
							);
						}
					}
				}
				$caps_changed = true;
			}
		}

		// ---- Pass 2: apply the validated mutations, then audit ------------
		if ( $renamed ) {
			$wp_roles->role_names[ $role_key ]    = $new_name;
			$wp_roles->roles[ $role_key ]['name'] = $new_name;
			// The display name lives in the roles option: a failed write
			// means the rename did not persist (the in-memory role array is
			// rebuilt from the option on the next request, so nothing is
			// left half-applied). Never report a rename that could not be
			// persisted as a success.
			if ( false === update_option( $wp_roles->role_key, $wp_roles->roles ) ) {
				return new WP_Error(
					'arm_rename_persistence_error',
					__( 'ثبت نام جدید نقش در پایگاه‌داده ناموفق بود؛ تغییر ذخیره نشد.', 'advanced-role-manager' ),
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

		// Audit records SEPARATE logical operations so each is accurately
		// described and independently rollbackable. A combined rename+cap
		// change produces TWO entries (rename_role + update_role_caps).
		// OWN-004: a failed audit write (0 = not persisted) never claims a
		// complete audit trail — the mutation response carries an explicit
		// audit_warning so the operator knows the change is NOT traceable.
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
				// No-op update: nothing to log, but return success so the UI
				// doesn't error on a legitimate no-change save.
				return new WP_REST_Response( array( 'role_key' => $role_key, 'changed' => false ), 200 );
			}

		$response = array( 'role_key' => $role_key, 'changed' => true );
		if ( $audit_failure ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'تغییر اعمال شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'advanced-role-manager' );
		}
		return new WP_REST_Response( $response, 200 );
	}

	public static function delete_role( WP_REST_Request $request ) {
		$role_key = $request->get_param( 'role_key' );
		$role     = get_role( $role_key );

		if ( ! $role ) {
			return new WP_Error( 'arm_role_not_found', __( 'نقش یافت نشد.', 'advanced-role-manager' ), array( 'status' => 404 ) );
		}

		// Protect WordPress's built-in administrator role from deletion to
		// avoid the site owner locking themselves out.
		if ( 'administrator' === $role_key ) {
			return new WP_Error( 'arm_protected_role', __( 'نقش مدیر کل قابل حذف نیست.', 'advanced-role-manager' ), array( 'status' => 403 ) );
		}

		$user_count = self::count_users_with_role( $role_key );
		if ( $user_count > 0 ) {
			return new WP_Error(
				'arm_role_in_use',
				sprintf(
					/* translators: %d: number of users */
					__( 'این نقش به %d کاربر اختصاص داده شده و قابل حذف نیست. ابتدا نقش کاربران را تغییر دهید.', 'advanced-role-manager' ),
					$user_count
				),
				array( 'status' => 409 )
			);
		}

		// Phase 3 ownership policy (fail closed): ARM deletes only the roles
		// it created itself (administrator was already refused by the
		// stronger existing guard above).
		if ( ! OwnedRoleRegistry::owns( $role_key ) ) {
			return new WP_Error(
				'arm_not_role_owner',
				__( 'این نقش توسط این افزونه ساخته نشده است؛ حذف آن مجاز نیست.', 'advanced-role-manager' ),
				array( 'status' => 403 )
			);
		}

		global $wp_roles;
		$before = array(
			'display_name' => $wp_roles->role_names[ $role_key ] ?? $role_key,
			'capabilities' => $role->capabilities,
		);

		remove_role( $role_key );

		// Phase 3 ownership policy: a deleted ARM-owned role releases its
		// ownership record. The release history kept by the registry is what
		// later allows the audit-log delete-rollback to recreate the role.
		OwnedRoleRegistry::unregister( $role_key );

		// The release must be PROVEN (same WP-1 read-back pattern as
		// create): if the registry still claims ownership after
		// unregister(), the released history that delete-rollback depends on
		// may not have landed. The deletion is complete, so no destructive
		// compensation is attempted — the operator gets an explicit warning
		// and the PHP error log carries the diagnostic.
		$release_verified = ! OwnedRoleRegistry::owns( $role_key );
		if ( ! $release_verified ) {
			error_log(
				sprintf(
					'[advanced-role-manager] Role "%s" was deleted but its ownership release in %s could not be verified — delete-rollback for this role may be unavailable.',
					$role_key,
					OwnedRoleRegistry::OPTION
				)
			);
		}

		// OWN-004: audit-result contract (same as create_role above).
		$audit_logged = AuditLogger::log( 'delete_role', 'role', $role_key, $before, null );

		$response = array( 'deleted' => true );
		if ( ! $release_verified || 0 === $audit_logged ) {
			$response['audit_logged'] = false;
			$response['audit_warning'] = __( 'حذف نقش اعمال شد اما ثبت رابط اجرایی آن (مالکیت/لاگ تغییرات) ناقص بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'advanced-role-manager' );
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
