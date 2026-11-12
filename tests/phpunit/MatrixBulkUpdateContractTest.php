<?php
/**
 * REST contract tests for MatrixController::bulk_update
 * (Phase 2: AF-11 identifier policy).
 *
 * Contracts enforced here:
 *  - VALID mixed-case/dotted WordPress role/capability identifiers pass
 *    through VERBATIM (no sanitize_key() rewriting) and are applied.
 *  - INVALID identifiers reject the WHOLE batch with HTTP 400
 *    (arm_invalid_identifier) BEFORE any write is performed — no partial
 *    application, no silent rewrite, no journal churn.
 *  - The pre-existing semantics that must NOT change: unknown roles are
 *    skipped with reported counts and administrator revokes are
 *    protected.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\OwnedRoleRegistry;
use AdvancedRoleManager\Rest\MatrixController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/MatrixController.php';

class MatrixBulkUpdateContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	private function request( array $changes ): \WP_REST_Request {
		return new \WP_REST_Request( array( 'changes' => $changes ) );
	}

	/** AF-11: valid mixed-case identifiers keep their identity exactly. */
	public function test_valid_mixed_case_identifiers_are_preserved_and_applied(): void {
		test_set_role( 'Editor_X' );
		// Phase 3 ownership policy: the matrix writes capabilities only on
		// ARM-owned roles. This seed registers the test role the same way
		// RolesController::create_role does at runtime.
		OwnedRoleRegistry::register( 'Editor_X' );

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'Editor_X', 'capability' => 'Edit_Posts', 'granted' => true ),
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 1, $data['applied'] );
		$this->assertSame( 0, $data['skipped'] );

		$this->assertTrue(
			(bool) ( $GLOBALS['arm_test_roles']['Editor_X']['capabilities']['Edit_Posts'] ?? false ),
			'The grant is applied under the VERBATIM capability key ("Edit_Posts", not "edit_posts").'
		);
	}

	/** AF-11: an invalid identifier is a 400 and nothing was written. */
	public function test_invalid_identifier_rejects_whole_batch_with_400(): void {
		test_set_role( 'editor' );

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'editor', 'capability' => 'bad key!', 'granted' => true ),
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_identifier', $response->get_error_code() );

		$invalid = $response->get_data()['invalid'] ?? array();
		$this->assertCount( 1, $invalid, 'The offending row is reported.' );
		$this->assertSame( 'bad key!', $invalid[0]['capability'] );

		$this->assertTrue(
			! isset( $GLOBALS['arm_test_roles']['editor']['capabilities']['bad key!'] ),
			'No corrupt key is ever created.'
		);
		$this->assertCount( 0, (array) $GLOBALS['arm_test_inserts'], 'No audit write for a rejected batch.' );
	}

	/** AF-11 regression: a MIXED batch (valid + invalid rows) is rejected atomically — the old code applied valid rows. */
	public function test_mixed_batch_is_rejected_atomically(): void {
		test_set_role( 'editor' );

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'editor', 'capability' => 'edit_posts', 'granted' => true ), // valid
				array( 'role' => 'editor', 'capability' => 'Edit Posts', 'granted' => true ), // invalid (space)
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );

		$this->assertArrayNotHasKey(
			'edit_posts',
			(array) ( $GLOBALS['arm_test_roles']['editor']['capabilities'] ?? array() ),
			'The valid row is NOT applied: no partially applied batch.'
		);
		$this->assertCount( 0, (array) $GLOBALS['arm_test_inserts'], 'No audit row for a rejected batch.' );
	}

	/** Unchanged semantics: unknown roles are skipped (not applied, not rejected). */
	public function test_unknown_role_is_skipped_as_before(): void {
		test_set_role( 'editor' );

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'ghost_role', 'capability' => 'edit_posts', 'granted' => true ),
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( 0, $data['applied'] );
		$this->assertSame( 1, $data['skipped'] );
	}

	/** Unchanged semantics (regression): administrator revokes stay protected in the matrix path. */
	public function test_administrator_revoke_stays_protected(): void {
		$GLOBALS['arm_test_roles']['administrator'] = array(
			'name'         => 'administrator',
			'capabilities' => array( 'manage_options' => true ),
		);

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'administrator', 'capability' => 'manage_options', 'granted' => false ),
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( 0, $data['applied'] );
		$this->assertSame( 'protected_role', $data['errors'][0]['code'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'], 'The administrator capability is untouched.' );
	}

	/**
	 * WP-6B (UI-004): skipped rows are NAMED in the response so a mixed
	 * operation is explainable row by row, with a stable per-row code.
	 */
	public function test_skipped_rows_are_reported_as_named_items(): void {
		test_set_role( 'Editor_Named' );
		OwnedRoleRegistry::register( 'Editor_Named' );

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'ghost_role', 'capability' => 'edit_posts', 'granted' => true ), // unknown role
				array( 'capability' => 'edit_posts', 'granted' => true ),                  // malformed: no role
				array( 'role' => 'Editor_Named', 'capability' => 'edit_posts', 'granted' => true ),   // applied
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( 1, $data['applied'] );
		$this->assertSame( 2, $data['skipped'] );

		// The named rows preserve batch order and carry an explicit code.
		$items = $data['skipped_items'];
		$this->assertCount( 2, $items );
		$this->assertSame( 'ghost_role', $items[0]['role'] );
		$this->assertSame( 'edit_posts', $items[0]['capability'] );
		$this->assertSame( 'unknown_role', $items[0]['code'] );
		$this->assertSame( '', $items[1]['role'] );
		$this->assertSame( 'malformed_row', $items[1]['code'] );
	}

	/**
	 * WP-6B (OWN-004): a failed audit write (log() == 0) on an applied
	 * batch must be surfaced: the success-shaped response carries
	 * audit_logged:false plus an explicit audit_warning.
	 */
	public function test_failed_audit_write_is_surfaced_in_response(): void {
		test_set_role( 'Editor_Audit' );
		OwnedRoleRegistry::register( 'Editor_Audit' );
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true; // The audit-log insert fails.

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'Editor_Audit', 'capability' => 'edit_posts', 'granted' => true ),
			) )
		);

		// The mutation still happened...
		$this->assertTrue( (bool) ( $GLOBALS['arm_test_roles']['Editor_Audit']['capabilities']['edit_posts'] ?? false ) );

		// ...but the response never claims a complete audit trail.
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( 1, $data['applied'] );
		$this->assertFalse( $data['audit_logged'] );
		$this->assertArrayHasKey( 'audit_warning', $data );
		$this->assertCount( 0, $GLOBALS['arm_test_audit_db'], 'No audit row was written.' );
	}

	/**
	 * WP-6B semantics guard: a batch with NOTHING applied (all rows
	 * skipped/protected) never touches the audit log and never shows the
	 * warning — $audit_logged is deliberately unset when applied == 0.
	 */
	public function test_skip_only_batch_writes_no_audit_and_no_warning(): void {
		$GLOBALS['arm_test_roles']['administrator'] = array(
			'name'         => 'administrator',
			'capabilities' => array( 'manage_options' => true ),
		);

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'administrator', 'capability' => 'manage_options', 'granted' => false ), // protected
				array( 'role' => 'ghost_role', 'capability' => 'edit_posts', 'granted' => true ),      // unknown role
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( 0, $data['applied'] );
		$this->assertArrayNotHasKey( 'audit_logged', $data );
		$this->assertArrayNotHasKey( 'audit_warning', $data );
		$this->assertCount( 0, $GLOBALS['arm_test_audit_db'] );
	}

	/**
	 * WP-6B (OWN-001): the matrix ownership-gate exception for the
	 * administrator role is a deliberate PERMISSION, pinned by test:
	 * granting (not revoking) a capability to 'administrator' succeeds
	 * without any ownership evidence and is audited like any other change.
	 */
	public function test_grant_to_administrator_is_allowed_and_audited(): void {
		$GLOBALS['arm_test_roles']['administrator'] = array(
			'name'         => 'administrator',
			'capabilities' => array( 'manage_options' => true ),
		);

		$response = MatrixController::bulk_update(
			$this->request( array(
				array( 'role' => 'administrator', 'capability' => 'new_granted_cap', 'granted' => true ),
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$data = $response->get_data();
		$this->assertSame( 1, $data['applied'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['new_granted_cap'] );

		// The change is audited (one bulk row), not silently skipped.
		$this->assertCount( 1, $GLOBALS['arm_test_audit_db'] );
		$this->assertSame( 'bulk_update_matrix', $GLOBALS['arm_test_audit_db'][0]['action_type'] );
	}
}
