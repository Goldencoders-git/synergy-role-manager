<?php
/**
 * Rule Engine enforcement tests: the highest-priority behaviour in the
 * plugin. These tests verify that conditional rules fire correctly across
 * primitive/meta capability boundaries, that malformed conditions fail
 * safe, and that protected capabilities cannot be targeted.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Rules\RuleEngine;
use SynergyRoleManager\Rules\RuleRepository;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleEngine.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';

class RuleEngineTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		RuleEngine::invalidate_rules_cache();
	}

	/**
	 * Builds a rule row as the repository would return it from the DB.
	 */
	private function rule( array $overrides = [] ): array {
		return array_merge(
			[
				'id'              => 1,
				'rule_name'       => 'Test rule',
				'role_key'        => null,
				'capability_key'  => 'edit_posts',
				'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'start_time' => '00:00', 'end_time' => '23:59' ] ] ] ),
				'match_logic'     => 'AND',
				'rule_action'     => 'deny',
				'is_active'       => 1,
				'priority'        => 10,
			],
			$overrides
		);
	}

	/**
	 * Injects rules into the engine's per-request cache (bypassing the DB)
	 * through reflection, keyed like load_all_active_rules() does.
	 */
	private function seedRules( array $rules ): void {
		$cache = [];
		foreach ( $rules as $rule ) {
			$cache[ $rule['capability_key'] ][] = $rule;
		}
		$prop = new \ReflectionProperty( RuleEngine::class, 'rules_cache' );
		$prop->setAccessible( true );
		$prop->setValue( null, $cache );
	}

	// -------------------------------------------------------------------
	// META → PRIMITIVE RESOLUTION (the critical fix)
	// -------------------------------------------------------------------

	public function testPrimitiveDenyRuleFiresForMetaCapabilityCheck(): void {
		// current_user_can('edit_post', 42) maps core's mapper to
		// [edit_posts, ...] primitives. A deny rule on the PRIMITIVE
		// edit_posts must convert the result to do_not_allow.
		$this->seedRules( [ $this->rule( [ 'capability_key' => 'edit_posts' ] ) ] );

		$result = RuleEngine::filter_map_meta_cap(
			[ 'edit_posts', 'edit_others_posts' ],
			'edit_post',
			1,
			[ 42 ]
		);

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testPrimitiveDenyRuleFiresForDirectPrimitiveCheck(): void {
		$this->seedRules( [ $this->rule( [ 'capability_key' => 'edit_posts' ] ) ] );

		$result = RuleEngine::filter_map_meta_cap(
			[ 'edit_posts' ],
			'edit_posts',
			1,
			[]
		);

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testRuleKeyedOnMetaCapNameFiresWhenRequestedDirectly(): void {
		$this->seedRules( [ $this->rule( [ 'capability_key' => 'edit_post' ] ) ] );

		$result = RuleEngine::filter_map_meta_cap(
			[ 'edit_posts' ],
			'edit_post',
			1,
			[ 42 ]
		);

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testUnrelatedRulesDoNotFire(): void {
		$this->seedRules( [ $this->rule( [ 'capability_key' => 'manage_categories' ] ) ] );

		$result = RuleEngine::filter_map_meta_cap(
			[ 'edit_posts' ],
			'edit_post',
			1,
			[ 42 ]
		);

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	// -------------------------------------------------------------------
	// ALLOW RULES
	// -------------------------------------------------------------------

	public function testAllowRuleDeniesWhenConditionsDoNotMatch(): void {
		// 'allow' semantics: capability is granted ONLY when conditions
		// match. Unmatched condition => do_not_allow.
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'eng' ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'sales' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testAllowRulePermitsWhenConditionsMatch(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'eng' ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'eng' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	// -------------------------------------------------------------------
	// ROLE SCOPING
	// -------------------------------------------------------------------

	public function testRoleScopedRuleSkipsUsersWithoutThatRole(): void {
		$this->seedRules( [ $this->rule( [ 'role_key' => 'editor' ] ) ] );
		test_set_user( 1, [ 'administrator' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	/**
	 * SRM-1115-008: an active unscoped rule must never restrict an
	 * administrator, even when it targets a common editing capability.
	 */
	public function testUnscopedRuleNeverRestrictsAdministrator(): void {
		$this->seedRules( [ $this->rule( [ 'role_key' => null, 'capability_key' => 'edit_posts' ] ) ] );
		test_set_user( 1, [ 'administrator' ] );

		foreach ( [ [ 'edit_posts' ], [ 'publish_posts' ], [ 'delete_posts' ] ] as $caps ) {
			$this->assertSame(
				$caps,
				RuleEngine::filter_map_meta_cap( $caps, $caps[0], 1, [] ),
				'administrator must not be restricted by an unscoped rule'
			);
		}

		// A non-administrator editor is still subject to the same rule.
		test_set_user( 2, [ 'editor' ] );
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 2, [] )
		);
	}

	/**
	 * Regression: is_super_admin() calls WP_User::has_cap(), which calls
	 * map_meta_cap(), which re-enters filter_map_meta_cap(). Calling it from
	 * inside the filter overflowed the PHP stack on real WordPress login
	 * requests (SRM-1115-008 administrator exemption).
	 */
	public function testAdministratorExemptionDoesNotRecurseThroughMapMetaCap(): void {
		$this->seedRules( [ $this->rule( [ 'role_key' => null, 'capability_key' => 'edit_posts' ] ) ] );
		test_set_user( 1, [ 'administrator' ] );
		test_set_user( 3, [ 'custom_super' ] );
		$GLOBALS['arm_test_users'][3]['allcaps'] = [ 'delete_users' => true ];

		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ),
			'administrator role remains exempt'
		);
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 3, [] ),
			'single-site super admin (raw delete_users) remains exempt'
		);
		$this->assertSame(
			0,
			(int) $GLOBALS['arm_test_is_super_admin_calls'],
			'map_meta_cap filter must never invoke is_super_admin() recursively'
		);
	}

	public function testRoleScopedRuleAppliesToUsersWithThatRole(): void {
		$this->seedRules( [ $this->rule( [ 'role_key' => 'editor' ] ) ] );
		test_set_user( 1, [ 'editor' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// OWNERSHIP CONDITION
	// -------------------------------------------------------------------

	public function testOwnershipConditionMatchesPostAuthor(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ownership', 'value' => [ 'object_type' => 'post' ] ] ] ),
					]
				),
			]
		);
		test_set_post( 42, 7 );
		test_set_user( 7, [ 'author' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_post', 7, [ 42 ] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	public function testOwnershipConditionFailsForNonAuthor(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ownership', 'value' => [ 'object_type' => 'post' ] ] ] ),
					]
				),
			]
		);
		test_set_post( 42, 7 );
		test_set_user( 8, [ 'author' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_post', 8, [ 42 ] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// IP CONDITION
	// -------------------------------------------------------------------

	public function testIpWhitelistConditionBlocksUnlistedIp(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '10.0.0.0/8' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testIpWhitelistConditionPermitsListedIp(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	public function testIpBlacklistConditionBlocksListedIp(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '203.0.113.5' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// ALLOW RULES + IP CONDITIONS (F-1 regression matrix)
	//
	// evaluate_ip_condition() is mode-aware: whitelist => "client IP is in
	// the list", blacklist => "client IP is NOT in the list". An ALLOW rule
	// consumes that result directly - the rule permits only clients the
	// IP condition matches and must NOT invert it (F-1 regression).
	// -------------------------------------------------------------------

	public function testAllowRuleIpWhitelistMatchesListedClient(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		// Condition result: MATCH -> the allow rule grants the capability.
		$this->assertSame( [ 'edit_posts' ], RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ) );

		// Black-box contract of the condition evaluator itself.
		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_ip_condition' );
		$ref->setAccessible( true );
		$this->assertTrue(
			$ref->invoke( null, [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] )
		);
	}

	public function testAllowRuleIpWhitelistDoesNotMatchUnlistedClient(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '10.0.0.0/8' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		// Condition result: NO MATCH -> the allow rule must NOT grant.
		$this->assertSame( [ 'do_not_allow' ], RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ) );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_ip_condition' );
		$ref->setAccessible( true );
		$this->assertFalse(
			$ref->invoke( null, [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '10.0.0.0/8' ] ] ] )
		);
	}

	public function testAllowRuleIpBlacklistDoesNotMatchListedClient(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '203.0.113.5' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		// Listed client under a blacklist: NO MATCH -> must NOT grant.
		$this->assertSame( [ 'do_not_allow' ], RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ) );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_ip_condition' );
		$ref->setAccessible( true );
		$this->assertFalse(
			$ref->invoke( null, [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '203.0.113.5' ] ] ] )
		);
	}

	public function testAllowRuleIpBlacklistMatchesUnlistedClient(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '198.51.100.0/24' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		// Unlisted client under a blacklist: MATCH -> the allow rule grants.
		$this->assertSame( [ 'edit_posts' ], RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ) );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_ip_condition' );
		$ref->setAccessible( true );
		$this->assertTrue(
			$ref->invoke( null, [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '198.51.100.0/24' ] ] ] )
		);
	}

	/**
	 * SECURITY: without a trusted-proxy configuration, a client-supplied
	 * X-Forwarded-For header must not influence IP rule decisions.
	 */
	public function testIpConditionIgnoresSpoofedForwardedHeaderByDefault(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '10.0.0.99' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR']          = '203.0.113.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.99';

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		// The spoofed header must NOT satisfy the whitelist.
		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// TIME CONDITION
	// -------------------------------------------------------------------

	public function testTimeConditionValidRangeMatches(): void {
		test_set_timezone( 'UTC' );
		$now = new \DateTimeImmutable( 'now', wp_timezone() );

		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'start_time' => '00:00', 'end_time' => '23:59', 'days' => [ (int) $now->format( 'w' ) ] ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result ); // deny rule matched
	}

	public function testTimeConditionOneSidedRangeFailsSafe(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						// Only start_time, no end_time: incomplete => never matches.
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'start_time' => '00:00' ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result ); // deny rule did NOT match
	}

	public function testTimeConditionInvalidTimeFormatFailsSafe(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'start_time' => '25:99', 'end_time' => '23:59' ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	// -------------------------------------------------------------------
	// TIME CONDITION — DAYS-ONLY (Phase 5 regression)
	//
	// A weekdays-only time condition is explicitly VALID per the
	// repository contract (RuleRepositoryTest::testAcceptsDaysOnlyTimeCondition)
	// and is creatable through the UI (tick weekday chips without setting a
	// time range). "Time-of-day range and/or set of allowed weekdays" means
	// the days-only form must match when today's weekday is selected.
	// -------------------------------------------------------------------

	public function testDaysOnlyTimeConditionMatchesOnSelectedWeekday(): void {
		test_set_timezone( 'UTC' );
		$today = (int) ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'w' );

		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'days' => [ $today ] ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		// Deny rule whose only condition is "today is a selected weekday"
		// must fire (the condition matches).
		$this->assertSame( [ 'do_not_allow' ], $result );

		// Black-box contract of the evaluator itself.
		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_time_condition' );
		$ref->setAccessible( true );
		$this->assertTrue(
			$ref->invoke( null, [ 'type' => 'time', 'value' => [ 'days' => [ $today ] ] ] )
		);
	}

	public function testDaysOnlyTimeConditionDoesNotMatchOnOtherWeekdays(): void {
		test_set_timezone( 'UTC' );
		$today = (int) ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'w' );
		$other = ( $today + 3 ) % 7; // A weekday that is definitely not today.

		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'days' => [ $other ] ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		// Day does not match => deny rule must NOT fire (fail safe).
		$this->assertSame( [ 'edit_posts' ], $result );
	}

	public function testDaysOnlyTimeConditionGrantsAllowRuleOnSelectedWeekday(): void {
		test_set_timezone( 'UTC' );
		$today = (int) ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'w' );

		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'days' => [ $today ] ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		// Allow rule matches on the selected weekday => capability granted.
		$this->assertSame( [ 'edit_posts' ], $result );
	}

	public function testDaysOnlyTimeConditionDeniesAllowRuleOnOtherWeekdays(): void {
		test_set_timezone( 'UTC' );
		$today = (int) ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'w' );
		$other = ( $today + 3 ) % 7;

		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'days' => [ $other ] ] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		// Allow rule does not match => capability withheld.
		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// IP GATE WITH AND / OR FOLDING (deny rules)
	//
	// Established semantics: every evaluated condition — including the
	// inverted deny-rule IP gate — is an ordinary member of the rule's
	// AND/OR expression. The IP gate is NOT a mandatory global gate on OR
	// expressions: under OR, a second matching condition can trigger the
	// deny even for a client inside the IP whitelist. These tests pin that
	// behavior so either a future contract change or this exact behavior is
	// a deliberate choice.
	// -------------------------------------------------------------------

	public function testDenyIpWhitelistWithAndBlocksOnlyUnlistedClients(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode(
							[
								[ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ],
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'eng' ] ],
							]
						),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'eng' ] );

		// Unlisted client: inverted gate MATCHES => AND matches => deny.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);

		// Whitelisted client: inverted gate does NOT match => AND fails.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testDenyIpWhitelistWithOrBlocksWhenGateBlocks(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'match_logic'     => 'OR',
						'conditions_json' => wp_json_encode(
							[
								[ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ],
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'sales' ] ],
							]
						),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'eng' ] ); // secondary condition: NO match

		// Unlisted client: inverted gate matches => OR matches => deny,
		// even though the secondary condition does not match.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);

		// Whitelisted client + non-matching secondary => neither side matches.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testDenyIpWhitelistWithOrFiresFromSecondaryConditionForListedClients(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'match_logic'     => 'OR',
						'conditions_json' => wp_json_encode(
							[
								[ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ],
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'sales' ] ],
							]
						),
					]
				),
			]
		);

		// Whitelisted client whose secondary condition DOES match: the deny
		// fires even though the client is inside the IP whitelist. This pins
		// the documented semantics that the deny-rule IP gate is NOT a global
		// gate on OR logic.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'sales' ] );

		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	// -------------------------------------------------------------------
	// UNKNOWN / INVALID CLIENT IP
	//
	// IpHelper::get_client_ip() returns '' when REMOTE_ADDR is missing or
	// not a valid IP (and no trusted proxy is configured).
	// evaluate_ip_condition() treats an unknown IP as "outside the whitelist"
	// and as "passed" for a blacklist — these tests pin each of the four
	// mode × action combinations so the failure direction is explicit.
	// -------------------------------------------------------------------

	public function testUnknownClientIpDenyWhitelistBlocksFailClosed(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
					]
				),
			]
		);
		unset( $_SERVER['REMOTE_ADDR'] );

		// Unknown IP: outside whitelist => gate matches => fail closed.
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testInvalidClientIpDenyWhitelistBlocks(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
					]
				),
			]
		);
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';

		// Invalid IP is treated the same as unknown: fail closed.
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testUnknownClientIpDenyBlacklistDoesNotBlock(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '198.51.100.0/24' ] ] ] ] ),
					]
				),
			]
		);
		unset( $_SERVER['REMOTE_ADDR'] );

		// DOCUMENTED fail-open: with an unknown IP the client cannot be shown
		// to be in the blacklist, so a deny/blacklist rule does not fire.
		// A product decision would be required to make this fail closed.
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testUnknownClientIpAllowWhitelistWithholds(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
					]
				),
			]
		);
		unset( $_SERVER['REMOTE_ADDR'] );

		// Unknown IP cannot satisfy a whitelist, so the allow rule denies.
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testUnknownClientIpAllowBlacklistGrants(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '198.51.100.0/24' ] ] ] ] ),
					]
				),
			]
		);
		unset( $_SERVER['REMOTE_ADDR'] );

		// DOCUMENTED: unknown IP counts as "not blacklisted", so the allow
		// rule's condition matches and the capability stays granted.
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testUnknownUserFailsSafeWithUnscopedDenyRule(): void {
		// Token-level corruption scenario: an unscoped deny rule with a valid
		// condition and an unresolvable user must still behave deterministically
		// (the rule is not user-dependent, so it fires).
		$this->seedRules( [ $this->rule() ] );
		// No user 99 seeded: get_userdata(99) => false.
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 99, [] )
		);
	}

	// -------------------------------------------------------------------
	// PRIORITY / MULTIPLE-RULE PRECEDENCE (B-4)
	//
	// The final decision is provably order-independent: it is do_not_allow
	// iff any rule matches (deny∧match) or (allow∧¬match); no rule can ever
	// ADD a capability. This test pins the deny-wins semantics across
	// priorities, which is the honest contract of the current model.
	// -------------------------------------------------------------------

	public function testDenyWinsOverHigherPriorityAllowAtAnyPriority(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'id'      => 1,
						'priority' => 1,
					]
				),
				$this->rule(
					[
						'id'              => 2,
						'priority'        => 100,
						'rule_action'     => 'allow',
						'role_key'        => 'editor',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'eng' ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'eng' ] ); // allow condition MATCHES

		// The higher-priority allow rule matches, but the lower-priority deny
		// rule still removes the capability — priority cannot re-grant.
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	// -------------------------------------------------------------------
	// USER META CONDITION
	// -------------------------------------------------------------------

	public function testUserMetaContainsOperator(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'contains', 'meta_value' => 'eng' ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'engineering' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testUserMetaInvalidOperatorFailsSafe(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode( [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'regex_injection', 'meta_value' => '.*' ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'anything' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	// -------------------------------------------------------------------
	// MALFORMED / EMPTY CONDITIONS - MUST FAIL SAFE
	// -------------------------------------------------------------------

	public function testMalformedJsonConditionsFailSafe(): void {
		$this->seedRules( [ $this->rule( [ 'conditions_json' => '{not valid json' ] ) ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	public function testEmptyConditionsFailSafe(): void {
		$this->seedRules( [ $this->rule( [ 'conditions_json' => '[]' ] ) ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	public function testUnknownConditionTypeFailsSafe(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow', // worst case: allow-gate must also fail safe
						'conditions_json' => wp_json_encode( [ [ 'type' => 'hacker_type', 'value' => [] ] ] ),
					]
				),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// MULTIPLE RULES + LOGIC
	// -------------------------------------------------------------------

	public function testMultipleDenyRulesFirstMatchWins(): void {
		$this->seedRules(
			[
				$this->rule( [ 'id' => 1, 'priority' => 1 ] ),
				$this->rule( [ 'id' => 2, 'priority' => 2 ] ),
			]
		);

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testOrLogicMatchesWhenAnyConditionMatches(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'match_logic'     => 'OR',
						'conditions_json' => wp_json_encode(
							[
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'a', 'operator' => 'equals', 'meta_value' => 'nope' ] ],
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'b', 'operator' => 'equals', 'meta_value' => 'yes' ] ],
							]
						),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'b' => 'yes' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testAndLogicRequiresAllConditions(): void {
		$this->seedRules(
			[
				$this->rule(
					[
						'match_logic'     => 'AND',
						'conditions_json' => wp_json_encode(
							[
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'a', 'operator' => 'equals', 'meta_value' => 'nope' ] ],
								[ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'b', 'operator' => 'equals', 'meta_value' => 'yes' ] ],
							]
						),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'b' => 'yes' ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	// -------------------------------------------------------------------
	// INACTIVE RULES
	// -------------------------------------------------------------------

	public function testInactiveRuleDirectEvaluationNeverMatches(): void {
		$inactive = $this->rule( [ 'is_active' => 0 ] );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_rule' );
		$ref->setAccessible( true );

		$this->assertFalse( $ref->invoke( null, $inactive, 1, [] ) );

		// And the filter path ignores it (not seeded into cache).
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	/**
	 * DATA-016 regression: an INACTIVE allow rule must have NO effect.
	 *
	 * evaluate_rule() returns false for an inactive rule (its fail-safe
	 * guard). For an allow rule, false is also the "conditions did not
	 * match" answer, so the filter's allow branch turned an inactive rule
	 * into an active deny: every capability check it targeted came back
	 * do_not_allow. An inactive rule must be skipped before any evaluation,
	 * whichever action it declares.
	 */
	public function testInactiveAllowRuleIsSkippedAndNeverDenies(): void {
		$this->seedRules( [ $this->rule( [ 'rule_action' => 'allow', 'is_active' => 0 ] ) ] );

		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ),
			'An inactive allow rule must leave the capability untouched, not withhold it.'
		);

		// Database values arrive as strings too: "0" is inactive.
		$this->seedRules( [ $this->rule( [ 'rule_action' => 'allow', 'is_active' => '0' ] ) ] );
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ),
			'A stored "0" is inactive for allow rules as well.'
		);

		// Guard: the same rule, active, with a condition that does NOT match
		// (no seeded user meta), still withholds the capability.
		$this->seedRules(
			[
				$this->rule(
					[
						'rule_action'     => 'allow',
						'is_active'       => 1,
						'conditions_json' => wp_json_encode( [ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'equals', 'meta_value' => 'eng' ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ] );
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ),
			'An ACTIVE unmatched allow rule still narrows the capability.'
		);
	}

	// -------------------------------------------------------------------
	// PROTECTED CAPABILITIES (lockout guard)
	// -------------------------------------------------------------------

	public function testProtectedCapabilitiesRejectDenyRules(): void {
		foreach ( RuleRepository::PROTECTED_CAPABILITIES as $cap ) {
			$this->assertArrayHasKey(
				'error',
				RuleRepository::create(
					[
						'rule_name'      => 'evil',
						'capability_key' => $cap,
						'conditions'     => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '10.0.0.1' ] ] ] ],
						'is_active'      => true,
					]
				),
				"Protected capability {$cap} must be rejected"
			);
		}
	}

	public function testDoNotAllowPassthroughIsUntouched(): void {
		// Core signals super-admin deny with exactly ['do_not_allow'] - the
		// engine must never escalate or alter that.
		$this->seedRules( [ $this->rule() ] );

		$result = RuleEngine::filter_map_meta_cap( [ 'do_not_allow' ], 'manage_options', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	// -------------------------------------------------------------------
	// MULTI-ROLE USERS (Phase 3 regression hardening)
	// -------------------------------------------------------------------

	public function testRoleScopedDenyRuleAppliesWhenUserHasMultipleRoles(): void {
		// A rule scoped to 'editor' must still fire for a user who holds
		// editor PLUS other roles - role matching is membership, not equality.
		$this->seedRules(
			[
				$this->rule( [ 'role_key' => 'editor' ] ),
			]
		);
		test_set_user( 1, [ 'editor', 'author' ] );
		test_set_role( 'editor' );
		test_set_role( 'author' );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );

		$this->assertSame( [ 'do_not_allow' ], $result );
	}

	public function testAllowRuleWithIpWhitelistGrantsOnlyListedClientEvenWhenRoleScoped(): void {
		// F-1 interaction with role scoping: the allow+whitelist rule must
		// grant ONLY for listed clients among role-holders, and deny for
		// others - the deny-only gate inversion must not leak back in when
		// role_key is set.
		$this->seedRules(
			[
				$this->rule(
					[
						'role_key'        => 'editor',
						'rule_action'     => 'allow',
						'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ] );

		// Listed client: matched condition -> allow rule grants.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
		$this->assertSame(
			[ 'edit_posts' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);

		// Unlisted client: unmatched condition -> allow rule denies.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
		$this->assertSame(
			[ 'do_not_allow' ],
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] )
		);
	}

	public function testUnknownUserFailsSafeWhenRoleRuleTargetsThem(): void {
		// A role-scoped rule on a user who cannot be loaded (get_userdata
		// returns false) must fail safe: no match, no allow-grant.
		$this->seedRules(
			[
				$this->rule(
					[
						'role_key'    => 'editor',
						'rule_action' => 'allow',
					]
				),
			]
		);
		// No user 99 seeded: get_userdata(99) => false => user_has_role false.

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 99, [] );

		$this->assertSame( [ 'edit_posts' ], $result );
	}

	// -------------------------------------------------------------------
	// DATA-012: ABSENT user meta vs deliberately stored empty value.
	//
	// Pre-fix, evaluate_user_meta_condition() read get_user_meta() which
	// returns '' for BOTH a missing key and a stored empty string, so a
	// rule like "user_meta dept contains ''" matched EVERY user who had
	// never set the key, silently deny-granting on absent data.
	//
	// Contract (WP-6B): when the key does not exist for the user,
	// equals/contains are false (nothing to match against) and not_equals
	// is true (strict sense: nothing present, cannot equal the expected
	// value). A deliberately stored EMPTY string keeps the original
	// comparison behavior.
	// -------------------------------------------------------------------

	private function userMetaCondition( string $operator, string $meta_value, string $meta_key = 'dept' ): array {
		return [
			'type'  => 'user_meta',
			'value' => [
				'meta_key'   => $meta_key,
				'operator'   => $operator,
				'meta_value' => $meta_value,
			],
		];
	}

	public function testAbsentMetaKeyContainsEmptyDoesNotMatch(): void {
		// THE reported defect: "contains ''" against a user who never set
		// the key at all. Pre-fix this returned true ( '' vs '' strpos ).
		test_set_user( 1, [ 'editor' ] ); // no 'dept' meta seeded.

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_user_meta_condition' );
		$ref->setAccessible( true );

		$this->assertFalse( $ref->invoke( null, $this->userMetaCondition( 'contains', '' ), 1 ) );
	}

	public function testAbsentMetaKeyEqualsDoesNotMatchAnyExpectedValue(): void {
		// equals must not leak true for unrelated absent data either.
		test_set_user( 1, [ 'editor' ] );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_user_meta_condition' );
		$ref->setAccessible( true );

		$this->assertFalse( $ref->invoke( null, $this->userMetaCondition( 'equals', '' ), 1 ) );
		$this->assertFalse( $ref->invoke( null, $this->userMetaCondition( 'equals', 'sales' ), 1 ) );
	}

	public function testAbsentMetaKeyNotEqualsIsTrueInStrictSense(): void {
		// Documented contract: nothing present, so it cannot equal the
		// forbidden expected value.
		test_set_user( 1, [ 'editor' ] );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_user_meta_condition' );
		$ref->setAccessible( true );

		$this->assertTrue( $ref->invoke( null, $this->userMetaCondition( 'not_equals', 'sales' ), 1 ) );
	}

	public function testStoredEmptyStringKeepsOriginalComparisonBehavior(): void {
		// A DELIBERATELY stored '' is still compared: equals '' = true,
		// contains '' = true, not_equals '' = false.
		test_set_user( 1, [ 'editor' ], [ 'dept' => '' ] );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_user_meta_condition' );
		$ref->setAccessible( true );

		$this->assertTrue( $ref->invoke( null, $this->userMetaCondition( 'equals', '' ), 1 ) );
		$this->assertTrue( $ref->invoke( null, $this->userMetaCondition( 'contains', '' ), 1 ) );
		$this->assertFalse( $ref->invoke( null, $this->userMetaCondition( 'not_equals', '' ), 1 ) );
	}

	public function testStoredValueStillMatchesNormally(): void {
		// Sanity: the absent-handling change must not affect present keys.
		test_set_user( 1, [ 'editor' ], [ 'dept' => 'engineering' ] );

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_user_meta_condition' );
		$ref->setAccessible( true );

		$this->assertTrue( $ref->invoke( null, $this->userMetaCondition( 'contains', 'eng' ), 1 ) );
		$this->assertTrue( $ref->invoke( null, $this->userMetaCondition( 'equals', 'engineering' ), 1 ) );
		$this->assertFalse( $ref->invoke( null, $this->userMetaCondition( 'not_equals', 'engineering' ), 1 ) );
	}

	public function testUserMetaConditionFailsSafeOnMissingKeyAndInvalidOperator(): void {
		test_set_user( 1, [ 'editor' ] ); // also absent 'dept'.

		$ref = new \ReflectionMethod( RuleEngine::class, 'evaluate_user_meta_condition' );
		$ref->setAccessible( true );

		// Missing meta_key: fail safe.
		$this->assertFalse( $ref->invoke( null, [ 'type' => 'user_meta', 'value' => [ 'operator' => 'equals', 'meta_value' => 'x' ] ], 1 ) );

		// Non-string/empty meta_key: fail safe.
		$this->assertFalse( $ref->invoke( null, [ 'type' => 'user_meta', 'value' => [ 'meta_key' => '', 'operator' => 'equals', 'meta_value' => 'x' ] ], 1 ) );

		// Unknown operator: fail safe (no regex-injection style bypass).
		$this->assertFalse( $ref->invoke( null, $this->userMetaCondition( 'regex_injection', '.*' ), 1 ) );
	}

	public function testDenyRuleOnAbsentUserMetaContainsEmptyDoesNotFire(): void {
		// Observable, through the full engine: a deny rule conditioned on
		// "dept contains ''" must NOT fire for a user who never set dept.
		// Pre-fix this stripped edit_posts from EVERY user without the key.
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode(
							[ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'contains', 'meta_value' => '' ] ] ]
						),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ] );

		$this->assertSame( [ 'edit_posts' ], RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ) );
	}

	public function testDenyRuleOnStoredEmptyUserMetaStillFires(): void {
		// Distinguishability check: the SAME rule fires when the key exists
		// with a stored empty value.
		$this->seedRules(
			[
				$this->rule(
					[
						'conditions_json' => wp_json_encode(
							[ [ 'type' => 'user_meta', 'value' => [ 'meta_key' => 'dept', 'operator' => 'contains', 'meta_value' => '' ] ] ]
						),
					]
				),
			]
		);
		test_set_user( 1, [ 'editor' ], [ 'dept' => '' ] );

		$this->assertSame( [ 'do_not_allow' ], RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] ) );
	}
}
