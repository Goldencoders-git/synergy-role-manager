<?php
/**
 * WP-6B (OWN-005): role update ordering contract.
 *
 * Backend contract under test (RolesController::update_role):
 *  - The ENTIRE input is validated BEFORE any mutation: a 4xx response
 *    (invalid capability key / protected-role refusal) must never leave a
 *    partially applied change (no renamed-and-rejected combination).
 *  - A failed wp_options write for the rename is a 500, never a success
 *    story: in-memory renames that could not persist are reported as
 *    failures.
 *  - A no-op update returns changed:false (and writes nothing).
 *  - OWN-004: a failed audit write (log() returning 0) still applies the
 *    mutation but the response carries audit_logged:false + audit_warning.
 *  - The Phase 3 ownership gate stays fail-closed: updates to roles ARM
 *    did not create are refused (403) before any read/write.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\OwnedRoleRegistry;
use AdvancedRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RolesController.php';

class RolesUpdateContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';
	}

	/**
	 * Seeds an ARM-owned role into BOTH modeled stores:
	 * - $GLOBALS['arm_test_roles'] backing get_role()/ARM_TestRole
	 *   (capability mutations land here),
	 * - $GLOBALS['arm_test_wp_roles'] backing wp_roles()
	 *   (display-name/roles-option reads/writes land here).
	 */
	private function seed_owned_role( string $key, string $display_name, array $capabilities ): void {
		$GLOBALS['arm_test_roles'][ $key ]     = array( 'name' => $display_name, 'capabilities' => $capabilities );
		$GLOBALS['arm_test_wp_roles'][ $key ]  = array( 'name' => $display_name, 'capabilities' => $capabilities );
		$GLOBALS['wp_roles']                   = wp_roles();
		OwnedRoleRegistry::register( $key, $display_name );
	}

	private function request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request( $params );
	}

	private function assertWPErrorWith( $response, string $code, int $status ): void {
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( $code, $response->get_error_code() );
		$this->assertSame( $status, $response->get_error_status() );
	}

	private function audit_actions(): array {
		$actions = array();
		foreach ( $GLOBALS['arm_test_audit_db'] as $row ) {
			$actions[] = $row['action_type'];
		}
		return $actions;
	}

	// ----- input validation happens before any write (OWN-005) ------------

	public function test_invalid_capability_key_rejects_without_applying_rename(): void {
		$this->seed_owned_role( 'arm_writer', 'ARM Writer', array( 'read' => true ) );

		$response = RolesController::update_role(
			$this->request( array(
				'role_key'     => 'arm_writer',
				'display_name' => 'Renamed First?',
				'capabilities' => array( 'read' => true, 'bad cap!' => true ),
			) )
		);

		$this->assertWPErrorWith( $response, 'arm_invalid_params', 400 );

		// The rename must NOT be persisted: the roles option write that the
		// old bug flowed through never happened.
		$this->assertArrayNotHasKey( 'wp_user_roles', $GLOBALS['arm_test_options'] );
		// The modeled WP state keeps the original name.
		$this->assertSame( 'ARM Writer', $GLOBALS['arm_test_roles']['arm_writer']['name'] );
		$this->assertSame( 'ARM Writer', $GLOBALS['wp_roles']->role_names['arm_writer'] );
		// Nothing changed at all: no audit trail for a rejected request.
		$this->assertSame( array(), $this->audit_actions(), 'A 400 must not leave an unaudited partial mutation behind.' );
	}

	// ----- ownership gate stays fail-closed -------------------------------

	public function test_update_of_foreign_role_is_refused_without_writes(): void {
		// An ARM role that was released (deleted) is no longer owned: the
		// registry holds the release record.
		$GLOBALS['arm_test_roles']['former_role']     = array( 'name' => 'Former', 'capabilities' => array( 'read' => true ) );
		$GLOBALS['arm_test_wp_roles']['former_role']  = array( 'name' => 'Former', 'capabilities' => array( 'read' => true ) );
		$GLOBALS['wp_roles']                          = wp_roles();
		OwnedRoleRegistry::register( 'former_role', 'Former' );
		OwnedRoleRegistry::unregister( 'former_role' );

		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'former_role', 'display_name' => 'Hijack?' ) )
		);

		$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403 );
		$this->assertSame( 'Former', $GLOBALS['arm_test_roles']['former_role']['name'] );
		$this->assertSame( array(), $this->audit_actions() );
	}

	public function test_unknown_role_returns_404(): void {
		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'ghost_role', 'display_name' => 'X' ) )
		);
		$this->assertWPErrorWith( $response, 'arm_role_not_found', 404 );
	}

	public function test_invalid_role_key_identifier_returns_400(): void {
		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'bad key', 'display_name' => 'X' ) )
		);
		$this->assertWPErrorWith( $response, 'arm_invalid_params', 400 );
	}

	// ----- the protected administrator refusal ALSO runs before write ------

	public function test_administrator_revocation_refused_before_rename_is_applied(): void {
		// The ownership gate requires an ARM registry entry to pass; the
		// unit-level fixture registers 'administrator' to reach the
		// protected-role validation branch (production registries never
		// contain core roles).
		$this->seed_owned_role( 'administrator', 'Administrator', array( 'manage_options' => true, 'read' => true ) );

		$response = RolesController::update_role(
			$this->request( array(
				'role_key'     => 'administrator',
				'display_name' => 'Renamed First?',
				'capabilities' => array( 'manage_options' => false, 'read' => true ),
			) )
		);

		$this->assertWPErrorWith( $response, 'arm_protected_role', 403 );

		// Self-lockout revocation AND rename: NEITHER was applied.
		$this->assertTrue( $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'] );
		$this->assertArrayNotHasKey( 'wp_user_roles', $GLOBALS['arm_test_options'] );
		$this->assertSame( 'Administrator', $GLOBALS['wp_roles']->role_names['administrator'] );
		$this->assertSame( array(), $this->audit_actions() );
	}

	public function test_administrator_explicit_false_revocation_is_refused_too(): void {
		// WP-6B (self-lockout guard hardening): WP's add_cap($cap, false)
		// denies the capability just like omitting the key — an explicit
		// false must not bypass the administrator protection.
		$this->seed_owned_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );

		$response = RolesController::update_role(
			$this->request( array(
				'role_key'     => 'administrator',
				'display_name' => 'Renamed First?',
				'capabilities' => array( 'manage_options' => false ),
			) )
		);

		$this->assertWPErrorWith( $response, 'arm_protected_role', 403 );
		$this->assertTrue( $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'] );
		$this->assertArrayNotHasKey( 'wp_user_roles', $GLOBALS['arm_test_options'] );
		$this->assertSame( array(), $this->audit_actions() );
	}

	public function test_administrator_grant_only_update_still_allowed(): void {
		// Positive control: granting a NEW cap to administrator is not a
		// revocation and must keep working (403s above must not over-reach).
		$this->seed_owned_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );

		$response = RolesController::update_role(
			$this->request( array(
				'role_key'     => 'administrator',
				'capabilities' => array( 'manage_options' => true, 'extra_cap' => true ),
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertTrue( $data['changed'] );
		$this->assertTrue( $GLOBALS['arm_test_roles']['administrator']['capabilities']['extra_cap'] );
		$this->assertSame( array( 'update_role_caps' ), $this->audit_actions() );
	}

	// ----- happy paths ------------------------------------------------------

	public function test_rename_only_update_persists_and_audits(): void {
		$this->seed_owned_role( 'arm_writer', 'ARM Writer', array( 'read' => true ) );

		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'arm_writer', 'display_name' => 'ARM Writer II' ) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['changed'] );

		// Persisted in the roles option AND reflected in the live object.
		$this->assertSame( 'ARM Writer II', $GLOBALS['arm_test_options']['wp_user_roles']['arm_writer']['name'] );
		$this->assertSame( 'ARM Writer II', $GLOBALS['wp_roles']->role_names['arm_writer'] );

		// Exactly one audit event, precisely typed as a rename.
		$this->assertSame( array( 'rename_role' ), $this->audit_actions() );
	}

	public function test_rename_and_capability_update_audits_two_separate_events(): void {
		$this->seed_owned_role( 'arm_writer', 'ARM Writer', array( 'read' => true ) );

		$response = RolesController::update_role(
			$this->request( array(
				'role_key'     => 'arm_writer',
				'display_name' => 'ARM Writer II',
				'capabilities' => array( 'read' => true, 'new_cap' => true ),
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertTrue( $data['changed'] );

		$this->assertTrue( $GLOBALS['arm_test_roles']['arm_writer']['capabilities']['new_cap'] );
		$this->assertSame( array( 'rename_role', 'update_role_caps' ), $this->audit_actions() );
	}

	public function test_noop_update_returns_changed_false_without_writes(): void {
		$this->seed_owned_role( 'arm_writer', 'ARM Writer', array( 'read' => true ) );

		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'arm_writer', 'display_name' => 'ARM Writer' ) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertFalse( $data['changed'] );
		$this->assertArrayNotHasKey( 'wp_user_roles', $GLOBALS['arm_test_options'] );
		$this->assertSame( array(), $this->audit_actions() );
	}

	// ----- persistence failure (500, never a fake success) ------------------

	public function test_failed_option_write_reports_rename_persistence_error(): void {
		$this->seed_owned_role( 'arm_writer', 'ARM Writer', array( 'read' => true ) );
		$GLOBALS['arm_test_update_option_fail_next'] = true; // The roles-option write fails.

		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'arm_writer', 'display_name' => 'ARM Writer II' ) )
		);

		$this->assertWPErrorWith( $response, 'arm_rename_persistence_error', 500 );
		// Nothing was persisted to the option store.
		$this->assertArrayNotHasKey( 'wp_user_roles', $GLOBALS['arm_test_options'] );
		// No success audit trail for a change that did not persist.
		$this->assertSame( array(), $this->audit_actions() );
	}

	// ----- OWN-004: failed audit write surfaces an explicit warning ---------

	public function test_failed_audit_write_applies_change_with_explicit_warning(): void {
		$this->seed_owned_role( 'arm_writer', 'ARM Writer', array( 'read' => true ) );
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true; // The audit-log insert fails.

		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'arm_writer', 'display_name' => 'ARM Writer II' ) )
		);

		// The MUTATION still happened: the rename is genuinely applied.
		$this->assertSame( 'ARM Writer II', $GLOBALS['arm_test_options']['wp_user_roles']['arm_writer']['name'] );

		// But the response never claims a complete audit trail.
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['changed'] );
		$this->assertFalse( $data['audit_logged'] );
		$this->assertArrayHasKey( 'audit_warning', $data );

		$this->assertSame( array(), $this->audit_actions() );
	}
}
