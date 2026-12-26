<?php
/**
 * Content access evaluator contracts (v1.1.6).
 *
 * The evaluator is the SINGLE decision point shared by enforcement, the
 * Access Inspector and the Permission Simulator. These tests pin its
 * documented semantics: priority order, allow-narrowing, role scope,
 * anonymous handling, taxonomy/media targets, and inconclusive rules.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Access\ContentAccessEvaluator;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessEvaluator.php';

class ContentAccessEvaluatorTest extends TestCase {

	protected function setUp(): void {
		test_reset();
	}

	/**
	 * @param array $overrides Rule overrides.
	 * @return array
	 */
	private function rule( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'              => 1,
				'rule_name'       => 'Rule',
				'target_type'     => 'post_type',
				'target_value'    => 'page',
				'role_key'        => '',
				'rule_action'     => 'deny',
				'conditions_json' => '[]',
				'match_logic'     => 'AND',
				'priority'        => 10,
				'is_active'       => 1,
			),
			$overrides
		);
	}

	/**
	 * @param string $name Condition type.
	 * @param array  $value Condition value.
	 * @return array
	 */
	private function condition( string $type, array $value ): array {
		return array( 'type' => $type, 'value' => $value );
	}

	private function subject( array $overrides = array() ): array {
		return array_merge(
			array(
				'user_id'       => 7,
				'authenticated' => true,
				'roles'         => array( 'subscriber' ),
				'capabilities'  => array( 'read' ),
			),
			$overrides
		);
	}

	private function pageTarget( array $overrides = array() ): array {
		return array_merge(
			array(
				'kind'        => 'singular',
				'post_id'     => 42,
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_author' => 3,
				'terms'       => array(
					array( 'taxonomy' => 'category', 'term_id' => 5, 'slug' => 'news' ),
				),
			),
			$overrides
		);
	}

	// -----------------------------------------------------------------
	// Target matching
	// -----------------------------------------------------------------

	public function testPostTypeTargetMatchesOnlyThatType(): void {
		$this->assertTrue( ContentAccessEvaluator::target_matches( $this->rule(), $this->pageTarget() ) );
		$this->assertFalse(
			ContentAccessEvaluator::target_matches( $this->rule(), $this->pageTarget( array( 'post_type' => 'post' ) ) )
		);
	}

	public function testSingleItemTargetMatchesOnlyThatId(): void {
		$rule = $this->rule( array( 'target_type' => 'post', 'target_value' => '42' ) );

		$this->assertTrue( ContentAccessEvaluator::target_matches( $rule, $this->pageTarget() ) );
		$this->assertFalse(
			ContentAccessEvaluator::target_matches( $rule, $this->pageTarget( array( 'post_id' => 43 ) ) )
		);
	}

	public function testTaxonomyTargetMatchesTermAndSpecificTerm(): void {
		$by_taxonomy = $this->rule( array( 'target_type' => 'taxonomy', 'target_value' => 'category' ) );
		$by_term     = $this->rule( array( 'target_type' => 'taxonomy', 'target_value' => 'category:5' ) );
		$other_term  = $this->rule( array( 'target_type' => 'taxonomy', 'target_value' => 'category:9' ) );

		$this->assertTrue( ContentAccessEvaluator::target_matches( $by_taxonomy, $this->pageTarget() ) );
		$this->assertTrue( ContentAccessEvaluator::target_matches( $by_term, $this->pageTarget() ) );
		$this->assertFalse( ContentAccessEvaluator::target_matches( $other_term, $this->pageTarget() ) );
	}

	public function testMediaTargetMatchesAttachmentsOnly(): void {
		$rule   = $this->rule( array( 'target_type' => 'media', 'target_value' => '' ) );
		$single = $this->rule( array( 'target_type' => 'media', 'target_value' => '88' ) );

		$attachment = $this->pageTarget( array( 'post_id' => 88, 'post_type' => 'attachment' ) );

		$this->assertTrue( ContentAccessEvaluator::target_matches( $rule, $attachment ) );
		$this->assertTrue( ContentAccessEvaluator::target_matches( $single, $attachment ) );
		$this->assertFalse( ContentAccessEvaluator::target_matches( $rule, $this->pageTarget() ) );
	}

	public function testCapabilityTargetIsNeverAContentTarget(): void {
		$rule = $this->rule( array( 'target_type' => 'capability', 'target_value' => '' ) );

		$this->assertFalse( ContentAccessEvaluator::is_content_target( 'capability' ) );
		$this->assertFalse( ContentAccessEvaluator::target_matches( $rule, $this->pageTarget() ) );
	}

	// -----------------------------------------------------------------
	// Decisions
	// -----------------------------------------------------------------

	public function testMatchingDenyRuleRestricts(): void {
		$decision = ContentAccessEvaluator::decide( array( $this->rule() ), $this->subject(), $this->pageTarget() );

		$this->assertSame( ContentAccessEvaluator::RESTRICT, $decision['decision'] );
		$this->assertSame( 'deny', $decision['action'] );
		$this->assertSame( 1, (int) $decision['rule']['id'] );
	}

	public function testUnscopedContentRuleNeverRestrictsAdministrator(): void {
		$decision = ContentAccessEvaluator::decide(
			array( $this->rule() ),
			$this->subject(
				array(
					'roles'        => array( 'administrator' ),
					'capabilities' => array( 'read', 'manage_options', 'edit_posts' ),
				)
			),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'administrator_exempt', $decision['reason'] );
	}

	public function testInactiveRuleHasNoEffect(): void {
		$decision = ContentAccessEvaluator::decide(
			array( $this->rule( array( 'is_active' => 0 ) ) ),
			$this->subject(),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
	}

	public function testRoleScopedRuleDoesNotApplyToOtherRoles(): void {
		$rule = $this->rule( array( 'role_key' => 'editor' ) );

		$decision = ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() );
		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );

		$editor = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'roles' => array( 'editor' ) ) ),
			$this->pageTarget()
		);
		$this->assertSame( ContentAccessEvaluator::RESTRICT, $editor['decision'] );
	}

	public function testLowerPriorityNumberDecidesFirst(): void {
		$allow_first = $this->rule(
			array(
				'id'          => 1,
				'priority'    => 5,
				'rule_action' => 'allow',
			)
		);
		$deny_later = $this->rule( array( 'id' => 2, 'priority' => 10, 'rule_action' => 'deny' ) );

		$decision = ContentAccessEvaluator::decide( array( $allow_first, $deny_later ), $this->subject(), $this->pageTarget() );
		$this->assertSame( ContentAccessEvaluator::ALLOW, $decision['decision'] );

		$reordered = ContentAccessEvaluator::decide(
			ContentAccessEvaluator::sort_rules( array( $deny_later, $allow_first ) ),
			$this->subject(),
			$this->pageTarget()
		);
		$this->assertSame( ContentAccessEvaluator::ALLOW, $reordered['decision'] );
	}

	public function testAllowRuleThatDoesNotMatchNarrows(): void {
		$rule = $this->rule(
			array(
				'id'              => 3,
				'rule_action'     => 'allow',
				'conditions_json' => wp_json_encode( array( $this->condition( 'role', array( 'roles' => array( 'editor' ) ) ) ) ),
			)
		);

		$decision = ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() );

		$this->assertSame( ContentAccessEvaluator::RESTRICT, $decision['decision'] );
		$this->assertSame( 'allow_not_matched', $decision['reason'] );
	}

	public function testMessageAndRedirectActionsAreRestricting(): void {
		$this->assertTrue( ContentAccessEvaluator::restricts( 'message' ) );
		$this->assertTrue( ContentAccessEvaluator::restricts( 'redirect' ) );
		$this->assertTrue( ContentAccessEvaluator::restricts( 'deny' ) );
		$this->assertFalse( ContentAccessEvaluator::restricts( 'allow' ) );
	}

	// -----------------------------------------------------------------
	// Conditions
	// -----------------------------------------------------------------

	public function testAnonymousLoginStateCondition(): void {
		$rule = $this->rule(
			array(
				'conditions_json' => wp_json_encode( array( $this->condition( 'login_state', array( 'state' => 'anonymous' ) ) ) ),
			)
		);

		$anon = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);
		$this->assertSame( ContentAccessEvaluator::RESTRICT, $anon['decision'] );

		$logged_in = ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() );
		$this->assertSame( ContentAccessEvaluator::NONE, $logged_in['decision'] );
	}

	public function testUserIdentityConditionUsesExactId(): void {
		$rule = $this->rule(
			array( 'conditions_json' => wp_json_encode( array( $this->condition( 'user_identity', array( 'user_ids' => array( 7 ) ) ) ) ) )
		);

		$this->assertSame(
			ContentAccessEvaluator::RESTRICT,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() )['decision']
		);
		$this->assertSame(
			ContentAccessEvaluator::NONE,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject( array( 'user_id' => 8 ) ), $this->pageTarget() )['decision']
		);
	}

	public function testContentItemCondition(): void {
		$rule = $this->rule(
			array(
				'target_type'     => 'post_type',
				'conditions_json' => wp_json_encode( array( $this->condition( 'content_item', array( 'post_ids' => array( 42 ) ) ) ) ),
			)
		);

		$this->assertSame(
			ContentAccessEvaluator::RESTRICT,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() )['decision']
		);
		$this->assertSame(
			ContentAccessEvaluator::NONE,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget( array( 'post_id' => 99 ) ) )['decision']
		);
	}

	public function testOwnershipConditionUsesTargetAuthor(): void {
		$rule = $this->rule(
			array( 'conditions_json' => wp_json_encode( array( $this->condition( 'ownership', array( 'object_type' => 'post' ) ) ) ) )
		);

		// Target author is 3; subject is 7 -> not matched, deny rule has no effect.
		$this->assertSame(
			ContentAccessEvaluator::NONE,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() )['decision']
		);

		// Owner subject -> matched -> restricted.
		$this->assertSame(
			ContentAccessEvaluator::RESTRICT,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject( array( 'user_id' => 3 ) ), $this->pageTarget() )['decision']
		);
	}

	public function testUserMetaConditionIsInconclusiveForAnonymous(): void {
		$rule = $this->rule(
			array(
				'conditions_json' => wp_json_encode(
					array( $this->condition( 'user_meta', array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'sales' ) ) )
				),
			)
		);

		$decision = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'inconclusive', $decision['reason'] );
		$this->assertContains( 'user_meta', $decision['unknown'] );
	}

	public function testAndLogicRequiresEveryCondition(): void {
		$rule = $this->rule(
			array(
				'conditions_json' => wp_json_encode(
					array(
						$this->condition( 'role', array( 'roles' => array( 'subscriber' ) ) ),
						$this->condition( 'content_item', array( 'post_ids' => array( 500 ) ) ),
					)
				),
			)
		);

		$this->assertSame(
			ContentAccessEvaluator::NONE,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() )['decision']
		);
	}

	public function testOrLogicAcceptsOneCondition(): void {
		$rule = $this->rule(
			array(
				'match_logic'     => 'OR',
				'conditions_json' => wp_json_encode(
					array(
						$this->condition( 'role', array( 'roles' => array( 'subscriber' ) ) ),
						$this->condition( 'content_item', array( 'post_ids' => array( 500 ) ) ),
					)
				),
			)
		);

		$this->assertSame(
			ContentAccessEvaluator::RESTRICT,
			ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() )['decision']
		);
	}

	public function testMalformedConditionsNeverDecide(): void {
		$rule = $this->rule( array( 'conditions_json' => wp_json_encode( array( 'not-an-array' ) ) ) );

		$decision = ContentAccessEvaluator::decide( array( $rule ), $this->subject(), $this->pageTarget() );

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'inconclusive', $decision['reason'] );
	}

	public function testNoRulesMeansNoRestriction(): void {
		$decision = ContentAccessEvaluator::decide( array(), $this->subject(), $this->pageTarget() );

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'no_rules', $decision['reason'] );
	}

	// -----------------------------------------------------------------
	// SRM-1115-004: inconclusive rules never suppress later rules and
	// three-valued AND/OR logic is applied.
	// -----------------------------------------------------------------

	public function testInconclusiveRuleDoesNotSuppressLaterDeny(): void {
		$inconclusive = $this->rule(
			array(
				'id'              => 1,
				'priority'        => 1,
				'conditions_json' => wp_json_encode(
					array( $this->condition( 'user_meta', array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'x' ) ) )
				),
			)
		);
		$deny = $this->rule( array( 'id' => 2, 'priority' => 5 ) );

		$decision = ContentAccessEvaluator::decide(
			array( $inconclusive, $deny ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::RESTRICT, $decision['decision'] );
		$this->assertSame( 2, (int) $decision['rule']['id'], 'the later decisive rule applies' );
	}

	public function testOrTrueAndUnknownMatches(): void {
		$rule = $this->rule(
			array(
				'match_logic'     => 'OR',
				'conditions_json' => wp_json_encode(
					array(
						$this->condition( 'content_item', array( 'post_ids' => array( 42 ) ) ),
						$this->condition( 'user_meta', array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'x' ) ),
					)
				),
			)
		);

		$decision = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::RESTRICT, $decision['decision'] );
	}

	public function testOrFalseAndUnknownIsInconclusive(): void {
		$rule = $this->rule(
			array(
				'match_logic'     => 'OR',
				'conditions_json' => wp_json_encode(
					array(
						$this->condition( 'login_state', array( 'state' => 'authenticated' ) ),
						$this->condition( 'user_meta', array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'x' ) ),
					)
				),
			)
		);

		$decision = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'inconclusive', $decision['reason'] );
		$this->assertContains( 'user_meta', $decision['unknown'] );
	}

	public function testAndUnknownAndTrueIsUnknown(): void {
		$rule = $this->rule(
			array(
				'conditions_json' => wp_json_encode(
					array(
						$this->condition( 'content_item', array( 'post_ids' => array( 42 ) ) ),
						$this->condition( 'user_meta', array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'x' ) ),
					)
				),
			)
		);

		$decision = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'inconclusive', $decision['reason'] );
	}

	public function testAndFalseAndUnknownIsNoMatch(): void {
		$rule = $this->rule(
			array(
				'conditions_json' => wp_json_encode(
					array(
						$this->condition( 'role', array( 'roles' => array( 'editor' ) ) ),
						$this->condition( 'user_meta', array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'x' ) ),
					)
				),
			)
		);

		$decision = ContentAccessEvaluator::decide(
			array( $rule ),
			$this->subject( array( 'user_id' => 0, 'authenticated' => false, 'roles' => array(), 'capabilities' => array() ) ),
			$this->pageTarget()
		);

		$this->assertSame( ContentAccessEvaluator::NONE, $decision['decision'] );
		$this->assertSame( 'no_rule_matched', $decision['reason'], 'false decides AND even with an unknown sibling' );
	}

	public function testMalformedConditionDoesNotSuppressLaterDeny(): void {
		$malformed = $this->rule(
			array(
				'id'              => 1,
				'priority'        => 1,
				'conditions_json' => wp_json_encode( array( 'not-an-array' ) ),
			)
		);
		$deny = $this->rule( array( 'id' => 2, 'priority' => 5 ) );

		$decision = ContentAccessEvaluator::decide( array( $malformed, $deny ), $this->subject(), $this->pageTarget() );

		$this->assertSame( ContentAccessEvaluator::RESTRICT, $decision['decision'] );
		$this->assertSame( 2, (int) $decision['rule']['id'] );
	}

	// -----------------------------------------------------------------
	// SRM-1115-005: IP condition polarity parity with RuleEngine.
	// -----------------------------------------------------------------

	public function testIpPolarityMatchesRuleEngineForEveryActionAndMode(): void {
		$previous = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		$ref    = new \ReflectionMethod( \SynergyRoleManager\Rules\RuleEngine::class, 'evaluate_rule' );
		$ref->setAccessible( true );
		$failed = array();

		try {
			foreach ( array( 'allow', 'deny', 'redirect', 'message' ) as $action ) {
				foreach ( array( 'whitelist', 'blacklist' ) as $mode ) {
					foreach ( array( array( '10.0.0.0/8' ), array( '203.0.113.0/24' ) ) as $ips ) {
						$conditions = array(
							$this->condition(
								'ip',
								array(
									'mode' => $mode,
									'ips'  => $ips,
								)
							),
						);

						$rule_row = array(
							'id'              => 1,
							'rule_action'     => $action,
							'conditions_json' => wp_json_encode( $conditions ),
							'match_logic'     => 'AND',
							'is_active'       => 1,
						);

						$cap_engine = (bool) $ref->invoke( null, $rule_row, 7, array() );

						$content_rule = array_merge(
							$rule_row,
							array(
								'target_type'  => 'post_type',
								'target_value' => 'page',
							)
						);
						$checked = ContentAccessEvaluator::conditions_result( $content_rule, $this->subject(), $this->pageTarget() );
						$evaluator = 'match' === $checked['result'];

						if ( $cap_engine !== $evaluator ) {
							$failed[] = sprintf(
								'action=%s mode=%s list=%s cap=%s content=%s',
								$action,
								$mode,
								implode( ',', $ips ),
								$cap_engine ? 'true' : 'false',
								$evaluator ? 'true' : 'false'
							);
						}
					}
				}
			}
		} finally {
			if ( null === $previous ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $previous;
			}
			\SynergyRoleManager\Core\IpHelper::reset_request_state();
		}

		$this->assertSame( array(), $failed, 'content evaluator IP polarity must match capability RuleEngine' );
	}
}
