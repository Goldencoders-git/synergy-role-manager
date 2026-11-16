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
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Audit\RollbackService;
use SynergyRoleManager\Core\OwnedRoleRegistry;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';
require_once dirname(__DIR__, 2) . '/src/Audit/RollbackService.php';

class RollbackIntegrityTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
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
		OwnedRoleRegistry::establish_generation( 'arm_tmp' );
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
		OwnedRoleRegistry::establish_generation( 'arm_once' );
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
		OwnedRoleRegistry::establish_generation( 'arm_mark' );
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
		OwnedRoleRegistry::establish_generation( 'arm_race' );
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

	// ----- DATA-016: restored capability values are real booleans --------
	//
	// Audit state normally holds booleans, but legacy/imported/corrupted
	// rows can carry strings. PHP and WordPress treat "false"/"no" as
	// truthy (non-empty, not "0") strings, so restoring them raw GRANTED
	// capabilities that were denied before the change. Restoring must never
	// grant on string truthiness, and incomplete state must fail instead of
	// guessing.

	private function seed_owned_role( string $key, array $caps ): void {
		add_role( $key, $key, $caps );
		OwnedRoleRegistry::register( $key, $key );
	}

	public function test_update_role_caps_rollback_never_grants_from_string_false(): void {
		$this->seed_owned_role( 'arm_truthy', array( 'edit_posts' => false ) );

		$result = $this->roll( 'update_role_caps', 'role', 'arm_truthy', array(
			'capabilities' => array( 'edit_posts' => 'false' ),
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertFalse(
			(bool) $GLOBALS['arm_test_roles']['arm_truthy']['capabilities']['edit_posts'],
			'"false" is a revoke, never a grant.'
		);
	}

	public function test_bulk_rollback_never_grants_from_string_false(): void {
		$this->seed_owned_role( 'arm_truthy2', array( 'edit_posts' => false ) );

		$result = $this->roll( 'bulk_update_matrix', 'capability', 'bulk', array(
			'arm_truthy2' => array( 'edit_posts' => 'false' ),
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertFalse( (bool) $GLOBALS['arm_test_roles']['arm_truthy2']['capabilities']['edit_posts'] );
	}

	public function test_single_cap_rollback_without_had_cap_fails_closed_and_touches_nothing(): void {
		$this->seed_owned_role( 'arm_partial', array( 'edit_posts' => true ) );

		$result = $this->roll( 'remove_capability', 'capability', 'edit_posts', array(
			'role' => 'arm_partial',
			'cap'  => 'edit_posts',
		) );

		$this->assertFalse( $result['success'], 'Incomplete state is reported, never guessed.' );
		$this->assertTrue(
			(bool) $GLOBALS['arm_test_roles']['arm_partial']['capabilities']['edit_posts'],
			'A missing had_cap must not strip the capability.'
		);
	}

	public function test_delete_role_rollback_recreates_caps_as_real_booleans(): void {
		$this->seed_released_ownership( 'arm_restored', 'Restored' );

		$result = $this->roll( 'delete_role', 'role', 'arm_restored', array(
			'display_name' => 'Restored',
			'capabilities' => array( 'edit_posts' => 'false', 'read' => true ),
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertFalse(
			(bool) $GLOBALS['arm_test_roles']['arm_restored']['capabilities']['edit_posts'],
			'The recreated role does not gain a capability stored as "false".'
		);
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_restored']['capabilities']['read'] );
	}

	public function test_legitimate_boolean_restore_still_applies(): void {
		$this->seed_owned_role( 'arm_bool', array( 'edit_posts' => false ) );

		$result = $this->roll( 'update_role_caps', 'role', 'arm_bool', array(
			'capabilities' => array( 'edit_posts' => true ),
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['arm_bool']['capabilities']['edit_posts'] );
	}

	// ----- AUD-24: an old create_role rollback never deletes a ROLE
	// ----- GENERATION it did not create (same key, different role).

	/**
	 * AUD-24 scenario from the owner contract, end to end:
	 *
	 *  1. a historical create_role event exists (with the identity evidence
	 *     the original role had);
	 *  2. the original role is removed externally;
	 *  3. a DIFFERENT role is created externally under the same role key;
	 *  4. the old rollback event is processed;
	 *  5. the externally recreated role must remain untouched.
	 */
	public function test_create_role_rollback_never_deletes_an_externally_recreated_role(): void {
		// 1) ARM created and owned the original generation.
		add_role( 'arm_generation', 'Generation One', array( 'read' => true, 'edit_posts' => true ) );
		OwnedRoleRegistry::register( 'arm_generation', 'Generation One' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_generation', array(
			'display_name' => 'Generation One',
			'capabilities' => array( 'read' => true, 'edit_posts' => true ),
		) );

		// 2) The original role disappears externally (ARM's registry lease is
		//    stale, exactly as in a real external deletion).
		remove_role( 'arm_generation' );
		$this->assertArrayNotHasKey( 'arm_generation', $GLOBALS['arm_test_roles'], 'Precondition: the original generation is gone.' );

		// 3) Somebody else creates a DIFFERENT role under the same key.
		add_role( 'arm_generation', 'Someone Else Admin', array( 'read' => true, 'manage_options' => true ) );
		$foreign = $GLOBALS['arm_test_roles']['arm_generation'];

		// 4) The historical rollback is processed.
		$result = RollbackService::rollback( $id );

		// 5) The foreign role is untouched and the rollback refuses.
		$this->assertFalse( $result['success'], 'A stale create_role rollback must not delete a different role.' );
		$this->assertSame( 'conflict', $result['failure'] ?? null, 'The refusal is reported as an identity conflict.' );
		$this->assertArrayHasKey( 'arm_generation', $GLOBALS['arm_test_roles'], 'The externally recreated role must survive.' );
		$this->assertSame( $foreign, $GLOBALS['arm_test_roles']['arm_generation'], 'Not one capability or the name was changed.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ), 'A refused rollback leaves the entry retryable (not marked).' );
	}

	/**
	 * The legitimate half of the same rule: when the live role still IS the
	 * generation the audit row recorded, the rollback proceeds normally.
	 */
	public function test_create_role_rollback_still_applies_to_the_matching_generation(): void {
		add_role( 'arm_same_generation', 'Same Generation', array( 'read' => true, 'edit_posts' => true ) );
		OwnedRoleRegistry::register( 'arm_same_generation', 'Same Generation' );
		$generation = OwnedRoleRegistry::establish_generation( 'arm_same_generation' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_same_generation', array(
			'display_name'      => 'Same Generation',
			'capabilities'      => array( 'read' => true, 'edit_posts' => true ),
			// The shape RolesController::create_role writes.
			'generation_token'  => $generation,
		) );

		$result = RollbackService::rollback( $id );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayNotHasKey( 'arm_same_generation', $GLOBALS['arm_test_roles'], 'The matching generation was removed.' );
		$this->assertSame( 1, $this->is_rolled_back( $id ) );
	}

	/**
	 * AUD-24 (Phase 3, the decisive case): an external actor deletes the role
	 * and re-creates it under the SAME key with the SAME display name and the
	 * SAME capability map. A content fingerprint cannot tell the two
	 * generations apart, so the rollback must rely on the generation token
	 * that lives inside the role entry — and refuse, because a re-creation
	 * necessarily produced a new entry without it.
	 */
	public function test_create_role_rollback_refuses_an_identical_external_recreation(): void {
		add_role( 'arm_twin', 'Twin Admin', array( 'read' => true, 'manage_options' => true ) );
		OwnedRoleRegistry::register( 'arm_twin', 'Twin Admin' );
		$generation = OwnedRoleRegistry::establish_generation( 'arm_twin' );
		$this->assertNotNull( $generation, 'Precondition: the original generation is provable.' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_twin', array(
			'display_name'     => 'Twin Admin',
			'capabilities'     => array( 'read' => true, 'manage_options' => true ),
			'generation_token' => $generation,
		) );

		// 1) External deletion, then an IDENTICAL re-creation (same key, same
		//    name, same capabilities) — the content fingerprint matches.
		remove_role( 'arm_twin' );
		add_role( 'arm_twin', 'Twin Admin', array( 'read' => true, 'manage_options' => true ) );
		$foreign = $GLOBALS['arm_test_roles']['arm_twin'];
		$this->assertArrayNotHasKey( 'arm_generation', $foreign, 'Precondition: re-creation stores a FRESH entry — no generation token, exactly like WP_Roles::add_role().' );
		$this->assertNull( OwnedRoleRegistry::current_generation( 'arm_twin' ), 'Precondition: the live entry has no provable generation.' );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'An identical external re-creation must not be deleted.' );
		$this->assertSame( 'conflict', $result['failure'] ?? null, 'The refusal names the generation difference.' );
		$this->assertSame( $foreign, $GLOBALS['arm_test_roles']['arm_twin'], 'The re-created role is byte-for-byte untouched.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ), 'The entry stays retryable (not marked).' );
	}

	/**
	 * AUD-24 fail-closed: the ledger still holds a live lease, but the role
	 * entry carries no generation token (a role created before generation
	 * recording existed, or one whose entry was rewritten by another role
	 * manager). Generation identity cannot be established, so the rollback
	 * refuses instead of deleting on content equality alone.
	 */
	public function test_create_role_rollback_refuses_a_role_without_generation_evidence(): void {
		add_role( 'arm_legacy', 'Legacy', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_legacy', 'Legacy' );
		// Deliberately NO establish_generation(): models a pre-Phase-3 role.
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_legacy', array(
			'display_name' => 'Legacy',
			'capabilities' => array( 'read' => true ),
		) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'Unprovable generation identity must fail closed.' );
		$this->assertSame( 'forbidden', $result['failure'] ?? null );
		$this->assertArrayHasKey( 'arm_legacy', $GLOBALS['arm_test_roles'], 'The role is untouched.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}

	/**
	 * AUD-24 compatibility: ordinary capability edits on a role (the only
	 * thing update_role/matrix do after creation) must NOT destroy the
	 * generation token — core's add_cap()/remove_cap() rewrite the entry and
	 * keep unknown keys. Otherwise a legitimate rollback would start
	 * refusing after an unrelated capability change.
	 */
	public function test_capability_edits_preserve_the_recorded_generation(): void {
		add_role( 'arm_caps', 'Caps', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_caps', 'Caps' );
		$generation = OwnedRoleRegistry::establish_generation( 'arm_caps' );
		$this->assertNotNull( $generation, 'Precondition: the generation is provable.' );

		// Model WP_Roles::add_cap(), which rewrites the stored entry but keeps
		// every key it does not know about.
		$GLOBALS['arm_test_roles']['arm_caps']['capabilities']['edit_posts'] = true;

		$this->assertSame( $generation, OwnedRoleRegistry::current_generation( 'arm_caps' ), 'A capability edit does not invalidate the generation.' );

		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_caps', array(
			'display_name'     => 'Caps',
			'capabilities'     => array( 'read' => true ),
			'generation_token' => $generation,
		) );
		// The entry no longer matches the recorded capability map after the
		// edit, so the CONTENT gate refuses — generation alone never deletes.
		$result = RollbackService::rollback( $id );
		$this->assertFalse( $result['success'], 'Content drift still refuses, even with a matching generation.' );
		$this->assertSame( 'conflict', $result['failure'] ?? null );
		$this->assertArrayHasKey( 'arm_caps', $GLOBALS['arm_test_roles'] );
	}

	/**
	 * AUD-24 fail-closed: a historical row that records neither an explicit
	 * fingerprint nor the display name + capability map cannot be verified,
	 * so the rollback refuses instead of deleting on the key alone.
	 */
	public function test_create_role_rollback_without_identity_evidence_is_refused(): void {
		add_role( 'arm_no_evidence', 'No Evidence', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_no_evidence', 'No Evidence' );
		$id = $this->seed_audit_entry( 'create_role', 'role', 'arm_no_evidence', array( 'note' => 'legacy row' ) );

		$result = RollbackService::rollback( $id );

		$this->assertFalse( $result['success'], 'Unverifiable identity must fail closed.' );
		$this->assertSame( 'forbidden', $result['failure'] ?? null );
		$this->assertArrayHasKey( 'arm_no_evidence', $GLOBALS['arm_test_roles'], 'The unverifiable role is untouched.' );
		$this->assertSame( 0, $this->is_rolled_back( $id ) );
	}
}
