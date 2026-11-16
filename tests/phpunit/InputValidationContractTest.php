<?php
/**
 * AUD-02 / AUD-03 / AUD-04 — strict input validation and honest persistence.
 *
 * PHP truthiness is not an input contract:
 *   - "false" must never grant a capability (AUD-02);
 *   - is_core "false" must never record a manual baseline entry as CORE, and
 *     an empty/invalid provenance label must never be stored (AUD-03);
 *   - "abc" must never become the retention value 0, and an update that did
 *     not persist must never be reported as saved (AUD-04).
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Rest\SettingsController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/AttributionController.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/SettingsController.php';

class InputValidationContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
	}

	private function request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request( $params );
	}

	// ----- AUD-02: the boolean contract ------------------------------------

	public function test_boolean_accepts_only_the_documented_representations(): void {
		$this->assertTrue( InputValidator::boolean( true ) );
		$this->assertFalse( InputValidator::boolean( false ) );
		$this->assertTrue( InputValidator::boolean( 1 ) );
		$this->assertFalse( InputValidator::boolean( 0 ) );
		$this->assertTrue( InputValidator::boolean( '1' ) );
		$this->assertFalse( InputValidator::boolean( '0' ) );
		$this->assertTrue( InputValidator::boolean( 'true' ) );
		$this->assertFalse( InputValidator::boolean( 'false' ), '"false" is FALSE, not truthy.' );
		$this->assertTrue( InputValidator::boolean( ' TRUE ' ) );
		$this->assertFalse( InputValidator::boolean( 'False' ) );
	}

	public function test_boolean_rejects_everything_else(): void {
		foreach ( array( '', ' ', 'yes', 'no', 'on', 'off', 'null', '2', '-1', 2, -1, 1.0, 0.0, null, array(), array( true ) ) as $invalid ) {
			$this->assertNull(
				InputValidator::boolean( $invalid ),
				'Invalid boolean representation must be rejected: ' . wp_json_encode( $invalid )
			);
		}
	}

	public function test_bounded_int_rejects_coercion(): void {
		$this->assertSame( 30, InputValidator::bounded_int( '30', 0, 3650 ) );
		$this->assertSame( 0, InputValidator::bounded_int( '0', 0, 3650 ) );
		$this->assertSame( 3650, InputValidator::bounded_int( 3650, 0, 3650 ) );
		$this->assertNull( InputValidator::bounded_int( 'abc', 0, 3650 ), 'Arbitrary text is not 0.' );
		$this->assertNull( InputValidator::bounded_int( '', 0, 3650 ) );
		$this->assertNull( InputValidator::bounded_int( '12abc', 0, 3650 ) );
		$this->assertNull( InputValidator::bounded_int( 3651, 0, 3650 ) );
		$this->assertNull( InputValidator::bounded_int( -1, 0, 3650 ) );
		$this->assertNull( InputValidator::bounded_int( 1.5, 0, 3650 ) );
		$this->assertNull( InputValidator::bounded_int( true, 0, 3650 ) );
	}

	// ----- AUD-03: manual baseline assertions ------------------------------

	public function test_baseline_is_core_string_false_is_not_core(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		$response = AttributionController::add_baseline_entry(
			$this->request(
				array(
					'item_type'    => 'role',
					'item_key'     => 'editor',
					'is_core'      => 'false',
					'source_label' => 'plugin:acme',
				)
			)
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );

		$rows = array_values( (array) $GLOBALS['arm_test_baseline_db'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 0, (int) $rows[0]['is_core'], '"false" must be stored as a non-core assertion.' );
		$this->assertSame( 'plugin:acme', $rows[0]['overridden_source'] );
	}

	public function test_baseline_rejects_invalid_boolean(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		$response = AttributionController::add_baseline_entry(
			$this->request(
				array(
					'item_type'    => 'role',
					'item_key'     => 'editor',
					'is_core'      => 'yes',
					'source_label' => 'plugin:acme',
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_boolean', $response->get_error_code() );
		$this->assertCount( 0, (array) $GLOBALS['arm_test_baseline_db'] );
	}

	public function test_baseline_rejects_empty_and_unrecognized_labels(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		$empty = AttributionController::add_baseline_entry(
			$this->request(
				array(
					'item_type'    => 'role',
					'item_key'     => 'editor',
					'is_core'      => false,
					'source_label' => '   ',
				)
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $empty );
		$this->assertSame( 400, $empty->get_error_status() );
		$this->assertSame( 'arm_invalid_label', $empty->get_error_code() );

		$bogus = AttributionController::add_baseline_entry(
			$this->request(
				array(
					'item_type'    => 'role',
					'item_key'     => 'editor',
					'is_core'      => false,
					'source_label' => 'totally-made-up',
				)
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $bogus );
		$this->assertSame( 400, $bogus->get_error_status() );

		$this->assertCount( 0, (array) $GLOBALS['arm_test_baseline_db'], 'No invalid label ever reaches storage.' );
	}

	public function test_baseline_core_assertion_without_label_defaults_to_core(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		$response = AttributionController::add_baseline_entry(
			$this->request(
				array(
					'item_type'    => 'role',
					'item_key'     => 'editor',
					'is_core'      => true,
					'source_label' => '',
				)
			)
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );

		$rows = array_values( (array) $GLOBALS['arm_test_baseline_db'] );
		$this->assertSame( 1, (int) $rows[0]['is_core'] );
		$this->assertSame( 'core', $rows[0]['overridden_source'], 'An empty label never reaches storage.' );
	}

	// ----- AUD-04: settings -------------------------------------------------

	public function test_settings_string_false_disables_tracking(): void {
		$response = SettingsController::update_settings( $this->request( array( 'enable_backtrace_tracking' => 'false' ) ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['changed'] );
		$this->assertFalse( $GLOBALS['arm_test_options']['arm_settings']['enable_backtrace_tracking'], '"false" must be persisted as false.' );
	}

	public function test_settings_reject_arbitrary_strings_and_out_of_range_values(): void {
		$bogus = SettingsController::update_settings( $this->request( array( 'backtrace_log_retention_days' => 'abc' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $bogus );
		$this->assertSame( 400, $bogus->get_error_status() );
		$this->assertSame( 'arm_invalid_settings', $bogus->get_error_code() );

		$negative = SettingsController::update_settings( $this->request( array( 'snapshot_retention_days' => -5 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $negative );
		$this->assertSame( 400, $negative->get_error_status() );

		$huge = SettingsController::update_settings( $this->request( array( 'snapshot_retention_days' => 999999 ) ) );
		$this->assertInstanceOf( \WP_Error::class, $huge );
		$this->assertSame( 400, $huge->get_error_status() );

		$this->assertArrayNotHasKey( 'arm_settings', $GLOBALS['arm_test_options'], 'Rejected values are never persisted.' );
	}

	public function test_settings_noop_is_reported_as_unchanged_without_writing(): void {
		$GLOBALS['arm_test_options']['arm_settings'] = array(
			'backtrace_log_retention_days' => 30,
			'snapshot_retention_days'      => 90,
			'enable_backtrace_tracking'    => true,
		);

		$response = SettingsController::update_settings( $this->request( array( 'backtrace_log_retention_days' => '30' ) ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['changed'] );
	}

	public function test_settings_storage_failure_is_reported_and_state_is_unchanged(): void {
		$GLOBALS['arm_test_options']['arm_settings'] = array(
			'backtrace_log_retention_days' => 30,
			'snapshot_retention_days'      => 90,
			'enable_backtrace_tracking'    => true,
		);

		$GLOBALS['arm_test_update_option_fail_next'] = true;

		$response = SettingsController::update_settings( $this->request( array( 'snapshot_retention_days' => 120 ) ) );

		$this->assertInstanceOf( \WP_Error::class, $response, 'A write that did not land must not be reported as saved.' );
		$this->assertSame( 500, $response->get_error_status() );
		$this->assertSame( 'arm_settings_storage_failed', $response->get_error_code() );
		$this->assertSame( 90, (int) $GLOBALS['arm_test_options']['arm_settings']['snapshot_retention_days'], 'Stored state is untouched.' );
	}

	public function test_settings_success_persists_the_validated_value(): void {
		$response = SettingsController::update_settings(
			$this->request(
				array(
					'backtrace_log_retention_days' => '7',
					'snapshot_retention_days'      => '14',
					'enable_backtrace_tracking'    => 'true',
				)
			)
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['changed'] );

		$stored = $GLOBALS['arm_test_options']['arm_settings'];
		$this->assertSame( 7, (int) $stored['backtrace_log_retention_days'] );
		$this->assertSame( 14, (int) $stored['snapshot_retention_days'] );
		$this->assertTrue( $stored['enable_backtrace_tracking'] );
	}

	public function test_get_settings_merges_defaults_over_stored_values(): void {
		$GLOBALS['arm_test_options']['arm_settings'] = array( 'snapshot_retention_days' => 45 );

		$response = SettingsController::get_settings( $this->request( array() ) );
		$data     = $response->get_data();

		$this->assertSame( 45, (int) $data['snapshot_retention_days'] );
		$this->assertSame( 30, (int) $data['backtrace_log_retention_days'] );
		$this->assertTrue( $data['enable_backtrace_tracking'] );
	}
}
