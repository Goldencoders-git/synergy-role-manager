<?php
/**
 * License-UNVERIFIED tests.
 *
 * Run in its own process with `ARM_LICENSE_SCENARIO=missing` (no artifact at
 * all) or `ARM_LICENSE_SCENARIO=tampered` (artifact present, hash mismatch),
 * PO-12. This is the state the gate derives when the licensing artifact itself
 * could not be validated, as opposed to an authentic-but-inactive license; the
 * bootstrap produces it by running the real gate, not by asserting a string.
 *
 * The point of the distinction (PO-8) is diagnostics: the behaviour toward
 * License-Protected Features is identical - refuse - but the admin notice
 * must say "could not be verified" rather than "inactive".
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Licensing\LicenseManager;
use SynergyRoleManager\Rest\AuditController;
use SynergyRoleManager\Rest\RolesController;
use SynergyRoleManager\Rest\RulesController;
use SynergyRoleManager\Rules\RuleEngine;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php';

class LicenseUnverifiedTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		RuleEngine::invalidate_rules_cache();
	}

	public function testStatusIsUnverifiedAndNotActive(): void {
		$this->assertSame( 'unverified', LicenseManager::status() );
		$this->assertFalse( LicenseManager::is_active() );
	}

	public function testUnverifiedIsTreatedAsLicensedOff(): void {
		$result = RulesController::list_rules( new \WP_REST_Request( array() ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'arm_license_required', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_status() );
	}

	public function testRollbackIsRefused(): void {
		$result = AuditController::rollback( new \WP_REST_Request( array( 'id' => 1 ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_status() );
	}

	public function testCoreRoleListingStillWorks(): void {
		$this->assertInstanceOf( \WP_REST_Response::class, RolesController::list_roles( new \WP_REST_Request( array() ) ) );
	}

	public function testDenyRuleStillEnforces(): void {
		$cache = array(
			'edit_posts' => array(
				array(
					'id'              => 1,
					'rule_name'       => 'Always deny',
					'role_key'        => null,
					'capability_key'  => 'edit_posts',
					'conditions_json' => wp_json_encode( array( array( 'type' => 'time', 'value' => array( 'start_time' => '00:00', 'end_time' => '23:59' ) ) ) ),
					'match_logic'     => 'AND',
					'rule_action'     => 'deny',
					'is_active'       => 1,
					'priority'        => 10,
				),
			),
		);
		$prop = new \ReflectionProperty( RuleEngine::class, 'rules_cache' );
		$prop->setAccessible( true );
		$prop->setValue( null, $cache );

		$this->assertSame(
			array( 'do_not_allow' ),
			RuleEngine::filter_map_meta_cap( array( 'edit_posts' ), 'edit_posts', 5, array() )
		);
	}
}
