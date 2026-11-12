<?php
/**
 * Regression tests for the RulesController REST contract (final-audit
 * B-1/B-3/B-7): not-found handling across GET/PUT/DELETE, database write
 * failures that must never look like success, and PUT full-replacement
 * semantics for omitted optional fields.
 *
 * The controller is exercised through its public contract:
 *   - WP_REST_Response with a 200/201/404 status, or WP_Error carrying the
 *     HTTP status the real REST server would derive (404/400).
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\RulesController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RulesController.php';

class RulesControllerContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_rules_db']      = array();
		$GLOBALS['arm_test_rules_deleted'] = array();
		$GLOBALS['arm_test_rows_returned'] = null;
	}

	/**
	 * Seeds one rule row that RuleRepository::get() can find (same shape
	 * the H-1 tests use).
	 */
	private function seed_rule_7(): void {
		$GLOBALS['arm_test_rules_db'][7] = array(
			'id'              => '7',
			'rule_name'       => 'Office-only editors',
			'role_key'        => 'editor',
			'capability_key'  => 'edit_posts',
			'conditions_json' => wp_json_encode( [ [ 'type' => 'ip', 'value' => [ 'mode' => 'whitelist', 'ips' => [ '203.0.113.0/24' ] ] ] ] ),
			'match_logic'     => 'AND',
			'rule_action'     => 'allow',
			'is_active'       => '1',
			'priority'        => '10',
		);
	}

	private function put_request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request(
			array_merge(
				array(
					'id'             => 7,
					'rule_name'      => 'Renamed rule',
					'capability_key' => 'edit_posts',
					'conditions'     => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '10.0.0.1' ] ] ] ],
					'is_active'      => true,
				),
				$params
			)
		);
	}

	// -------------------------------------------------------------------
	// GET contract
	// -------------------------------------------------------------------

	public function testGetExistingRuleReturns200WithoutRawJson(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::get_rule( new \WP_REST_Request( [ 'id' => 7 ] ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'edit_posts', $data['capability_key'] );
		$this->assertSame( 1, $data['is_active'], 'is_active must be normalized to int for the UI' );
		$this->assertIsArray( $data['conditions'] );
		$this->assertArrayNotHasKey( 'conditions_json', $data );
	}

	public function testGetMissingRuleReturns404(): void {
		$GLOBALS['arm_test_rows_returned'] = null;

		$response = RulesController::get_rule( new \WP_REST_Request( [ 'id' => 999 ] ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 404, $response->get_error_status() );
		$this->assertSame( 'arm_rule_not_found', $response->get_error_code() );
	}

	// -------------------------------------------------------------------
	// PUT contract (not-found + full replacement + validation)
	// -------------------------------------------------------------------

	public function testPutMissingRuleReturns404Not400(): void {
		// No rule seeded: update() must report not_found, and the controller
		// must answer 404 like GET/DELETE instead of 400 invalid-payload.
		$response = RulesController::update_rule( $this->put_request( array() ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 404, $response->get_error_status() );
		$this->assertSame( 'arm_rule_not_found', $response->get_error_code() );
	}

	public function testPutFullPayloadUpdatesRuleAndReturnsId(): void {
		$this->seed_rule_7();
		test_set_role( 'author' ); // repository validates role existence
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::update_rule(
			$this->put_request( array( 'description' => 'Only office staff', 'role_key' => 'author' ) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 7, $response->get_data()['id'] );

		$updates = $GLOBALS['arm_test_updates'];
		$this->assertCount( 1, $updates, 'Exactly one UPDATE statement is expected' );
		$data = $updates[0]['data'];
		$this->assertSame( 'Renamed rule', $data['rule_name'] );
		$this->assertSame( 'author', $data['role_key'], 'an explicit role_key must be stored as submitted' );
		$this->assertSame( 'Only office staff', $data['description'] );
		$this->assertSame( 1, $data['is_active'] );
	}

	public function testPutOmittedOptionalFieldsBehaveAsFullReplacement(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		// The payload omits description and role_key entirely. PUT is
		// documented FULL REPLACEMENT (the React editor always sends every
		// field), so the stored values are reset rather than back-merged.
		$response = RulesController::update_rule( $this->put_request( array() ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$data = $GLOBALS['arm_test_updates'][0]['data'];
		$this->assertNull( $data['role_key'], 'omitted role clears the scope (full replacement)' );
		$this->assertSame( '', $data['description'], 'omitted description clears it (full replacement)' );
	}

	// ---------- WP-6B (DATA-013): priority handling in partial updates ----

	public function testPutWithoutPriorityPreservesTheStoredPriority(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rules_db'][7]['priority'] = '7'; // stored value ≠ default 10
		$GLOBALS['arm_test_rows_returned']           = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::update_rule( $this->put_request( array() ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$data = $GLOBALS['arm_test_updates'][0]['data'];
		$this->assertSame(
			7,
			(int) $data['priority'],
			'DATA-013: an update whose payload omits priority must NOT reset the stored priority to the 10 default.'
		);
	}

	public function testPutWithExplicitPriorityStillWins(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::update_rule( $this->put_request( array( 'priority' => 3 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 3, $GLOBALS['arm_test_updates'][0]['data']['priority'], 'A submitted priority always wins.' );
	}

	public function testCreateWithoutPriorityDefaultsTo10(): void {
		test_set_role( 'author' );

		$request = new \WP_REST_Request(
			array(
				'rule_name'      => 'Fresh rule',
				'role_key'       => 'author',
				'capability_key' => 'edit_posts',
				'conditions'     => array( array( 'type' => 'ip', 'value' => array( 'mode' => 'blacklist', 'ips' => array( '10.0.0.1' ) ) ) ),
				'is_active'      => true,
				// no priority key at all
			)
		);

		$response = RulesController::create_rule( $request );
		$this->assertSame( 201, $response->get_status() );

		$insert = $GLOBALS['arm_test_inserts'][ count( $GLOBALS['arm_test_inserts'] ) - 1 ];
		$this->assertSame( 10, $insert['data']['priority'], 'Creation keeps the documented 10 default.' );
	}

	public function testPutInvalidCapabilityReturns400(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];

		$response = RulesController::update_rule( $this->put_request( array( 'capability_key' => 'has space!' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_rule_invalid', $response->get_error_code() );
	}

	public function testPutUnchangedRecordStillReturns200(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];
		$GLOBALS['arm_test_wpdb_update_result'] = 0; // zero rows changed

		// The record exists, so 0 affected rows = identical values = success.
		$this->assertSame( 200, RulesController::update_rule( $this->put_request( array() ) )->get_status() );
	}

	public function testPutDatabaseFailureReturns500Never400(): void {
		$this->seed_rule_7();
		$GLOBALS['arm_test_rows_returned'] = $GLOBALS['arm_test_rules_db'][7];
		$GLOBALS['arm_test_wpdb_update_result'] = false; // database error

		$response = RulesController::update_rule( $this->put_request( array() ) );

		// The request payload is VALID; the failure is server-side (a
		// database write error), so it must not surface as a 4xx "client
		// error". 500 documents the server-side persistence failure while
		// validation stays 400 and a missing rule stays 404.
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 500, $response->get_error_status() );
		$this->assertSame( 'arm_rule_persistence_error', $response->get_error_code() );
	}

	// -------------------------------------------------------------------
	// POST contract (database failure must not fake a 201 with an ID)
	// -------------------------------------------------------------------

	public function testCreateOnDatabaseFailureReturns500WithoutId(): void {
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$response = RulesController::create_rule(
			new \WP_REST_Request(
				array(
					'rule_name'      => 'Should not exist',
					'capability_key' => 'edit_posts',
					'conditions'     => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '10.0.0.1' ] ] ] ],
					'is_active'      => true,
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 500, $response->get_error_status(), 'A valid create whose INSERT failed is a server-side failure, not a 4xx' );
		$this->assertSame( 'arm_rule_persistence_error', $response->get_error_code() );
		$this->assertSame( 0, count( $this->inserted_rule_rows() ), 'No rule row may be reported as created' );
	}

	public function testCreateSuccessReturns201WithPositiveId(): void {
		$response = RulesController::create_rule(
			new \WP_REST_Request(
				array(
					'rule_name'      => 'Created rule',
					'capability_key' => 'edit_posts',
					'conditions'     => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '10.0.0.1' ] ] ] ],
					'is_active'      => true,
				)
			)
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertGreaterThan( 0, $response->get_data()['id'] );
	}

	public function testCreateWithInvalidPayloadReturns400(): void {
		$response = RulesController::create_rule(
			new \WP_REST_Request(
				array(
					'rule_name'      => 'Broken',
					'capability_key' => 'has space!',
					'conditions'     => [ [ 'type' => 'ip', 'value' => [ 'mode' => 'blacklist', 'ips' => [ '10.0.0.1' ] ] ] ],
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
	}

	private function inserted_rule_rows(): array {
		return array_values(
			array_filter(
				$GLOBALS['arm_test_inserts'] ?? array(),
				static function ( $row ) {
					return is_string( $row['table'] ?? null ) && false !== strpos( $row['table'], 'arm_rules' );
				}
			)
		);
	}
}
