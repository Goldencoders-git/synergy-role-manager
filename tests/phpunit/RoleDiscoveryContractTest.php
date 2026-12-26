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
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Rest\CapabilitiesController;
use SynergyRoleManager\Rest\MatrixController;
use SynergyRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/RestServer.php';
require_once dirname(__DIR__, 2) . '/src/Rest/AttributionController.php';
require_once dirname(__DIR__, 2) . '/src/Rest/RolesController.php';
require_once dirname(__DIR__, 2) . '/src/Rest/CapabilitiesController.php';
require_once dirname(__DIR__, 2) . '/src/Rest/MatrixController.php';

class RoleDiscoveryContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['arm_test_wp_roles']         = array();
		$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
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
				'item_hash'              => \SynergyRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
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
				'item_hash'              => \SynergyRoleManager\Core\Database::item_hash( 'role', 'arm_partner', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:synergy-role-manager',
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

	/**
	 * SRM-1115-021: the attribution query result must be exposed as additive
	 * per-role origin evidence rather than built and discarded.
	 */
	public function test_capability_discovery_exposes_attribution_by_role(): void {
		$this->seed_mixed_role_landscape();
		$GLOBALS['arm_test_attribution_db'][] = array(
			'id'                     => 61,
			'item_type'              => 'capability',
			'item_key'               => 'arm_special_cap',
			'role_key'               => 'arm_partner',
			'item_hash'              => \SynergyRoleManager\Core\Database::item_hash( 'capability', 'arm_special_cap', 'arm_partner' ),
			'source_type'            => 'plugin',
			'source_name'            => 'plugin:synergy-role-manager',
			'confidence'             => 'high',
			'resolved_by_layer'      => 'layer2_backtrace',
			'is_manually_overridden' => 0,
		);

		$response = CapabilitiesController::list_capabilities( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$by_cap = array();
		foreach ( $response->get_data() as $entry ) {
			$by_cap[ $entry['capability_key'] ] = $entry;
		}

		$this->assertArrayHasKey( 'attribution_by_role', $by_cap['arm_special_cap'] );
		$attribution = $by_cap['arm_special_cap']['attribution_by_role']['arm_partner'] ?? null;
		$this->assertIsArray( $attribution );
		$this->assertSame( 'plugin', $attribution['source_type'] );
		$this->assertSame( 'plugin:synergy-role-manager', $attribution['source_name'] );
		$this->assertSame( 'high', $attribution['confidence'] );
		$this->assertSame( 'layer2_backtrace', $attribution['resolved_by_layer'] );
		$this->assertSame( 0, $attribution['is_manually_overridden'] );
		$this->assertSame( 0, $attribution['origin_is_manual'] );

		// Capabilities with no attribution row still expose an empty map
		// rather than a missing or fabricated entry.
		$this->assertSame( array(), $by_cap['read']['attribution_by_role'] ?? null );
	}

	// ----- E2: coverage work never distorts discovery -----------------------

	// ----- AUD-17: /roles listing is bounded -------------------------------

	/**
	 * AUD-17: pagination is OPT-IN, so the existing contract (a bare array of
	 * every role) is preserved for current clients while a caller can request
	 * a bounded page.
	 */
	public function test_roles_listing_keeps_the_unbounded_default_and_slices_when_asked(): void {
		$default = RolesController::list_roles( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $default );
		$this->assertCount( 5, $default->get_data(), 'No per_page → the historical complete list.' );

		$page_one = RolesController::list_roles( new \WP_REST_Request( array( 'per_page' => 2 ) ) )->get_data();
		$this->assertCount( 2, $page_one );
		$this->assertSame( array_slice( $default->get_data(), 0, 2 ), $page_one, 'A page is a slice of the same stable order.' );

		$page_two = RolesController::list_roles( new \WP_REST_Request( array( 'per_page' => 2, 'page' => 2 ) ) )->get_data();
		$this->assertCount( 2, $page_two );
		$this->assertSame( array_slice( $default->get_data(), 2, 2 ), $page_two );
		$this->assertSame( array(), array_intersect( array_column( $page_one, 'role_key' ), array_column( $page_two, 'role_key' ) ), 'Pages do not overlap.' );

		$this->assertCount( 1, RolesController::list_roles( new \WP_REST_Request( array( 'per_page' => 2, 'page' => 3 ) ) )->get_data() );
	}

	public function test_roles_listing_rejects_invalid_pagination_and_caps_the_page_size(): void {
		foreach ( array( '0', '-3', 'abc', '' ) as $invalid ) {
			$response = RolesController::list_roles( new \WP_REST_Request( array( 'per_page' => $invalid ) ) );
			if ( '' === $invalid ) {
				// An empty value means "not supplied" (documented opt-in default).
				$this->assertInstanceOf( \WP_REST_Response::class, $response );
				continue;
			}
			$this->assertInstanceOf( \WP_Error::class, $response, "per_page={$invalid} must be rejected, not silently unbounded." );
			$this->assertSame( 400, $response->get_error_data()['status'] );
		}

		$response = RolesController::list_roles( new \WP_REST_Request( array( 'per_page' => 500 ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response, 'An oversized page is capped, not rejected.' );
		$this->assertLessThanOrEqual( 100, count( $response->get_data() ) );
	}

	// ----- AUD-07: missing storage is never iterated as null ----------------

	/**
	 * A missing/unreadable role registry must answer an honest EMPTY state on
	 * both read controllers — never `foreach (null)` (warning + silently
	 * "authoritative" empty answer) and never a fatal.
	 */
	public function test_missing_role_registry_answers_an_honest_empty_state(): void {
		$GLOBALS['arm_test_wp_roles_missing'] = true;

		$capabilities = CapabilitiesController::list_capabilities( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $capabilities );
		$this->assertSame( 200, $capabilities->get_status() );
		$this->assertSame( array(), $capabilities->get_data(), 'No warnings, no fabricated capabilities.' );

		$matrix = MatrixController::get_matrix( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $matrix );
		$this->assertSame( 200, $matrix->get_status() );
		$data = $matrix->get_data();
		$this->assertSame( array(), $data['roles'], 'The matrix does not iterate a null registry.' );
	}

	/**
	 * A missing attribution TABLE is a storage failure (503), not the empty
	 * state a genuine zero-row table produces.
	 */
	public function test_missing_attribution_table_is_a_storage_failure_not_empty(): void {
		unset( $GLOBALS['arm_test_existing_tables']['source_attribution'] );

		$capabilities = CapabilitiesController::list_capabilities( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_Error::class, $capabilities, 'Unreadable attribution storage must not read as "no capabilities".' );
		$this->assertSame( 503, $capabilities->get_error_data()['status'] );
		$this->assertSame( 'arm_storage_unavailable', $capabilities->get_error_code() );

		$matrix = MatrixController::get_matrix( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_Error::class, $matrix );
		$this->assertSame( 503, $matrix->get_error_data()['status'] );
		$this->assertSame( 'arm_storage_unavailable', $matrix->get_error_code() );
	}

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
