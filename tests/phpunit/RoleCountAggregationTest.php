<?php
/**
 * AUD-17 (Phase 3): the user-count aggregation contract.
 *
 * The original finding was "one WP_User_Query per role when listing roles".
 * The corrected controller asks count_users() ONCE per listing and builds no
 * per-role query at all. That behaviour was implemented but never exercised:
 * the suite had no count_users() double, so every existing role-listing test
 * silently ran the documented (and practically unreachable) per-role
 * fallback.
 *
 * These tests pin the aggregation branch itself, including the N+1 guard:
 * WP_User_Query::$instances must stay at ZERO while the aggregation is
 * available, and the fallback must be used — with the same numbers and the
 * same response shape — only when count_users() is unreadable.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Rest\RolesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RolesController.php';

class RoleCountAggregationTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['arm_test_wp_roles']         = array();
		$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
	}

	/**
	 * @param array<string,int> $counts role_key => user count
	 */
	private function seed_roles( array $counts ): void {
		foreach ( array_keys( $counts ) as $role_key ) {
			test_set_wp_role( (string) $role_key, array( 'read' => true ) );
		}
		$GLOBALS['arm_test_role_user_counts'] = $counts;
	}

	/** @return array<string,int> role_key => user_count from the REST payload */
	private function counts_from_response( $response ): array {
		$out = array();
		foreach ( $response->get_data() as $row ) {
			$out[ $row['role_key'] ] = $row['user_count'];
		}
		return $out;
	}

	/**
	 * The aggregation is the real path (count_users() exists on every
	 * supported WordPress) and it is used exactly once per listing, with no
	 * per-role user query at all.
	 */
	public function test_one_aggregation_answers_every_role_with_no_user_query(): void {
		$this->assertTrue( function_exists( 'count_users' ), 'Precondition: the double models WordPress, which always ships count_users().' );

		$this->seed_roles(
			array(
				'editor'       => 4,
				'subscriber'   => 9,
				'shop_manager' => 2,
			)
		);

		$response = RolesController::list_roles( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame(
			array(
				'editor'       => 4,
				'subscriber'   => 9,
				'shop_manager' => 2,
			),
			$this->counts_from_response( $response ),
			'Every role reports the aggregation’s own number.'
		);
		$this->assertSame( 1, $GLOBALS['arm_test_count_users_calls'], 'Exactly ONE aggregation per listing.' );
		$this->assertSame( 0, \WP_User_Query::$instances, 'AUD-17: no WP_User_Query may be built while the aggregation is available.' );
	}

	/** An empty registry answers an empty list from the same single call. */
	public function test_empty_registry_uses_one_aggregation_and_builds_no_query(): void {
		$response = RolesController::list_roles( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( array(), $response->get_data() );
		$this->assertSame( 1, $GLOBALS['arm_test_count_users_calls'] );
		$this->assertSame( 0, \WP_User_Query::$instances );
	}

	/**
	 * A role the aggregation does not mention (for example a role created
	 * between the two reads) reports 0 and still costs no extra query.
	 */
	public function test_role_absent_from_the_aggregation_reports_zero(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		test_set_wp_role( 'brand_new', array( 'read' => true ) );
		$GLOBALS['arm_test_count_users_roles'] = array( 'editor' => 3 );

		$response = RolesController::list_roles( new \WP_REST_Request() );

		$this->assertSame(
			array(
				'editor'    => 3,
				'brand_new' => 0,
			),
			$this->counts_from_response( $response )
		);
		$this->assertSame( 1, $GLOBALS['arm_test_count_users_calls'] );
		$this->assertSame( 0, \WP_User_Query::$instances );
	}

	/**
	 * Storage failure path: count_users() returning null falls back to the
	 * documented per-role counting queries. The response shape and the
	 * numbers are identical — only the query strategy changes — and the
	 * fallback is visibly ONE query per role (never more).
	 */
	public function test_unreadable_aggregation_falls_back_to_one_query_per_role(): void {
		$this->seed_roles(
			array(
				'editor'     => 4,
				'subscriber' => 9,
			)
		);
		$GLOBALS['arm_test_count_users_failure'] = true;

		$response = RolesController::list_roles( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response, 'A failed aggregation is not an error response.' );
		$this->assertSame(
			array(
				'editor'     => 4,
				'subscriber' => 9,
			),
			$this->counts_from_response( $response )
		);
		$this->assertSame( 1, $GLOBALS['arm_test_count_users_calls'], 'The aggregation was attempted once, not per role.' );
		$this->assertSame( 2, \WP_User_Query::$instances, 'The fallback is one query per role — never an N+1 inside the fallback.' );
	}

	/**
	 * Pagination must not change how counts are obtained: a page is a slice
	 * of the same single-aggregation result, and the unbounded default is
	 * byte-identical for existing clients.
	 */
	public function test_pagination_slices_without_extra_aggregation_or_queries(): void {
		$this->seed_roles(
			array(
				'aaa' => 1,
				'bbb' => 2,
				'ccc' => 3,
			)
		);

		$all = RolesController::list_roles( new \WP_REST_Request() )->get_data();
		$this->assertCount( 3, $all );

		$page = RolesController::list_roles( new \WP_REST_Request( array( 'per_page' => 2, 'page' => 2 ) ) )->get_data();

		$this->assertCount( 1, $page );
		$this->assertSame( 'ccc', $page[0]['role_key'] );
		$this->assertSame( 3, $page[0]['user_count'], 'The page carries the aggregation’s count, not a re-count.' );
		$this->assertSame( 2, $GLOBALS['arm_test_count_users_calls'], 'One aggregation for each of the two listings — none per role.' );
		$this->assertSame( 0, \WP_User_Query::$instances );
	}
}
