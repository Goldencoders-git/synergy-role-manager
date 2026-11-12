<?php
/**
 * Phase 3: ownership enforcement on EVERY RollbackService write branch.
 *
 * Policy: rollback performs role/capability WRITES — an audit entry may
 * only be rolled back when the registry can prove the target role is (or
 * was, for delete-rollbacks) ARM-owned. Administrator keeps its dedicated,
 * stronger guard ahead of the ownership question. All denials are fail
 * closed and must leave the live role system untouched.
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

class RollbackOwnershipTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	/** Mirrors RollbackService::rollback() — the only public entry point. */
	private function roll( string $action_type, string $object_type, string $object_key, $before_state ): array {
		$entry_id = $this->seed_audit_entry( $action_type, $object_type, $object_key, $before_state );
		return RollbackService::rollback( $entry_id );
	}

	private function seed_audit_entry( string $action_type, string $object_type, string $object_key, $before_state ): int {
		AuditLogger::log( $action_type, $object_type, $object_key, $before_state, null );

		// The modeled table applies the real audit_log defaults: the insert
		// payload alone lacks the is_rolled_back column.
		$last = array_key_last( $GLOBALS['arm_test_audit_db'] );
		$GLOBALS['arm_test_audit_db'][ $last ]['is_rolled_back'] = 0;

		return (int) $GLOBALS['arm_test_audit_db'][ $last ]['id'];
	}

	// ----- allowed paths (ARM-owned roles) -------------------------------

	public function test_cap_restore_rollback_succeeds_for_arm_owned_role(): void {
		add_role( 'arm_clerk', 'ARM Clerk', array( 'read' => true, 'upload_files' => true ) );
		OwnedRoleRegistry::register( 'arm_clerk', 'ARM Clerk' );

		$result = $this->roll( 'remove_capability', 'capability', 'upload_files', array(
			'role'    => 'arm_clerk',
			'cap'     => 'upload_files',
			'had_cap' => null,
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayNotHasKey( 'upload_files', $GLOBALS['arm_test_roles']['arm_clerk']['capabilities'] );
	}

	public function test_bulk_matrix_rollback_succeeds_for_arm_owned_roles(): void {
		add_role( 'arm_a', 'ARM A', array( 'read' => true ) );
		add_role( 'arm_b', 'ARM B', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_a' );
		OwnedRoleRegistry::register( 'arm_b' );

		$result = $this->roll( 'bulk_update_matrix', 'role', 'arm_a', array(
			'arm_a' => array( 'edit_posts' => true ),
			'arm_b' => array( 'read' => null ),
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertTrue( (bool) ( $GLOBALS['arm_test_roles']['arm_a']['capabilities']['edit_posts'] ?? false ) );
		$this->assertArrayNotHasKey( 'read', $GLOBALS['arm_test_roles']['arm_b']['capabilities'] );
	}

	public function test_delete_role_rollback_recreates_only_released_arm_roles(): void {
		// Simulate the full legitimate lifecycle: created → owned → DELETED
		// (role gone from WordPress + ownership released).
		add_role( 'arm_seasonal', 'Seasonal', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_seasonal', 'Seasonal' );
		remove_role( 'arm_seasonal' );
		OwnedRoleRegistry::unregister( 'arm_seasonal' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_seasonal' ), 'Precondition: ownership released with the deletion.' );
		$this->assertArrayNotHasKey( 'arm_seasonal', $GLOBALS['arm_test_roles'], 'Precondition: the role is actually gone.' );

		$result = $this->roll( 'delete_role', 'role', 'arm_seasonal', array(
			'display_name' => 'Seasonal',
			'capabilities' => array( 'read' => true ),
		) );

		$this->assertTrue( $result['success'], $result['message'] );
		$this->assertArrayHasKey( 'arm_seasonal', $GLOBALS['arm_test_roles'], 'The role was recreated.' );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_seasonal' ), 'A recreated role is ARM-owned again (fresh lease).' );
		$this->assertTrue( (bool) ( $GLOBALS['arm_test_roles']['arm_seasonal']['capabilities']['read'] ?? false ) );
	}

	public function test_rename_role_rollback_succeeds_for_arm_owned_role(): void {
		$this->seed_wp_role( 'arm_named', array(), 'Before Name' );
		OwnedRoleRegistry::register( 'arm_named', 'Before Name' );

		$result = $this->roll( 'rename_role', 'role', 'arm_named', array(
			'display_name' => 'Before Name',
		) );

		$this->assertTrue( $result['success'], $result['message'] );
	}

	// ----- denied paths (core / other-plugin / misleading evidence) ------

	public function test_cap_restore_rollback_denied_for_unowned_role_and_state_untouched(): void {
		add_role( 'editor', 'Editor', array( 'edit_posts' => true ) );
		// Misleading data: a manual baseline row claims this role is core.
		$GLOBALS['arm_test_baseline_db'][] = array(
			'id'                     => '7',
			'item_type'              => 'role',
			'item_key'               => 'editor',
			'role_key'               => null,
			'is_core'                => '1',
			'is_manually_overridden' => '1',
			'overridden_source'      => '',
			'overridden_by'          => '1',
			'overridden_at'          => '2026-10-18 00:00:00',
			'captured_at'            => '2026-10-18 00:00:00',
		);

		$result = $this->roll( 'remove_capability', 'capability', 'edit_posts', array(
			'role'    => 'editor',
			'cap'     => 'edit_posts',
			'had_cap' => null,
		) );

		$this->assertFalse( $result['success'], 'Baseline membership is not ownership evidence; the rollback must fail closed.' );
		$this->assertArrayHasKey( 'edit_posts', $GLOBALS['arm_test_roles']['editor']['capabilities'], 'The target capability is untouched.' );
	}

	public function test_create_role_rollback_denied_for_unowned_role_and_role_survives(): void {
		add_role( 'wpseo_city', 'SEO City', array( 'read' => true ) );

		$result = $this->roll( 'create_role', 'role', 'wpseo_city', array(
			'display_name' => 'SEO City',
			'capabilities' => array( 'read' => true ),
		) );

		$this->assertFalse( $result['success'], 'A pre-policy/fabricated create_role row must not delete a third-party role.' );
		$this->assertArrayHasKey( 'wpseo_city', $GLOBALS['arm_test_roles'], 'The third-party role was not removed.' );
	}

	public function test_delete_role_rollback_denied_for_never_owned_role(): void {
		$result = $this->roll( 'delete_role', 'role', 'unknown_plugin_role', array(
			'display_name' => 'Unknown',
			'capabilities' => array( 'read' => true ),
		) );

		$this->assertFalse( $result['success'], 'Recreation requires proof the role was ARM-owned before deletion.' );
		$this->assertArrayNotHasKey( 'unknown_plugin_role', $GLOBALS['arm_test_roles'], 'No role was created.' );
	}

	public function test_update_role_caps_rollback_denied_for_unowned_role(): void {
		add_role( 'author', 'Author', array( 'edit_posts' => true ) );

		$result = $this->roll( 'update_role_caps', 'role', 'author', array(
			'capabilities' => array( 'edit_posts' => true, 'publish_posts' => true ),
		) );

		$this->assertFalse( $result['success'] );
		$this->assertFalse(
			(bool) ( $GLOBALS['arm_test_roles']['author']['capabilities']['publish_posts'] ?? false ),
			'No capability write reached the unowned role.'
		);
	}

	public function test_bulk_rollback_with_any_unowned_row_denies_whole_batch(): void {
		add_role( 'arm_ok', 'ARM OK', array( 'read' => true ) );
		add_role( 'editor', 'Editor', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_ok' );
		// 'editor' deliberately NOT registered: one mixed row must poison the batch.

		$result = $this->roll( 'bulk_update_matrix', 'role', 'arm_ok', array(
			'arm_ok' => array( 'upload_files' => true ),
			'editor' => array( 'edit_posts' => true ),
		) );

		$this->assertFalse( $result['success'], 'A half-applied rollback is worse than none: whole batch denied.' );
		$this->assertArrayNotHasKey( 'upload_files', (array) ( $GLOBALS['arm_test_roles']['arm_ok']['capabilities'] ?? array() ), 'The owned row was not applied either.' );
		$this->assertArrayNotHasKey( 'edit_posts', (array) ( $GLOBALS['arm_test_roles']['editor']['capabilities'] ?? array() ), 'The unowned row reached nothing.' );
	}

	public function test_corrupted_registry_fails_closed_for_all_rollback_branches(): void {
		add_role( 'arm_corrupt', 'ARM Corrupt', array( 'read' => true ) );
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = 'corrupted';

		foreach (
			array(
				array( 'create_role', array( 'display_name' => 'x', 'capabilities' => array() ) ),
				array( 'rename_role', array( 'display_name' => 'x' ) ),
			) as $case
		) {
			$result = $this->roll( $case[0], 'role', 'arm_corrupt', $case[1] );
			$this->assertFalse( $result['success'], "{$case[0]} rollback fails closed on a corrupted registry." );
		}

		$this->assertArrayHasKey( 'arm_corrupt', $GLOBALS['arm_test_roles'], 'No write reached the role.' );
	}

	// ----- administrator: dedicated guard stays ahead --------------------

	public function test_administrator_dedicated_guard_untouched_by_ownership_layer(): void {
		add_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );

		$result = $this->roll( 'remove_capability', 'capability', 'manage_options', array(
			'role'    => 'administrator',
			'cap'     => 'manage_options',
			'had_cap' => null,
		) );

		$this->assertFalse( $result['success'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'] );
	}

	// ----- helpers --------------------------------------------------------

	private function seed_wp_role( string $key, array $caps, string $name ): void {
		test_set_role( $key );
		$GLOBALS['arm_test_roles'][ $key ]['capabilities'] = $caps;
		$GLOBALS['arm_test_wp_roles'][ $key ]              = array(
			'name'         => $name,
			'capabilities' => $caps,
		);
	}
}
