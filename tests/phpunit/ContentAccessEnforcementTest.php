<?php
/**
 * Content access enforcement contracts (v1.1.6).
 *
 * Covers the server-side paths that do not depend on a rendered page:
 *  - Media Library query filtering (whole library + single items),
 *  - REST single-object and collection refusal,
 *  - administrator exemption and recursion safety,
 *  - schema/migration facts for the extended rule table.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Access\ContentAccessService;
use SynergyRoleManager\Core\Database;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessEvaluator.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessService.php';

/**
 * Request double with the route/method surface the REST filter reads.
 */
class ArmTestContentRequest extends \WP_REST_Request {
	private $route;
	private $method;

	public function __construct( string $route, string $method = 'GET', array $params = array() ) {
		parent::__construct( $params );
		$this->route  = $route;
		$this->method = $method;
	}

	public function get_route() {
		return $this->route;
	}

	public function get_method() {
		return $this->method;
	}
}

class ContentAccessEnforcementTest extends TestCase {

	protected function setUp(): void {
		test_reset();

		test_set_role( 'subscriber' );
		test_set_role( 'administrator' );

		$GLOBALS['arm_test_roles']['subscriber']['capabilities']    = array( 'read' => true );
		$GLOBALS['arm_test_roles']['administrator']['capabilities'] = array( 'read' => true, 'manage_options' => true );

		test_set_user( 7, array( 'subscriber' ) );
		test_set_user( 9, array( 'administrator' ) );

		$GLOBALS['arm_test_posts'][88] = array(
			'post_author' => 3,
			'post_status' => 'inherit',
			'post_type'   => 'attachment',
			'post_title'  => 'private-document.pdf',
		);
		$GLOBALS['arm_test_posts'][42] = array(
			'post_author' => 3,
			'post_status' => 'publish',
			'post_type'   => 'page',
			'post_title'  => 'Members area',
		);

		$GLOBALS['arm_test_current_user_id']   = 7;
		$GLOBALS['arm_test_is_user_logged_in'] = true;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read' );

		ContentAccessService::reset();
	}

	protected function tearDown(): void {
		ContentAccessService::reset();
	}

	/**
	 * @param array $overrides Rule overrides.
	 * @return array
	 */
	private function seedRule( array $overrides = array() ): array {
		static $next_id = 1;

		$rule = array_merge(
			array(
				'id'              => $next_id++,
				'rule_name'       => 'Rule',
				'target_type'     => 'media',
				'target_value'    => '',
				'role_key'        => 'subscriber',
				'rule_action'     => 'deny',
				'conditions_json' => '[]',
				'match_logic'     => 'AND',
				'priority'        => 10,
				'is_active'       => 1,
			),
			$overrides
		);

		$GLOBALS['arm_test_rules_db'][ (int) $rule['id'] ] = $rule;

		return $rule;
	}

	// -----------------------------------------------------------------
	// Media Library
	// -----------------------------------------------------------------

	public function testWholeLibraryRestrictionEmptiesTheQuery(): void {
		$this->seedRule();

		$args = ContentAccessService::filter_media_query_args( array( 'post_mime_type' => 'image' ) );

		$this->assertSame( array( 0 ), $args['post__in'] );
		$this->assertSame( 'image', $args['post_mime_type'] );
	}

	public function testAdministratorIsExempt(): void {
		$this->seedRule();

		$GLOBALS['arm_test_current_user_id']   = 9;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read', 'manage_options' );
		ContentAccessService::reset();

		$args = ContentAccessService::filter_media_query_args( array() );

		$this->assertArrayNotHasKey( 'post__in', $args );
	}

	public function testSingleItemRuleExcludesOnlyThatAttachment(): void {
		$this->seedRule(
			array(
				'target_type'  => 'post',
				'target_value' => '88',
				'role_key'     => '',
			)
		);

		$denied = ContentAccessService::denied_media_ids( 7 );

		$this->assertSame( array( 88 ), $denied );

		$args = ContentAccessService::filter_media_query_args( array( 'post__not_in' => array( 5 ) ) );
		$this->assertSame( array( 5, 88 ), $args['post__not_in'] );
	}

	public function testNonAttachmentItemRuleDoesNotFilterMedia(): void {
		$this->seedRule(
			array(
				'target_type'  => 'post',
				'target_value' => '42',
				'role_key'     => '',
			)
		);

		$this->assertSame( array(), ContentAccessService::denied_media_ids( 7 ) );
	}

	public function testAnonymousUserIsNotExempt(): void {
		// No role scope: an anonymous visitor has no roles at all, so a
		// role-scoped rule cannot describe them (see the evaluator tests).
		$this->seedRule( array( 'role_key' => '' ) );

		$GLOBALS['arm_test_current_user_id']   = 0;
		$GLOBALS['arm_test_is_user_logged_in'] = false;
		ContentAccessService::reset();

		$args = ContentAccessService::filter_media_query_args( array() );

		$this->assertSame( array( 0 ), $args['post__in'] );
	}

	// -----------------------------------------------------------------
	// REST
	// -----------------------------------------------------------------

	public function testRestSingleMediaReturnsForbidden(): void {
		$this->seedRule();

		$result = ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/wp/v2/media/88' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'arm_content_restricted', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_status() );
	}

	public function testRestSingleMediaAllowsUnrestrictedItem(): void {
		$this->seedRule( array( 'target_type' => 'post', 'target_value' => '42' ) );

		$result = ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/wp/v2/media/88' ) );

		$this->assertNull( $result );
	}

	public function testRestCollectionIsRefusedWhenLibraryIsRestricted(): void {
		$this->seedRule();

		$result = ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/wp/v2/media' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function testRestWriteRequestsAreNotBlockedByCollectionRules(): void {
		$this->seedRule();

		$result = ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/wp/v2/media', 'POST' ) );

		$this->assertNull( $result );
	}

	public function testRestAdministratorIsExempt(): void {
		$this->seedRule();

		$GLOBALS['arm_test_current_user_id']   = 9;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read', 'manage_options' );
		ContentAccessService::reset();

		$result = ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/wp/v2/media/88' ) );

		$this->assertNull( $result );
	}

	public function testOtherRestNamespacesAreIgnored(): void {
		$this->seedRule();

		$result = ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/synergy-role-manager/v1/rules' ) );

		$this->assertNull( $result );
	}

	public function testCapabilityRulesAreNotContentRules(): void {
		$this->seedRule(
			array(
				'target_type'    => 'capability',
				'target_value'   => '',
				'capability_key' => 'edit_posts',
			)
		);

		$this->assertSame( array(), ContentAccessService::content_rules() );
		$this->assertNull( ContentAccessService::filter_rest_dispatch( null, null, new ArmTestContentRequest( '/wp/v2/media/88' ) ) );
	}

	public function testInactiveContentRuleIsIgnored(): void {
		$this->seedRule( array( 'is_active' => 0 ) );

		$this->assertSame( array(), ContentAccessService::content_rules() );
	}

	// -----------------------------------------------------------------
	// Front-end restriction template (F-19)
	// -----------------------------------------------------------------

	public function testRestrictionMarkupIsSemanticAndEscaped(): void {
		$method = new \ReflectionMethod( ContentAccessService::class, 'restriction_markup' );
		$method->setAccessible( true );

		$html = (string) $method->invoke( null, 'Access <restricted>', 'Message <b>hello</b>' );

		$this->assertStringContainsString( '<main', $html );
		$this->assertStringContainsString( 'role="main"', $html );
		$this->assertStringContainsString( 'aria-labelledby="arm-restriction-title"', $html );
		$this->assertStringContainsString( '<h1 id="arm-restriction-title"', $html );
		$this->assertStringContainsString( '&lt;restricted&gt;', $html );
		$this->assertStringContainsString( '&lt;b&gt;hello&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<restricted>', $html );
		$this->assertStringNotContainsString( '<b>hello</b>', $html );
	}

	public function testFrontendRestrictionUsesThemeShellAndKeepsRestJsonContract(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Access/ContentAccessService.php' );

		$this->assertStringContainsString( 'status_header( 403 )', $source );
		$this->assertStringContainsString( "ARM_PLUGIN_URL . 'assets/css/frontend-restriction.css'", $source );
		$this->assertStringContainsString( 'wp_enqueue_style(', $source );
		$this->assertStringContainsString( 'get_header();', $source );
		$this->assertStringContainsString( 'get_footer();', $source );
		$this->assertStringContainsString( 'self::restriction_markup( $title, $message )', $source );
		$this->assertStringContainsString( 'arm-restriction-standalone', $source );

		$css_path = dirname( __DIR__, 2 ) . '/assets/css/frontend-restriction.css';
		$this->assertFileExists( $css_path );
		$css = (string) file_get_contents( $css_path );
		$this->assertStringContainsString( '.arm-restriction__panel', $css );
		$this->assertStringContainsString( '@media (forced-colors: active)', $css );
	}

	// -----------------------------------------------------------------
	// Schema / migration
	// -----------------------------------------------------------------

	public function testRuleTableRequiresTheExtendedColumns(): void {
		$this->assertSame( '1.1.6', Database::DB_VERSION );

		$required = Database::REQUIRED_COLUMNS['rules'];
		$this->assertContains( 'target_type', $required );
		$this->assertContains( 'target_value', $required );
		$this->assertContains( 'action_config', $required );
	}

	public function testUpgradeAddsColumnsWithoutTouchingExistingRules(): void {
		$existing = array(
			'id'             => 5,
			'rule_name'      => 'Legacy rule',
			'capability_key' => 'edit_posts',
			'rule_action'    => 'deny',
			'is_active'      => 1,
		);
		$GLOBALS['arm_test_rules_db'][5] = $existing;

		// Model a pre-1.1.6 physical table: the extended columns are absent.
		$GLOBALS['arm_test_table_columns']['rules'] = array(
			'id',
			'rule_name',
			'description',
			'role_key',
			'capability_key',
			'conditions_json',
			'match_logic',
			'rule_action',
			'is_active',
			'priority',
			'created_by',
			'created_at',
			'updated_at',
		);

		$this->assertTrue( Database::create_tables() );

		$columns = $GLOBALS['arm_test_table_columns']['rules'];
		$this->assertContains( 'target_type', $columns );
		$this->assertContains( 'target_value', $columns );
		$this->assertContains( 'action_config', $columns );

		// The stored rule is untouched: no data migration, no rewrite.
		$this->assertSame( $existing, $GLOBALS['arm_test_rules_db'][5] );
		$this->assertSame( array(), $GLOBALS['arm_test_updates'] ?? array() );
	}
}
