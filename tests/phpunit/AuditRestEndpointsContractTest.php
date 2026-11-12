<?php
/**
 * WP-6B REST contract tests for the audit endpoints:
 *
 *  - DATA-010: a storage failure is a distinct outcome — /audit returns a
 *    500 WP_Error (never a success-shaped empty page) and /audit/{id}
 *    distinguishes missing (404) from unreadable (500).
 *  - DATA-015: the is_rolled_back filter is part of the URL contract —
 *    BOTH states (0 = pending, 1 = done) are accepted and validated;
 *    anything else is a 400, never a silently ignored filter.
 *  - DATA-005: entries are annotated with a server-computed `rollbackable`
 *    flag so the UI stops offering always-refused rollback actions.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Audit\AuditLogger;
use AdvancedRoleManager\Rest\AuditController;
use PHPUnit\Framework\TestCase;

foreach ( array(
	'/includes/Core/Database.php',
	'/includes/Core/IpHelper.php',
	'/includes/Audit/AuditLogger.php',
	'/includes/Audit/RollbackService.php',
	'/includes/Core/OwnedRoleRegistry.php',
	'/includes/Rest/AuditController.php',
	'/includes/Rest/RestServer.php',
	'/includes/Rest/CapabilitiesController.php',
	'/includes/Rest/RolesController.php',
	'/includes/Rest/MatrixController.php',
	'/includes/Rest/AttributionController.php',
	'/includes/Rest/RulesController.php',
	'/includes/Rest/SettingsController.php',
	'/includes/Rules/RuleEngine.php',
	'/includes/Rules/RuleRepository.php',
) as $rel ) {
	require_once dirname( __DIR__, 2 ) . $rel;
}

class AuditRestEndpointsContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
	}

	// -------------------------------------------------------------------
	// DATA-010: storage failure is never an empty-200.
	// -------------------------------------------------------------------

	public function test_list_returns_500_wp_error_on_storage_failure(): void {
		$GLOBALS['arm_test_existing_tables'] = array(); // audit table gone

		$response = AuditController::list_entries( new \WP_REST_Request( array() ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_audit_storage_failed', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );
	}

	public function test_get_entry_distinguishes_missing_404_from_broken_500(): void {
		// Missing: healthy table, unknown id.
		$response = AuditController::get_entry( new \WP_REST_Request( array( 'id' => 999 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_audit_not_found', $response->get_error_code() );
		$this->assertSame( 404, $response->get_error_status() );

		// Broken: table gone → storage failure, NOT a fake 404.
		$GLOBALS['arm_test_existing_tables'] = array();
		$response = AuditController::get_entry( new \WP_REST_Request( array( 'id' => 999 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_audit_storage_failed', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );
	}

	// -------------------------------------------------------------------
	// DATA-005: server-computed rollbackable annotation.
	// -------------------------------------------------------------------

	public function test_entries_carry_rollbackable_annotation(): void {
		AuditLogger::log( 'rename_role', 'role', 'editor', array(), array() );
		AuditLogger::log( 'delete_rule', 'rule', '5', array(), null );

		$last_two = array_slice( $GLOBALS['arm_test_audit_db'], 0 );
		$rename_id = $last_two[0]['id'];
		$rule_id   = $last_two[1]['id'];

		$response = AuditController::get_entry( new \WP_REST_Request( array( 'id' => $rename_id ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertTrue( $response->get_data()['rollbackable'], 'Role/capability mutations are rollbackable.' );

		$response = AuditController::get_entry( new \WP_REST_Request( array( 'id' => $rule_id ) ) );
		$this->assertFalse( $response->get_data()['rollbackable'], 'Rule-builder events cannot be rolled back (RollbackService refuses them).' );

		// The list endpoint exposes exactly the same flag per row.
		$result = AuditController::list_entries( new \WP_REST_Request( array() ) )->get_data();
		$flags_by_id = array();
		foreach ( $result['items'] as $row ) {
			$flags_by_id[ $row['id'] ] = $row['rollbackable'];
		}
		$this->assertTrue( $flags_by_id[ $rename_id ] );
		$this->assertFalse( $flags_by_id[ $rule_id ] );
	}

	// -------------------------------------------------------------------
	// DATA-015: the is_rolled_back filter (0 AND 1) is honored.
	// -------------------------------------------------------------------

	private function seed_two_entries_one_rolled_back(): array {
		$id_not_rolled  = AuditLogger::log( 'rename_role', 'role', 'editor', array(), array() );
		$id_rolled_back = AuditLogger::log( 'rename_role', 'role', 'author', array(), array() );

		$GLOBALS['arm_test_audit_db'][ $id_rolled_back - 1 ]['is_rolled_back'] = 1;

		return array( $id_not_rolled, $id_rolled_back );
	}

	public function test_filter_is_rolled_back_1_returns_only_rolled_back_entries(): void {
		list( $id_not_rolled, $id_rolled_back ) = $this->seed_two_entries_one_rolled_back();

		$result = AuditController::list_entries(
			new \WP_REST_Request( array( 'is_rolled_back' => 1 ) )
		)->get_data();

		$this->assertSame( 1, $result['total'], 'Only the rolled-back entry matches.' );
		foreach ( $result['items'] as $row ) {
			$this->assertSame( $id_rolled_back, (int) $row['id'] );
		}
	}

	public function test_filter_is_rolled_back_0_returns_only_pending_entries(): void {
		list( $id_not_rolled, $id_rolled_back ) = $this->seed_two_entries_one_rolled_back();

		// DATA-015 regression essence: the filter value 0 selects the
		// PENDING entries — under the previous truthiness guard this value
		// was dropped and both states came back.
		$result = AuditController::list_entries(
			new \WP_REST_Request( array( 'is_rolled_back' => 0 ) )
		)->get_data();

		$this->assertSame( 1, $result['total'], 'The 0 filter must reach the query.' );
		foreach ( $result['items'] as $row ) {
			$this->assertSame( $id_not_rolled, (int) $row['id'] );
		}
	}

	public function test_filter_is_rolled_back_1_accepts_string_values_like_rest_would(): void {
		list( , $id_rolled_back ) = $this->seed_two_entries_one_rolled_back();

		// URL parameters arrive as strings; the contract must not depend on
		// the caller casting.
		$result = AuditController::list_entries(
			new \WP_REST_Request( array( 'is_rolled_back' => '1' ) )
		)->get_data();

		$this->assertSame( 1, $result['total'] );
		$this->assertSame( $id_rolled_back, (int) $result['items'][0]['id'] );
	}

	public function test_filter_is_rolled_back_invalid_value_is_a_400_not_a_silent_ignore(): void {
		$this->seed_two_entries_one_rolled_back();

		$response = AuditController::list_entries(
			new \WP_REST_Request( array( 'is_rolled_back' => 2 ) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_invalid_params', $response->get_error_code() );
		$this->assertSame( 400, $response->get_error_status() );
	}

	public function test_no_filter_returns_both_states(): void {
		$this->seed_two_entries_one_rolled_back();

		$result = AuditController::list_entries( new \WP_REST_Request( array() ) )->get_data();

		$this->assertSame( 2, $result['total'] );
	}
}
