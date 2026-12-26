<?php
/**
 * Access Inspector contracts (v1.1.5).
 *
 * The inspector must never present an inference as a guaranteed decision.
 * These tests pin each result class: a confirmed allow, a confirmed deny, an
 * inconclusive rule, an unresolvable URL, and the explicit limitation notice.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Access\ContentAccessService;
use SynergyRoleManager\Inspector\AccessInspector;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessEvaluator.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessService.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleService.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Inspector/AccessInspector.php';

class AccessInspectorTest extends TestCase {

	private const PAGE_URL = 'https://example.test/about/';
	private const PRIVATE_URL = 'https://example.test/secret/';
	private const POST_PRIVATE_URL = 'https://example.test/private-post/';
	private const UNKNOWN_URL = 'https://example.test/no-such-object/';
	private const LOCKED_URL  = 'https://example.test/locked/';
	private const DRAFT_URL   = 'https://example.test/draft/';

	protected function setUp(): void {
		test_reset();

		test_set_role( 'subscriber' );
		test_set_role( 'editor' );
		test_set_role( 'administrator' );
		test_set_role( 'page_reviewer' );
		test_set_role( 'post_private_reader' );

		$GLOBALS['arm_test_roles']['subscriber']['capabilities'] = array( 'read' => true );
		$GLOBALS['arm_test_roles']['editor']['capabilities']     = array(
			'read'               => true,
			'edit_posts'         => true,
			'read_private_pages' => true,
		);
		$GLOBALS['arm_test_roles']['administrator']['capabilities'] = array(
			'read'           => true,
			'manage_options' => true,
		);
		$GLOBALS['arm_test_roles']['page_reviewer']['capabilities'] = array(
			'read'             => true,
			'edit_others_pages' => true,
		);
		$GLOBALS['arm_test_roles']['post_private_reader']['capabilities'] = array(
			'read'               => true,
			'read_private_posts' => true,
		);

		test_set_user( 7, array( 'subscriber' ) );
		test_set_user( 8, array( 'editor' ) );

		$GLOBALS['arm_test_posts'][42] = array(
			'post_author' => 1,
			'post_status' => 'publish',
			'post_type'   => 'page',
			'post_title'  => 'About',
		);
		$GLOBALS['arm_test_posts'][43] = array(
			'post_author' => 1,
			'post_status' => 'private',
			'post_type'   => 'page',
			'post_title'  => 'Secret',
		);

		$GLOBALS['arm_test_posts'][44] = array(
			'post_author'   => 1,
			'post_status'   => 'publish',
			'post_type'     => 'page',
			'post_title'    => 'Locked',
			'post_password' => 'secret',
		);
		$GLOBALS['arm_test_posts'][45] = array(
			'post_author' => 1,
			'post_status' => 'draft',
			'post_type'   => 'page',
			'post_title'  => 'Draft',
		);
		$GLOBALS['arm_test_posts'][46] = array(
			'post_author' => 1,
			'post_status' => 'private',
			'post_type'   => 'post',
			'post_title'  => 'Private Post',
		);

		$GLOBALS['arm_test_url_post_map'][ self::PAGE_URL ]    = 42;
		$GLOBALS['arm_test_url_post_map'][ self::PRIVATE_URL ] = 43;
		$GLOBALS['arm_test_url_post_map'][ self::LOCKED_URL ]  = 44;
		$GLOBALS['arm_test_url_post_map'][ self::DRAFT_URL ]   = 45;
		$GLOBALS['arm_test_url_post_map'][ self::POST_PRIVATE_URL ] = 46;
	}

	/**
	 * @param array  $checks Result checks.
	 * @param string $id     Check id.
	 * @return array|null
	 */
	private function check( array $checks, string $id ): ?array {
		foreach ( $checks as $check ) {
			if ( $id === $check['id'] ) {
				return $check;
			}
		}
		return null;
	}

	// -----------------------------------------------------------------
	// URL handling
	// -----------------------------------------------------------------

	public function testInvalidUrlIsRejected(): void {
		$result = AccessInspector::inspect(
			array( 'url' => 'not a url', 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'invalid_url', $result['error'] );
	}

	public function testUrlFromAnotherSiteIsRejected(): void {
		$result = AccessInspector::inspect(
			array( 'url' => 'https://other.example/page/', 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'external_url', $result['error'] );
	}

	public function testInvalidSubjectIsRejected(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'missing_role' )
		);

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'invalid_subject', $result['error'] );
	}

	// -----------------------------------------------------------------
	// WordPress visibility
	// -----------------------------------------------------------------

	public function testPublishedPageIsAllowedForARole(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'allowed', $result['result']['overall'] );
		$this->assertSame( 'allow', $this->check( $result['result']['checks'], 'wordpress-visibility' )['result'] );
		$this->assertSame( 42, $result['result']['target']['post_id'] );
	}

	public function testPrivatePageIsDeniedForASubscriber(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PRIVATE_URL, 'subject_type' => 'user', 'subject_key' => '7' )
		);

		$this->assertSame( 'denied', $result['result']['overall'] );
		$visibility = $this->check( $result['result']['checks'], 'wordpress-visibility' );
		$this->assertSame( 'deny', $visibility['result'] );
		$this->assertSame( 'read_private_pages', $visibility['capability'] );
	}

	public function testPrivatePageIsAllowedForARoleWithTheReadPrivateCapability(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PRIVATE_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);

		$this->assertSame( 'allowed', $result['result']['overall'] );
		$this->assertSame( 'allow', $this->check( $result['result']['checks'], 'wordpress-visibility' )['result'] );
	}

	public function testUnresolvableUrlIsInconclusiveAndExplained(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::UNKNOWN_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$this->assertSame( 'inconclusive', $result['result']['overall'] );
		$this->assertSame( 'unknown', $result['result']['target']['resolution'] );
		$this->assertSame( 'inconclusive', $this->check( $result['result']['checks'], 'wordpress-visibility' )['result'] );
	}

	// -----------------------------------------------------------------
	// Synergy rules
	// -----------------------------------------------------------------

	public function testAUserMetaDenyRuleIsReportedAsDeny(): void {
		test_set_user( 7, array( 'subscriber' ), array( 'department' => 'sales' ) );

		$GLOBALS['arm_test_rules_db'][1] = array(
			'id'              => 1,
			'rule_name'       => 'Block private pages for sales',
			'capability_key'  => 'read',
			'role_key'        => '',
			'conditions_json' => wp_json_encode(
				array(
					array(
						'type'  => 'user_meta',
						'value' => array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'sales' ),
					),
				)
			),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'user', 'subject_key' => '7' )
		);

		$rule = $this->check( $result['result']['checks'], 'rule-1' );
		$this->assertNotNull( $rule );
		$this->assertSame( 'deny', $rule['result'] );
		$this->assertSame( 'denied', $result['result']['overall'] );
		$this->assertSame( 1, $rule['rule_id'] );
	}

	public function testARuleDependingOnTheRequestIsInconclusive(): void {
		$GLOBALS['arm_test_rules_db'][2] = array(
			'id'              => 2,
			'rule_name'       => 'Office hours only',
			'capability_key'  => 'read_private_pages',
			'role_key'        => '',
			'conditions_json' => wp_json_encode(
				array(
					array(
						'type'  => 'time',
						'value' => array( 'start_time' => '09:00', 'end_time' => '17:00' ),
					),
				)
			),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$result = AccessInspector::inspect(
			array( 'url' => self::PRIVATE_URL, 'subject_type' => 'user', 'subject_key' => '8' )
		);

		$rule = $this->check( $result['result']['checks'], 'rule-2' );
		$this->assertSame( 'inconclusive', $rule['result'] );
		$this->assertSame( array( 'time window' ), $rule['runtime_conditions'] );
		$this->assertSame( 'inconclusive', $result['result']['overall'] );
	}

	public function testAUserMetaRuleIsInconclusiveForARoleSubject(): void {
		$GLOBALS['arm_test_rules_db'][3] = array(
			'id'              => 3,
			'rule_name'       => 'Department rule',
			'capability_key'  => 'read',
			'role_key'        => '',
			'conditions_json' => wp_json_encode(
				array(
					array(
						'type'  => 'user_meta',
						'value' => array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'sales' ),
					),
				)
			),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$this->assertSame( 'inconclusive', $this->check( $result['result']['checks'], 'rule-3' )['result'] );
	}

	// -----------------------------------------------------------------
	// Transparency and navigation
	// -----------------------------------------------------------------

	public function testLimitationsStateWhatTheToolCannotSee(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$limitations = implode( ' ', $result['result']['limitations'] );

		$this->assertStringContainsString( 'no central URL-permission registry', $limitations );
		$this->assertStringContainsString( 'Other plugins, themes and custom code', $limitations );
		$this->assertStringContainsString( 'time, IP or ownership', $limitations );
		$this->assertSame( 'allowed', $result['result']['overall'], 'the limitation must not turn a confirmed allow into a refusal claim' );

		foreach ( $result['result']['checks'] as $check ) {
			$this->assertNotSame( 'unknown', $check['source'], 'checks only report what was actually evaluated' );
		}
	}

	// -----------------------------------------------------------------
	// Content visibility and subject types
	// -----------------------------------------------------------------

	public function testPasswordProtectedContentIsInconclusive(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::LOCKED_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);

		$visibility = $this->check( $result['result']['checks'], 'wordpress-visibility' );
		$this->assertSame( 'inconclusive', $visibility['result'] );
		$this->assertStringContainsString( 'password', $visibility['explanation'] );
		$this->assertSame( 'inconclusive', $result['result']['overall'] );
	}

	public function testDraftContentIsDeniedForASubscriberAndInconclusiveForAnEditor(): void {
		$subscriber = AccessInspector::inspect(
			array( 'url' => self::DRAFT_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$this->assertSame( 'deny', $this->check( $subscriber['result']['checks'], 'wordpress-visibility' )['result'] );
		$this->assertSame( 'denied', $subscriber['result']['overall'] );

		$editor = AccessInspector::inspect(
			array( 'url' => self::DRAFT_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);

		$this->assertSame(
			'inconclusive',
			$this->check( $editor['result']['checks'], 'wordpress-visibility' )['result'],
			'an editor may preview it, but ownership and the exact edit capability decide'
		);
		$this->assertSame( 'inconclusive', $editor['result']['overall'] );
	}

	public function testAPrivatePageIsAllowedForAUserWhoHoldsTheCapableRole(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PRIVATE_URL, 'subject_type' => 'user', 'subject_key' => '8' )
		);

		$this->assertSame( 'user', $result['result']['subject']['type'] );
		$this->assertSame( array( 'editor' ), $result['result']['subject']['roles'] );
		$this->assertSame( 'allowed', $result['result']['overall'] );
	}

	public function testTheSameUrlCanDifferByRole(): void {
		$subscriber = AccessInspector::inspect(
			array( 'url' => self::PRIVATE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);
		$editor = AccessInspector::inspect(
			array( 'url' => self::PRIVATE_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);

		$this->assertSame( 'denied', $subscriber['result']['overall'] );
		$this->assertSame( 'allowed', $editor['result']['overall'] );
	}

	// -----------------------------------------------------------------
	// Rule relevance and rule actions
	// -----------------------------------------------------------------

	public function testARuleOnACapabilityTheSubjectLacksDoesNotDecideThePage(): void {
		$GLOBALS['arm_test_rules_db'][4] = array(
			'id'              => 4,
			'rule_name'       => 'Deny private reads',
			'capability_key'  => 'read_private_posts',
			'role_key'        => '',
			'conditions_json' => wp_json_encode( array() ),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);

		$rule = $this->check( $result['result']['checks'], 'rule-4' );
		$this->assertSame( 'not_applicable', $rule['result'] );
		$this->assertSame(
			'allowed',
			$result['result']['overall'],
			'a deny rule on a capability the subject lacks must not report the page as denied'
		);
	}

	public function testAnAllowRuleNarrowsAnExistingCapability(): void {
		test_set_user( 7, array( 'subscriber' ), array( 'department' => 'sales' ) );

		$GLOBALS['arm_test_rules_db'][5] = array(
			'id'              => 5,
			'rule_name'       => 'Read only for sales',
			'capability_key'  => 'read',
			'role_key'        => '',
			'conditions_json' => wp_json_encode(
				array(
					array(
						'type'  => 'user_meta',
						'value' => array( 'meta_key' => 'department', 'operator' => 'equals', 'meta_value' => 'sales' ),
					),
				)
			),
			'match_logic'     => 'AND',
			'rule_action'     => 'allow',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$matched = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'user', 'subject_key' => '7' )
		);
		$this->assertSame( 'allow', $this->check( $matched['result']['checks'], 'rule-5' )['result'] );

		test_set_user( 7, array( 'subscriber' ), array( 'department' => 'support' ) );
		$unmatched = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'user', 'subject_key' => '7' )
		);
		$this->assertSame( 'deny', $this->check( $unmatched['result']['checks'], 'rule-5' )['result'] );
		$this->assertSame( 'denied', $unmatched['result']['overall'] );
	}

	public function testAnUnknownConditionTypeIsInconclusive(): void {
		$GLOBALS['arm_test_rules_db'][6] = array(
			'id'              => 6,
			'rule_name'       => 'Device rule',
			'capability_key'  => 'read',
			'role_key'        => '',
			'conditions_json' => wp_json_encode(
				array( array( 'type' => 'device', 'value' => array( 'kind' => 'mobile' ) ) )
			),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'user', 'subject_key' => '7' )
		);

		$rule = $this->check( $result['result']['checks'], 'rule-6' );
		$this->assertSame( 'inconclusive', $rule['result'] );
		$this->assertContains( 'unknown condition', $rule['runtime_conditions'] );
	}

	public function testLinksPointAtTheConfigurationScreens(): void {
		$result = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'user', 'subject_key' => '7' )
		);

		$urls = array_column( $result['result']['links'], 'url' );

		$this->assertContains( '#/rules', $urls );
		$this->assertContains( '#/roles', $urls );
		$this->assertContains( '#/lifecycle', $urls );
		$this->assertContains( 'https://example.test/wp-admin/user-edit.php?user_id=7', $urls );
	}

	public function testRoleComparisonReturnsOneEntryPerRole(): void {
		$result = AccessInspector::compare_roles( self::PRIVATE_URL );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'subscriber', $result['items'][0]['role_key'] );
		$this->assertSame( 'denied', $result['items'][0]['overall'] );
		$editor = null;
		foreach ( $result['items'] as $item ) {
			if ( 'editor' === $item['role_key'] ) {
				$editor = $item;
			}
		}
		$this->assertNotNull( $editor );
		$this->assertSame( 'allowed', $editor['overall'] );
	}

	// -----------------------------------------------------------------
	// SRM-1115-019: post-type capability parity and role scope
	// -----------------------------------------------------------------

	public function testPrivatePostUsesThePostPrivateCapability(): void {
		$reader = AccessInspector::inspect(
			array( 'url' => self::POST_PRIVATE_URL, 'subject_type' => 'role', 'subject_key' => 'post_private_reader' )
		);
		$visibility = $this->check( $reader['result']['checks'], 'wordpress-visibility' );
		$this->assertSame( 'allow', $visibility['result'] );
		$this->assertSame( 'read_private_posts', $visibility['capability'] );

		// The editor holds read_private_pages only, which does not grant
		// access to private posts.
		$editor = AccessInspector::inspect(
			array( 'url' => self::POST_PRIVATE_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);
		$visibility = $this->check( $editor['result']['checks'], 'wordpress-visibility' );
		$this->assertSame( 'deny', $visibility['result'] );
		$this->assertSame( 'read_private_posts', $visibility['capability'] );
		$this->assertSame( 'denied', $editor['result']['overall'] );
	}

	public function testPageEditingCapabilitiesAreRecognizedForDraftsAndRules(): void {
		$reviewer = AccessInspector::inspect(
			array( 'url' => self::DRAFT_URL, 'subject_type' => 'role', 'subject_key' => 'page_reviewer' )
		);
		$this->assertSame(
			'inconclusive',
			$this->check( $reviewer['result']['checks'], 'wordpress-visibility' )['result']
		);

		$GLOBALS['arm_test_rules_db'][7] = array(
			'id'              => 7,
			'rule_name'       => 'Restrict page editing for reviewers',
			'capability_key'  => 'edit_others_pages',
			'role_key'        => 'page_reviewer',
			'conditions_json' => wp_json_encode( array() ),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$reviewer = AccessInspector::inspect(
			array( 'url' => self::DRAFT_URL, 'subject_type' => 'role', 'subject_key' => 'page_reviewer' )
		);
		$rule = $this->check( $reviewer['result']['checks'], 'rule-7' );
		$this->assertNotNull( $rule );
		$this->assertSame( 'deny', $rule['result'] );
		$this->assertSame( 'page_reviewer', $rule['role_scope'] );

		// Other roles must not receive a rule scoped to page_reviewer.
		$editor = AccessInspector::inspect(
			array( 'url' => self::DRAFT_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);
		$this->assertNull( $this->check( $editor['result']['checks'], 'rule-7' ) );
	}

	public function testRoleScopedRuleReportsTheActualRoleScope(): void {
		$GLOBALS['arm_test_rules_db'][8] = array(
			'id'              => 8,
			'rule_name'       => 'Scoped deny for editors',
			'capability_key'  => 'read',
			'role_key'        => 'editor',
			'conditions_json' => wp_json_encode( array() ),
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
		);

		$editor = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'editor' )
		);

		$rule = $this->check( $editor['result']['checks'], 'rule-8' );
		$this->assertNotNull( $rule );
		$this->assertSame( 'editor', $rule['role_scope'] );
		$this->assertSame( 'deny', $rule['result'] );

		$subscriber = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);
		$this->assertNull( $this->check( $subscriber['result']['checks'], 'rule-8' ) );
	}

	public function testAdministratorIsExemptFromContentRulesInTheInspector(): void {
		$GLOBALS['arm_test_rules_db'][9] = array(
			'id'              => 9,
			'rule_name'       => 'Deny this page',
			'target_type'     => 'post',
			'target_value'    => '42',
			'role_key'        => '',
			'rule_action'     => 'deny',
			'conditions_json' => wp_json_encode( array() ),
			'match_logic'     => 'AND',
			'is_active'       => 1,
			'priority'        => 10,
		);
		ContentAccessService::reset();

		$subscriber = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'subscriber' )
		);
		$content = $this->check( $subscriber['result']['checks'], 'synergy-content-access' );
		$this->assertNotNull( $content );
		$this->assertSame( 'deny', $content['result'] );
		$this->assertSame( 'denied', $subscriber['result']['overall'] );

		$admin = AccessInspector::inspect(
			array( 'url' => self::PAGE_URL, 'subject_type' => 'role', 'subject_key' => 'administrator' )
		);
		$content = $this->check( $admin['result']['checks'], 'synergy-content-access' );
		$this->assertNotNull( $content );
		$this->assertSame( 'not_applicable', $content['result'] );
		$this->assertStringContainsString( 'administrators', $content['explanation'] );
		$this->assertSame( 'allowed', $admin['result']['overall'] );
	}
}
