<?php
/**
 * AF-06 server-side contract, tightened by WP-6B (DATA-010): the audit
 * LIST never fabricates data — a storage failure is now a distinguished
 * outcome (get_entries() returns null, which the REST layer turns into a
 * 500), while a genuinely empty audit log keeps the valid
 * { items: [], total: 0 } page. Reporting a broken table as "the log is
 * empty" was the exact masquerade this contract is here to prevent.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\AuditLogger;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';

class AuditEntriesContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
	}

	public function test_populated_listing_returns_rows_and_pagination(): void {
		AuditLogger::log( 'rename_role', 'role', 'editor', array( 'display_name' => 'Editor' ), array( 'display_name' => 'Editor X' ) );
		AuditLogger::log( 'rename_role', 'role', 'author', array( 'display_name' => 'Author' ), array( 'display_name' => 'Author X' ) );

		$result = AuditLogger::get_entries( 1, 20 );

		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 20, $result['per_page'] );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( 1, $result['total_pages'] );
		$this->assertCount( 2, $result['items'], 'Rows are returned verbatim.' );
		$this->assertIsArray( $result['items'] );
	}

	public function test_empty_log_returns_a_valid_empty_page(): void {
		$result = AuditLogger::get_entries();

		$this->assertSame( array( 'items', 'total', 'page', 'per_page', 'total_pages' ), array_keys( $result ) );
		$this->assertSame( array(), $result['items'], 'A genuinely empty log is an empty ARRAY in the contract.' );
		$this->assertSame( 0, $result['total'] );
	}

	/**
	 * DATA-016 regression: pagination arguments are guarded inside the
	 * public read. A non-positive per_page previously reached the
	 * total_pages division as a DivisionByZeroError fatal, and a negative
	 * per_page produced an invalid negative LIMIT (a storage failure on a
	 * real engine). The reported page/per_page always describe the rows
	 * actually read.
	 */
	public function test_non_positive_pagination_is_clamped_not_fatal(): void {
		AuditLogger::log( 'rename_role', 'role', 'one', array(), array() );
		AuditLogger::log( 'rename_role', 'role', 'two', array(), array() );

		$result = AuditLogger::get_entries( 1, 0 );
		$this->assertSame( 1, $result['per_page'] );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( 2, $result['total_pages'] );
		$this->assertCount( 1, $result['items'] );

		$result = AuditLogger::get_entries( 0, -5 );
		$this->assertSame( 1, $result['page'], 'The reported page describes the rows actually read.' );
		$this->assertSame( 1, $result['per_page'] );
		$this->assertCount( 1, $result['items'] );
	}

	public function test_storage_failure_returns_null_not_a_fabricated_empty_page(): void {
		// Model the real failure: the required table does not exist.
		$GLOBALS['arm_test_existing_tables'] = array();

		$result = AuditLogger::get_entries();

		// WP-6B (DATA-010): null is the storage-failure signal — the previous
		// behavior returned a success-shaped { items: [], total: 0 }, which
		// read as "the audit log is empty" over REST and erased the failure.
		$this->assertNull( $result, 'A broken audit table must NOT masquerade as an empty log.' );
		$this->assertStringContainsString(
			"doesn't exist",
			(string) ( $GLOBALS['wpdb']->last_error ?? '' ),
			'The modeled failure remains diagnosable through wpdb error state.'
		);
	}

	// ---- WP-6B (DATA-009): deterministic same-second ordering ------------

	public function test_same_second_entries_are_ordered_by_id_desc_not_engine_order(): void {
		// Three logs in the SAME second: created_at is identical for all of
		// them, so without the id tiebreaker the order between them was
		// engine-resolved (potentially unstable).
		$id1 = AuditLogger::log( 'rename_role', 'role', 'one', array(), array() );
		$id2 = AuditLogger::log( 'rename_role', 'role', 'two', array(), array() );
		$id3 = AuditLogger::log( 'rename_role', 'role', 'three', array(), array() );

		$this->assertNotSame( $id1, $id2, 'Guard: the ids really differ.' );
		$this->assertSame(
			(string) $GLOBALS['arm_test_audit_db'][ $id1 - 1 ]['created_at'],
			(string) $GLOBALS['arm_test_audit_db'][ $id2 - 1 ]['created_at'],
			'Guard: the seeds really do share second-granularity created_at.'
		);
		$result = AuditLogger::get_entries( 1, 20 );

		$this->assertSame(
			array( $id3, $id2, $id1 ),
			array_map( static function ( $row ) { return (int) $row['id']; }, $result['items'] ),
			'created_at DESC, id DESC: newest id first, deterministic across engines.'
		);
	}

	public function test_object_type_and_user_filters_reach_the_query(): void {
		$id_role = AuditLogger::log( 'rename_role', 'role', 'one', array(), array() );
		AuditLogger::log( 'create_role', 'role', 'two', array(), array() );

		// Make the two rows distinct by acting user (log() stamps the
		// modeled current user, ID 1) so the user_id filter can be observed
		// to reach the WHERE clause.
		$GLOBALS['arm_test_audit_db'][ $id_role - 1 ]['user_id'] = 7;

		// by object_type (both rows match)
		$result = AuditLogger::get_entries( 1, 20, array( 'object_type' => 'role' ) );
		$this->assertSame( 2, $result['total'] );

		// by user_id: exactly the patched row, never the other one.
		$result = AuditLogger::get_entries( 1, 20, array( 'user_id' => 7 ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( $id_role, (int) $result['items'][0]['id'] );

		// And the default user stays distinguishable too.
		$result = AuditLogger::get_entries( 1, 20, array( 'user_id' => 1 ) );
		$this->assertSame( 1, $result['total'] );
	}

	// ---- WP-6B (DATA-010): three-state single-entry read ------------------

	public function test_get_entry_status_states_found_missing_and_error(): void {
		$id = AuditLogger::log( 'rename_role', 'role', 'editor', array(), array() );

		$found = AuditLogger::get_entry_status( $id );
		$this->assertSame( 'found', $found['status'] );
		$this->assertIsArray( $found['entry'] );
		$this->assertSame( (int) $id, (int) $found['entry']['id'] );

		$missing = AuditLogger::get_entry_status( 999 );
		$this->assertSame( 'missing', $missing['status'], 'A healthy table without the row is genuinely missing, not an error.' );
		$this->assertNull( $missing['entry'] );

		$GLOBALS['arm_test_existing_tables'] = array();
		$broken = AuditLogger::get_entry_status( $id );
		$this->assertSame( 'error', $broken['status'], 'A broken table is a storage error, not "not found".' );
		$this->assertNull( $broken['entry'] );

		$this->assertNull( AuditLogger::get_entry( 999 ), 'The legacy nullable read stays available for non-REST callers.' );
	}

	// ----- Phase 3.2 (P3.1-01): insert-result + idempotency contracts ------

	public function test_log_returns_zero_and_records_nothing_when_insert_fails(): void {
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$id = AuditLogger::log( 'rename_role', 'role', 'editor', array( 'display_name' => 'Before' ), null );

		$this->assertSame(
			0,
			$id,
			'A failed insert must be reported as NOT persisted (insert_id alone is not proof).'
		);
		$this->assertSame(
			array(),
			$GLOBALS['arm_test_audit_db'] ?? array(),
			'No half-persisted audit row exists after the failed insert.'
		);
	}

	public function test_event_exists_matches_the_exact_event_identity_only(): void {
		AuditLogger::log( 'reconcile_item_removed', 'role', 'role|arm_a|', array( 'identity' => 'role|arm_a|' ), null );
		AuditLogger::log( 'reconcile_item_removed', 'capability', 'capability|read|arm_a', array( 'identity' => 'capability|read|arm_a' ), null );
		AuditLogger::log( 'create_role', 'role', 'role|arm_a|', null, array() );

		$this->assertTrue( AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_a|' ) );
		$this->assertTrue( AuditLogger::event_exists( 'reconcile_item_removed', 'capability', 'capability|read|arm_a' ) );

		$this->assertFalse(
			AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_b|' ),
			'A different identity is never matched.'
		);
		$this->assertFalse(
			AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_a_extra|' ),
			'Matching is boundary-exact: role|arm_a| does not match role|arm_a_extra|.'
		);
		$this->assertFalse(
			AuditLogger::event_exists( 'delete_role', 'role', 'role|arm_a|' ),
			'A different action type is never matched, even for the same key.'
		);
	}

	public function test_event_exists_is_false_when_audit_storage_is_missing(): void {
		$GLOBALS['arm_test_existing_tables'] = array();

		$this->assertFalse(
			AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_a|' ),
			'A failed lookup is a clean miss, never a false "already recorded".'
		);
	}

	/**
	 * Phase 3.4 (P3.3-01): the removal-event identity is scoped to the
	 * stored row instance — the same role/capability key on a DIFFERENT
	 * row id is a different event for dedup purposes.
	 */
	public function test_event_exists_distinguishes_row_instances_of_the_same_identity(): void {
		AuditLogger::log( 'reconcile_item_removed', 'role', 'role|arm_a||row3', array( 'identity' => 'role|arm_a|' ), null );

		$this->assertTrue(
			AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_a||row3' ),
			'The row-scoped event is found by its exact key.'
		);
		$this->assertFalse(
			AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_a||row4' ),
			'A different row instance is a different event identity — a re-created row records its own event.'
		);
		$this->assertFalse(
			AuditLogger::event_exists( 'reconcile_item_removed', 'role', 'role|arm_a|' ),
			'The unscoped pre-3.4 identity must never match a row-scoped event.'
		);
	}
}
