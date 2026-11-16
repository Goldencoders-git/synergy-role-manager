<?php
/**
 * AUD-05 / AUD-06 — REST contract for POST /audit/{id}/rollback.
 *
 * AUD-05: a rollback outcome must be reported with the status that actually
 * describes it. Previously EVERY failure came back as 400, so a database
 * failure read as a client error. The contract asserted here:
 *
 *   400 — invalid input (unrestorable/invalid captured state)
 *   403 — refused target (administrator role / role ARM does not own)
 *   404 — missing audit entry
 *   409 — conflict (already rolled back)
 *   503 — storage failure
 *
 * AUD-06: the trailing audit write is checked but never rewrites the primary
 * outcome: a successful rollback whose audit insert failed is still a 200
 * with `audit_logged: false`, never a fabricated error and never a silent
 * success pretending the trail is complete.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Rest\AuditController;
use PHPUnit\Framework\TestCase;

foreach ( array(
	'/src/Core/Database.php',
	'/src/Core/IpHelper.php',
	'/src/Core/OwnedRoleRegistry.php',
	'/src/Audit/AuditLogger.php',
	'/src/Audit/RollbackService.php',
	'/src/Rules/RuleRepository.php',
	'/src/Rest/RestServer.php',
	'/src/Rest/AuditController.php',
) as $rel ) {
	require_once dirname( __DIR__, 2 ) . $rel;
}

class RollbackRestStatusContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['wpdb']                    = new ARMTestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	private function seed_entry( string $action_type, string $object_type, string $object_key, $before_state ): int {
		AuditLogger::log( $action_type, $object_type, $object_key, $before_state, null );

		$last = array_key_last( $GLOBALS['arm_test_audit_db'] );
		$GLOBALS['arm_test_audit_db'][ $last ]['is_rolled_back'] = 0;

		return (int) $GLOBALS['arm_test_audit_db'][ $last ]['id'];
	}

	private function rollback( int $id ) {
		return AuditController::rollback( new \WP_REST_Request( array( 'id' => $id ) ) );
	}

	private function seed_owned_role( string $key, array $caps ): void {
		add_role( $key, $key, $caps );
		OwnedRoleRegistry::register( $key, $key );
	}

	/**
	 * Storage failure → 503 with the machine-readable kind. This is the case
	 * that used to be reported as 400 (a client error).
	 */
	public function test_storage_failure_maps_to_503(): void {
		$GLOBALS['arm_test_existing_tables'] = array(); // audit table gone

		$response = $this->rollback( 1 );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_rollback_failed', $response->get_error_code() );
		$this->assertSame( 503, $response->get_error_status() );
		$this->assertSame( 'storage', $response->get_error_data()['failure'] ?? null );
	}

	public function test_missing_entry_maps_to_404(): void {
		$response = $this->rollback( 999 );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 404, $response->get_error_status() );
		$this->assertSame( 'not_found', $response->get_error_data()['failure'] ?? null );
	}

	public function test_already_rolled_back_maps_to_409(): void {
		$id = $this->seed_entry( 'rename_role', 'role', 'editor', array( 'display_name' => 'Editor' ) );
		$GLOBALS['arm_test_audit_db'][ $id - 1 ]['is_rolled_back'] = 1;

		$response = $this->rollback( $id );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 409, $response->get_error_status() );
		$this->assertSame( 'conflict', $response->get_error_data()['failure'] ?? null );
	}

	public function test_protected_administrator_target_maps_to_403(): void {
		$id = $this->seed_entry( 'remove_capability', 'capability', 'edit_posts', array(
			'role'    => 'administrator',
			'cap'     => 'edit_posts',
			'had_cap' => true,
		) );

		$response = $this->rollback( $id );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 403, $response->get_error_status() );
		$this->assertSame( 'forbidden', $response->get_error_data()['failure'] ?? null );
	}

	public function test_unowned_foreign_role_maps_to_403(): void {
		test_set_role( 'foreign_role' );

		$id = $this->seed_entry( 'remove_capability', 'capability', 'edit_posts', array(
			'role'    => 'foreign_role',
			'cap'     => 'edit_posts',
			'had_cap' => true,
		) );

		$response = $this->rollback( $id );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 403, $response->get_error_status() );
	}

	public function test_invalid_captured_state_maps_to_400(): void {
		$id = $this->seed_entry( 'rename_role', 'role', 'editor', null );

		$response = $this->rollback( $id );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'invalid_input', $response->get_error_data()['failure'] ?? null );
	}

	/**
	 * Success is a 200 and claims nothing about a failed audit write it did
	 * not have to report.
	 */
	public function test_successful_rollback_returns_200_without_audit_warning(): void {
		$this->seed_owned_role( 'arm_ok', array( 'edit_posts' => false ) );

		$id = $this->seed_entry( 'update_role_caps', 'role', 'arm_ok', array(
			'capabilities' => array( 'edit_posts' => true ),
		) );

		$response = $this->rollback( $id );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'audit_logged', $response->get_data(), 'A logged rollback makes no failure claim.' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_ok']['capabilities']['edit_posts'] );
	}

	/**
	 * AUD-06: failed audit insert → the rollback still succeeded (200), the
	 * response says audit_logged = false, and the entry IS marked so the
	 * operator cannot roll it back twice.
	 */
	public function test_failed_audit_write_is_reported_truthfully_and_preserves_success(): void {
		$this->seed_owned_role( 'arm_audit_fail', array( 'edit_posts' => false ) );

		$id = $this->seed_entry( 'update_role_caps', 'role', 'arm_audit_fail', array(
			'capabilities' => array( 'edit_posts' => true ),
		) );

		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$response = $this->rollback( $id );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'], 'The rollback itself happened.' );
		$this->assertFalse( $data['audit_logged'], 'The missing audit event is reported, not hidden.' );
		$this->assertArrayHasKey( 'audit_warning', $data );

		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_audit_fail']['capabilities']['edit_posts'] );
		$entry = AuditLogger::get_entry( $id );
		$this->assertSame( 1, (int) $entry['is_rolled_back'], 'The successful rollback stays marked.' );
	}
}
