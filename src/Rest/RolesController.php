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

	/**
	 * AUD-17: the previous implementation issued ONE WP_User_Query per role
	 * (a full user-table scan, with `number => 1` not limiting the count, for
	 * every single role). The user counts are now aggregated in a SINGLE
	 * pass. Response shape and per-role semantics are unchanged.
	 */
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

		// AUD-17: bounded listing. `per_page` is OPTIONAL and defaults to
		// "unbounded", so the existing response (a bare array of every role)
		// is byte-identical for current clients; a caller that asks for a
		// page gets exactly that slice. Roles are a small, admin-scale set,
		// so pagination is opt-in rather than a compatibility break.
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
	 * One aggregation for every role's user count (AUD-17).
	 *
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

		// Fallback for environments without count_users() (it has existed
		// since WP 3.0, so this is effectively unreachable on any supported
		// install): one counting query per role, the previous behaviour.
		// It is kept instead of a full user query because counting users in
		// PHP would load every user object just to count roles.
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
		// AUD-08: capabilities go through the SAME centralized validator the
		// other write paths use. Previously the raw array was handed straight
		// to add_role(): malformed structures and non-boolean grants ("false",
		// arbitrary strings) were silently persisted by WordPress truthiness —
		// a role could be created with a capability it was never granted.
		$validated_caps = InputValidator::capability_map( $request->get_param( 'capabilities' ) );
		if ( ! $validated_caps['valid'] ) {
			return new WP_Error( 'arm_invalid_params', $validated_caps['error'], array( 'status' => 400 ) );
		}
		$capabilities = $validated_caps['capabilities'];

		// AF-11 (WP-1): validate the RAW identifier BEFORE any normalization
		// — sanitize_key() rewriting ("EditPosts" -> "editposts") is exactly
		// the silent transform the identifier policy forbids. Role keys use
		// the charset the REST route itself accepts for /roles/{role} (see
		// register_routes above), the same pattern update_role() enforces:
		// letters, digits, underscore, dash; 1-191 chars.
		if ( ! is_string( $role_key ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $role_key ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش نامعتبر است.', 'synergy-role-manager' ), array( 'status' => 400 ) );
		}

		if ( empty( $display_name ) ) {
			return new WP_Error( 'arm_invalid_params', __( 'کلید نقش و نام نمایشی الزامی هستند.', 'synergy-role-manager' ), array( 'status' => 400 ) );
		}

		if ( get_role( $role_key ) ) {
			return new WP_Error( 'arm_role_exists', __( 'نقشی با این کلید از قبل وجود دارد.', 'synergy-role-manager' ), array( 'status' => 409 ) );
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
			return new WP_Error( 'arm_role_exists', __( 'نقشی با این کلید از قبل وجود دارد.', 'synergy-role-manager' ), array( 'status' => 409 ) );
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
		// AUD-24 (Phase 3): ownership alone is not enough. A create_role
		// rollback deletes the role, and it may only do that when the live
		// entry still carries the generation token minted for THIS creation
		// (content alone cannot distinguish an identical external
		// re-creation). If either evidence did not land, the role is removed
		// again — this request holds the creation proof above — so the site
		// never keeps an ARM-created role that could not be safely managed.
		// establish_generation() first requires the ownership lease, then
		// mints and verifies the token in BOTH stores; null therefore covers
		// "ownership did not land" and "generation did not land" alike.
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
			// AUD-24: the lease must mirror reality. Without this the ledger
			// would keep claiming a role this request just removed; unregister()
			// records it as ARM-created-then-removed ("was owned"), which is
			// exactly what happened and stays distinguishable from a foreign key.
			OwnedRoleRegistry::unregister( $role_key );

			return new WP_Error(
				'arm_role_registration_failed',
				__( 'ایجاد نقش با موفقیت ثبت نشد و تغییرات بازگردانده شد. لطفاً دوباره تلاش کنید.', 'synergy-role-manager' ),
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
			array(
				'display_name' => $display_name,
				'capabilities' => $capabilities,
				// AUD-24: the generation this call created, so a later
				// create_role rollback can prove the role it deletes is still
				// THIS generation and not an external re-creation.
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

		// Phase 3 ownership policy (fail closed): ARM never alters a role it
		// did not create — display name or capabilities alike. The exact
		// role key is the registry question; baseline membership, is_core
		// flags and attribution labels are NOT ownership evidence.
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

		// AUD-08: identical centralized validation contract on the update path
		// (the same "false"-is-truthy hazard existed here).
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
		$caps_before  = array(); // only the caps that actually changed: cap => previous value (null = was absent)
		$caps_after   = array(); // cap => new value

		if ( $caps_submitted ) {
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
							__( 'کلید قابلیت نامعتبر است: %s', 'synergy-role-manager' ),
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
				if ( ProtectedTargets::is_protected_role( $role_key ) ) {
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
								__( 'حذف قابلیت از نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
								array( 'status' => 403 )
							);
						}
					}
				}
				$caps_changed = true;
			}
		}

		// ---- Pass 2: apply the validated mutations, then audit ------------
		// SRM-1115-013: writes are verified by read-back and ANY failure
		// compensates everything already applied (rename AND capabilities),
		// so a failure never leaves a silent half-applied role update. Only
		// changes that genuinely remain are audited.
		$display_before    = (string) $before['display_name'];
		$caps_original     = array();
		foreach ( (array) $before['capabilities'] as $cap_key => $cap_value ) {
			$caps_original[ (string) $cap_key ] = (bool) $cap_value;
		}

		$rename_applied = false;
		$caps_applied   = false;
		$failure_code   = '';

		if ( $renamed ) {
			$wp_roles->role_names[ $role_key ]    = $new_name;
			$wp_roles->roles[ $role_key ]['name'] = $new_name;
			// The display name lives in the roles option: a failed write
			// means the rename did not persist (the in-memory role array is
			// rebuilt from the option on the next request, so nothing is
			// left half-applied). Never report a rename that could not be
			// persisted as a success.
			$persisted = update_option( $wp_roles->role_key, $wp_roles->roles );
			$stored    = false === $persisted ? null : get_option( $wp_roles->role_key );
			$stored_name = is_array( $stored ) && isset( $stored[ $role_key ]['name'] )
				? (string) $stored[ $role_key ]['name']
				: null;

			if ( false === $persisted || $stored_name !== $new_name ) {
				// Revert the in-memory mutation; nothing was persisted.
				$wp_roles->role_names[ $role_key ]    = $display_before;
				$wp_roles->roles[ $role_key ]['name'] = $display_before;
				return new WP_Error(
					'arm_rename_persistence_error',
					__( 'ثبت نام جدید نقش در پایگاه‌داده ناموفق بود؛ تغییر ذخیره نشد.', 'synergy-role-manager' ),
					array( 'status' => 500 )
				);
			}

			$rename_applied = true;
		}

		if ( $caps_changed ) {
			$caps_applied = self::apply_role_capabilities_verified( $role_key, $capabilities, $failure_code );
		}

		if ( '' !== $failure_code ) {
			// Determine exactly what remained after compensation (normally
			// nothing) so the response and audit trail stay truthful.
			$rollback_failed = false;
			$audit_failure   = false;

			// Roll back the rename if it had been applied.
			if ( $rename_applied ) {
				$wp_roles->role_names[ $role_key ]    = $display_before;
				$wp_roles->roles[ $role_key ]['name'] = $display_before;
				$reverted = update_option( $wp_roles->role_key, $wp_roles->roles );
				$stored_c = false === $reverted ? null : get_option( $wp_roles->role_key );
				$stored_n = is_array( $stored_c ) && isset( $stored_c[ $role_key ]['name'] )
					? (string) $stored_c[ $role_key ]['name']
					: null;

				if ( false === $reverted || $stored_n !== $display_before ) {
					$rollback_failed = true;
				}
			}

			$live_caps = self::read_role_capabilities( $role_key );
			if ( null === $live_caps || ! self::role_capabilities_match( $role_key, $caps_original ) ) {
				$rollback_failed = true;
			}

			// Audit any residual applied state (partial rollback).
			if ( $rename_applied ) {
				$current_name = (string) ( $wp_roles->role_names[ $role_key ] ?? $display_before );
				if ( $current_name !== $display_before ) {
					if ( 0 === AuditLogger::log(
						'rename_role',
						'role',
						$role_key,
						array( 'display_name' => $display_before ),
						array( 'display_name' => $current_name )
					) ) {
						$audit_failure = true;
					}
				}
			}

			if ( is_array( $live_caps ) ) {
				$live_norm   = self::normalize_cap_map( $live_caps );
				$remain_diff = array();
				foreach ( $caps_original as $cap_key => $was ) {
					$now = array_key_exists( $cap_key, $live_norm ) ? $live_norm[ $cap_key ] : null;
					if ( $now !== $was ) {
						$remain_diff[ $cap_key ] = array( $was, $now );
					}
				}
				foreach ( $live_norm as $cap_key => $now ) {
					if ( ! array_key_exists( $cap_key, $caps_original ) ) {
						$remain_diff[ $cap_key ] = array( null, $now );
					}
				}

				if ( ! empty( $remain_diff ) ) {
					$rem_before = array();
					$rem_after  = array();
					foreach ( $remain_diff as $cap_key => $pair ) {
						$rem_before[ $cap_key ] = $pair[0];
						$rem_after[ $cap_key ]  = $pair[1];
					}
					if ( 0 === AuditLogger::log(
						'update_role_caps',
						'role',
						$role_key,
						array( 'capabilities' => $rem_before ),
						array( 'capabilities' => $rem_after )
					) ) {
						$audit_failure = true;
					}
				}
			}

			$data = array(
				'status'          => 500,
				'rolled_back'     => ! $rollback_failed,
				'partial'         => $rollback_failed,
				'rollback_failed' => $rollback_failed,
			);
			if ( $audit_failure ) {
				$data['audit_logged']  = false;
				$data['audit_warning'] = __( 'بخشی از تغییرات اعمال شد اما ثبت آن در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
			}

			return new WP_Error(
				$failure_code,
				$rollback_failed
					? __( 'ذخیرهٔ تغییرات نقش ناموفق بود و بازگردانی کامل انجام نشد؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' )
					: __( 'ذخیرهٔ تغییرات نقش ناموفق بود؛ همهٔ تغییرات به حالت قبلی بازگردانده شد.', 'synergy-role-manager' ),
				$data
			);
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

		// Protect WordPress's built-in administrator role from deletion to
		// avoid the site owner locking themselves out (AUD-15: central guard).
		if ( ProtectedTargets::is_protected_role( (string) $role_key ) ) {
			return new WP_Error( 'arm_protected_role', __( 'نقش مدیر کل قابل حذف نیست.', 'synergy-role-manager' ), array( 'status' => 403 ) );
		}

		$user_count = self::count_users_with_role( $role_key );
		if ( $user_count > 0 ) {
			return new WP_Error(
				'arm_role_in_use',
				sprintf(
					/* translators: %d: number of users */
					__( 'این نقش به %d کاربر اختصاص داده شده و قابل حذف نیست. ابتدا نقش کاربران را تغییر دهید.', 'synergy-role-manager' ),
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
					'[synergy-role-manager] Role "%s" was deleted but its ownership release in %s could not be verified — delete-rollback for this role may be unavailable.',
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

	/**
	 * Applies a validated full capability replacement with read-back
	 * verification; on ANY mismatch restores the original capability set and
	 * reports the failure code.
	 *
	 * @param string $role_key     Role key.
	 * @param array  $target       Validated target capabilities (cap => bool).
	 * @param string $failure_code Out: error code on failure.
	 * @return bool True only when the read-back state equals the target.
	 */
	private static function apply_role_capabilities_verified( string $role_key, array $target, string &$failure_code ): bool {
		$original = self::read_role_capabilities( $role_key );
		if ( null === $original ) {
			$failure_code = 'arm_role_not_found';
			return false;
		}
		$original = self::normalize_cap_map( $original );
		$target   = self::normalize_cap_map( $target );

		$current = self::read_role_capabilities( $role_key );
		$current = null === $current ? array() : self::normalize_cap_map( $current );

		foreach ( $current as $existing_cap => $granted ) {
			if ( ! array_key_exists( $existing_cap, $target ) ) {
				$role = get_role( $role_key );
				if ( $role ) {
					$role->remove_cap( (string) $existing_cap );
				}
			}
		}

		foreach ( $target as $cap_key => $granted ) {
			$role = get_role( $role_key );
			if ( $role ) {
				$role->add_cap( (string) $cap_key, (bool) $granted );
			}
		}

		if ( self::role_capabilities_match( $role_key, $target ) ) {
			return true;
		}

		$failure_code = 'arm_capability_persistence_error';
		self::restore_role_capabilities( $role_key, $original );
		return false;
	}

	/**
	 * @param string $role_key Role key.
	 * @return array<string,bool>|null Live capability map, or null if gone.
	 */
	private static function read_role_capabilities( string $role_key ): ?array {
		$role = get_role( $role_key );
		if ( ! $role || ! is_array( $role->capabilities ) ) {
			return null;
		}
		return $role->capabilities;
	}

	/**
	 * @param array $caps Raw capability map.
	 * @return array<string,bool>
	 */
	private static function normalize_cap_map( array $caps ): array {
		$out = array();
		foreach ( $caps as $cap_key => $granted ) {
			$out[ (string) $cap_key ] = (bool) $granted;
		}
		return $out;
	}

	/**
	 * @param string $role_key Role key.
	 * @param array  $expected Normalized expected capability map.
	 * @return bool
	 */
	private static function role_capabilities_match( string $role_key, array $expected ): bool {
		$live = self::read_role_capabilities( $role_key );
		if ( null === $live ) {
			return false;
		}
		$live     = self::normalize_cap_map( $live );
		$expected = self::normalize_cap_map( $expected );

		if ( count( $live ) !== count( $expected ) ) {
			return false;
		}
		foreach ( $expected as $cap_key => $granted ) {
			if ( ! array_key_exists( $cap_key, $live ) || $live[ $cap_key ] !== $granted ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Restores a role's capabilities to a normalized snapshot and verifies
	 * the read-back result.
	 *
	 * @param string $role_key Role key.
	 * @param array  $original Normalized original capability map.
	 * @return bool
	 */
	private static function restore_role_capabilities( string $role_key, array $original ): bool {
		$original = self::normalize_cap_map( $original );
		$live     = self::read_role_capabilities( $role_key );
		if ( null === $live ) {
			return false;
		}
		$live = self::normalize_cap_map( $live );

		foreach ( $live as $cap_key => $granted ) {
			if ( ! array_key_exists( $cap_key, $original ) ) {
				$role = get_role( $role_key );
				if ( $role ) {
					$role->remove_cap( (string) $cap_key );
				}
			}
		}

		$live = self::read_role_capabilities( $role_key );
		$live = null === $live ? array() : self::normalize_cap_map( $live );
		foreach ( $original as $cap_key => $granted ) {
			if ( ! array_key_exists( $cap_key, $live ) || $live[ $cap_key ] !== $granted ) {
				$role = get_role( $role_key );
				if ( $role ) {
					$role->add_cap( (string) $cap_key, (bool) $granted );
				}
			}
		}

		return self::role_capabilities_match( $role_key, $original );
	}
}
