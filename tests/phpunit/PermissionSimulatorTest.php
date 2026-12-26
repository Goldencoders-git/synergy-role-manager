<?php
/**
 * Permission Simulator contracts (v1.1.6).
 *
 * Two guarantees are pinned here:
 *  1. the comparison answers current vs. hypothetical correctly, and
 *  2. the simulator NEVER writes: no insert, no update, no delete, and the
 *     stored rule set is untouched afterwards.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Access\PermissionSimulator;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessEvaluator.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessService.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleService.php';
require_once dirname( __DIR__, 2 ) . '/src/Inspector/AccessInspector.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/PermissionSimulator.php';

class PermissionSimulatorTest extends TestCase {

	protected function setUp(): void {
		test_reset();

		test_set_role( 'subscriber' );
		test_set_role( 'editor' );

		$GLOBALS['arm_test_roles']['subscriber']['capabilities'] = array( 'read' => true );
		$GLOBALS['arm_test_roles']['editor']['capabilities']     = array( 'read' => true, 'edit_posts' => true );

		test_set_user( 7, array( 'subscriber' ) );
		test_set_user( 8, array( 'editor' ) );

		$GLOBALS['arm_test_posts'][42] = array(
			'post_author' => 3,
			'post_status' => 'publish',
			'post_type'   => 'page',
			'post_title'  => 'Members area',
		);

		\SynergyRoleManager\Access\ContentAccessService::reset();
	}

	protected function tearDown(): void {
		\SynergyRoleManager\Access\ContentAccessService::reset();
	}

	/**
	 * @param array $overrides Rule overrides.
	 * @return array
	 */
	private function storedRule( array $overrides = array() ): array {
		$rule = array_merge(
			array(
				'id'              => 1,
				'rule_name'       => 'Members area for editors',
				'target_type'     => 'post',
				'target_value'    => '42',
				'role_key'        => 'editor',
				'rule_action'     => 'deny',
				'conditions_json' => '[]',
				'match_logic'     => 'AND',
				'priority'        => 10,
				'is_active'       => 1,
				'action_config'   => null,
			),
			$overrides
		);

		$GLOBALS['arm_test_rules_db'][ (int) $rule['id'] ] = $rule;

		return $rule;
	}

	private function simulate( array $overrides = array() ): array {
		return PermissionSimulator::simulate(
			array_merge(
				array(
					'subject_type' => 'user',
					'subject_key'  => '7',
					'post_id'      => 42,
					'hypothetical' => array(),
				),
				$overrides
			)
		);
	}

	// -----------------------------------------------------------------
	// Isolation
	// -----------------------------------------------------------------

	public function testSimulationWritesNothing(): void {
		$this->storedRule();

		$result = $this->simulate(
			array(
				'hypothetical' => array(
					'add_roles' => array( 'editor' ),
					'rules'     => array(
						array(
							'rule_name'    => 'Hypothetical deny',
							'target_type'  => 'post',
							'target_value' => '42',
							'rule_action'  => 'deny',
							'conditions'   => array(),
						),
					),
				),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['result']['read_only'] );

		$this->assertSame( array(), $GLOBALS['arm_test_inserts'] ?? array() );
		$this->assertSame( array(), $GLOBALS['arm_test_updates'] ?? array() );
		$this->assertSame( array(), $GLOBALS['arm_test_rules_deleted'] ?? array() );
		// Role objects are read, never mutated: the stored capability map of
		// every role is exactly what the fixture set.
		$this->assertSame( array( 'read' => true ), $GLOBALS['arm_test_roles']['subscriber']['capabilities'] );
	}

	public function testStoredRulesAreNotModified(): void {
		$before = $this->storedRule();

		$this->simulate(
			array(
				'hypothetical' => array(
					'rules' => array(
						array( 'target_type' => 'post_type', 'target_value' => 'page', 'rule_action' => 'message' ),
					),
				),
			)
		);

		$this->assertSame( $before, $GLOBALS['arm_test_rules_db'][1] );
		$this->assertCount( 1, $GLOBALS['arm_test_rules_db'] );
	}

	// -----------------------------------------------------------------
	// Comparison
	// -----------------------------------------------------------------

	public function testHypotheticalDenyChangesTheDecision(): void {
		$result = $this->simulate(
			array(
				'hypothetical' => array(
					'rules' => array(
						array(
							'rule_name'    => 'Block members area',
							'target_type'  => 'post',
							'target_value' => '42',
							'rule_action'  => 'deny',
							'conditions'   => array(),
						),
					),
				),
			)
		);

		$this->assertSame( 'no_rule', $result['result']['current']['access'] );
		$this->assertSame( 'restricted', $result['result']['hypothetical']['access'] );
		$this->assertTrue( $result['result']['changed'] );
		$this->assertSame( 'access', $result['result']['differences'][0]['kind'] );
	}

	public function testHypotheticalRoleChangeActivatesARoleScopedRule(): void {
		$this->storedRule();

		$result = $this->simulate(
			array(
				'hypothetical' => array( 'add_roles' => array( 'editor' ) ),
			)
		);

		$this->assertSame( 'no_rule', $result['result']['current']['access'] );
		$this->assertSame( 'restricted', $result['result']['hypothetical']['access'] );
		$this->assertContains( 'editor', $result['result']['subject']['hypothetical_roles'] );

		$kinds = array_column( $result['result']['differences'], 'kind' );
		$this->assertContains( 'access', $kinds );
		$this->assertContains( 'role_added', $kinds );
	}

	public function testRemovingARoleClearsItsRule(): void {
		$GLOBALS['arm_test_rules_db'][1] = array(
			'id'              => 1,
			'rule_name'       => 'Editors blocked',
			'target_type'     => 'post_type',
			'target_value'    => 'page',
			'role_key'        => 'editor',
			'rule_action'     => 'deny',
			'conditions_json' => '[]',
			'match_logic'     => 'AND',
			'priority'        => 10,
			'is_active'       => 1,
		);

		$result = $this->simulate(
			array(
				'subject_key'  => '8',
				'hypothetical' => array( 'remove_roles' => array( 'editor' ) ),
			)
		);

		$this->assertSame( 'restricted', $result['result']['current']['access'] );
		$this->assertSame( 'no_rule', $result['result']['hypothetical']['access'] );
		$this->assertContains( 'role_removed', array_column( $result['result']['differences'], 'kind' ) );
	}

	public function testRoleSubjectIsSupported(): void {
		$result = $this->simulate(
			array(
				'subject_type' => 'role',
				'subject_key'  => 'subscriber',
				'hypothetical' => array( 'add_capabilities' => array( 'edit_posts' ) ),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'role', $result['result']['subject']['type'] );
		$this->assertContains( 'edit_posts', $result['result']['subject']['hypothetical_capabilities'] );
	}

	public function testRuntimeConditionsAreReported(): void {
		$GLOBALS['arm_test_rules_db'][2] = array(
			'id'              => 2,
			'rule_name'       => 'Office hours only',
			'target_type'     => 'post',
			'target_value'    => '42',
			'role_key'        => '',
			'rule_action'     => 'deny',
			'conditions_json' => wp_json_encode(
				// A whole-day window: the assertion is about the REPORTED
				// runtime dependency, not about the wall clock of the run.
				array( array( 'type' => 'time', 'value' => array( 'start_time' => '00:00', 'end_time' => '23:59' ) ) )
			),
			'match_logic'     => 'AND',
			'priority'        => 10,
			'is_active'       => 1,
		);

		$result = $this->simulate();

		$this->assertSame( 'restricted', $result['result']['current']['access'] );
		$this->assertContains( 'time', $result['result']['current']['runtime_conditions'] );
	}

	// -----------------------------------------------------------------
	// Validation
	// -----------------------------------------------------------------

	public function testUnknownSubjectIsRejected(): void {
		$result = $this->simulate( array( 'subject_key' => '9999' ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'invalid_subject', $result['error'] );
	}

	public function testUnknownTargetIsRejected(): void {
		$result = $this->simulate( array( 'post_id' => 9999 ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'invalid_target', $result['error'] );
	}

	public function testMalformedHypotheticalRulesAreDropped(): void {
		$result = $this->simulate(
			array(
				'hypothetical' => array(
					'rules' => array(
						array( 'target_type' => 'nonsense', 'rule_action' => 'deny' ),
						array( 'target_type' => 'post_type', 'target_value' => 'page', 'rule_action' => 'obliterate' ),
					),
				),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 0, $result['result']['input']['hypothetical_rules'] );
		$this->assertSame( 'no_rule', $result['result']['hypothetical']['access'] );
	}
}
