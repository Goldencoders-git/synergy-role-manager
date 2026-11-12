<?php
/**
 * WP-6E (Test E): discovery versus attribution are INDEPENDENT datasets.
 *
 * The reported defect pair (WP-6D) leaned on the same confusion:
 * "unknown origin" on the Role Origins page must never mean "missing from
 * WordPress". These focused assertions lock the discovery contract:
 *
 *  - role discovery enumerates EVERY registered WordPress identity —
 *    canonical core, third-party, ARM-owned, and unknown-origin alike —
 *    with NO is_core or source filter of any kind;
 *  - capability aggregation exposes capabilities that exist ONLY inside
 *    non-core roles;
 *  - and after attribution coverage work (H5), the discovery lists remain
 *    byte-identical: coverage filling must never filter or reorder
 *    discovery by Core status or source labels.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\OwnedRoleRegistry;
use AdvancedRoleManager\Rest\AttributionController;
use AdvancedRoleManager\Rest\CapabilitiesController;
use AdvancedRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/AttributionController.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RolesController.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/CapabilitiesController.php';

class RoleDiscoveryContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['arm_test_wp_roles']         = array();
		$GLOBALS['wpdb']                      = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';

		$this->seed_mixed_role_landscape();
	}

	/**
	 * Registers one identity of every origin class:
	 * canonical core (editor), a second core role (subscriber), a
	 * third-party role (shop_manager), an ARM-created role (arm_partner,
	 * in the trusted ownership registry), and an unknown-origin third-party
	 * role (ghost_tool_role).
	 */
	private function seed_mixed_role_landscape(): void {
		test_set_wp_role( 'editor', array( 'read' => true, 'edit_posts' => true ) );
		test_set_wp_role( 'subscriber', array( 'read' => true ) );
		test_set_wp_role( 'shop_manager', array( 'manage_woocommerce' => true, 'read' => true ) );
		test_set_wp_role( 'arm_partner', array( 'read' => true, 'arm_special_cap' => true ) );
		test_set_wp_role( 'ghost_tool_role', array( 'ghost_cap' => true ) );

		OwnedRoleRegistry::register( 'arm_partner', 'Partner Manager' );

		// Partial attribution state (the H5 shape) is deliberate here:
		// editor has a core row, arm_partner has its immediate ARM-origin
		// row, and the third-party/unknown roles have NO row at all.
		$GLOBALS['arm_test_baseline_db'][] = array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 );
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 51,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => \AdvancedRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
				'source_type'            => 'core',
				'source_name'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			array(
				'id'                     => 52,
				'item_type'              => 'role',
				'item_key'               => 'arm_partner',
				'role_key'               => null,
				'item_hash'              => \AdvancedRoleManager\Core\Database::item_hash( 'role', 'arm_partner', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:advanced-role-manager',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'layer2_backtrace',
				'is_manually_overridden' => 0,
			),
		);
	}

	// ----- E1: discovery is complete and unfiltered ------------------------

	public function test_role_discovery_lists_every_identity_without_origin_filters(): void {
		$response = RolesController::list_roles( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$discovered = array();
		foreach ( $response->get_data() as $entry ) {
			$discovered[ $entry['role_key'] ] = $entry;
		}

		$this->assertCount( 5, $discovered, 'Every registered WordPress identity must appear — no is_core/source filter.' );
		foreach ( array( 'editor', 'subscriber', 'shop_manager', 'arm_partner', 'ghost_tool_role' ) as $expected_key ) {
			$this->assertArrayHasKey( $expected_key, $discovered, "Unknown or non-core origin must NOT remove {$expected_key} from discovery." );
		}

		// Third-party capability counts still resolve inside discovery
		// (count of truthy granted caps: manage_woocommerce + read).
		$this->assertSame( 2, (int) $discovered['shop_manager']['capability_count'] );
		$this->assertSame( 2, (int) $discovered['arm_partner']['capability_count'] );
	}

	public function test_capabilities_unique_to_noncore_roles_are_discoverable(): void {
		$response = CapabilitiesController::list_capabilities( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$by_cap = array();
		foreach ( $response->get_data() as $entry ) {
			$by_cap[ $entry['capability_key'] ] = $entry;
		}

		$this->assertArrayHasKey( 'manage_woocommerce', $by_cap, 'A capability that exists ONLY in a third-party role is still discoverable.' );
		$this->assertContains( 'shop_manager', $by_cap['manage_woocommerce']['assigned_roles'] );
		$this->assertArrayHasKey( 'arm_special_cap', $by_cap, 'A capability unique to an ARM-owned role is discoverable.' );
		$this->assertContains( 'arm_partner', $by_cap['arm_special_cap']['assigned_roles'] );
	}

	// ----- E2: coverage work never distorts discovery -----------------------

	public function test_attribution_coverage_does_not_filter_or_reorder_discovery(): void {
		$before = RolesController::list_roles( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $before );
		$before_data = $before->get_data();

		// The Origins read performs the H5 coverage fill (shop_manager and
		// ghost_tool_role gain unknown/low rows here).
		$origins = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $origins );
		$this->assertSame( 200, $origins->get_status() );

		$after_data = RolesController::list_roles( new \WP_REST_Request() )->get_data();

		$this->assertSame( $before_data, $after_data, 'Discovery lists must be untouched by attribution coverage work.' );
		$this->assertCount( 5, $after_data );
	}
}
