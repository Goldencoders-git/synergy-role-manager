<?php
/**
 * Regression tests for AF-13: the administrator capability protection must
 * hold on ALL rollback write paths, not only update_role_caps.
 *
 * Before the fix: restore_capability_state() (single-cap and bulk-matrix
 * formats) and the create_role removal path performed administrator writes
 * without the guard; a historical audit row whose before_state claims a
 * capability was absent on administrator could, on rollback, strip it —
 * a self-lockout / defense-in-depth breach.
 *
 * The whole-batch fail-closed behavior for bulk states is deliberate
 * (a half-applied rollback is worse than none) and documented in the
 * RollbackService docblock.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\RollbackService;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';
require_once dirname(__DIR__, 2) . '/src/Audit/RollbackService.php';

class RollbackProtectionTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['wpdb'] = new \ARMTests\ARMTestWPDB();
	}

	private function apply_state( string $action_type, string $object_type, string $object_key, $before_state ): array {
		$method = new \ReflectionMethod( RollbackService::class, 'apply_state' );
		$method->setAccessible( true );

		return (array) $method->invoke( null, $action_type, $object_type, $object_key, $before_state );
	}

	/** The update_role_caps administrator denial remains in force (regression). */
	public function test_update_role_caps_administrator_denial_remains(): void {
		$result = $this->apply_state( 'update_role_caps', 'role', 'administrator', array(
			'capabilities' => array( 'manage_options' => true ),
		) );

		$this->assertFalse( $result['success'] );
		$this->assertNotSame( '', $result['message'], 'The denial is a translated, user-visible message.' );
	}

	/** AF-13: the single-capability restore format may not touch administrator. */
	public function test_single_capability_restore_of_administrator_is_denied(): void {
		$GLOBALS['arm_test_roles']['administrator'] = array(
			'name'         => 'administrator',
			'capabilities' => array( 'manage_options' => true ),
		);

		// A historical row claiming the cap WAS absent on administrator (a
		// revoke) must not strip it.
		$result = $this->apply_state( 'remove_capability', 'capability', 'manage_options', array(
			'role'    => 'administrator',
			'cap'     => 'manage_options',
			'had_cap' => null,
		) );

		$this->assertFalse( (bool) $result['success'], 'The administrator row is denied.' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'], 'The administrator capability survives the attempted rollback.' );

		// Even a RE-GRANT must be refused: rollback paths write administrator
		// state never, grant or revoke alike.
		$result = $this->apply_state( 'add_capability', 'capability', 'edit_users', array(
			'role'    => 'administrator',
			'cap'     => 'edit_users',
			'had_cap' => true,
		) );

		$this->assertFalse( (bool) $result['success'] );
		$this->assertArrayNotHasKey( 'edit_users', $GLOBALS['arm_test_roles']['administrator']['capabilities'], 'No new write reached administrator either.' );
	}

	/** AF-13: a bulk rollback containing administrator denies the WHOLE batch (fail closed). */
	public function test_bulk_restore_touching_administrator_is_denied_atomically(): void {
		$GLOBALS['arm_test_roles']['administrator'] = array(
			'name'         => 'administrator',
			'capabilities' => array( 'manage_options' => true ),
		);
		$GLOBALS['arm_test_roles']['editor']        = array(
			'name'         => 'editor',
			'capabilities' => array(),
		);

		$result = $this->apply_state( 'bulk_update_matrix', 'capability', 'bulk', array(
			'editor'        => array( 'edit_posts' => true ),
			'administrator' => array( 'manage_options' => false ),
		) );

		$this->assertFalse( (bool) $result['success'], 'The whole batch is refused.' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['administrator']['capabilities']['manage_options'], 'The administrator row is untouched.' );
		$this->assertArrayNotHasKey(
			'edit_posts',
			(array) $GLOBALS['arm_test_roles']['editor']['capabilities'],
			'Fail closed: the editor row is not half-applied either.'
		);
	}

	/** AF-13: a create_role rollback (role removal) must not remove administrator. */
	public function test_create_role_rollback_cannot_remove_administrator(): void {
		$GLOBALS['arm_test_roles']['administrator'] = array(
			'name'         => 'administrator',
			'capabilities' => array( 'manage_options' => true ),
		);

		$result = $this->apply_state( 'create_role', 'role', 'administrator', array(
			'display_name' => 'Administrator',
			'capabilities' => array( 'manage_options' => true ),
		) );

		$this->assertFalse( (bool) $result['success'], 'The removal is refused.' );
		$this->assertArrayHasKey( 'administrator', $GLOBALS['arm_test_roles'], 'The administrator role was not removed.' );
	}

	/** Positive control: restores for non-protected roles still work end to end.
	 *
	 * Phase 3 ownership precondition: the restore mechanism applies to
	 * ARM-owned roles; the test registers the role the same way
	 * RolesController::create_role does at runtime (the registry is the
	 * only ownership evidence, so the seed is part of the scenario).
	 */
	public function test_non_protected_rollback_still_restores_state(): void {
		require_once dirname(__DIR__, 2) . '/src/Core/OwnedRoleRegistry.php';
		$GLOBALS['arm_test_roles']['editor'] = array(
			'name'         => 'editor',
			'capabilities' => array( 'edit_posts' => true, 'manage_categories' => true ),
		);
		\SynergyRoleManager\Core\OwnedRoleRegistry::register( 'editor' );

		// Revoke rollback: the cap was absent before the change → removed.
		$result = $this->apply_state( 'remove_capability', 'capability', 'manage_categories', array(
			'role'    => 'editor',
			'cap'     => 'manage_categories',
			'had_cap' => null,
		) );

		$this->assertTrue( (bool) $result['success'] );
		$this->assertArrayNotHasKey( 'manage_categories', $GLOBALS['arm_test_roles']['editor']['capabilities'] );

		// Grant rollback: the cap was granted before the change → restored.
		$result = $this->apply_state( 'remove_capability', 'capability', 'edit_posts', array(
			'role'    => 'editor',
			'cap'     => 'edit_posts',
			'had_cap' => true,
		) );

		$this->assertTrue( (bool) $result['success'] );
		$this->assertTrue( (bool) $GLOBALS['arm_test_roles']['editor']['capabilities']['edit_posts'] );
	}

	/** Positive control: deleting and recreating a non-protected role round-trips through create_role/delete_role rollbacks.
	 *
	 * Phase 3 ownership precondition: create_role rollback removes a role
	 * ONLY when the registry proves ARM ownership; register before the call.
	 */
	public function test_non_protected_role_creation_rollback_round_trip(): void {
		require_once dirname(__DIR__, 2) . '/src/Core/OwnedRoleRegistry.php';
		add_role( 'vendor_admin', 'Vendor Admin', array( 'read' => true ) );
		\SynergyRoleManager\Core\OwnedRoleRegistry::register( 'vendor_admin', 'Vendor Admin' );
		// AUD-24: the real creation path also establishes a generation; a
		// create_role rollback refuses without it.
		\SynergyRoleManager\Core\OwnedRoleRegistry::establish_generation( 'vendor_admin' );

		$result = $this->apply_state( 'create_role', 'role', 'vendor_admin', array(
			'display_name' => 'Vendor Admin',
			'capabilities' => array( 'read' => true ),
		) );

		$this->assertTrue( (bool) $result['success'] );
		$this->assertArrayNotHasKey( 'vendor_admin', $GLOBALS['arm_test_roles'], 'A created ARM-owned role is removed by its rollback.' );
		// The removal also releases the ownership record (registry mirrors reality).
		$this->assertFalse( \SynergyRoleManager\Core\OwnedRoleRegistry::owns( 'vendor_admin' ) );
		$this->assertTrue( \SynergyRoleManager\Core\OwnedRoleRegistry::was_owned( 'vendor_admin' ) );
	}
}
