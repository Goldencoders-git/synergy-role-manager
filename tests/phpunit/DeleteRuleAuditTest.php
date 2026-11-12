<?php
/**
 * Regression tests for the Phase 3 H-1 fix: RulesController::delete_rule()
 * must record a rule-deletion audit event (with a full rule snapshot as
 * before_state), return 404 for a nonexistent rule without logging anything,
 * and never report success when the deletion itself failed.
 *
 * WP-6B deltas to the contract (kept here because this suite owns it):
 *   - DATA-014: a wpdb delete failure is now a WP_Error with status 500
 *     (previously a success-shaped 200 { deleted: false }), and the 0-rows
 *     vanished-race case is a 404.
 *   - OWN-004: a failed audit insert no longer travels silently — the
 *     200 response carries audit_logged=false plus an audit_warning.
 *
 * The controller is exercised through its public contract:
 *   - WP_REST_Response/WP_Error with a 200/404/500 status and an array payload
 *   - AuditLogger::log() rows captured by the test wpdb double
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\RulesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RulesController.php';

class DeleteRuleAuditTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$this->reset_db_double();

		// Seed exactly one rule row that RuleRepository::get() can find.
		$GLOBALS['arm_test_rules_db'] = [
			7 => [
				'id'              => '7',
				'rule_name'       => 'Office-only editors',
				'role_key'        => 'editor',
				'capability_key'  => 'edit_posts',
				'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
				'match_logic'     => 'AND',
				'rule_action'     => 'allow',
				'is_active'       => '1',
				'priority'        => '10',
			],
		];
	}

	private function reset_db_double(): void {
		$GLOBALS['arm_test_rules_db']      = [];
		$GLOBALS['arm_test_rules_deleted'] = [];
		$GLOBALS['arm_test_rows_returned'] = null; // get_row result per test
		// ARM_TestWPDB is defined in the global namespace by bootstrap.php.
		$GLOBALS['wpdb'] = new \ARM_TestWPDB();
	}

	/**
	 * The audit event the controller is expected to emit, asserted against
	 * the actual wpdb insert the AuditLogger performed (public behavior).
	 *
	 * @return array|false
	 */
	private const AUDIT_TABLE_MARKER = 'arm_audit_log';

	private function audit_rows_filtered( string $action_type ) {
		$marker = self::AUDIT_TABLE_MARKER;
		return array_values(
			array_filter(
				$GLOBALS['arm_test_inserts'] ?? [],
				static function ( $row ) use ( $action_type, $marker ) {
					return is_string( $row['table'] ?? null )
						&& false !== strpos( $row['table'], $marker )
						&& $action_type === ( $row['data']['action_type'] ?? '' );
				}
			)
		);
	}

	private function audit_insert_count(): int {
		$marker = self::AUDIT_TABLE_MARKER;
		return count(
			array_filter(
				$GLOBALS['arm_test_inserts'] ?? [],
				static function ( $row ) use ( $marker ) {
					return is_string( $row['table'] ?? null )
						&& false !== strpos( $row['table'], $marker );
				}
			)
		);
	}

	// -------------------------------------------------------------------
	// TEST A — successful deletion is audit-logged exactly once
	// -------------------------------------------------------------------

	public function testSuccessfulDeleteRecordsDeleteRuleAuditEvent(): void {
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::delete_rule(
			new \WP_REST_Request( [ 'id' => 7 ] )
		);

		// The controller must report a successful deletion.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'deleted' => true ], $response->get_data() );

		// Exactly ONE delete_rule audit event, identifying the entity.
		$events = $this->audit_rows_filtered( 'delete_rule' );
		$this->assertCount( 1, $events, 'Exactly one delete_rule audit row must be inserted' );

		$data  = $events[0]['data'];
		$this->assertSame( 'rule', $data['object_type'] );
		$this->assertSame( '7', $data['object_key'] );

		// before_state carries the full rule snapshot captured BEFORE deletion.
		$before = json_decode( $data['before_state'], true );
		$this->assertSame( 'Office-only editors', $before['rule_name'] );
		$this->assertSame( 'editor', $before['role_key'] );
		$this->assertSame( 'edit_posts', $before['capability_key'] );
		$this->assertSame( 'allow', $before['rule_action'] );

		// The conditions_json column is exposed through `conditions` (the
		// convention taken from RulesController::list_rules) - not raw JSON.
		$this->assertArrayNotHasKey( 'conditions_json', $before );
		$this->assertIsArray( $before['conditions'] );
		$this->assertSame( 'ip', $before['conditions'][0]['type'] );

		// Deletion convention: after_state is "null" (JSON), i.e. nothing
		// exists after the event.
		$this->assertSame( 'null', $data['after_state'] );
	}

	public function testSuccessfulDeleteActuallyRemovedTheRule(): void {
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::delete_rule(
			new \WP_REST_Request( [ 'id' => 7 ] )
		);

		$this->assertSame( [ 'deleted' => true ], $response->get_data() );

		// The repository must have been asked to delete THIS rule id.
		$this->assertContains( 'arm_rules:7', $GLOBALS['arm_test_rules_deleted'] );
	}

	// -------------------------------------------------------------------
	// TEST B — missing rule: 404, no audit event, no false success
	// -------------------------------------------------------------------

	public function testMissingRuleReturns404WithoutAuditEvent(): void {
		// No rule row seeded for id 42 and get_row returns null.
		$GLOBALS['arm_test_rows_returned'] = null;

		$response = RulesController::delete_rule(
			new \WP_REST_Request( [ 'id' => 42 ] )
		);

		$this->assertSame( 404, $response->get_status() );

		// The frontend contract: an array payload containing `deleted` so it
		// can be handled the same way other delete responses are.
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'deleted', $data );
		$this->assertFalse( $data['deleted'], 'A missing rule must NOT be reported as deleted' );

		// No delete_rule audit event may be recorded for a rule that did
		// not exist - and, in fact, no audit insert at all.
		$this->assertSame( 0, $this->audit_insert_count() );
	}

	// -------------------------------------------------------------------
	// TEST C — deletion failure: no success, no audit event
	// -------------------------------------------------------------------

	public function testDeletionFailureReportsFailureWithoutAuditEvent(): void {
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];
		$GLOBALS['arm_test_wpdb_fail_next_delete'] = true;

		$response = RulesController::delete_rule(
			new \WP_REST_Request( [ 'id' => 7 ] )
		);

		// WP-6B (DATA-014): a failing (false) wpdb delete is a STORAGE
		// failure, not a success-shaped { deleted: false } 200. The
		// controller now returns a WP_Error with status 500; the
		// controller must NOT claim success in ANY status and must NOT
		// audit-log, because the deletion didn't happen.
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_rule_persistence_error', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );
		$this->assertSame( 0, $this->audit_insert_count(), 'No audit event when the rule was not actually deleted' );
		// The stale rule row must still be present in the double's store:
		// a failed delete may not have removed it.
		$this->assertArrayHasKey( 7, $GLOBALS['arm_test_rules_db'] );
	}

	// -------------------------------------------------------------------
	// TEST C2 — audit insert failure (B-9)
	//
	// Policy: the RULE deletion is the primary operation and the audit row
	// is best-effort (no transaction support in the table design). If the
	// audit insert fails, the deletion is still real and still reported as
	// deleted, but NO audit event exists — never the other way around.
	// -------------------------------------------------------------------

	public function testAuditInsertFailureDoesNotFabricateAuditRecord(): void {
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true; // the audit insert fails

		$response = RulesController::delete_rule( new \WP_REST_Request( [ 'id' => 7 ] ) );

		// The rule itself WAS deleted - success must stay honest, but the
		// response must NOT pretend the audit trail is complete (WP-6B
		// OWN-004: a failed audit write is surfaced as audit_logged=false
		// plus an explicit audit_warning, never silently swallowed).
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( true, $response->get_data()['deleted'] );
		$this->assertFalse( $response->get_data()['audit_logged'] ?? true, 'The failed audit write is explicitly flagged.' );
		$this->assertNotEmpty( (string) ( $response->get_data()['audit_warning'] ?? '' ), 'The warning is user-reportable.' );
		$this->assertContains( 'arm_rules:7', $GLOBALS['arm_test_rules_deleted'] );

		// And no audit event contraire to reality exists either.
		$this->assertSame( 0, $this->audit_insert_count() );
	}

	// -------------------------------------------------------------------
	// TEST C3 — zero-rows-affected delete (B-2 race scenario)
	//
	// The rule is found by get(), but between the lookup and the DELETE the
	// row vanishes: wpdb->delete() affects 0 rows. That is NOT a deletion.
	// -------------------------------------------------------------------

	public function testZeroRowDeleteReportsFailureWithoutAuditRecord(): void {
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];
		$GLOBALS['arm_test_wpdb_delete_result'] = 0; // row gone: nothing to delete

		$response = RulesController::delete_rule( new \WP_REST_Request( [ 'id' => 7 ] ) );

		// WP-6B (DATA-014): 0 affected rows is the vanished-race case —
		// same contract as the not-found pre-check: 404 with
		// { deleted: false }, never a success-shaped 200.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( [ 'deleted' => false ], $response->get_data(), 'A delete affecting zero rows must not report success' );
		$this->assertSame( 0, $this->audit_insert_count(), 'No audit event for an operation that did not occur' );
		$this->assertNotContains( 'arm_rules:7', $GLOBALS['arm_test_rules_deleted'] );
	}

	// -------------------------------------------------------------------
	// TEST D — isolation: each test starts from a clean slate
	// -------------------------------------------------------------------

	public function testStateIsResetBetweenTests(): void {
		// Sanity of isolation: after setUp() runs test_reset() and the db
		// double is rebuilt, no leaked audit rows or rule rows can exist.
		$this->assertCount( 0, $GLOBALS['arm_test_inserts'] );
		$this->assertCount( 0, $GLOBALS['arm_test_rules_deleted'] );
		$this->assertCount( 1, $GLOBALS['arm_test_rules_db'], 'setUp seeds exactly one rule' );
	}
}
