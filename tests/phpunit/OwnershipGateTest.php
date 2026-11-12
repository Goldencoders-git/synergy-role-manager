<?php
/**
 * Phase 3: backend ownership enforcement on EVERY role/capability write
 * path ARM exposes (product policy: ARM may modify only roles it created
 * itself, with ownership established by the trusted persistent registry).
 *
 * Required coverage (Phase 3 mandate, section 7):
 *  - ARM-owned role (valid registry evidence): allowed everywhere.
 *  - WordPress-core role: denied everywhere (administrator keeps its
 *    separate, stronger protection first).
 *  - Other-plugin / theme roles: denied everywhere.
 *  - Manually added baseline record / is_core / attribution label:
 *    never ownership evidence (denied).
 *  - Missing, inconsistent, corrupted registry: fail closed.
 *  - Every denial leaves the target role and its capabilities untouched.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\OwnedRoleRegistry;
use AdvancedRoleManager\Rest\MatrixController;
use AdvancedRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/MatrixController.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RolesController.php';

class OwnershipGateTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	private function request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request( $params );
	}

	/** MatrixController contract: the batch rides under the 'changes' key. */
	private function matrix_request( array $changes ): \WP_REST_Request {
		return new \WP_REST_Request( array( 'changes' => $changes ) );
	}

	/** Seeds a role into BOTH modeled role stores (get_role + wp_roles). */
	private function seed_wp_test_role( string $key, array $capabilities = array() ): void {
		test_set_role( $key );
		$GLOBALS['arm_test_roles'][ $key ]['capabilities'] = $capabilities;
		$GLOBALS['arm_test_wp_roles'][ $key ]              = array(
			'name'         => $key,
			'capabilities' => $capabilities,
		);
	}

	/** Misleading seed: every unreliable ownership signal at once, empty registry. */
	private function seed_misleading_baseline_signals( string $role_key ): void {
		$this->seed_wp_test_role( $role_key );
		$GLOBALS['arm_test_baseline_db'][]         = array(
			'id'                     => '9',
			'item_type'              => 'role',
			'item_key'               => $role_key,
			'role_key'               => null,
			'is_core'                => '1',
			'is_manually_overridden' => '1',
			'overridden_source'      => '',
			'overridden_by'          => '1',
			'overridden_at'          => '2026-10-18 00:00:00',
			'captured_at'            => '2026-10-18 00:00:00',
		);
		$GLOBALS['arm_test_attribution_db'][]      = array(
			'item_type'        => 'role',
			'item_key'         => $role_key,
			'role_key'         => null,
			'source_type'      => 'plugin',
			'source_name'      => 'plugin:acme-tools',
			'confidence'       => 'high',
			'is_manually_overridden' => 0,
		);
	}

	// ----- ARM-owned role: every write path is allowed -----------------

	public function test_arm_owned_role_is_modifiable_on_every_write_path(): void {
		$this->seed_wp_test_role( 'arm_vendor', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_vendor', 'ARM Vendor' );
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_vendor' ), 'Test precondition: valid registry evidence.' );

		// update_role (capability replacement on an ARM-owned role) succeeds.
		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'arm_vendor', 'capabilities' => array( 'read' => true, 'analyze_backlinks' => true ) ) )
		);
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue(
			(bool) ( $GLOBALS['arm_test_roles']['arm_vendor']['capabilities']['analyze_backlinks'] ?? false ),
			'The ARM-owned role accepted the capability change.'
		);

		// delete_role succeeds (no users) and releases ownership.
		$response = RolesController::delete_role( $this->request( array( 'role_key' => 'arm_vendor' ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'arm_vendor', $GLOBALS['arm_test_roles'] );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_vendor' ) );
		$this->assertTrue( OwnedRoleRegistry::was_owned( 'arm_vendor' ), 'Release history supports only the audit delete-rollback path.' );
	}

	public function test_arm_owned_role_matrix_changes_are_applied(): void {
		test_set_role( 'arm_worker' );
		OwnedRoleRegistry::register( 'arm_worker' );

		$response = MatrixController::bulk_update(
			$this->matrix_request( array(
				array( 'role' => 'arm_worker', 'capability' => 'edit_posts', 'granted' => true ),
			) )
		);
		$data = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['applied'] );
		$this->assertSame( array(), $data['errors'] );
		$this->assertTrue( (bool) ( $GLOBALS['arm_test_roles']['arm_worker']['capabilities']['edit_posts'] ?? false ) );
	}

	// ----- create -> register; delete -> release round trip --------------

	public function test_create_role_registers_ownership_and_matrix_then_allows_it(): void {
		$response = RolesController::create_role(
			$this->request( array( 'role_key' => 'arm_new_role', 'display_name' => 'ARM New' ) )
		);
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );

		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_new_role' ), 'Creation is the only ownership-establishing event.' );

		$response = MatrixController::bulk_update(
			$this->matrix_request( array(
				array( 'role' => 'arm_new_role', 'capability' => 'read', 'granted' => true ),
			) )
		);
		$data = $response->get_data();
		$this->assertSame( 1, $data['applied'], 'The freshly created ARM-owned role is writable through the matrix.' );
	}

	// ----- deny paths: core / plugin / theme / misleading evidence ------

	public function test_core_roles_are_denied_on_every_write_path(): void {
		$this->seed_wp_test_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_misleading_baseline_signals( 'editor' );

		// update_role -> 403, role untouched.
		$response = RolesController::update_role(
			$this->request( array( 'role_key' => 'editor', 'display_name' => 'Renamed Editor' ) )
		);
		$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403 );
		$this->assertSame( 'editor', $GLOBALS['arm_test_roles']['editor']['name'], 'The name was not altered.' );

		// delete_role -> 403, role untouched.
		$response = RolesController::delete_role( $this->request( array( 'role_key' => 'editor' ) ) );
		$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403 );
		$this->assertArrayHasKey( 'editor', $GLOBALS['arm_test_roles'], 'The role still exists.' );

		// matrix -> per-row denial, capability untouched.
		$response = MatrixController::bulk_update(
			$this->matrix_request( array(
				array( 'role' => 'editor', 'capability' => 'manage_categories', 'granted' => true ),
			) )
		);
		$data = $response->get_data();
		$this->assertSame( 0, $data['applied'], 'The core role row is not applied.' );
		$this->assertSame( 'not_role_owner', $data['errors'][0]['code'] ?? '' );
		$this->assertArrayNotHasKey( 'manage_categories', (array) ( $GLOBALS['arm_test_roles']['editor']['capabilities'] ?? array() ) );
	}

	public function test_other_plugin_and_theme_roles_are_denied(): void {
		$this->seed_wp_test_role( 'wpseo_manager' );
		$this->seed_wp_test_role( 'theme_demo_role' );

		foreach ( array( 'wpseo_manager', 'theme_demo_role' ) as $role_key ) {
			$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array(); // registry never contains them
			$response = RolesController::delete_role( $this->request( array( 'role_key' => $role_key ) ) );
			$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403, "Delete denied for {$role_key}." );
			$this->assertArrayHasKey( $role_key, $GLOBALS['arm_test_roles'], "{$role_key} was not removed." );

			$response = MatrixController::bulk_update(
				$this->matrix_request( array(
					array( 'role' => $role_key, 'capability' => 'read', 'granted' => true ),
				) )
			);
			$data = $response->get_data();
			$this->assertSame( 'not_role_owner', $data['errors'][0]['code'] ?? '', "Matrix denial for {$role_key}." );
			$this->assertArrayNotHasKey( 'read', (array) ( $GLOBALS['arm_test_roles'][ $role_key ]['capabilities'] ?? array() ) );
		}
	}

	public function test_manually_entered_baseline_record_is_never_ownership_evidence(): void {
		$this->seed_misleading_baseline_signals( 'vendor_admin' );

		$this->assertFalse( OwnedRoleRegistry::owns( 'vendor_admin' ) );

		foreach ( array( 'update_role', 'delete_role' ) as $path ) {
			if ( 'update_role' === $path ) {
				$response = RolesController::update_role(
					$this->request( array( 'role_key' => 'vendor_admin', 'display_name' => 'Nope' ) )
				);
			} else {
				$response = RolesController::delete_role( $this->request( array( 'role_key' => 'vendor_admin' ) ) );
			}
			$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403, "{$path} denied despite baseline/attribution signals." );
		}

		$this->assertArrayHasKey( 'vendor_admin', $GLOBALS['arm_test_roles'], 'The role survives every attempted write.' );
	}

	public function test_missing_inconsistent_and_corrupted_registry_fail_closed(): void {
		$this->seed_wp_test_role( 'ghost_target' );

		// 1) Option entirely missing.
		$response = RolesController::update_role( $this->request( array( 'role_key' => 'ghost_target', 'display_name' => 'X' ) ) );
		$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403, 'Missing registry option fails closed.' );

		// 2) Corrupted (non-array) option value.
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = '{ broken json';
		$response = RolesController::update_role( $this->request( array( 'role_key' => 'ghost_target', 'display_name' => 'X' ) ) );
		$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403, 'Corrupted registry fails closed.' );

		// 3) Inconsistent (malformed) entry.
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array(
			'ghost_target' => array( 'display_name' => 'evidence missing' ),
		);
		$response = RolesController::delete_role( $this->request( array( 'role_key' => 'ghost_target' ) ) );
		$this->assertWPErrorWith( $response, 'arm_not_role_owner', 403, 'Inconsistent registry entry fails closed.' );

		$this->assertArrayHasKey( 'ghost_target', $GLOBALS['arm_test_roles'], 'No write reached the role in any of the three states.' );
	}

	// ----- administrator: strongest safeguard preserved -----------------

	public function test_administrator_is_denied_before_any_ownership_question(): void {
		$this->seed_wp_test_role( 'administrator', array( 'manage_options' => true ) );

		// delete_role keeps its dedicated protection first (never 404/409 shaped).
		$response = RolesController::delete_role( $this->request( array( 'role_key' => 'administrator' ) ) );
		$this->assertWPErrorWith( $response, 'arm_protected_role', 403 );
		$this->assertArrayHasKey( 'administrator', $GLOBALS['arm_test_roles'] );
		$this->assertSame(
			array( 'manage_options' => true ),
			$GLOBALS['arm_test_roles']['administrator']['capabilities'],
			'Administrator capabilities are untouched by any attempt.'
		);

		// matrix revoke stays the pre-existing protected_role code.
		$response = MatrixController::bulk_update(
			$this->matrix_request( array(
				array( 'role' => 'administrator', 'capability' => 'manage_options', 'granted' => false ),
			) )
		);
		$data = $response->get_data();
		$this->assertSame( 'protected_role', $data['errors'][0]['code'] ?? '' );
		$this->assertTrue( (bool) $GLOBALS['arm_test_wp_roles']['administrator']['capabilities']['manage_options'] );
	}

	/** Shared assertion helper: WP_Error with an exact code + status. */
	private function assertWPErrorWith( $response, string $code, int $status, string $message = '' ): void {
		$this->assertInstanceOf( \WP_Error::class, $response, $message );
		$this->assertSame( $code, $response->get_error_code(), $message );
		$this->assertSame( $status, $response->get_error_status(), $message );
	}
}
