<?php
/**
 * License-ACTIVE behaviour of the protected surface.
 *
 * These lock in that the licence gate is a no-op when the licence is active:
 * an active customer must see exactly the pre-1.1.15 behaviour, and the
 * pre-existing contract statuses (404/409/503 ...) must not be replaced by a
 * licence refusal.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Audit\RollbackService;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Rest\AuditController;
use SynergyRoleManager\Rest\RulesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php';

class LicensedProAccessTest extends TestCase {

	protected function setUp(): void {
		test_reset();
	}

	public function testRulesMetaIsServed(): void {
		$response = RulesController::get_meta( new \WP_REST_Request( array() ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * SRM-1115-021: metadata must advertise every condition type the
	 * repository accepts (single source of truth), not a stale subset.
	 */
	public function testRulesMetaAdvertisesEverySupportedConditionType(): void {
		$response = RulesController::get_meta( new \WP_REST_Request( array() ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );

		$data  = $response->get_data();
		$types = array_column( $data['condition_types'], 'type' );

		$this->assertSame( \SynergyRoleManager\Rules\RuleRepository::SUPPORTED_CONDITION_TYPES, $types );

		$fields_by_type = array();
		foreach ( $data['condition_types'] as $entry ) {
			$fields_by_type[ $entry['type'] ] = $entry['fields'];
		}

		$expected_fields = array(
			'time'          => array( 'start_time', 'end_time', 'days' ),
			'ip'            => array( 'mode', 'ips' ),
			'ownership'     => array( 'object_type' ),
			'user_meta'     => array( 'meta_key', 'operator', 'meta_value' ),
			'role'          => array( 'roles', 'match' ),
			'user_identity' => array( 'user_ids' ),
			'login_state'   => array( 'state' ),
			'content_type'  => array( 'post_types' ),
			'content_item'  => array( 'post_ids' ),
			'taxonomy'      => array( 'taxonomy', 'term_ids' ),
		);
		$this->assertSame( $expected_fields, $fields_by_type );
	}

	public function testRulesListIsServed(): void {
		$this->assertInstanceOf(
			\WP_REST_Response::class,
			RulesController::list_rules( new \WP_REST_Request( array() ) )
		);
	}

	public function testAuditListIsServed(): void {
		$this->assertInstanceOf(
			\WP_REST_Response::class,
			AuditController::list_entries( new \WP_REST_Request( array() ) )
		);
	}

	/**
	 * The three-state read contract must survive the licence gate: a missing
	 * entry is still 404, never a licence refusal.
	 */
	public function testMissingAuditEntryIs404NotLicenceRefusal(): void {
		$result = AuditController::get_entry( new \WP_REST_Request( array( 'id' => 999 ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'arm_audit_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_status() );
	}

	public function testRollbackReachesItsNormalFailureContract(): void {
		$result = RollbackService::rollback( 999 );

		$this->assertFalse( $result['success'] );
		$this->assertNotSame( 'license', $result['failure'], 'an active licence must never produce a licence refusal' );
		$this->assertSame( 'not_found', $result['failure'] );
	}

	public function testAttributionSurfacesAreServed(): void {
		$this->assertInstanceOf(
			\WP_REST_Response::class,
			AttributionController::list_attribution( new \WP_REST_Request( array() ) )
		);
		$this->assertInstanceOf(
			\WP_REST_Response::class,
			AttributionController::list_baseline( new \WP_REST_Request( array() ) )
		);
	}

	public function testUnchangedCoreBehaviourForRoles(): void {
		$this->assertInstanceOf(
			\WP_REST_Response::class,
			\SynergyRoleManager\Rest\RolesController::list_roles( new \WP_REST_Request( array() ) )
		);
	}
}
