<?php
/**
 * Content visibility in listings (v1.1.6 completion).
 *
 * Covers the item-level rules that must hide a restricted post from every
 * listing (archives, search, feeds, REST collections) while keeping direct
 * access refusal, administrator/editor workflows, pagination and unrelated
 * content untouched.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Access\ContentAccessService;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessEvaluator.php';
require_once dirname( __DIR__, 2 ) . '/src/Access/ContentAccessService.php';

/**
 * Minimal WP_Query stand-in: the filter only reads it defensively.
 */
class ArmTestListingQuery {
	public function get( $key, $default = '' ) {
		return $default;
	}
}

/**
 * Singular query double: `is_singular` is set by WP_Query before the SQL
 * clauses are built, and `is_main_query()` tells the two cases apart.
 */
class ArmTestSingularQuery {
	public $is_singular = true;
	private $main;

	public function __construct( bool $main = true ) {
		$this->main = $main;
	}

	public function get( $key, $default = '' ) {
		return $default;
	}

	public function is_main_query() {
		return $this->main;
	}
}

/**
 * Media Library admin query double.
 *
 * The real Media Library modal sends `post_type` as a LIST, so the double
 * must return whatever the test put in the query vars, not a default.
 */
class ArmTestMediaAdminQuery {
	private $vars;
	private $sets = array();

	public function __construct( array $vars ) {
		$this->vars = $vars;
	}

	public function get( $key, $default = '' ) {
		if ( array_key_exists( $key, $this->sets ) ) {
			return $this->sets[ $key ];
		}
		return array_key_exists( $key, $this->vars ) ? $this->vars[ $key ] : $default;
	}

	public function set( $key, $value ) {
		$this->sets[ $key ] = $value;
	}
}

/**
 * Request double for the REST dispatcher.
 */
class ArmTestVisibilityRequest extends \WP_REST_Request {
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

class ContentVisibilityTest extends TestCase {

	protected function setUp(): void {
		test_reset();

		test_set_role( 'subscriber' );
		test_set_role( 'editor' );
		test_set_role( 'administrator' );

		$GLOBALS['arm_test_roles']['subscriber']['capabilities']    = array( 'read' => true );
		$GLOBALS['arm_test_roles']['editor']['capabilities']        = array( 'read' => true, 'edit_posts' => true );
		$GLOBALS['arm_test_roles']['administrator']['capabilities'] = array(
			'read'            => true,
			'edit_posts'      => true,
			'manage_options'  => true,
		);

		test_set_user( 7, array( 'subscriber' ) );
		test_set_user( 8, array( 'editor' ) );
		test_set_user( 9, array( 'administrator' ) );

		$GLOBALS['arm_test_posts'][42] = array(
			'post_author' => 3,
			'post_status' => 'publish',
			'post_type'   => 'page',
			'post_title'  => 'Members area',
		);
		$GLOBALS['arm_test_posts'][43] = array(
			'post_author' => 3,
			'post_status' => 'publish',
			'post_type'   => 'post',
			'post_title'  => 'Public post',
		);
		$GLOBALS['arm_test_posts'][77] = array(
			'post_author' => 3,
			'post_status' => 'publish',
			'post_type'   => 'post',
			'post_title'  => 'Restricted post',
		);
		$GLOBALS['arm_test_posts'][88] = array(
			'post_author' => 3,
			'post_status' => 'inherit',
			'post_type'   => 'attachment',
			'post_title'  => 'private-document.pdf',
		);
		$GLOBALS['arm_test_posts'][89] = array(
			'post_author' => 3,
			'post_status' => 'inherit',
			'post_type'   => 'attachment',
			'post_title'  => 'public-image.jpg',
		);

		$GLOBALS['arm_test_current_user_id']   = 7;
		$GLOBALS['arm_test_is_user_logged_in'] = true;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read' );
		$GLOBALS['arm_test_is_admin']          = false;

		ContentAccessService::reset();
	}

	protected function tearDown(): void {
		ContentAccessService::reset();
	}

	/**
	 * @param array $overrides Rule overrides.
	 * @return array
	 */
	private function rule( array $overrides = array() ): array {
		$rule = array_merge(
			array(
				'id'              => 1,
				'rule_name'       => 'Test rule',
				'target_type'     => 'post',
				'target_value'    => '42',
				'rule_action'     => 'deny',
				'action_config'   => null,
				'conditions_json' => '[]',
				'match_logic'     => 'AND',
				'is_active'       => '1',
				'priority'        => 10,
				'role_key'        => null,
			),
			$overrides
		);

		$GLOBALS['arm_test_rules_db'][] = $rule;

		return $rule;
	}

	// -----------------------------------------------------------------
	// Denied item IDs
	// -----------------------------------------------------------------

	public function test_item_rule_denies_only_its_own_id(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$denied = ContentAccessService::denied_post_ids( 7 );

		$this->assertSame( array( 42 ), $denied, 'the restricted page is denied' );
		$this->assertNotContains( 43, $denied, 'an unrestricted post is never hidden' );
		$this->assertNotContains( 77, $denied, 'an unrelated post is never hidden' );
	}

	public function test_administrator_is_exempt_from_listing_filtering(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$this->assertSame( array(), ContentAccessService::denied_post_ids( 9 ) );
	}

	public function test_user_who_can_edit_the_post_keeps_it(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		// Editor session: WordPress grants edit_post for this object to the
		// supplied editor user.
		$GLOBALS['arm_test_roles']['editor']['capabilities']['edit_post'] = true;
		$GLOBALS['arm_test_current_user_id']   = 8;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read', 'edit_posts', 'edit_post' );

		$this->assertSame(
			array(),
			ContentAccessService::denied_post_ids( 8 ),
			'legitimate editing workflow is preserved'
		);
	}

	public function test_edit_capability_check_uses_supplied_user_not_current_user(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		// The CURRENT user (7, subscriber) is modeled with an edit_post
		// capability, while the SUPPLIED user (8, editor) lacks it. The old
		// current_user_can() check leaked the current user's capability and
		// let user 8 see the restricted post; the fix must honor user 8.
		$GLOBALS['arm_test_current_user_id']   = 7;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read', 'edit_post' );

		$this->assertSame(
			array( 42 ),
			ContentAccessService::denied_post_ids( 8 ),
			'the supplied user\'s capabilities decide, not the current user\'s'
		);

		// Conversely, granting edit_post to the supplied editor keeps the
		// post visible even though the current user has no such capability.
		$GLOBALS['arm_test_roles']['editor']['capabilities']['edit_post'] = true;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read' );
		ContentAccessService::reset();

		$this->assertSame( array(), ContentAccessService::denied_post_ids( 8 ) );
	}

	public function test_target_type_media_with_a_numeric_value_is_an_item_rule(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '88',
			)
		);

		$this->assertSame( array( 88 ), ContentAccessService::denied_post_ids( 7 ) );
		$this->assertSame(
			array( 88 ),
			ContentAccessService::denied_media_ids( 7 ),
			'media item rules are part of the media library filter'
		);
		$this->assertNotContains( 89, ContentAccessService::denied_media_ids( 7 ) );
	}

	public function test_whole_library_rule_does_not_produce_item_ids(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '',
			)
		);

		$this->assertSame(
			array(),
			ContentAccessService::denied_post_ids( 7 ),
			'a whole-library rule is enforced on the collection, not item by item'
		);
	}

	public function test_post_type_rule_does_not_produce_item_ids(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'post_type',
				'target_value' => 'post',
			)
		);

		$this->assertSame( array(), ContentAccessService::denied_post_ids( 7 ) );
	}

	public function test_inactive_rule_is_ignored_for_listings(): void {
		$this->rule(
			array(
				'id'        => 1,
				'target_value' => '42',
				'is_active' => '0',
			)
		);

		$this->assertSame( array(), ContentAccessService::denied_post_ids( 7 ) );
	}

	public function test_conditions_are_evaluated_per_item(): void {
		// Only anonymous visitors lose the page: a logged-in subscriber keeps it.
		$this->rule(
			array(
				'id'              => 1,
				'target_value'    => '42',
				'conditions_json' => wp_json_encode(
					array(
						array(
							'type'  => 'login_state',
							'value' => array( 'state' => 'anonymous' ),
						),
					)
				),
			)
		);

		$this->assertSame( array(), ContentAccessService::denied_post_ids( 7 ) );
		$this->assertSame(
			array( 42 ),
			ContentAccessService::denied_post_ids( 0 ),
			'anonymous visitors do lose it'
		);
	}

	// -----------------------------------------------------------------
	// Listing clauses
	// -----------------------------------------------------------------

	public function test_listing_clause_excludes_restricted_ids_only(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$clauses = ContentAccessService::filter_listing_clauses(
			array(
				'where'    => 'WHERE 1=1',
				'orderby'  => 'ORDER BY wp_posts.post_date DESC',
				'limits'   => 'LIMIT 0, 10',
				'join'     => '',
				'groupby'  => '',
				'fields'   => '',
			),
			new ArmTestListingQuery()
		);

		$this->assertStringContainsString( 'wp_posts.ID NOT IN (42)', $clauses['where'] );
		$this->assertSame( 'LIMIT 0, 10', $clauses['limits'], 'pagination is untouched' );
		$this->assertSame(
			'ORDER BY wp_posts.post_date DESC',
			$clauses['orderby'],
			'ordering is untouched'
		);
	}

	public function test_singular_main_query_is_left_to_frontend_enforcement(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$before = array( 'where' => 'WHERE 1=1', 'limits' => 'LIMIT 0, 1' );

		$this->assertSame(
			$before,
			ContentAccessService::filter_listing_clauses( $before, new ArmTestSingularQuery( true ) ),
			'the permalink query keeps its row so template_redirect can answer with the rule action'
		);
	}

	public function test_secondary_singular_query_is_still_filtered(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestSingularQuery( false )
		);

		$this->assertStringContainsString(
			'wp_posts.ID NOT IN (42)',
			$clauses['where'],
			'a related-posts style singular query does not leak the item'
		);
	}

	public function test_listing_clause_is_untouched_without_rules(): void {
		$before = array( 'where' => 'WHERE 1=1', 'limits' => 'LIMIT 0, 10' );

		$this->assertSame(
			$before,
			ContentAccessService::filter_listing_clauses( $before, new ArmTestListingQuery() )
		);
	}

	public function test_listing_clause_is_untouched_in_wp_admin(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );
		$GLOBALS['arm_test_is_admin'] = true;

		$before = array( 'where' => 'WHERE 1=1', 'limits' => 'LIMIT 0, 10' );

		$this->assertSame(
			$before,
			ContentAccessService::filter_listing_clauses( $before, new ArmTestListingQuery() ),
			'management screens keep every row'
		);
	}

	public function test_listing_clause_is_untouched_for_administrators(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$GLOBALS['arm_test_current_user_id']   = 9;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read', 'manage_options' );

		$before = array( 'where' => 'WHERE 1=1' );

		$this->assertSame(
			$before,
			ContentAccessService::filter_listing_clauses( $before, new ArmTestListingQuery() )
		);
	}

	public function test_cache_is_isolated_per_user(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$this->assertSame( array( 42 ), ContentAccessService::denied_post_ids( 7 ) );

		$GLOBALS['arm_test_current_user_id']   = 9;
		$GLOBALS['arm_test_user_capabilities'] = array( 'read', 'manage_options' );

		$this->assertSame(
			array(),
			ContentAccessService::denied_post_ids( 9 ),
			'another user never inherits the first user\'s decision'
		);
	}

	// -----------------------------------------------------------------
	// Media Library admin list
	// -----------------------------------------------------------------

	public function test_media_admin_query_accepts_a_post_type_list(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '88',
			)
		);
		$GLOBALS['arm_test_is_admin'] = true;

		$query    = new ArmTestMediaAdminQuery(
			array(
				'post_type'    => array( 'attachment' ),
				'post__not_in' => array(),
			)
		);
		$warnings = array();

		set_error_handler(
			static function ( $errno, $errstr ) use ( &$warnings ) {
				$warnings[] = $errstr;
				return true;
			},
			E_WARNING
		);

		try {
			ContentAccessService::filter_media_admin_query( $query );
		} finally {
			restore_error_handler();
		}

		$this->assertSame(
			array(),
			$warnings,
			'a post_type list must not be cast to a string'
		);
		$this->assertSame(
			array( 88 ),
			$query->get( 'post__not_in' ),
			'the restricted attachment is hidden from the admin media list'
		);
	}

	public function test_media_admin_query_leaves_other_post_types_alone(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '88',
			)
		);
		$GLOBALS['arm_test_is_admin'] = true;

		$query = new ArmTestMediaAdminQuery( array( 'post_type' => array( 'page' ) ) );

		ContentAccessService::filter_media_admin_query( $query );

		$this->assertNull( $query->get( 'post__not_in', null ), 'a non-media query is untouched' );
	}

	// -----------------------------------------------------------------
	// REST routes
	// -----------------------------------------------------------------

	public function test_rest_single_read_is_refused(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$result = ContentAccessService::filter_rest_dispatch(
			null,
			null,
			new ArmTestVisibilityRequest( '/wp/v2/pages/42' )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_rest_read_sub_routes_are_refused(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		foreach ( array( '/wp/v2/pages/42/revisions', '/wp/v2/pages/42/autosaves' ) as $route ) {
			$result = ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( $route )
			);

			$this->assertInstanceOf( \WP_Error::class, $result, $route . ' must not expose the item' );
		}
	}

	public function test_rest_write_routes_are_left_to_wordpress_capabilities(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		foreach ( array( 'POST', 'PUT', 'DELETE' ) as $method ) {
			$this->assertNull(
				ContentAccessService::filter_rest_dispatch(
					null,
					null,
					new ArmTestVisibilityRequest( '/wp/v2/pages/42', $method )
				),
				$method . ' is decided by edit_post/delete_post, not here'
			);
		}
	}

	public function test_rest_item_rule_collection_is_not_refused(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		// The collection stays 200; the item is removed by the SQL clause.
		$this->assertNull(
			ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/pages' )
			)
		);
	}

	public function test_rest_archive_rule_refuses_the_collection(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'post_type',
				'target_value' => 'post',
			)
		);

		$result = ContentAccessService::filter_rest_dispatch(
			null,
			null,
			new ArmTestVisibilityRequest( '/wp/v2/posts' )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_media_collection_is_refused_for_a_whole_library_rule(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '',
			)
		);

		$result = ContentAccessService::filter_rest_dispatch(
			null,
			null,
			new ArmTestVisibilityRequest( '/wp/v2/media' )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_media_collection_with_an_item_rule_stays_readable(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '88',
			)
		);

		$this->assertNull(
			ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/media' )
			),
			'the collection stays 200; the item is removed by the SQL clause'
		);

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1', 'limits' => 'LIMIT 0, 10' ),
			new ArmTestListingQuery()
		);

		$this->assertStringContainsString( 'wp_posts.ID NOT IN (88)', $clauses['where'] );
	}

	public function test_rest_base_maps_to_the_post_type(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'post_type',
				'target_value' => 'post',
			)
		);

		// /wp/v2/posts is the REST base of `post`, not its slug.
		$result = ContentAccessService::filter_rest_dispatch(
			null,
			null,
			new ArmTestVisibilityRequest( '/wp/v2/posts' )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_unrelated_routes_are_ignored(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		foreach ( array( '/synergy-role-manager/v1/rules', '/wp/v2/types', '/wp/v2' ) as $route ) {
			$this->assertNull(
				ContentAccessService::filter_rest_dispatch(
					null,
					null,
					new ArmTestVisibilityRequest( $route )
				),
				$route . ' is not a content read'
			);
		}
	}

	// -----------------------------------------------------------------
	// SRM-1115-006: REST read routes and listing filters beyond the
	// /wp/v2/<type> collection convention.
	// -----------------------------------------------------------------

	public function test_rest_block_renderer_checks_its_post_id(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		foreach ( array( '/wp/v2/block-renderer/core/paragraph', '/wp/v2/block-renderer/core/paragraph/' ) as $route ) {
			$restricted = ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( $route, 'GET', array( 'post_id' => 42 ) )
			);
			$this->assertInstanceOf( \WP_Error::class, $restricted, $route . ' must not render a restricted post' );
			$this->assertSame( 403, $restricted->get_error_status() );

			$this->assertNull(
				ContentAccessService::filter_rest_dispatch(
					null,
					null,
					new ArmTestVisibilityRequest( $route, 'GET', array( 'post_id' => 43 ) )
				),
				'an unrestricted post_id stays readable'
			);
			$this->assertNull(
				ContentAccessService::filter_rest_dispatch(
					null,
					null,
					new ArmTestVisibilityRequest( $route, 'GET' )
				),
				'no post context keeps the route usable'
			);
		}
	}

	public function test_rest_oembed_checks_the_resolved_post(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );
		$GLOBALS['arm_test_url_post_map']['https://example.test/members/'] = 42;
		$GLOBALS['arm_test_url_post_map']['https://example.test/public/']  = 43;

		foreach ( array( '/oembed/1.0/embed', '/oembed/1.0/proxy' ) as $route ) {
			$restricted = ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( $route, 'GET', array( 'url' => 'https://example.test/members/' ) )
			);
			$this->assertInstanceOf( \WP_Error::class, $restricted, $route . ' must not expose a restricted post' );
			$this->assertSame( 403, $restricted->get_error_status() );

			$this->assertNull(
				ContentAccessService::filter_rest_dispatch(
					null,
					null,
					new ArmTestVisibilityRequest( $route, 'GET', array( 'url' => 'https://example.test/public/' ) )
				)
			);
			$this->assertNull(
				ContentAccessService::filter_rest_dispatch(
					null,
					null,
					new ArmTestVisibilityRequest( $route, 'GET', array( 'url' => 'https://example.test/unmapped/' ) )
				)
			);
		}
	}

	public function test_oembed_url_resolution_bypasses_listing_filter_guard(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );
		$GLOBALS['arm_test_url_post_map']['https://example.test/members/'] = 42;

		$observed = array();
		$GLOBALS['arm_test_url_to_postid_probe'] = static function () use ( &$observed ): void {
			$clauses          = ContentAccessService::filter_listing_clauses(
				array( 'where' => 'WHERE 1=1' ),
				new ArmTestListingQuery()
			);
			$observed['where'] = $clauses['where'];
		};

		try {
			$result = ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/oembed/1.0/embed', 'GET', array( 'url' => 'https://example.test/members/' ) )
			);
		} finally {
			unset( $GLOBALS['arm_test_url_to_postid_probe'] );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 403, $result->get_error_status() );
		$this->assertSame(
			'WHERE 1=1',
			$observed['where'] ?? null,
			'url_to_postid() must resolve the restricted post even while the listing filter is active'
		);

		$after = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestListingQuery()
		);
		$this->assertStringContainsString(
			'wp_posts.ID NOT IN (42)',
			$after['where'],
			'the listing guard is restored after internal URL resolution'
		);
	}

	public function test_rest_search_checks_requested_subtypes(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'post_type',
				'target_value' => 'post',
			)
		);

		$cases = array(
			array( 'params' => array( 'subtype' => 'post' ), 'restricted' => true ),
			array( 'params' => array( 'subtype' => array( 'post' ) ), 'restricted' => true ),
			array( 'params' => array( 'subtype' => 'any' ), 'restricted' => true ),
			array( 'params' => array(), 'restricted' => true ),
			array( 'params' => array( 'subtype' => 'page' ), 'restricted' => false ),
			array( 'params' => array( 'subtype' => array( 'page' ) ), 'restricted' => false ),
			array(
				'params'     => array(
					'type'    => 'term',
					'subtype' => 'post',
				),
				'restricted' => false,
			),
		);

		foreach ( $cases as $case ) {
			$result = ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/search', 'GET', $case['params'] )
			);
			if ( $case['restricted'] ) {
				$this->assertInstanceOf( \WP_Error::class, $result, wp_json_encode( $case['params'] ) . ' must be refused' );
				$this->assertSame( 403, $result->get_error_status() );
			} else {
				$this->assertNull( $result, wp_json_encode( $case['params'] ) . ' must stay readable' );
			}
		}
	}

	public function test_rest_comments_for_restricted_posts_are_refused(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );
		$GLOBALS['arm_test_comments'][99]  = (object) array( 'comment_post_ID' => 42 );
		$GLOBALS['arm_test_comments'][100] = (object) array( 'comment_post_ID' => 43 );

		foreach ( array( 42, array( 42 ) ) as $post_param ) {
			$result = ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/comments', 'GET', array( 'post' => $post_param ) )
			);
			$this->assertInstanceOf( \WP_Error::class, $result, 'collection filtered to a restricted post is refused' );
			$this->assertSame( 403, $result->get_error_status() );
		}

		$this->assertNull(
			ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/comments', 'GET', array( 'post' => 43 ) )
			)
		);

		$single = ContentAccessService::filter_rest_dispatch(
			null,
			null,
			new ArmTestVisibilityRequest( '/wp/v2/comments/99' )
		);
		$this->assertInstanceOf( \WP_Error::class, $single );
		$this->assertSame( 403, $single->get_error_status() );

		$this->assertNull(
			ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/comments/100' )
			)
		);
		$this->assertNull(
			ContentAccessService::filter_rest_dispatch(
				null,
				null,
				new ArmTestVisibilityRequest( '/wp/v2/comments' )
			),
			'an unfiltered comments collection stays 200 and is filtered by SQL'
		);
	}

	public function test_comments_clause_excludes_restricted_posts(): void {
		$this->rule( array( 'id' => 1, 'target_value' => '42' ) );

		$clauses = ContentAccessService::filter_comment_clauses( array( 'where' => 'WHERE 1=1' ) );

		$this->assertStringContainsString( 'wp_comments.comment_post_ID NOT IN', $clauses['where'] );
		$this->assertStringContainsString( 'wp_posts.ID IN (42)', $clauses['where'] );

		$GLOBALS['arm_test_is_admin'] = true;
		$before = array( 'where' => 'WHERE 1=1' );
		$this->assertSame(
			$before,
			ContentAccessService::filter_comment_clauses( $before ),
			'management screens keep every comment'
		);
	}

	public function test_post_type_rule_filters_listings_by_type(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'post_type',
				'target_value' => 'post',
			)
		);

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestListingQuery()
		);

		$this->assertStringContainsString( "wp_posts.post_type NOT IN ('post')", $clauses['where'] );
	}

	public function test_taxonomy_rule_filters_listings_by_term(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'taxonomy',
				'target_value' => 'category:5',
			)
		);

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestListingQuery()
		);

		$where = $clauses['where'];
		$this->assertStringContainsString( 'wp_posts.ID NOT IN (SELECT tr.object_id FROM wp_term_relationships tr', $where );
		$this->assertStringContainsString( 'INNER JOIN wp_term_taxonomy tt', $where );
		$this->assertStringContainsString( "tt.taxonomy = 'category'", $where );
		$this->assertStringContainsString( 'tt.term_id = 5', $where );
	}

	public function test_taxonomy_rule_with_content_type_condition_filters_listings(): void {
		$taxonomy              = new \stdClass();
		$taxonomy->object_type = array( 'post' );
		$GLOBALS['arm_test_taxonomies']['category'] = $taxonomy;

		$this->rule(
			array(
				'id'              => 1,
				'target_type'     => 'taxonomy',
				'target_value'    => 'category:5',
				'conditions_json' => wp_json_encode(
					array(
						array(
							'type'  => 'content_type',
							'value' => array( 'post_types' => array( 'post' ) ),
						),
					)
				),
			)
		);

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestListingQuery()
		);
		$where = $clauses['where'];

		$this->assertStringContainsString(
			'wp_posts.ID NOT IN (SELECT tr.object_id FROM wp_term_relationships tr INNER JOIN wp_term_taxonomy tt',
			$where,
			'the synthetic taxonomy target must carry the attached post types for content_type conditions'
		);
		$this->assertStringContainsString( "tt.taxonomy = 'category'", $where );
		$this->assertStringContainsString( 'tt.term_id = 5', $where );
	}

	public function test_taxonomy_rule_content_type_condition_mismatch_does_not_filter(): void {
		$taxonomy              = new \stdClass();
		$taxonomy->object_type = array( 'post' );
		$GLOBALS['arm_test_taxonomies']['category'] = $taxonomy;

		$this->rule(
			array(
				'id'              => 1,
				'target_type'     => 'taxonomy',
				'target_value'    => 'category:5',
				'conditions_json' => wp_json_encode(
					array(
						array(
							'type'  => 'content_type',
							'value' => array( 'post_types' => array( 'page' ) ),
						),
					)
				),
			)
		);

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestListingQuery()
		);

		$this->assertSame(
			'WHERE 1=1',
			$clauses['where'],
			'a rule whose content_type condition does not match the taxonomy target stays inert'
		);
	}

	public function test_whole_media_rule_filters_listings_by_post_type(): void {
		$this->rule(
			array(
				'id'           => 1,
				'target_type'  => 'media',
				'target_value' => '',
			)
		);

		$this->assertSame( array(), ContentAccessService::denied_post_ids( 7 ) );

		$clauses = ContentAccessService::filter_listing_clauses(
			array( 'where' => 'WHERE 1=1' ),
			new ArmTestListingQuery()
		);

		$this->assertStringContainsString( "wp_posts.post_type NOT IN ('attachment')", $clauses['where'] );
	}

	public function test_target_for_request_populates_archive_post_types(): void {
		$method = new \ReflectionMethod( ContentAccessService::class, 'target_for_request' );
		$method->setAccessible( true );

		// Taxonomy archive: post types come from the taxonomy object.
		$GLOBALS['arm_test_query_flags']   = array( 'is_tax' => true );
		$term                              = new \stdClass();
		$term->term_id                     = 5;
		$term->taxonomy                    = 'category';
		$term->slug                        = 'news';
		$GLOBALS['arm_test_queried_object'] = $term;
		$taxonomy                          = new \stdClass();
		$taxonomy->object_type             = array( 'post', 'page' );
		$GLOBALS['arm_test_taxonomies']['category'] = $taxonomy;

		$target = $method->invoke( null );

		$this->assertSame( array( 'post', 'page' ), $target['post_types'] );
		$this->assertSame( 'category', $target['terms'][0]['taxonomy'] );
		$this->assertSame( 5, $target['terms'][0]['term_id'] );
		$this->assertTrue(
			\SynergyRoleManager\Access\ContentAccessEvaluator::target_matches(
				array(
					'target_type'  => 'post_type',
					'target_value' => 'page',
				),
				$target
			),
			'an archive covering the page post type matches a page rule'
		);

		// Fallback: without get_taxonomy() data, object taxonomies are scanned.
		$GLOBALS['arm_test_taxonomies']          = array();
		$GLOBALS['arm_test_object_taxonomies']   = array(
			'post' => array( 'category' ),
			'page' => array(),
		);
		$fallback_target = $method->invoke( null );
		$this->assertSame( array( 'post' ), $fallback_target['post_types'] );

		// Search and feed targets cover all searchable post types.
		foreach ( array( 'is_search' => 'search', 'is_feed' => 'feed' ) as $flag => $kind ) {
			$GLOBALS['arm_test_query_flags']    = array( $flag => true );
			$GLOBALS['arm_test_queried_object'] = null;
			$archive_target                     = $method->invoke( null );

			$this->assertSame( $kind, $archive_target['kind'] );
			$this->assertContains( 'post', $archive_target['post_types'] );
			$this->assertNotContains( 'attachment', $archive_target['post_types'] );
		}
	}
}
