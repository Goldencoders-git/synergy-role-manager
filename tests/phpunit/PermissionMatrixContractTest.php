<?php
/**
 * Phase 4 final QA: permission and nested-condition matrix.
 *
 * The plugin has exactly ONE user-authorisation decision of its own —
 * RestServer::check_permission(), i.e. current_user_can(manage_options) —
 * and WordPress core resolves the rest: whether the request is authenticated
 * (rest_authorization_required_code() → 401 logged out / 403 logged in) and
 * how a user's roles plus direct user capabilities become an effective
 * capability set (WP_User::allcaps: the union of every assigned role's
 * GRANTED capabilities, plus the user's own capabilities).
 *
 * These tests pin the INTERACTION, which is where false-allow and
 * false-deny bugs hide:
 *   - capability provenance (one role / several roles / direct user cap /
 *     explicit deny in a sibling role) never changes the gate's answer,
 *     because ARM asks core for one capability and adds no role logic;
 *   - the permission gate runs BEFORE the route callback, so an
 *     unauthorised caller learns nothing about input validation;
 *   - an authorised caller still faces the target-role layer: existence,
 *     protected-role policy, then ownership evidence (fail closed);
 *   - no denial path mutates anything.
 *
 * The test double models core's dispatch order — permission_callback, then
 * callback — and the documented 401/403 mapping; the callbacks themselves
 * are the production ones.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Rest\MatrixController;
use SynergyRoleManager\Rest\RestServer;
use SynergyRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/MatrixController.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RolesController.php';

class PermissionMatrixContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']    = array();
		$GLOBALS['arm_test_baseline_db']       = array();
		$GLOBALS['arm_test_options']           = array();
		$GLOBALS['arm_test_role_user_counts']  = array();
		$GLOBALS['wpdb']                       = new \ARMTests\ARMTestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']     = '203.0.113.10';
	}

	// -----------------------------------------------------------------
	// Fixtures
	// -----------------------------------------------------------------

	private function request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request( $params );
	}

	/** MatrixController contract: the batch rides under the 'changes' key. */
	private function matrix_request( array $changes ): \WP_REST_Request {
		return new \WP_REST_Request( array( 'changes' => $changes ) );
	}

	/** Seeds a role into BOTH modeled stores (get_role + wp_roles). */
	private function seed_role( string $key, string $display_name, array $capabilities ): void {
		$GLOBALS['arm_test_roles'][ $key ]    = array( 'name' => $display_name, 'capabilities' => $capabilities );
		$GLOBALS['arm_test_wp_roles'][ $key ] = array( 'name' => $display_name, 'capabilities' => $capabilities );
		$GLOBALS['wp_roles']                  = wp_roles();
	}

	/** Seeds an ARM-created role: both stores + ownership lease. */
	private function seed_owned_role( string $key, string $display_name, array $capabilities ): void {
		$this->seed_role( $key, $display_name, $capabilities );
		OwnedRoleRegistry::register( $key, $display_name );
	}

	/**
	 * Models WP_User::allcaps for a signed-in user: the union of every
	 * assigned role's GRANTED capabilities, plus the user's own direct
	 * capabilities. A capability stored as false is a denial — it is not a
	 * grant (and does not subtract a grant from another role: WordPress
	 * capabilities are a union of truthy values).
	 *
	 * This is the documented core behaviour the plugin delegates to; the
	 * assertions below then check that ARM's single-capability gate honours
	 * it and adds no role logic of its own.
	 */
	private function effective_caps( array $role_keys, array $direct = array() ): array {
		$caps = array();
		foreach ( $direct as $cap => $granted ) {
			if ( $granted ) {
				$caps[] = (string) $cap;
			}
		}
		foreach ( $role_keys as $role_key ) {
			$entry = $GLOBALS['arm_test_roles'][ $role_key ] ?? null;
			if ( ! is_array( $entry ) ) {
				continue;
			}
			foreach ( (array) ( $entry['capabilities'] ?? array() ) as $cap => $granted ) {
				if ( $granted && ! in_array( (string) $cap, $caps, true ) ) {
					$caps[] = (string) $cap;
				}
			}
		}
		return $caps;
	}

	/** Signs a modeled user in with the given roles and direct capabilities. */
	private function sign_in( array $role_keys, array $direct = array() ): void {
		test_set_user( 1, $role_keys );
		$GLOBALS['arm_test_user_capabilities'] = $this->effective_caps( $role_keys, $direct );
	}

	/** Signs in a user whose effective capability set is given verbatim. */
	private function sign_in_with_caps( array $caps ): void {
		$GLOBALS['arm_test_user_capabilities'] = $caps;
	}

	/** Convenience: a fully-privileged site administrator. */
	private function sign_in_administrator(): void {
		$this->seed_role( 'administrator', 'Administrator', array( 'manage_options' => true, 'read' => true ) );
		$this->sign_in( array( 'administrator' ) );
	}

	/**
	 * Models WordPress's REST dispatch for one route: authentication →
	 * permission_callback → callback. Returns the status, the error code (if
	 * any) and the raw result.
	 *
	 * Core's mapping (rest_authorization_required_code()): a false
	 * permission_callback is 401 for a logged-out request and 403 for a
	 * logged-in one. The permission callback always runs first, so the
	 * callback is never reached on a denial.
	 *
	 * @return array{status:int,code:string,result:mixed}
	 */
	private function dispatch( callable $handler, \WP_REST_Request $request, bool $logged_in = true ): array {
		if ( ! $logged_in ) {
			return array( 'status' => 401, 'code' => 'rest_not_logged_in', 'result' => null );
		}

		if ( ! RestServer::check_permission() ) {
			return array( 'status' => 403, 'code' => 'rest_forbidden', 'result' => null );
		}

		$result = $handler( $request );

		if ( $result instanceof \WP_Error ) {
			return array(
				'status' => $result->get_error_status(),
				'code'   => (string) $result->get_error_code(),
				'result' => $result,
			);
		}

		return array(
			'status' => $result instanceof \WP_REST_Response ? $result->get_status() : 0,
			'code'   => '',
			'result' => $result,
		);
	}

	private function audit_actions(): array {
		$actions = array();
		foreach ( $GLOBALS['arm_test_audit_db'] as $row ) {
			$actions[] = $row['action_type'];
		}
		return $actions;
	}

	// -----------------------------------------------------------------
	// A. User × role capability combinations
	// -----------------------------------------------------------------

	/**
	 * Decision table: every legitimate way to end up holding manage_options
	 * must open the gate. ARM must not re-derive authorisation from a role
	 * list, a name, or a single "primary" role.
	 */
	public function test_gate_accepts_manage_options_from_every_legitimate_grant_path(): void {
		$scenarios = array(
			'single administrator role'            => array( array( 'administrator' ), array() ),
			'one of two roles grants it'           => array( array( 'arm_viewer', 'arm_manager' ), array() ),
			'direct user capability only'          => array( array( 'arm_viewer' ), array( 'manage_options' => true ) ),
			'direct user capability alongside role' => array( array( 'arm_worker' ), array( 'manage_options' => true, 'read' => true ) ),
		);

		foreach ( $scenarios as $label => $scenario ) {
			test_reset();
			$this->seed_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );
			$this->seed_role( 'arm_viewer', 'Viewer', array( 'read' => true ) );
			$this->seed_role( 'arm_manager', 'Manager', array( 'manage_options' => true, 'read' => true ) );
			$this->seed_role( 'arm_worker', 'Worker', array( 'edit_posts' => true ) );
			$GLOBALS['wp_roles'] = wp_roles();

			$this->sign_in( $scenario[0], $scenario[1] );

			$this->assertTrue(
				RestServer::check_permission(),
				sprintf( 'The gate must allow manage_options when it is granted via: %s.', $label )
			);
		}
	}

	/**
	 * Decision table: everything that is NOT a grant of the exact required
	 * capability must deny. WordPress capability names are case-sensitive
	 * and an explicit false is a denial, never a grant.
	 */
	public function test_gate_denies_everything_that_is_not_the_exact_capability(): void {
		$scenarios = array(
			'no roles and no direct capabilities'  => array( array(), array() ),
			'ordinary subscriber-like role'        => array( array( 'arm_viewer' ), array() ),
			'several roles, none grants it'        => array( array( 'arm_viewer', 'arm_worker' ), array() ),
			'misspelled capability'                => array( array( 'arm_viewer' ), array( 'manage_option' => true ) ),
			'different letter case'                => array( array( 'arm_viewer' ), array( 'Manage_Options' => true ) ),
			'explicit denial in a role'            => array( array( 'arm_denied' ), array() ),
			'explicit denial as a direct cap'      => array( array( 'arm_viewer' ), array( 'manage_options' => false ) ),
		);

		$this->seed_role( 'arm_viewer', 'Viewer', array( 'read' => true ) );
		$this->seed_role( 'arm_worker', 'Worker', array( 'edit_posts' => true ) );
		$this->seed_role( 'arm_denied', 'Denied', array( 'read' => true, 'manage_options' => false ) );
		$GLOBALS['wp_roles'] = wp_roles();

		foreach ( $scenarios as $label => $scenario ) {
			$this->sign_in( $scenario[0], $scenario[1] );
			$this->assertFalse(
				RestServer::check_permission(),
				sprintf( 'The gate must deny manage_options for: %s.', $label )
			);
		}
	}

	/**
	 * A capability present on ONE role and absent from ANOTHER (or explicitly
	 * false there) stays granted: roles combine by union, and ARM's gate must
	 * not treat a sibling role's absence as a veto (false-deny guard).
	 */
	public function test_a_capability_absent_from_a_sibling_role_does_not_veto_the_grant(): void {
		$this->seed_role( 'arm_manager', 'Manager', array( 'manage_options' => true ) );
		$this->seed_role( 'arm_limited', 'Limited', array( 'read' => true, 'manage_options' => false ) );
		$GLOBALS['wp_roles'] = wp_roles();

		$this->sign_in( array( 'arm_limited', 'arm_manager' ) );

		$this->assertContains( 'manage_options', $GLOBALS['arm_test_user_capabilities'], 'Fixture: the union holds the grant.' );
		$this->assertTrue( RestServer::check_permission(), 'A denial in one of the user\'s roles does not cancel the grant in another.' );
	}

	// -----------------------------------------------------------------
	// C. REST authorization layering
	// -----------------------------------------------------------------

	/**
	 * Authentication, then the permission gate, then the callback — in that
	 * order. An unauthorised caller must be refused identically for valid
	 * and invalid payloads (no validation feedback leak), and nothing may be
	 * written.
	 */
	public function test_gate_refuses_before_validation_and_mutates_nothing(): void {
		$this->seed_role( 'arm_viewer', 'Viewer', array( 'read' => true ) );
		$this->seed_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );
		$GLOBALS['wp_roles'] = wp_roles();

		$create = static fn( \WP_REST_Request $r ) => RolesController::create_role( $r );

		// Logged out: 401 regardless of payload validity.
		$this->sign_in_with_caps( array() );
		$result = $this->dispatch( $create, $this->request( array( 'role_key' => 'arm_new', 'display_name' => 'New' ) ), false );
		$this->assertSame( 401, $result['status'], 'A logged-out request is 401 (rest_authorization_required_code).' );
		$this->assertSame( 'rest_not_logged_in', $result['code'] );

		// Logged in without the capability: 403 for a VALID payload...
		$this->sign_in( array( 'arm_viewer' ) );
		$result = $this->dispatch( $create, $this->request( array( 'role_key' => 'arm_new', 'display_name' => 'New' ) ) );
		$this->assertSame( 403, $result['status'], 'A logged-in user without manage_options is 403.' );

		// ...and 403 (never 400) for an INVALID payload: validation must not
		// run, so the refusal cannot become an input-probing oracle.
		$result = $this->dispatch( $create, $this->request( array( 'role_key' => 'bad.key', 'display_name' => '' ) ) );
		$this->assertSame( 403, $result['status'], 'Authorisation runs before input validation.' );
		$this->assertSame( 'rest_forbidden', $result['code'] );

		$this->assertArrayNotHasKey( 'arm_new', $GLOBALS['arm_test_roles'], 'No denied request created a role.' );
		$this->assertArrayNotHasKey(
			'arm_new',
			(array) ( $GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] ?? array() ),
			'No denied request claimed ownership.'
		);
	}

	/**
	 * Authorised requests whose INPUT is invalid: 400 with nothing mutated —
	 * including no partially applied rename (OW? no: nested validation row).
	 */
	public function test_authorised_but_invalid_input_is_400_and_mutates_nothing(): void {
		$this->sign_in_administrator();
		$this->seed_owned_role( 'arm_editable', 'Editable', array( 'read' => true ) );

		$create = static fn( \WP_REST_Request $r ) => RolesController::create_role( $r );
		$update = static fn( \WP_REST_Request $r ) => RolesController::update_role( $r );

		// Invalid role key charset.
		$result = $this->dispatch( $create, $this->request( array( 'role_key' => 'bad.key', 'display_name' => 'Bad' ) ) );
		$this->assertSame( 400, $result['status'] );
		$this->assertSame( 'arm_invalid_params', $result['code'] );

		// Missing display name.
		$result = $this->dispatch( $create, $this->request( array( 'role_key' => 'arm_ok', 'display_name' => '   ' ) ) );
		$this->assertSame( 400, $result['status'] );

		// Non-boolean capability value ("maybe"): the role must not exist.
		$result = $this->dispatch(
			$create,
			$this->request( array( 'role_key' => 'arm_ok', 'display_name' => 'Ok', 'capabilities' => array( 'read' => 'maybe' ) ) )
		);
		$this->assertSame( 400, $result['status'] );

		// Invalid capability key on update: the rename must not be persisted
		// either (validate-everything-before-any-write).
		$result = $this->dispatch(
			$update,
			$this->request( array( 'role_key' => 'arm_editable', 'display_name' => 'Renamed?', 'capabilities' => array( 'bad cap!' => true ) ) )
		);
		$this->assertSame( 400, $result['status'] );
		$this->assertSame( 'Editable', $GLOBALS['arm_test_wp_roles']['arm_editable']['name'], 'The refused update did not rename the role.' );
		$this->assertSame( array(), $this->audit_actions(), 'A refused request wrote no audit entry.' );

		$this->assertArrayNotHasKey( 'arm_ok', $GLOBALS['arm_test_roles'], 'No invalid create reached add_role().' );
	}

	/**
	 * Authorised + valid: the positive control for the whole layering. Create
	 * (201), update (200), delete (200) — the denials elsewhere must not
	 * over-reach (false-deny guard).
	 */
	public function test_authorised_and_valid_requests_succeed_end_to_end(): void {
		$this->sign_in_administrator();

		$create = static fn( \WP_REST_Request $r ) => RolesController::create_role( $r );
		$delete = static fn( \WP_REST_Request $r ) => RolesController::delete_role( $r );

		$result = $this->dispatch(
			$create,
			$this->request( array( 'role_key' => 'arm_roundtrip', 'display_name' => 'Round Trip', 'capabilities' => array( 'read' => true ) ) )
		);
		$this->assertSame( 201, $result['status'] );
		$this->assertArrayHasKey( 'arm_roundtrip', $GLOBALS['arm_test_roles'] );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_roundtrip' ), 'Creation established ownership.' );
		$this->assertNotNull( OwnedRoleRegistry::current_generation( 'arm_roundtrip' ), 'Creation stamped the generation.' );

		$result = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::update_role( $r ),
			$this->request( array( 'role_key' => 'arm_roundtrip', 'capabilities' => array( 'read' => true, 'edit_posts' => true ) ) )
		);
		$this->assertSame( 200, $result['status'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_roundtrip']['capabilities']['edit_posts'] );

		$result = $this->dispatch( $delete, $this->request( array( 'role_key' => 'arm_roundtrip' ) ) );
		$this->assertSame( 200, $result['status'] );
		$this->assertArrayNotHasKey( 'arm_roundtrip', $GLOBALS['arm_test_roles'] );
	}

	/**
	 * Targets that do not exist are 404 for a fully-authorised caller, and the
	 * matrix reports unknown roles as skipped rows rather than failing the
	 * whole batch (existing client contract).
	 */
	public function test_missing_target_role_is_404_for_writes_and_skipped_in_the_matrix(): void {
		$this->sign_in_administrator();

		$update = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::update_role( $r ),
			$this->request( array( 'role_key' => 'arm_ghost', 'display_name' => 'Ghost' ) )
		);
		$this->assertSame( 404, $update['status'] );
		$this->assertSame( 'arm_role_not_found', $update['code'] );

		$delete = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::delete_role( $r ),
			$this->request( array( 'role_key' => 'arm_ghost' ) )
		);
		$this->assertSame( 404, $delete['status'] );

		$matrix = $this->dispatch(
			static fn( \WP_REST_Request $r ) => MatrixController::bulk_update( $r ),
			$this->matrix_request( array( array( 'role' => 'arm_ghost', 'capability' => 'read', 'granted' => true ) ) )
		);
		$this->assertSame( 200, $matrix['status'] );
		$data = $matrix['result']->get_data();
		$this->assertSame( 0, $data['applied'] );
		$this->assertSame( 1, $data['skipped'] );
	}

	// -----------------------------------------------------------------
	// B. Protected-role combinations and nested denials
	// -----------------------------------------------------------------

	/**
	 * Nested denial where one layer would allow: even a FORGED ownership
	 * lease naming the administrator role (the check that would otherwise
	 * pass) cannot unlock a protected role — the protected policy is asked
	 * first on delete, and the transition policy on the matrix.
	 */
	public function test_forged_ownership_lease_cannot_unprotect_the_administrator_role(): void {
		$this->sign_in_administrator();
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array(
			'administrator' => array(
				'display_name'  => 'Administrator',
				'registered_at' => '2026-11-01 00:00:00',
			),
		);
		$this->assertTrue( OwnedRoleRegistry::owns( 'administrator' ), 'Fixture: the forged lease satisfies the ownership layer.' );

		$delete = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::delete_role( $r ),
			$this->request( array( 'role_key' => 'administrator' ) )
		);
		$this->assertSame( 403, $delete['status'], 'Protected-role policy still refuses the delete.' );
		$this->assertSame( 'arm_protected_role', $delete['code'] );
		$this->assertArrayHasKey( 'administrator', $GLOBALS['arm_test_roles'] );

		$matrix = $this->dispatch(
			static fn( \WP_REST_Request $r ) => MatrixController::bulk_update( $r ),
			$this->matrix_request( array( array( 'role' => 'administrator', 'capability' => 'manage_options', 'granted' => false ) ) )
		);
		$data = $matrix['result']->get_data();
		$this->assertSame( 0, $data['applied'], 'The self-lockout revocation is refused.' );
		$this->assertSame( 'protected_role', $data['errors'][0]['code'] ?? '' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'], 'manage_options survived.' );

		$update = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::update_role( $r ),
			$this->request( array( 'role_key' => 'administrator', 'capabilities' => array( 'manage_options' => false ) ) )
		);
		$this->assertSame( 403, $update['status'], 'The update path refuses the same revocation.' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'] );
	}

	/**
	 * Ownership layer, nested under a passing permission gate: the actor may
	 * manage roles, but this role was not created by ARM. Denied on every
	 * write path, with the role and its capabilities untouched — including
	 * when a RELEASED lease exists for the key (history is not ownership).
	 */
	public function test_authorised_but_unowned_role_is_denied_without_mutation(): void {
		$this->sign_in_administrator();
		$this->seed_role( 'wpseo_manager', 'SEO Manager', array( 'read' => true, 'manage_options' => true ) );
		$before = $GLOBALS['arm_test_roles']['wpseo_manager'];

		$update = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::update_role( $r ),
			$this->request( array( 'role_key' => 'wpseo_manager', 'display_name' => 'Hijacked' ) )
		);
		$this->assertSame( 403, $update['status'] );
		$this->assertSame( 'arm_not_role_owner', $update['code'] );

		$delete = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::delete_role( $r ),
			$this->request( array( 'role_key' => 'wpseo_manager' ) )
		);
		$this->assertSame( 403, $delete['status'] );

		$matrix = $this->dispatch(
			static fn( \WP_REST_Request $r ) => MatrixController::bulk_update( $r ),
			$this->matrix_request( array( array( 'role' => 'wpseo_manager', 'capability' => 'edit_posts', 'granted' => true ) ) )
		);
		$data = $matrix['result']->get_data();
		$this->assertSame( 0, $data['applied'] );
		$this->assertSame( 'not_role_owner', $data['errors'][0]['code'] ?? '' );

		$this->assertSame( $before, $GLOBALS['arm_test_roles']['wpseo_manager'], 'Not one byte of the foreign role changed.' );

		// A RELEASED lease is history, not ownership (its role may be gone).
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ]['__released']['wpseo_manager'] = array(
			'registered_at' => '2026-10-01 00:00:01',
			'released_at'   => '2026-10-02 00:00:00',
		);
		$this->assertFalse( OwnedRoleRegistry::owns( 'wpseo_manager' ) );
		$delete = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::delete_role( $r ),
			$this->request( array( 'role_key' => 'wpseo_manager' ) )
		);
		$this->assertSame( 403, $delete['status'], 'A released lease is not ownership evidence.' );
	}

	/**
	 * False-deny guards for the target layer: a neighbouring key that merely
	 * LOOKS protected is not protected, and an ARM-owned custom role keeps
	 * full write access (the protection rules must not over-reach).
	 */
	public function test_protection_is_exact_and_owned_custom_roles_stay_writable(): void {
		$this->sign_in_administrator();
		$this->seed_owned_role( 'administrator_2', 'Administrator 2', array( 'read' => true ) );
		$this->seed_owned_role( 'arm_custom', 'ARM Custom', array( 'read' => true, 'edit_posts' => true ) );

		$revoke = $this->dispatch(
			static fn( \WP_REST_Request $r ) => MatrixController::bulk_update( $r ),
			$this->matrix_request( array( array( 'role' => 'arm_custom', 'capability' => 'edit_posts', 'granted' => false ) ) )
		);
		$data = $revoke['result']->get_data();
		$this->assertSame( 1, $data['applied'], 'An ARM-owned non-core role accepts a revocation.' );
		// WordPress stores an explicit denial as `cap => false` (it does not
		// unset the key), so the revocation is observable as a false value.
		$this->assertFalse( (bool) ( $GLOBALS['arm_test_roles']['arm_custom']['capabilities']['edit_posts'] ?? true ), 'The revocation was persisted.' );

		$delete = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::delete_role( $r ),
			$this->request( array( 'role_key' => 'administrator_2' ) )
		);
		$this->assertSame( 200, $delete['status'], 'Only the exact administrator key is protected.' );
		$this->assertArrayNotHasKey( 'administrator_2', $GLOBALS['arm_test_roles'] );
	}

	/**
	 * Reads are not ownership-gated: any caller who passes the permission gate
	 * can inspect a role it may not modify. (The ownership gate belongs to
	 * write paths only — applying it to reads would be a false deny.)
	 */
	public function test_reading_a_foreign_role_is_allowed(): void {
		$this->sign_in_administrator();
		$this->seed_role( 'wpseo_manager', 'SEO Manager', array( 'read' => true, 'manage_options' => true ) );

		$read = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::get_role( $r ),
			$this->request( array( 'role_key' => 'wpseo_manager' ) )
		);
		$this->assertSame( 200, $read['status'] );
		$data = $read['result']->get_data();
		$this->assertSame( 'wpseo_manager', $data['role_key'] );
		$this->assertTrue( (bool) $data['capabilities']['manage_options'] );

		$list = $this->dispatch( static fn( \WP_REST_Request $r ) => RolesController::list_roles( $r ), $this->request( array() ) );
		$this->assertSame( 200, $list['status'] );
		$keys = array_column( $list['result']->get_data(), 'role_key' );
		$this->assertContains( 'wpseo_manager', $keys, 'The listing is not filtered by ownership.' );
	}

	// -----------------------------------------------------------------
	// D. Boundary conditions
	// -----------------------------------------------------------------

	/**
	 * Identifier boundary shared by every write path: 191 characters create
	 * successfully, 192 are rejected — and a rejected create leaves no trace.
	 */
	public function test_role_key_length_boundary_is_enforced_without_partial_writes(): void {
		$this->sign_in_administrator();

		$max = str_repeat( 'a', 191 );
		$ok  = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::create_role( $r ),
			$this->request( array( 'role_key' => $max, 'display_name' => 'Max' ) )
		);
		$this->assertSame( 201, $ok['status'], 'A 191-character key is accepted.' );
		$this->assertArrayHasKey( $max, $GLOBALS['arm_test_roles'] );

		$too_long = $max . 'b';
		$rejected = $this->dispatch(
			static fn( \WP_REST_Request $r ) => RolesController::create_role( $r ),
			$this->request( array( 'role_key' => $too_long, 'display_name' => 'Too Long' ) )
		);
		$this->assertSame( 400, $rejected['status'], 'A 192-character key is rejected.' );
		$this->assertArrayNotHasKey( $too_long, $GLOBALS['arm_test_roles'] );
	}

	/**
	 * The matrix is atomic on input validation: one invalid row rejects the
	 * whole batch (400) and applies nothing — the caller has permission, so
	 * this is purely the input layer refusing to partially write.
	 */
	public function test_matrix_invalid_row_rejects_the_whole_batch_without_writes(): void {
		$this->sign_in_administrator();
		$this->seed_owned_role( 'arm_row_ok', 'Row OK', array( 'read' => true ) );
		$before = $GLOBALS['arm_test_roles']['arm_row_ok']['capabilities'];

		$result = $this->dispatch(
			static fn( \WP_REST_Request $r ) => MatrixController::bulk_update( $r ),
			$this->matrix_request(
				array(
					array( 'role' => 'arm_row_ok', 'capability' => 'edit_posts', 'granted' => true ),
					array( 'role' => 'arm_row_ok', 'capability' => 'bad cap!', 'granted' => true ),
				)
			)
		);

		$this->assertSame( 400, $result['status'] );
		$this->assertSame( 'arm_invalid_identifier', $result['code'] );
		$this->assertSame( $before, $GLOBALS['arm_test_roles']['arm_row_ok']['capabilities'], 'The valid row was not applied either.' );
		$this->assertSame( array(), $this->audit_actions() );
	}
}
