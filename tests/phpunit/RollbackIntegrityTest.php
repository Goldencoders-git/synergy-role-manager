<?php
/**
 * WP-6A regression tests: rollback integrity (OWN-002 + DATA-003).
 *
 * OWN-002: delete-role rollback may register ownership only after
 * verifiable proof that THIS call created the role (add_role() returning
 * a role object). A null result - e.g. a racing foreign writer recreated
 * the key - must fail closed: no ownership claimed, no foreign role
 * touched, no destructive compensation.
 *
 * DATA-003: rollback must never report complete success for skipped,
 * failed, or partially applied restorations. Incomplete outcomes return
 * success=false (with partial/skipped detail where applicable) and leave
 * the audit entry unmarked and retryable; the entry is marked
 * is_rolled_back=1 only after a complete restoration.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Audit\AuditLogger;
use AdvancedRoleManager\Audit\RollbackService;
use AdvancedRoleManager\Core\OwnedRoleRegistry;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/RollbackService.php';

class RollbackIntegrityTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	private function seed_audit_entry( string $action_type, string $object_type, string $object_key, $before_state ): int {
		AuditLogger::log( $action_type, $object_type, $object_key, $before_state, null );

		// The modeled table applies the real audit_log defaults: the insert
		// payload alone lacks the is_rolled_back column.
		$last = array_key_last( $GLOBALS['arm_test_audit_db'] );
		$GLOBALS['arm_test_audit_db'][ $last ]['is_rolled_back'] = 0;

		return (int) $GLOBALS['arm_test_audit_db'][ $last ]['id'];
	}

	private function roll( string $action_type, string $object_type, string $object_key, $before_state ): array {
		return RollbackService::rollback( $this->seed_audit_entry( $action_type, $object_type, $object_key, $before_state ) );
	}

	private function is_rolled_back( int $id ): int {
		$entry = AuditLogger::get_entry( $id );
		$this->assertIsArray( $entry, 'The audit entry must still exist.' );
		return (int) $entry['is_rolled_back'];
	}

	/** Models the legitimate lifecycle: ARM created it, owned it, deleted it. */
	private function seed_released_ownership( string $key, string $name ): void {
		add_role( $key, $name, array( 'read' => true ) );
		OwnedRoleRegistry::register( $key, $name );
		remove_role( $key );
		OwnedRoleRegistry::unregister( $key );
	}

	private function seed_wp_role( string $key, array $caps, string $name ): void {
		test_set_role( $key );
		$GLOBALS['arm_test_roles'][ $key ]['capabilities'] = $caps;
		$GLOBALS['arm_test_wp_roles'][ $key ]              = array(
			'name'         => $name,
			'capabilities' => $caps,
		);
	}

	// ----- DATA-003: create-role rollback outcomes ------------------------

	public function test_create_rollback_with_role_present_verifies_removal_and_marks(): void {
		add_role( 'arm_tmp', 'Temporary', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_tmp', 'Temporary' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_tmp', array(
			'display_name' => 'Temporary',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayNotHasKey( 'arm_tmp', $GLOBALS['arm_test_roles'], 'The role is gone.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_tmp' ), 'Ownership is released with the role.' );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	public function test_create_rollback_with_role_already_absent_is_documented_idempotent_success(): void {
		// Only the registry lease remains - the role itself is already gone
		// (another actor removed it after the audit row was written). The
		// rollback goal state holds; unregistering the stale lease is the
		// correct hygiene. Resurrecting the role just to delete it again
		// would be destructive theater.
		OwnedRoleRegistry::register( 'arm_gone', 'Gone' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_gone', array(
			'display_name' => 'Gone',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayNotHasKey( 'arm_gone', $GLOBALS['arm_test_roles'], 'No role was resurrected to be deleted.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_gone' ), 'The stale lease is released.' );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	// ----- OWN-002 + DATA-003: delete-role rollback outcomes --------------

	public function test_delete_rollback_success_recreates_and_marks(): void {
		$this->seed_released_ownership( 'arm_seasonal', 'Seasonal' );
		$id = $this->seed_audit_entry( 'delete_role', 'role', 'arm_seasonal', array(
			'display_name' => 'Seasonal',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayHasKey( 'arm_seasonal', $GLOBALS['arm_test_roles'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_seasonal']['capabilities']['read'] );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_seasonal' ), 'A recreated role is ARM-owned again.' );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	public function test_delete_rollback_with_existing_role_fails_and_never_overwrites_it(): void {
		// Another actor recreated a role under the same key between the
		// deletion and the rollback. Restoring "over" it would clobber a
		// role ARM did not create in this operation.
		$this->seed_released_ownership( 'arm_back', 'Was ARM' );
		$GLOBALS['arm_test_roles']['arm_back'] = array(
			'name'         => 'Other Actor',
			'capabilities' => array( 'foreign_cap' => true ),
		);
		$id = $this->seed_audit_entry( 'delete_role', 'role', 'arm_back', array(
			'display_name' => 'Was ARM',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'An existing role must not be reported as successfully restored.' );
		$this->assertSame(
			array( 'foreign_cap' => true ),
			$GLOBALS['arm_test_roles']['arm_back']['capabilities'],
			'The foreign role was not touched or adopted.'
		);
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_back' ), 'No ownership is claimed for a role this rollback did not create.' );
		$this->assertTrue( OwnedRoleRegistry::was_owned( 'arm_back' ), 'The released history stays intact for transparency.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}

	public function test_delete_rollback_race_null_creation_fails_closed(): void {
		// The add_role() double injects a foreign creator inside the call,
		// AFTER the pre-check ran - the exact check-time/create-time race.
		// WordPress returns null; the caller must never adopt the foreign
		// role or claim to have restored the deleted one.
		$this->seed_released_ownership( 'arm_raced', 'Raced' );
		$GLOBALS['arm_test_add_role_race'] = true;
		$id = $this->seed_audit_entry( 'delete_role', 'role', 'arm_raced', array(
			'display_name' => 'Raced',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'A refused creation is never reported as a completed restoration.' );
		$this->assertSame(
			array( 'foreign_cap' => true ),
			$GLOBALS['arm_test_roles']['arm_raced']['capabilities'],
			'The racing foreign role survived, untouched and unclaimed.'
		);
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_raced' ), 'Ownership is registered only for provably self-created roles.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}

	public function test_delete_rollback_with_missing_before_state_fails(): void {
		$this->seed_released_ownership( 'arm_nostate', 'No State' );
		$id = $this->seed_audit_entry( 'delete_role', 'role', 'arm_nostate', null );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'Without captured state there is nothing to restore - no silent no-op success.' );
		$this->assertArrayNotHasKey( 'arm_nostate', $GLOBALS['arm_test_roles'], 'No role was created from nothing.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ), 'The entry stays unmarked (retryable once intact data exists).' );
	}

	// ----- DATA-003: rename rollback outcomes -----------------------------

	public function test_rename_rollback_without_previous_name_fails(): void {
		$this->seed_wp_role( 'arm_named', array(), 'Current Name' );
		OwnedRoleRegistry::register( 'arm_named', 'Current Name' );
		$id = $this->seed_audit_entry( 'rename_role', 'role', 'arm_named', array( 'unrelated' => 'payload' ) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'A rename rollback without the captured name cannot be a success.' );
		$this->assertSame( 'Current Name', $GLOBALS['arm_test_wp_roles']['arm_named']['name'], 'The live name is untouched.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}

	public function test_rename_rollback_with_missing_role_fails(): void {
		OwnedRoleRegistry::register( 'arm_ghost', 'Ghost' );
		$id = $this->seed_audit_entry( 'rename_role', 'role', 'arm_ghost', array( 'display_name' => 'Before' ) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'A rename cannot be restored onto a role that no longer exists.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}

	public function test_rename_rollback_failed_option_write_fails(): void {
		$this->seed_wp_role( 'arm_renamed', array(), 'Current Name' );
		OwnedRoleRegistry::register( 'arm_renamed', 'Current Name' );
		$GLOBALS['arm_test_update_option_fail_next'] = true; // The roles-option write fails.
		$id = $this->seed_audit_entry( 'rename_role', 'role', 'arm_renamed', array( 'display_name' => 'Before Name' ) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'A failed persist means the restoration did not happen - never a success.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ), 'The entry stays unmarked.' );
		$this->assertArrayNotHasKey( 'wp_user_roles', $GLOBALS['arm_test_options'], 'No roles-option write landed.' );
	}

	public function test_rename_rollback_success_persists_name_and_marks(): void {
		$this->seed_wp_role( 'arm_named2', array(), 'Current Name' );
		OwnedRoleRegistry::register( 'arm_named2', 'Before Name' );
		$id = $this->seed_audit_entry( 'rename_role', 'role', 'arm_named2', array( 'display_name' => 'Before Name' ) );

		$result = RollbackService::rollback( $id );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertSame(
			'Before Name',
			$GLOBALS['arm_test_options']['wp_user_roles']['arm_named2']['name'],
			'The restored display name is persisted in the roles option.'
		);
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	// ----- DATA-003: bulk matrix rollback outcomes ------------------------

	public function test_bulk_rollback_partial_reports_skipped_and_stays_retryable(): void {
		OwnedRoleRegistry::register( 'arm_a', 'ARM A' );
		OwnedRoleRegistry::register( 'arm_b', 'ARM B' );
		add_role( 'arm_a', 'ARM A', array( 'read' => true ) );
		// arm_b: registry-owned, but its role is missing at rollback time.
		$id = $this->seed_audit_entry( 'bulk_update_matrix', 'role', 'arm_a', array(
			'arm_a' => array( 'edit_posts' => true ),
			'arm_b' => array( 'read' => null ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'Partial application is never reported as complete success.' );
		$this->assertTrue( (bool) ( $result['partial'] ?? false ), 'The partial state is explicit.' );
		$this->assertSame( array( 'arm_b' ), $result['skipped'], 'The skipped roles are named.' );
		$this->assertStringContainsString( 'arm_b', (string) $result['message'], 'The message names what did not restore.' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_a']['capabilities']['edit_posts'], 'The applied rows did land.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ), 'A partial rollback is not marked.' );

		// Retryability: once the missing role exists again, the same entry
		// rolls back completely and is then marked.
		add_role( 'arm_b', 'ARM B', array( 'read' => true ) );
		$retry = RollbackService::rollback( $id );
		$this->assertTrue( $retry['success'], $retry['message'] );
		$this->assertArrayNotHasKey( 'read', $GLOBALS['arm_test_roles']['arm_b']['capabilities'], 'The retry completes the skipped row.' );
		$this->assertSame( 1, $this->is_rolled_back( $id ), 'Only the completed rollback is marked.' );
	}

	public function test_bulk_rollback_full_success_marks_entry(): void {
		OwnedRoleRegistry::register( 'arm_x', 'ARM X' );
		OwnedRoleRegistry::register( 'arm_y', 'ARM Y' );
		add_role( 'arm_x', 'ARM X', array( 'read' => true ) );
		add_role( 'arm_y', 'ARM Y', array( 'read' => true ) );
		$id = $this->seed_audit_entry( 'bulk_update_matrix', 'role', 'arm_x', array(
			'arm_x' => array( 'upload_files' => true ),
			'arm_y' => array( 'read' => null ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayNotHasKey( 'partial', $result, 'A complete rollback is not flagged partial.' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_x']['capabilities']['upload_files'] );
		$this->assertArrayNotHasKey( 'read', $GLOBALS['arm_test_roles']['arm_y']['capabilities'] );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	// ----- WP-6B (DATA-004): the marking is a compare-and-set --------------

	private function count_rollback_events(): int {
		$n = 0;
		foreach ( (array) $GLOBALS['arm_test_audit_db'] as $row ) {
			if ( 'rollback' === ( $row['action_type'] ?? '' ) ) {
				++$n;
			}
		}
		return $n;
	}

	public function test_mark_rolled_back_second_call_reports_zero_rows_not_success(): void {
		add_role( 'arm_once', 'Once', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_once', 'Once' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_once', array(
			'display_name' => 'Once',
			'capabilities' => array( 'read' => true ),
		) );

		$this->assertTrue( RollbackService::rollback( $id )['success'] );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
		$this->assertSame( 1, $this->count_rollback_events(), 'Exactly one rollback event exists.' );

		// The conditional UPDATE only matches is_rolled_back = 0 rows: a
		// second marking attempt writes nothing and reports 0.
		$this->assertSame(
			0,
			AuditLogger::mark_rolled_back( $id, 1 ),
			'DATA-004: the marking is a compare-and-set — a second actor cannot double-mark.'
		);
		$this->assertSame( 1, $this->count_rollback_events(), 'No second rollback event was fabricated.' );
	}

	public function test_rollback_with_failing_mark_write_fails_and_stays_retryable(): void {
		add_role( 'arm_mark', 'Mark', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_mark', 'Mark' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_mark', array(
			'display_name' => 'Mark',
			'capabilities' => array( 'read' => true ),
		) );

		// The restore completes, then the marking write fails.
		$GLOBALS['arm_test_wpdb_update_result'] = false;

		$log_file = tempnam( sys_get_temp_dir(), 'armlog' );
		$prev_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log_file );

		try {
			$result = RollbackService::rollback( $id );
		} finally {
			ini_set( 'error_log', $prev_log );
			$log = (string) file_get_contents( $log_file );
			unlink( $log_file );
		}

		// DATA-004: success means "restored AND marked". The marking failed,
		// so the outcome is failure — even though the restore itself landed.
		$this->assertFalse( $result['success'], 'A failed marking write is never reported as a complete rollback.' );
		$this->assertStringContainsString( 'could NOT be marked', $log, 'The marking failure is diagnosable in the error log.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ), 'The entry stays UNMARKED and retryable (DATA-003 policy).' );
		$this->assertSame( 0, $this->count_rollback_events(), 'No rollback event claims completion.' );

		// Retry without the fault: idempotent re-restore + successful marking.
		$retry = RollbackService::rollback( $id );
		$this->assertTrue( $retry['success'], $retry['message'] );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	public function test_rollback_with_lost_mark_race_fails_and_stays_retryable(): void {
		add_role( 'arm_race', 'Race', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_race', 'Race' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_race', array(
			'display_name' => 'Race',
			'capabilities' => array( 'read' => true ),
		) );

		// 0 affected rows = another actor marked it first in the real
		// compare-and-set (or the row changed under us).
		$GLOBALS['arm_test_wpdb_update_result'] = 0;

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'A lost marking race is not reported as a complete rollback.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
		$this->assertSame( 0, $this->count_rollback_events() );
	}

	public function test_rollback_ghost_create_row_without_any_registry_history_is_refused(): void {
		// A create_role audit row for a role with NO ownership evidence at
		// all (never owned, role absent): refusal stays fail-closed —
		// DATA-004's was_owned retry allowance is limited to ARM's own
		// released history, not absence alone.
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_fabricated', array(
			'display_name' => 'Fabricated',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'] );
		$this->assertArrayNotHasKey( 'arm_fabricated', $GLOBALS['arm_test_roles'] );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}

	public function test_rollback_on_unreadable_audit_table_fails_with_storage_message(): void {
		$id = AuditLogger::log( 'create_role', 'role', 'arm_ghost', array(), array() );
		$GLOBALS['arm_test_audit_db'][ $id - 1 ]['is_rolled_back'] = 0;

		// The audit table becomes unreadable AFTER the controller chose the
		// entry: DATA-010 keeps this distinct from "record not found".
		$GLOBALS['arm_test_existing_tables'] = array();

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'] );
		$this->assertArrayNotHasKey( 'partial', $result );
		$this->assertSame( 0, $this->count_rollback_events(), 'A storage failure never produces a rollback event.' );
	}

	public function test_rollback_on_missing_entry_fails_with_not_found_message(): void {
		// Healthy table, unknown id: genuinely missing (DATA-010 contract).
		$result = RollbackService::rollback( 424242 );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 0, $this->count_rollback_events() );
	}
}
