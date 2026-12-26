<?php
/**
 * SRM-1115-013 regression coverage: verified, atomic capability mutations and
 * verified/idempotent rollback paths.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Audit\RollbackService;
use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Rest\MatrixController;
use SynergyRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/src/Audit/RollbackService.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/MatrixController.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RolesController.php';

class MutationVerificationTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';
	}

	private function seed_owned_role( string $key, array $capabilities, string $name = 'ARM Role' ): void {
		$GLOBALS['arm_test_roles'][ $key ]    = array( 'name' => $name, 'capabilities' => $capabilities );
		$GLOBALS['arm_test_wp_roles'][ $key ] = array( 'name' => $name, 'capabilities' => $capabilities );
		$GLOBALS['wp_roles']                  = wp_roles();
		OwnedRoleRegistry::register( $key, $name );
	}

	private function bulk( array $changes ): \WP_REST_Response {
		$response = MatrixController::bulk_update( new \WP_REST_Request( array( 'changes' => $changes ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		return $response;
	}

	private function seed_audit_entry( string $action_type, string $object_type, string $object_key, $before_state ): int {
		AuditLogger::log( $action_type, $object_type, $object_key, $before_state, null );
		$last = array_key_last( $GLOBALS['arm_test_audit_db'] );
		$GLOBALS['arm_test_audit_db'][ $last ]['is_rolled_back'] = 0;
		return (int) $GLOBALS['arm_test_audit_db'][ $last ]['id'];
	}

	// ------------------------------------------------------------------
	// MatrixController::bulk_update atomicity + duplicates
	// ------------------------------------------------------------------

	public function test_matrix_write_failure_rolls_back_prior_changes(): void {
		$this->seed_owned_role( 'arm_matrix', array( 'a_cap' => true ) );
		$GLOBALS['arm_test_role_add_cap_fail'] = 'c_cap';

		$data = $this->bulk(
			array(
				array( 'role' => 'arm_matrix', 'capability' => 'b_cap', 'granted' => true ),
				array( 'role' => 'arm_matrix', 'capability' => 'c_cap', 'granted' => true ),
			)
		)->get_data();

		$this->assertSame( 0, $data['applied'] );
		$this->assertTrue( $data['rolled_back'] );
		$this->assertSame( 'capability_write_failed', $data['errors'][0]['code'] );
		$this->assertSame( 'c_cap', $data['errors'][0]['capability'] );

		$caps = $GLOBALS['arm_test_roles']['arm_matrix']['capabilities'];
		$this->assertTrue( $caps['a_cap'] );
		$this->assertArrayNotHasKey( 'b_cap', $caps, 'the earlier write was compensated' );
		$this->assertArrayNotHasKey( 'c_cap', $caps );
		$this->assertCount( 0, (array) $GLOBALS['arm_test_audit_db'], 'a fully rolled back batch writes no audit row' );
	}

	public function test_matrix_partial_rollback_reports_remaining_and_audits_only_remaining(): void {
		$this->seed_owned_role( 'arm_matrix', array( 'a_cap' => true ) );
		$GLOBALS['arm_test_role_add_cap_fail']    = 'c_cap';
		$GLOBALS['arm_test_role_remove_cap_fail'] = 'b_cap';

		$data = $this->bulk(
			array(
				array( 'role' => 'arm_matrix', 'capability' => 'b_cap', 'granted' => true ),
				array( 'role' => 'arm_matrix', 'capability' => 'c_cap', 'granted' => true ),
			)
		)->get_data();

		$this->assertSame( 1, $data['applied'], 'only the change that genuinely remains is counted' );
		$this->assertTrue( $data['rolled_back'] === false );
		$this->assertTrue( $data['partial'] );
		$this->assertSame( 'b_cap', $data['rollback_errors'][0]['capability'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_matrix']['capabilities']['b_cap'] );
		$this->assertArrayNotHasKey( 'c_cap', $GLOBALS['arm_test_roles']['arm_matrix']['capabilities'] );

		$this->assertCount( 1, (array) $GLOBALS['arm_test_audit_db'] );
		$row = $GLOBALS['arm_test_audit_db'][0];
		$this->assertSame( 'bulk_update_matrix', $row['action_type'] );
		$this->assertSame(
			array( 'arm_matrix' => array( 'b_cap' => null ) ),
			json_decode( (string) $row['before_state'], true )
		);
		$this->assertSame(
			array( 'arm_matrix' => array( 'b_cap' => true ) ),
			json_decode( (string) $row['after_state'], true )
		);
	}

	public function test_matrix_duplicate_rows_are_aggregated_and_before_state_uses_original_value(): void {
		$this->seed_owned_role( 'arm_matrix', array() );

		$same = $this->bulk(
			array(
				array( 'role' => 'arm_matrix', 'capability' => 'dup_cap', 'granted' => true ),
				array( 'role' => 'arm_matrix', 'capability' => 'dup_cap', 'granted' => true ),
			)
		)->get_data();

		$this->assertSame( 1, $same['applied'] );
		$this->assertSame( 1, $same['skipped'] );
		$this->assertSame( 'duplicate_entry', $same['skipped_items'][0]['code'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_matrix']['capabilities']['dup_cap'] );

		$this->assertCount( 1, (array) $GLOBALS['arm_test_audit_db'] );
		$row = $GLOBALS['arm_test_audit_db'][0];
		$this->assertSame(
			array( 'arm_matrix' => array( 'dup_cap' => null ) ),
			json_decode( (string) $row['before_state'], true ),
			'before_state reflects the original stored state'
		);
		$this->assertSame(
			array( 'arm_matrix' => array( 'dup_cap' => true ) ),
			json_decode( (string) $row['after_state'], true )
		);
	}

	public function test_matrix_conflicting_duplicates_apply_last_request_from_original_state(): void {
		$this->seed_owned_role( 'arm_matrix', array() );

		$data = $this->bulk(
			array(
				array( 'role' => 'arm_matrix', 'capability' => 'flip_cap', 'granted' => true ),
				array( 'role' => 'arm_matrix', 'capability' => 'flip_cap', 'granted' => false ),
			)
		)->get_data();

		$this->assertSame( 1, $data['applied'] );
		$this->assertSame( 1, $data['skipped'] );
		$this->assertFalse( (bool) $GLOBALS['arm_test_roles']['arm_matrix']['capabilities']['flip_cap'] );

		$this->assertCount( 1, (array) $GLOBALS['arm_test_audit_db'] );
		$row = $GLOBALS['arm_test_audit_db'][0];
		$this->assertSame(
			array( 'arm_matrix' => array( 'flip_cap' => null ) ),
			json_decode( (string) $row['before_state'], true ),
			'before_state is null (absent), never the in-batch true value'
		);
		$this->assertSame(
			array( 'arm_matrix' => array( 'flip_cap' => false ) ),
			json_decode( (string) $row['after_state'], true )
		);
	}

	// ------------------------------------------------------------------
	// RolesController::update_role partial failure rollback
	// ------------------------------------------------------------------

	public function test_role_update_cap_failure_rolls_back_rename_and_caps(): void {
		$this->seed_owned_role( 'arm_writer', array( 'read' => true ), 'ARM Writer' );
		$GLOBALS['arm_test_role_add_cap_fail'] = 'new_cap';

		$response = RolesController::update_role(
			new \WP_REST_Request(
				array(
					'role_key'     => 'arm_writer',
					'display_name' => 'ARM Writer II',
					'capabilities' => array( 'read' => true, 'new_cap' => true ),
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_capability_persistence_error', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );
		$data = $response->get_error_data();
		$this->assertTrue( $data['rolled_back'] );

		$this->assertSame( 'ARM Writer', $GLOBALS['wp_roles']->role_names['arm_writer'] );
		$this->assertSame( 'ARM Writer', $GLOBALS['arm_test_options']['wp_user_roles']['arm_writer']['name'], 'the persisted rename was rolled back too' );
		$this->assertSame( array( 'read' => true ), $GLOBALS['arm_test_roles']['arm_writer']['capabilities'] );
		$this->assertCount( 0, (array) $GLOBALS['arm_test_audit_db'], 'no audit row for a fully compensated update' );
	}

	public function test_role_update_cap_removal_failure_reports_error_without_changing_state(): void {
		$this->seed_owned_role( 'arm_writer', array( 'read' => true, 'old_cap' => true ), 'ARM Writer' );
		$GLOBALS['arm_test_role_remove_cap_fail'] = 'old_cap';

		$response = RolesController::update_role(
			new \WP_REST_Request(
				array(
					'role_key'     => 'arm_writer',
					'capabilities' => array( 'read' => true ),
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_capability_persistence_error', $response->get_error_code() );
		$this->assertSame( array( 'read' => true, 'old_cap' => true ), $GLOBALS['arm_test_roles']['arm_writer']['capabilities'] );
		$this->assertCount( 0, (array) $GLOBALS['arm_test_audit_db'] );
	}

	public function test_role_update_partial_rollback_reports_partial_and_audits_residual(): void {
		$this->seed_owned_role( 'arm_writer', array( 'read' => true ), 'ARM Writer' );
		$GLOBALS['arm_test_role_add_cap_fail'] = array( 'new_cap', 'read' );

		$response = RolesController::update_role(
			new \WP_REST_Request(
				array(
					'role_key'     => 'arm_writer',
					'capabilities' => array( 'new_cap' => true ),
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 500, $response->get_error_status() );
		$data = $response->get_error_data();
		$this->assertFalse( $data['rolled_back'] );
		$this->assertTrue( $data['partial'] );
		$this->assertArrayNotHasKey( 'read', $GLOBALS['arm_test_roles']['arm_writer']['capabilities'], 'the uncompensated removal genuinely remains' );
		$this->assertArrayNotHasKey( 'new_cap', $GLOBALS['arm_test_roles']['arm_writer']['capabilities'] );

		$rows = array_values( (array) $GLOBALS['arm_test_audit_db'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'update_role_caps', $rows[0]['action_type'] );
		$this->assertSame(
			array( 'capabilities' => array( 'read' => true ) ),
			json_decode( (string) $rows[0]['before_state'], true )
		);
		$this->assertSame(
			array( 'capabilities' => array( 'read' => null ) ),
			json_decode( (string) $rows[0]['after_state'], true )
		);
	}

	// ------------------------------------------------------------------
	// RollbackService read-back verification + idempotent retries
	// ------------------------------------------------------------------

	public function test_update_role_caps_rollback_verifies_write(): void {
		$this->seed_owned_role( 'arm_rb', array( 'existing' => true ) );
		$id = $this->seed_audit_entry(
			'update_role_caps',
			'role',
			'arm_rb',
			array( 'capabilities' => array( 'blocked_cap' => true ) )
		);
		$GLOBALS['arm_test_role_add_cap_fail'] = 'blocked_cap';

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'storage', $result['failure'] );
		$this->assertSame( array( 'blocked_cap' ), $result['failed'] );
		$this->assertArrayNotHasKey( 'blocked_cap', $GLOBALS['arm_test_roles']['arm_rb']['capabilities'] );
		$this->assertSame( 0, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'], 'unverified restore does not mark the entry' );
	}

	public function test_single_cap_rollback_verifies_write(): void {
		$this->seed_owned_role( 'arm_rb', array() );
		$id = $this->seed_audit_entry(
			'add_capability',
			'capability',
			'arm_rb',
			array( 'role' => 'arm_rb', 'cap' => 'blocked_cap', 'had_cap' => true )
		);
		$GLOBALS['arm_test_role_add_cap_fail'] = 'blocked_cap';

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'storage', $result['failure'] );
		$this->assertArrayNotHasKey( 'blocked_cap', $GLOBALS['arm_test_roles']['arm_rb']['capabilities'] );
		$this->assertSame( 0, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'] );
	}

	public function test_bulk_rollback_verifies_writes_and_reports_failed_capability(): void {
		$this->seed_owned_role( 'arm_rb', array() );
		$id = $this->seed_audit_entry(
			'bulk_update_matrix',
			'role',
			'arm_rb',
			array( 'arm_rb' => array( 'blocked_cap' => true ) )
		);
		$GLOBALS['arm_test_role_add_cap_fail'] = 'blocked_cap';

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'storage', $result['failure'] );
		$this->assertTrue( $result['partial'] );
		$this->assertSame( array( 'arm_rb' ), $result['skipped'] );
		$this->assertSame( array( 'arm_rb:blocked_cap' ), $result['failed'] );
		$this->assertArrayNotHasKey( 'blocked_cap', $GLOBALS['arm_test_roles']['arm_rb']['capabilities'] );
		$this->assertSame( 0, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'] );
	}

	public function test_capability_rollback_retry_after_mark_failure_is_idempotent(): void {
		$this->seed_owned_role( 'arm_rb', array( 'read' => true ) );
		$id = $this->seed_audit_entry(
			'update_role_caps',
			'role',
			'arm_rb',
			array( 'capabilities' => array( 'read' => false ) )
		);

		// First attempt restores read=false, then the marking write fails.
		$GLOBALS['arm_test_wpdb_update_result'] = false;
		$first = RollbackService::rollback( $id );
		$this->assertFalse( $first['success'] );
		$this->assertSame( 'storage', $first['failure'] );
		$this->assertFalse( (bool) $GLOBALS['arm_test_roles']['arm_rb']['capabilities']['read'] );
		$this->assertSame( 0, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'] );

		// Retry: the target state already holds, so no write is needed — even
		// with capability writes blocked the retry completes and marks.
		$GLOBALS['arm_test_role_add_cap_fail'] = 'read';
		$retry = RollbackService::rollback( $id );
		$this->assertTrue( $retry['success'], $retry['message'] );
		$this->assertSame( 1, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'] );
	}

	public function test_delete_role_rollback_retry_after_mark_failure_completes_idempotently(): void {
		// ARM created and then deleted the role.
		$GLOBALS['arm_test_roles']['arm_del'] = array( 'name' => 'Del Role', 'capabilities' => array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_del', 'Del Role' );
		unset( $GLOBALS['arm_test_roles']['arm_del'] );
		OwnedRoleRegistry::unregister( 'arm_del' );

		$id = $this->seed_audit_entry(
			'delete_role',
			'role',
			'arm_del',
			array( 'display_name' => 'Del Role', 'capabilities' => array( 'read' => true ) )
		);

		$GLOBALS['arm_test_wpdb_update_result'] = false;
		$first = RollbackService::rollback( $id );
		$this->assertFalse( $first['success'] );
		$this->assertSame( 'storage', $first['failure'] );
		$this->assertArrayHasKey( 'arm_del', $GLOBALS['arm_test_roles'], 'the role was recreated' );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_del' ) );
		$this->assertSame( 0, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'] );

		$retry = RollbackService::rollback( $id );
		$this->assertTrue( $retry['success'], $retry['message'] );
		$this->assertSame( 1, (int) $GLOBALS['arm_test_audit_db'][0]['is_rolled_back'] );
		$this->assertSame( array( 'read' => true ), $GLOBALS['arm_test_roles']['arm_del']['capabilities'] );
	}
}
