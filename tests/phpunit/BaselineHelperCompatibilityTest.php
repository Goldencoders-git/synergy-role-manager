<?php
/**
 * AUD-23 — retained baseline-helper semantics (compatibility surface).
 *
 * The reconciliation flagged `CoreBaselineReference::is_role_in_baseline()`
 * and `is_capability_in_baseline()` as apparently unused. They are part of a
 * PUBLIC static class, so "no internal caller" is not proof that removing
 * them is safe: third-party integrations and documented extension points can
 * call them. The owner-approved scope therefore retains them and pins their
 * behaviour instead of deleting a public surface.
 *
 * Pinned here:
 *  - a role/capability that is a verified core baseline member answers true;
 *  - a present-but-non-core row (is_core = 0) answers false — the helpers
 *    were never a "was it seen at capture time" test;
 *  - a different role key answers false for a capability;
 *  - the null-role form answers "any role";
 *  - an unreadable/missing table answers false instead of fataling.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Activator;
use SynergyRoleManager\Tracking\CoreBaselineReference;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/Activator.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/CoreBaselineReference.php';

class BaselineHelperCompatibilityTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
	}

	private function seed( string $item_type, string $item_key, ?string $role_key, int $is_core ): void {
		$GLOBALS['arm_test_baseline_db'][] = array(
			'id'          => count( $GLOBALS['arm_test_baseline_db'] ) + 1,
			'item_type'   => $item_type,
			'item_key'    => $item_key,
			'role_key'    => $role_key,
			'item_hash'   => \SynergyRoleManager\Core\Database::item_hash( $item_type, $item_key, $role_key ),
			'is_core'     => $is_core,
			'captured_at' => '2026-01-01 00:00:00',
		);
	}

	public function test_core_role_is_in_baseline(): void {
		$this->seed( 'role', 'editor', null, 1 );
		$this->seed( 'role', 'partner_admin', null, 0 );

		$this->assertTrue( CoreBaselineReference::is_role_in_baseline( 'editor' ) );
		$this->assertFalse(
			CoreBaselineReference::is_role_in_baseline( 'partner_admin' ),
			'A present-but-non-core role is not a core baseline member.'
		);
		$this->assertFalse( CoreBaselineReference::is_role_in_baseline( 'never_seen' ) );
	}

	public function test_core_capability_membership_is_role_scoped(): void {
		$this->seed( 'capability', 'edit_posts', 'editor', 1 );
		$this->seed( 'capability', 'manage_woocommerce', 'shop_manager', 0 );

		$this->assertTrue( CoreBaselineReference::is_capability_in_baseline( 'edit_posts', 'editor' ) );
		$this->assertFalse(
			CoreBaselineReference::is_capability_in_baseline( 'edit_posts', 'author' ),
			'The pair is role-scoped: the capability on another role is not this pair.'
		);
		$this->assertFalse( CoreBaselineReference::is_capability_in_baseline( 'manage_woocommerce', 'shop_manager' ) );
	}

	public function test_null_role_form_answers_any_role(): void {
		$this->seed( 'capability', 'edit_posts', 'editor', 1 );

		$this->assertTrue(
			CoreBaselineReference::is_capability_in_baseline( 'edit_posts' ),
			'The null-role form asks whether ANY core row carries this capability.'
		);
		$this->assertFalse( CoreBaselineReference::is_capability_in_baseline( 'no_such_cap' ) );
	}

	public function test_missing_table_answers_false_without_fatal(): void {
		unset( $GLOBALS['arm_test_existing_tables']['core_baseline'] );

		$this->assertFalse( CoreBaselineReference::is_role_in_baseline( 'editor' ) );
		$this->assertFalse( CoreBaselineReference::is_capability_in_baseline( 'edit_posts', 'editor' ) );
	}
}
