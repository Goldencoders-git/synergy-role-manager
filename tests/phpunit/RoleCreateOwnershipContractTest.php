<?php
/**
 * WP-1: secure role creation + ownership registration contract.
 *
 * Backend contract under test (RolesController::create_role):
 *  - The RAW submitted role key is validated, never silently rewritten
 *    (AF-11: sanitize_key() lossy normalization is gone).
 *  - add_role()'s return is the creation proof (WP_Roles, verified from
 *    WordPress 5.8 through 7.1.3: object ONLY when this call wrote).
 *  - A role that this request did not provably create is never adopted:
 *    no ownership registry entry, no HTTP 201, no audit event.
 *  - Ownership evidence must be PROVEN to have landed (registry read-back
 *    through OwnedRoleRegistry::owns(), P3.1-05 fail-closed); otherwise the
 *    just-created role is rolled back and the endpoint does not lie.
 *  - Administrator protections, authorization and duplicate-role behavior
 *    are covered by the existing suites (OwnershipGateTest et al.) and stay
 *    untouched — re-run in full after this file lands.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/RestServer.php';
require_once dirname(__DIR__, 2) . '/src/Rest/RolesController.php';

class RoleCreateOwnershipContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']  = '203.0.113.10';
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

	// ----- 1: a valid identifier is created verbatim, never rewritten ----

	public function test_valid_role_key_is_created_verbatim_and_owned(): void {
		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'ARM_Mixed-Case_1', 'display_name' => 'Mixed Case Role', 'capabilities' => array( 'read' => true ) ) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'ARM_Mixed-Case_1', $data['role_key'], 'The key is returned exactly as submitted.' );

		// Created verbatim in the modeled WordPress state.
		$this->assertSame( 'Mixed Case Role', $GLOBALS['arm_test_roles']['ARM_Mixed-Case_1']['name'] );
		$this->assertSame( array( 'read' => true ), $GLOBALS['arm_test_roles']['ARM_Mixed-Case_1']['capabilities'] );

		// Ownership established by creation itself.
		$this->assertTrue( OwnedRoleRegistry::owns( 'ARM_Mixed-Case_1' ) );

		// Exactly one audit event, for the successful creation.
		$this->assertSame( array( 'create_role' ), $this->audit_actions() );
	}

	// ----- 2: invalid identifiers are rejected, never transformed --------

	public function test_invalid_role_key_is_rejected_not_rewritten(): void {
		$bad_keys = array(
			'has space',        // whitespace
			'arm.dot.key',      // dot: not routable for /roles/{role}
			'خواندنی',          // non-ASCII
			'has*star',         // punctuation outside the contract
			'',                 // empty
			str_repeat( 'a', 192 ), // length cap 191
		);

		foreach ( $bad_keys as $key ) {
			$response = RolesController::create_role(
				$this->request( array( 'role_key' => $key, 'display_name' => 'X' ) )
			);
			$this->assertWPErrorWith( $response, 'arm_invalid_params', 400, "Identifier {$key} must be rejected." );
		}

		// Nothing was created under a silently rewritten key either.
		$this->assertArrayNotHasKey( 'hasspace', $GLOBALS['arm_test_roles'], 'sanitize_key()-style rewriting must not resurrect a rejected identifier.' );
		$this->assertArrayNotHasKey( 'armdotkey', $GLOBALS['arm_test_roles'] );
		$this->assertSame( array(), $GLOBALS['arm_test_options'], 'No side-effect writes may occur for a rejected request.' );
		$this->assertSame( array(), $this->audit_actions(), 'A rejection logs nothing.' );
	}

	// ----- 3+6: an unsuccessful add_role() never yields 201 (race model) --

	public function test_racing_foreign_creator_is_never_claimed_or_harmed(): void {
		// The double injects the foreign role INSIDE add_role(), after any
		// pre-check would have run — the exact check-time/create-time race.
		$GLOBALS['arm_test_add_role_race'] = true;

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'race_target', 'display_name' => 'ARM Would Be Owner?' ) )
		);

		$this->assertWPErrorWith( $response, 'arm_role_exists', 409, 'An unprovable creation is a conflict, never a 201.' );

		// The foreign writer's role survived, untouched and unclaimed.
		$this->assertSame(
			array( 'foreign_cap' => true ),
			$GLOBALS['arm_test_roles']['race_target']['capabilities'],
			'The racing creator’s role was not overwritten or adopted.'
		);
		$this->assertFalse( OwnedRoleRegistry::owns( 'race_target' ), 'Ownership must never be registered for a role this request did not create.' );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'race_target' ) );
		$this->assertSame( array(), $this->audit_actions(), 'No create_role audit evidence for a role that does not exist.' );
	}

	// ----- 4: failed creation leaves no registry entry ---------------------

	public function test_failed_creation_registers_nothing_and_audits_nothing(): void {
		$GLOBALS['arm_test_add_role_race'] = true;

		RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_create_fail', 'display_name' => 'Nope' ) )
		);

		$this->assertSame(
			array(),
			array_keys( $GLOBALS['arm_test_options'] ),
			'The ownership registry option must not exist after a failed creation.'
		);
		$this->assertSame( array(), $this->audit_actions() );
	}

	// ----- 5: a pre-existing role is never claimed as ARM-owned -----------

	public function test_preexisting_role_is_rejected_and_never_claimed(): void {
		test_set_role( 'arm_taken' );
		$GLOBALS['arm_test_roles']['arm_taken']['capabilities'] = array( 'import' => true );

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_taken', 'display_name' => 'Hostile Takeover', 'capabilities' => array( 'manage_options' => true ) ) )
		);

		$this->assertWPErrorWith( $response, 'arm_role_exists', 409 );
		$this->assertSame( array( 'import' => true ), $GLOBALS['arm_test_roles']['arm_taken']['capabilities'], 'The pre-existing role was not altered.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_taken' ), 'Duplicate-role behavior: no false ownership.' );
		$this->assertSame( array(), $this->audit_actions() );
	}

	// ----- 7: registry persistence failure is not reported as success ----

	public function test_registry_write_failure_rolls_back_and_reports_error(): void {
		$GLOBALS['arm_test_update_option_fail_next'] = true;

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_orphan_risk', 'display_name' => 'Roll Me Back' ) )
		);

		$this->assertWPErrorWith( $response, 'arm_role_registration_failed', 500, 'An unmanaged ARM-created role must never be reported as HTTP 201.' );

		// Rollback: the original site state is restored (the role was created
		// by THIS request, so removal is provably safe).
		$this->assertArrayNotHasKey( 'arm_orphan_risk', $GLOBALS['arm_test_roles'], 'The unclaimed role was removed instead of being left unmanaged.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_orphan_risk' ) );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'arm_orphan_risk' ) );
		$this->assertSame( array(), $this->audit_actions(), 'Nothing was fully accomplished, so the audit log records nothing.' );

		// Retry-safe: the next attempt uses healthy storage and succeeds.
		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_orphan_risk', 'display_name' => 'Retry' ) )
		);
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_orphan_risk' ) );
		$this->assertSame( array( 'create_role' ), $this->audit_actions() );
	}

	/**
	 * AUD-24 (Phase 3): the OWNERSHIP write succeeds but the GENERATION stamp
	 * (a write to the roles option) fails. A role whose generation cannot be
	 * proven must not be left behind as "managed": it is removed, the lease
	 * is released, nothing is audited as created, and no create_role rollback
	 * can ever delete a role it cannot identify.
	 */
	public function test_generation_stamp_failure_rolls_back_and_releases_the_lease(): void {
		$GLOBALS['arm_test_update_option_fail_name'] = 'wp_user_roles';

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_unprovable', 'display_name' => 'Unprovable' ) )
		);

		$this->assertWPErrorWith( $response, 'arm_role_registration_failed', 500, 'A role without provable generation is never reported as created.' );
		$this->assertArrayNotHasKey( 'arm_unprovable', $GLOBALS['arm_test_roles'], 'The unprovable role was removed.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_unprovable' ), 'No live lease survives the rollback.' );
		$this->assertTrue( OwnedRoleRegistry::was_owned( 'arm_unprovable' ), 'The ledger records what actually happened: ARM created it, then removed it.' );
		$this->assertSame( array(), $this->audit_actions(), 'No create_role audit row is written for a rolled-back creation.' );

		// Retry with healthy storage proves the rollback left no residue.
		$retry = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_unprovable', 'display_name' => 'Provable' ) )
		);
		$this->assertInstanceOf( \WP_REST_Response::class, $retry );
		$this->assertSame( 201, $retry->get_status() );
		$this->assertNotNull( OwnedRoleRegistry::current_generation( 'arm_unprovable' ), 'The retry establishes a provable generation.' );
	}
}
