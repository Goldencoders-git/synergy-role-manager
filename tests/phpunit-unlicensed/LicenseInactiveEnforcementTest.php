<?php
/**
 * License-INACTIVE enforcement tests.
 *
 * Run in its own process with `ARM_LICENSE_SCENARIO=inactive` (PO-12). The
 * bootstrap does not assert a state: it runs the real gate against a test
 * double of the vendor artifact, so LicenseManager reports the verdict the
 * gate actually derived from an authentic-but-deactivated license.
 *
 * What is asserted here:
 *  - every License-Protected REST callback refuses with 403/arm_license_required;
 *  - every Core operation still works;
 *  - stored Allow AND Deny rules keep enforcing (PO-2/PO-11);
 *  - services, hooks and cron entry points refuse without touching data;
 *  - Core integrity writes (audit, attribution) still land;
 *  - no stored row is modified by any refusal.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Audit\RollbackService;
use SynergyRoleManager\Core\Cleanup;
use SynergyRoleManager\Core\Plugin;
use SynergyRoleManager\Licensing\LicenseManager;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Rest\AuditController;
use SynergyRoleManager\Rest\CapabilitiesController;
use SynergyRoleManager\Rest\MatrixController;
use SynergyRoleManager\Rest\RolesController;
use SynergyRoleManager\Rest\RulesController;
use SynergyRoleManager\Rest\SettingsController;
use SynergyRoleManager\Rules\RuleEngine;
use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\BacktraceTracker;
use SynergyRoleManager\Tracking\SnapshotManager;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php';

class LicenseInactiveEnforcementTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		RuleEngine::invalidate_rules_cache();
	}

	/**
	 * The fourteen License-Protected callbacks, as
	 * [controller class, method, request].
	 *
	 * @return array<string, array{0:class-string,1:string,2:\WP_REST_Request}>
	 */
	private function protected_callbacks(): array {
		$plain = function ( array $params = array() ) {
			return new \WP_REST_Request( $params );
		};

		return array(
			'attribution.list'          => array( AttributionController::class, 'list_attribution', $plain() ),
			'attribution.reconcile'     => array( AttributionController::class, 'reconcile', $plain() ),
			'attribution.baseline.get'  => array( AttributionController::class, 'list_baseline', $plain() ),
			'attribution.baseline.add'  => array( AttributionController::class, 'add_baseline_entry', $plain( array( 'item_type' => 'role' ) ) ),
			'attribution.baseline.over' => array( AttributionController::class, 'override_baseline_entry', $plain( array( 'id' => 1 ) ) ),
			'audit.list'                => array( AuditController::class, 'list_entries', $plain() ),
			'audit.get'                 => array( AuditController::class, 'get_entry', $plain( array( 'id' => 1 ) ) ),
			'audit.rollback'            => array( AuditController::class, 'rollback', $plain( array( 'id' => 1 ) ) ),
			'rules.meta'                => array( RulesController::class, 'get_meta', $plain() ),
			'rules.list'                => array( RulesController::class, 'list_rules', $plain() ),
			'rules.get'                 => array( RulesController::class, 'get_rule', $plain( array( 'id' => 1 ) ) ),
			'rules.create'              => array( RulesController::class, 'create_rule', $plain( array( 'rule_name' => 'x' ) ) ),
			'rules.update'              => array( RulesController::class, 'update_rule', $plain( array( 'id' => 1, 'rule_name' => 'x' ) ) ),
			'rules.delete'              => array( RulesController::class, 'delete_rule', $plain( array( 'id' => 1 ) ) ),
		);
	}

	/**
	 * Seeds the engine's per-request cache (same approach as RuleEngineTest).
	 */
	private function seed_rules( array $rules ): void {
		$cache = array();
		foreach ( $rules as $rule ) {
			$cache[ $rule['capability_key'] ][] = $rule;
		}
		$prop = new \ReflectionProperty( RuleEngine::class, 'rules_cache' );
		$prop->setAccessible( true );
		$prop->setValue( null, $cache );
	}

	private function rule( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'              => 1,
				'rule_name'       => 'Test rule',
				'role_key'        => null,
				'capability_key'  => 'edit_posts',
				'conditions_json' => wp_json_encode( array( array( 'type' => 'time', 'value' => array( 'start_time' => '00:00', 'end_time' => '23:59' ) ) ) ),
				'match_logic'     => 'AND',
				'rule_action'     => 'deny',
				'is_active'       => 1,
				'priority'        => 10,
			),
			$overrides
		);
	}

	// -----------------------------------------------------------------
	// Licence state
	// -----------------------------------------------------------------

	public function testLicenseManagerReportsInactive(): void {
		$this->assertFalse( LicenseManager::is_active(), 'the inactive process must not report an active licence' );
		$this->assertSame( 'inactive', LicenseManager::status() );
	}

	// -----------------------------------------------------------------
	// REST enforcement: all fourteen protected callbacks
	// -----------------------------------------------------------------

	public function testEveryProtectedCallbackRefusesWith403(): void {
		foreach ( $this->protected_callbacks() as $label => list( $class, $method, $request ) ) {
			$result = call_user_func( array( $class, $method ), $request );

			$this->assertInstanceOf( \WP_Error::class, $result, "$label must be refused while unlicensed" );
			$this->assertSame( 'arm_license_required', $result->get_error_code(), "$label must use the stable error code" );
			$this->assertSame( 403, $result->get_error_status(), "$label must answer HTTP 403" );
		}
	}

	public function testRefusalPrecedesValidation(): void {
		// An otherwise-invalid payload must still answer 403, never 400: the
		// licence check runs before any validation or storage access.
		$result = RulesController::create_rule( new \WP_REST_Request( array( 'rule_name' => '', 'capability_key' => '', 'conditions' => array() ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_status() );
		$this->assertSame( 'arm_license_required', $result->get_error_code() );
	}

	// -----------------------------------------------------------------
	// Core operations keep working
	// -----------------------------------------------------------------

	public function testCoreReadEndpointsStillWork(): void {
		$capability = array( 'manage_options' => true );
		test_set_wp_role( 'editor', $capability );
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options' );

		$this->assertInstanceOf( \WP_REST_Response::class, RolesController::list_roles( new \WP_REST_Request( array() ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, MatrixController::get_matrix( new \WP_REST_Request( array() ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, CapabilitiesController::list_capabilities( new \WP_REST_Request( array() ) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, SettingsController::get_settings( new \WP_REST_Request( array() ) ) );
	}

	public function testCoreRoleCreationStillWorksAndKeepsAttributionEvidence(): void {
		$response = RolesController::create_role(
			new \WP_REST_Request(
				array(
					'role_key'     => 'lic_core_role',
					'display_name' => 'Licence Core Role',
					'capabilities' => array(),
				)
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $response, 'Core role creation must never be blocked by the licence' );
		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayHasKey( 'lic_core_role', (array) $GLOBALS['arm_test_roles'], 'the role must actually exist' );

		// HAZARD 6.2: a licence must never suppress Core attribution evidence.
		$found = false;
		foreach ( (array) ( $GLOBALS['arm_test_attribution_db'] ?? array() ) as $row ) {
			if ( isset( $row['item_key'] ) && 'lic_core_role' === $row['item_key'] ) {
				$found = true;
				break;
			}
		}
		$this->assertTrue( $found, 'record_arm_created_role() must still write evidence while unlicensed' );
	}

	public function testCoreAuditWriteStillLands(): void {
		// PO-9 / HAZARD 6.1: audit WRITES are Core and must never be gated.
		$id = AuditLogger::log( 'add_cap', 'capability', 'lic_core_role|manage_options', null, array( 'granted' => true ) );

		$this->assertIsInt( $id, 'audit logging must return its documented int contract' );

		$audited = false;
		foreach ( (array) $GLOBALS['arm_test_inserts'] as $insert ) {
			if ( isset( $insert['table'] ) && false !== strpos( (string) $insert['table'], 'arm_audit_log' ) ) {
				$audited = true;
				break;
			}
		}
		$this->assertTrue( $audited, 'a Core role/capability mutation must still be auditable while unlicensed' );
	}

	// -----------------------------------------------------------------
	// Rule execution continues (PO-2 + PO-11)
	// -----------------------------------------------------------------

	public function testDenyRuleStillBlocksWhileUnlicensed(): void {
		$this->seed_rules( array( $this->rule( array( 'rule_action' => 'deny', 'capability_key' => 'edit_posts' ) ) ) );

		$result = RuleEngine::filter_map_meta_cap( array( 'edit_posts' ), 'edit_posts', 5, array() );

		$this->assertSame( array( 'do_not_allow' ), $result, 'an existing deny rule must keep enforcing after a licence lapse' );
	}

	public function testAllowRuleStillNarrowsWhileUnlicensed(): void {
		// An allow rule that does NOT match withholds the capability.
		$this->seed_rules(
			array(
				$this->rule(
					array(
						'rule_action'     => 'allow',
						'capability_key'  => 'edit_posts',
						'conditions_json' => wp_json_encode( array( array( 'type' => 'user_meta', 'value' => array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'sales' ) ) ) ),
					)
				),
			)
		);
		test_set_user( 5, array( 'editor' ), array( 'department' => 'engineering' ) );

		$result = RuleEngine::filter_map_meta_cap( array( 'edit_posts' ), 'edit_posts', 5, array() );

		$this->assertSame( array( 'do_not_allow' ), $result, 'an existing allow rule must keep narrowing after a licence lapse (PO-11)' );
	}

	public function testInactiveRuleStillHasNoEffect(): void {
		$this->seed_rules( array( $this->rule( array( 'is_active' => 0 ) ) ) );

		$this->assertSame(
			array( 'edit_posts' ),
			RuleEngine::filter_map_meta_cap( array( 'edit_posts' ), 'edit_posts', 5, array() )
		);
	}

	// -----------------------------------------------------------------
	// Service-level enforcement
	// -----------------------------------------------------------------

	public function testRollbackServiceRefusesDirectInvocation(): void {
		$result = RollbackService::rollback( 1 );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'license', $result['failure'] );
		$this->assertArrayNotHasKey( 'partial', $result, 'a licence refusal is not a partial rollback' );
	}

	public function testRollbackControllerMapsRefusalTo403(): void {
		$result = AuditController::rollback( new \WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_status() );
		$this->assertSame( 'arm_license_required', $result->get_error_code() );
	}

	// -----------------------------------------------------------------
	// Hooks / tracking
	// -----------------------------------------------------------------

	public function testBacktraceTrackerRegistersNoFilter(): void {
		$GLOBALS['arm_test_options']['arm_settings'] = array( 'enable_backtrace_tracking' => true );

		BacktraceTracker::init();

		$this->assertArrayNotHasKey(
			'pre_update_option_wp_user_roles',
			(array) ( $GLOBALS['arm_test_filters'] ?? array() ),
			'Layer-2 tracking must not observe role writes while unlicensed'
		);
	}

	public function testSnapshotManagerWritesNoSnapshot(): void {
		SnapshotManager::before_plugin_activate( 'some-plugin/some-plugin.php', false );
		SnapshotManager::after_plugin_activate( 'some-plugin/some-plugin.php', false );

		$this->assertEmpty(
			(array) ( $GLOBALS['arm_test_transients'] ?? array() ),
			'no pending-snapshot transient may be written while unlicensed'
		);
		$this->assertEmpty(
			(array) ( $GLOBALS['arm_test_snapshot_db'] ?? array() ),
			'no snapshot row may be written while unlicensed'
		);
	}

	// -----------------------------------------------------------------
	// Background operations
	// -----------------------------------------------------------------

	public function testScheduledReconciliationReturnsEarly(): void {
		AttributionResolver::reconcile_all_scheduled();

		$this->assertEmpty(
			(array) ( $GLOBALS['arm_test_inserts'] ?? array() ),
			'the scheduled reconciliation must not write attribution rows while unlicensed'
		);
	}

	public function testPostUpgradeReconcileReturnsEarly(): void {
		$GLOBALS['arm_test_doing_cron'] = true;

		Plugin::post_upgrade_reconcile();

		$this->assertEmpty(
			(array) ( $GLOBALS['arm_test_inserts'] ?? array() ),
			'the post-upgrade reconciliation must not run while unlicensed'
		);
	}

	public function testCleanupStillPrunesByRetention(): void {
		// HAZARD 6.4: retention is a data-lifecycle operation, NEVER a licence
		// enforcement point. It must keep running while unlicensed.
		$GLOBALS['arm_test_options']['arm_settings'] = array(
			'backtrace_log_retention_days' => 30,
			'snapshot_retention_days'      => 90,
			'enable_backtrace_tracking'    => true,
		);

		Cleanup::run();

		$deleted_backtrace = false;
		foreach ( (array) ( $GLOBALS['arm_test_queries'] ?? array() ) as $query ) {
			$sql = is_array( $query ) ? (string) ( $query['query'] ?? '' ) : (string) $query;
			if ( false !== strpos( $sql, 'DELETE FROM' ) && false !== strpos( $sql, 'arm_backtrace_log' ) ) {
				$deleted_backtrace = true;
				break;
			}
		}

		$this->assertTrue( $deleted_backtrace, 'Cleanup::run() must keep pruning by retention regardless of licence state' );
	}

	// -----------------------------------------------------------------
	// Data preservation
	// -----------------------------------------------------------------

	public function testRefusalsNeverModifyStoredProData(): void {
		$GLOBALS['arm_test_rules_db'][11] = array(
			'id'             => '11',
			'rule_name'      => 'Keep me',
			'capability_key' => 'edit_posts',
			'rule_action'    => 'deny',
			'is_active'      => '1',
		);
		$GLOBALS['arm_test_audit_db'][3] = array(
			'id'             => '3',
			'action_type'    => 'add_cap',
			'object_key'     => 'editor|edit_posts',
			'is_rolled_back' => '0',
			'before_state'   => wp_json_encode( array() ),
			'after_state'    => wp_json_encode( array() ),
		);
		$GLOBALS['arm_test_attribution_db'][5] = array(
			'id'        => '5',
			'item_type' => 'role',
			'item_key'  => 'editor',
			'role_key'  => null,
			'source'    => 'core',
		);

		$rules_before       = $GLOBALS['arm_test_rules_db'];
		$audit_before       = $GLOBALS['arm_test_audit_db'];
		$attribution_before = $GLOBALS['arm_test_attribution_db'];

		foreach ( $this->protected_callbacks() as list( $class, $method, $request ) ) {
			call_user_func( array( $class, $method ), $request );
		}

		$this->assertSame( $rules_before, $GLOBALS['arm_test_rules_db'], 'rules must be untouched by a licence refusal' );
		$this->assertSame( $audit_before, $GLOBALS['arm_test_audit_db'], 'audit history must be untouched by a licence refusal' );
		$this->assertSame( $attribution_before, $GLOBALS['arm_test_attribution_db'], 'attribution must be untouched by a licence refusal' );

		$this->assertSame( '1', $GLOBALS['arm_test_rules_db'][11]['is_active'], 'no stored rule may be deactivated because of the licence' );
		$this->assertSame( '0', $GLOBALS['arm_test_audit_db'][3]['is_rolled_back'], 'no audit row may be marked rolled back' );
	}
}
