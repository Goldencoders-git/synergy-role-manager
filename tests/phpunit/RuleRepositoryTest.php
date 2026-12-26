<?php
/**
 * Unit tests for the RuleRepository validation layer: identifier rules,
 * condition validation, and boolean normalization contract.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Rules\RuleRepository;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';

class RuleRepositoryTest extends TestCase {

	protected function setUp(): void {
		test_reset();
	}

	private function validPayload( array $overrides = [] ): array {
		return array_merge(
			[
				'rule_name'      => 'My rule',
				'capability_key' => 'edit_posts',
				'conditions'     => [
					[ 'type' => 'time', 'value' => [ 'start_time' => '09:00', 'end_time' => '17:00' ] ],
				],
				'is_active'      => true,
			],
			$overrides
		);
	}

	// -------------------------------------------------------------------
	// BOOLEAN NORMALIZATION
	// -------------------------------------------------------------------

	public function testNormalizeBoolContract(): void {
		$this->assertTrue( RuleRepository::normalize_bool( true ) );
		$this->assertTrue( RuleRepository::normalize_bool( 1 ) );
		$this->assertTrue( RuleRepository::normalize_bool( '1' ) );
		$this->assertTrue( RuleRepository::normalize_bool( 'true' ) );

		// The critical cases: string "0" and integer 0 are FALSE.
		$this->assertFalse( RuleRepository::normalize_bool( '0' ) );
		$this->assertFalse( RuleRepository::normalize_bool( 0 ) );
		$this->assertFalse( RuleRepository::normalize_bool( false ) );
		$this->assertFalse( RuleRepository::normalize_bool( 'false' ) );
		$this->assertFalse( RuleRepository::normalize_bool( '' ) );
		$this->assertFalse( RuleRepository::normalize_bool( null ) );
	}

	// -------------------------------------------------------------------
	// IDENTIFIER VALIDATION (no silent sanitize_key transforms)
	// -------------------------------------------------------------------

	public function testRejectsInvalidCapabilityKey(): void {
		$result = RuleRepository::create( $this->validPayload( [ 'capability_key' => 'has space!' ] ) );
		$this->assertArrayHasKey( 'error', $result );
		// Validation failures carry NO failure kind: the REST layer must
		// keep answering 400 for them instead of confusing them with the
		// db_write / not_found kinds it maps to 500 / 404.
		$this->assertArrayNotHasKey( 'failure', $result );
	}

	public function testRejectsArrayCapabilityKey(): void {
		$result = RuleRepository::create( $this->validPayload( [ 'capability_key' => [ 'evil' ] ] ) );
		$this->assertArrayHasKey( 'error', $result );
	}

	/**
	 * DATA-016 regression: a MAP-shaped conditions payload (JSON object
	 * instead of list) must not crash validation with a TypeError. The
	 * contract for malformed payloads is a clean validation result, never
	 * an uncaught PHP error / HTTP 500.
	 */
	public function testMapShapedConditionsAreValidatedWithoutTypeError(): void {
		$valid = [ 'type' => 'time', 'value' => [ 'start_time' => '09:00', 'end_time' => '17:00' ] ];

		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ 'night_shift' => $valid ] ] )
		);

		$this->assertArrayNotHasKey( 'error', $result, 'A map-shaped container is validated by position, not fatal.' );
		$this->assertGreaterThan( 0, $result['id'] );

		// A malformed VALUE inside a map-shaped container is a normal
		// per-condition validation failure (numbered by position).
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ 'night_shift' => 'not-a-condition' ] ] )
		);

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame(
			'شرط شماره 1 نامعتبر است.',
			$result['error'],
			'The failing condition is named by its position.'
		);
	}

	public function testAcceptsValidMixedCaseCapabilityKey(): void {
		// "Edit_Posts-v2.x" must be accepted AS-IS - never silently
		// transformed into a different identifier by sanitize_key().
		$this->assertArrayNotHasKey(
			'error',
			RuleRepository::create( $this->validPayload( [ 'capability_key' => 'Edit_Posts-v2.x' ] ) )
		);
	}

	public function testRejectsUnknownRoleKey(): void {
		$result = RuleRepository::create( $this->validPayload( [ 'role_key' => 'ghost_role' ] ) );
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testAcceptsKnownRoleKey(): void {
		test_set_role( 'editor' );
		$this->assertArrayNotHasKey(
			'error',
			RuleRepository::create( $this->validPayload( [ 'role_key' => 'editor' ] ) )
		);
	}

	// -------------------------------------------------------------------
	// CONDITION VALIDATION (strict + fail-safe)
	// -------------------------------------------------------------------

	public function testRejectsEmptyConditions(): void {
		$this->assertArrayHasKey( 'error', RuleRepository::create( $this->validPayload( [ 'conditions' => [] ] ) ) );
		$this->assertArrayHasKey( 'error', RuleRepository::create( $this->validPayload( [ 'conditions' => 'time' ] ) ) );
	}

	public function testRejectsUnknownConditionType(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'freeform', 'value' => [] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsOneSidedTimeRange(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'time', 'value' => [ 'start_time' => '09:00' ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsInvalidTimeFormat(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'time', 'value' => [ 'start_time' => '9am', 'end_time' => '5pm' ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsEmptyTimeCondition(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'time', 'value' => [] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testAcceptsDaysOnlyTimeCondition(): void {
		$this->assertArrayNotHasKey(
			'error',
			RuleRepository::create(
				$this->validPayload( [ 'conditions' => [ [ 'type' => 'time', 'value' => [ 'days' => [ 1, 2, 3 ] ] ] ] ] )
			)
		);
	}

	public function testRejectsInvalidWeekdayRange(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'time', 'value' => [ 'days' => [ 9 ] ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsIpConditionWithEmptyList(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [] ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsInvalidIpEntry(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '999.1.2.3' ] ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsInvalidIpMode(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'around', 'ips' => [ '10.0.0.1' ] ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testAcceptsValidCidrEntry(): void {
		$this->assertArrayNotHasKey(
			'error',
			RuleRepository::create(
				$this->validPayload( [ 'conditions' => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '10.0.0.0/8' ] ] ] ] ] )
			)
		);
	}

	public function testRejectsUserMetaWithoutKey(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'user_meta', 'value' => [ 'operator' => 'equals', 'meta_value' => 'x' ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testRejectsUserMetaWithInvalidOperator(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'k', 'operator' => 'DROP TABLE', 'meta_value' => 'x' ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function testAcceptsUserMetaWithEmptyValue(): void {
		// An empty meta_value is a legitimate comparison target.
		$this->assertArrayNotHasKey(
			'error',
			RuleRepository::create(
				$this->validPayload( [ 'conditions' => [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'k', 'operator' => 'equals', 'meta_value' => '' ] ] ] ] )
			)
		);
	}

	public function testRejectsOwnershipWithUnsupportedObjectType(): void {
		$result = RuleRepository::create(
			$this->validPayload( [ 'conditions' => [ [ 'type' => 'ownership', 'value' => [ 'object_type' => 'attachment' ] ] ] ] )
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	// -------------------------------------------------------------------
	// PROTECTED CAPABILITIES
	// -------------------------------------------------------------------

	public function testProtectedCapabilityListContainsCriticalAdminCaps(): void {
		foreach ( [ 'manage_options', 'activate_plugins', 'read' ] as $required ) {
			$this->assertContains( $required, RuleRepository::PROTECTED_CAPABILITIES );
		}
	}

	/**
	 * SRM-1115-008: plugin/theme/network/core administration capabilities are
	 * protected from rule targeting.
	 */
	public function testProtectedCapabilityListCoversAdministrativeSubsystems(): void {
		foreach ( [ 'install_plugins', 'update_plugins', 'install_themes', 'manage_network', 'update_core', 'unfiltered_html' ] as $required ) {
			$this->assertTrue(
				\SynergyRoleManager\Core\ProtectedTargets::is_protected_capability( $required ),
				"{$required} must be protected"
			);
			$result = RuleRepository::create( $this->validPayload( [ 'capability_key' => $required ] ) );
			$this->assertArrayHasKey( 'error', $result, "{$required} rule creation must be rejected" );
		}
	}

	// -------------------------------------------------------------------
	// PERSISTENCE CONTRACT (final-audit B-1/B-2)
	//
	// A failed database write must never look like a successful create,
	// update, or delete: the REST layer would otherwise answer 201/200 for
	// an operation that did not happen, possibly with a fabricated ID.
	// -------------------------------------------------------------------

	public function testCreateReturnsErrorWhenDatabaseInsertFails(): void {
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$result = RuleRepository::create( $this->validPayload() );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertArrayNotHasKey( 'id', $result, 'A failed insert must not return an ID' );
		// The failure kind matters to the REST layer: a database failure must
		// be distinguishable from a validation error (which carries no kind).
		$this->assertSame( 'db_write', $result['failure'], 'A failed insert must be tagged as a db_write failure, not left ambiguous with validation errors' );
	}

	public function testCreateReturnsPositiveIdOnSuccess(): void {
		$result = RuleRepository::create( $this->validPayload() );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertGreaterThan( 0, $result['id'] );
	}

	public function testUpdateMarksMissingRuleAsNotFound(): void {
		// No row seeded for id 999: get() returns null.
		$result = RuleRepository::update( 999, $this->validPayload() );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'not_found', $result['failure'] );
	}

	public function testUpdateTreatsUnchangedRecordAsSuccess(): void {
		$this->seed_rule_row( 7 );
		$GLOBALS['arm_test_wpdb_update_result'] = 0; // zero rows changed

		$result = RuleRepository::update( 7, $this->validPayload() );

		// The record exists (verified before the UPDATE), so 0 affected rows
		// can only mean the submitted values were identical: success.
		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( 7, $result['id'] );
	}

	public function testUpdateReturnsErrorWhenDatabaseUpdateFails(): void {
		$this->seed_rule_row( 7 );
		$GLOBALS['arm_test_wpdb_update_result'] = false; // database error

		$result = RuleRepository::update( 7, $this->validPayload() );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'db_write', $result['failure'] );
	}

	// WP-6B (DATA-014): RuleRepository::delete() now returns the same array
	// contract as create()/update() — three distinguishable outcomes
	// (db_write error / not_found race / success) instead of a boolean that
	// collapsed a database failure and the vanished-race into one `false`.
	// The REST layer needs that split: a failed delete must produce a 500,
	// never a success-shaped 200 { deleted: false }.

	public function testDeleteReportsNotFoundWhenZeroRowsAffected(): void {
		$this->seed_rule_row( 7 );
		$GLOBALS['arm_test_wpdb_delete_result'] = 0;

		$result = RuleRepository::delete( 7 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'not_found', $result['failure'], '0 rows is the vanished-race (or already-gone) outcome, not a write error.' );
	}

	public function testDeleteReturnsDbWriteFailureOnDatabaseError(): void {
		$this->seed_rule_row( 7 );
		$GLOBALS['arm_test_wpdb_fail_next_delete'] = true;

		$result = RuleRepository::delete( 7 );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertSame( 'db_write', $result['failure'] );
	}

	public function testDeleteSucceedsWhenRowsAreAffected(): void {
		$this->seed_rule_row( 7 );

		$result = RuleRepository::delete( 7 );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( array( 'id' => 7 ), $result );
		$this->assertContains( 'arm_rules:7', $GLOBALS['arm_test_rules_deleted'] );
	}

	/**
	 * Seeds a rule row the wpdb double's get_row()/delete() paths can see.
	 */
	private function seed_rule_row( int $id ): void {
		$GLOBALS['arm_test_rules_db'][ $id ] = array(
			'id'              => (string) $id,
			'rule_name'       => 'Seeded rule',
			'role_key'        => null,
			'capability_key'  => 'edit_posts',
			'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'start_time' => '09:00', 'end_time' => '17:00' ] ] ] ),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => '1',
			'priority'        => '10',
		);
	}
}
