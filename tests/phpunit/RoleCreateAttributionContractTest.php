<?php
/**
 * WP-6E (H3): an ARM-created role must receive its ARM-origin attribution
 * row IMMEDIATELY on successful creation — not an indefinite "Unknown"
 * on the Role Origins page until the next scheduled reconciliation.
 *
 * Mechanism context (verified against current source): BacktraceTracker's
 * Layer-2 observer deliberately skips this plugin's own mutations
 * (BacktraceTracker::find_relevant_caller_file(), ARM-plugin-dir skip +
 * the AF-02/AF-12 recognized-label gate), so nothing else writes an
 * attribution row for ARM's own role creation. Ownership (the trusted
 * registry) and origin attribution (display-only provenance) are separate
 * concepts; this contract requires the ORIGIN row only and must never
 * weaken ownership proof.
 *
 * Design decision (safest partial-failure behavior, aligned with the
 * existing OWN-004 convention): a failed attribution write does NOT fail
 * role creation and does NOT remove the role (the role + ownership landed
 * on this request's proof). The failure is logged loudly; the next
 * reconciliation fills the missing row honestly as unknown/low. No atomic
 * rollback is claimed because none exists.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\OwnedRoleRegistry;
use AdvancedRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RolesController.php';

class RoleCreateAttributionContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';
	}

	private function request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request( $params );
	}

	private function attribution_row_for( string $role_key ): ?array {
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'role' === ( $row['item_type'] ?? '' ) && $role_key === ( $row['item_key'] ?? '' ) ) {
				return $row;
			}
		}
		return null;
	}

	// ----- A1: successful creation writes the ARM-origin row at once -------

	public function test_created_role_receives_immediate_arm_origin_attribution(): void {
		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_partner', 'display_name' => 'Partner Manager', 'capabilities' => array( 'read' => true ) ) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );

		// The proven WordPress role exists and ownership is untouched.
		$this->assertArrayHasKey( 'arm_partner', $GLOBALS['arm_test_roles'] );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_partner' ) );

		// H3: the Origins row must exist NOW, with ARM's own recognized
		// label, layer-2 "exact caller observed" semantics, and no manual
		// override claim (this is evidence, not an admin decision).
		$row = $this->attribution_row_for( 'arm_partner' );
		$this->assertNotNull( $row, 'Role Origins page must be able to show the origin immediately after creation.' );
		$this->assertSame( 'plugin', $row['source_type'] );
		$this->assertSame( 'plugin:advanced-role-manager', $row['source_name'] );
		$this->assertSame( 'high', $row['confidence'] );
		$this->assertSame( 'layer2_backtrace', $row['resolved_by_layer'] );
		$this->assertSame( 0, (int) ( $row['is_manually_overridden'] ?? 0 ), 'The row is evidence, not an admin decision: never marked manually overridden.' );
	}

	// ----- A2: failed/raced creation registers nothing ----

	public function test_failed_creation_writes_no_attribution_or_ownership(): void {
		$GLOBALS['arm_test_add_role_race'] = true;

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'race_target', 'display_name' => 'Not Ours' ) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 409, $response->get_error_status() );
		$this->assertNull( $this->attribution_row_for( 'race_target' ), 'No ARM-origin attribution for a role this request did not create.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'race_target' ) );
	}

	public function test_preexisting_foreign_role_is_never_attributed_to_arm(): void {
		test_set_role( 'shop_manager' );
		$GLOBALS['arm_test_roles']['shop_manager']['capabilities'] = array( 'manage_woocommerce' => true );

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'shop_manager', 'display_name' => 'Duplicate Attempt' ) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 409, $response->get_error_status() );
		$this->assertNull( $this->attribution_row_for( 'shop_manager' ), 'A pre-existing third-party role must never be adopted or attributed to ARM.' );
		$this->assertSame( array(), $GLOBALS['arm_test_attribution_db'] );
	}

	// ----- A3: attribution write failure is honest and role-safe -----------

	public function test_attribution_write_failure_does_not_break_role_creation(): void {
		// The one-shot flag consumes the FIRST insert of the flow, which is
		// the attribution write (placed after ownership verification, before
		// the audit event). The role itself and ownership must remain
		// intact, and the response must not pretend the attribution landed.
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_retry_origin', 'display_name' => 'Origin Retry', 'capabilities' => array( 'read' => true ) ) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response, 'A failed origin write must not fail role creation.' );
		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayHasKey( 'arm_retry_origin', $GLOBALS['arm_test_roles'], 'The role exists on this request\'s proven creation evidence.' );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_retry_origin' ) );
		$this->assertNull( $this->attribution_row_for( 'arm_retry_origin' ), 'No fabricated attribution row: the failed write must not be claimed.' );
	}
}
