<?php
/**
 * Phase 2.1 regression suite: numeric-string Boolean defect in the baseline
 * read contract (GET /attribution/baseline).
 *
 * The verified root cause: wpdb/mysqli returns every column as a PHP string,
 * wp_json_encode() emits them verbatim, and JavaScript truthiness treats the
 * string "0" as TRUE — which made every baseline row display "Manually
 * corrected" and made the override dialog pre-check "Mark as core".
 *
 * These tests seed the tracked baseline store in the EXACT shape the real
 * database produces (string "1"/"0" values, string-or-NULL overridden_by),
 * which the genuine wpdb text protocol yields — reproducing WordPress's
 * string-valued database results at the REST boundary without changing the
 * shared test double. Every assertion here is JSON-decoded from the exact
 * payload the REST layer serializes, so the types asserted are the types the
 * JavaScript UI receives.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\AttributionController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Activator.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/AttributionController.php';

class BaselineValueContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_wp_roles']       = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
	}

	/**
	 * Seeds a baseline row exactly as the mysqli text protocol (and therefore
	 * wpdb::get_results(..., ARRAY_A)) hands it to the repositories: every
	 * scalar is a string, and NULL columns remain PHP null.
	 *
	 * @return int The modeled row id.
	 */
	private function seed_string_row( string $item_type, string $item_key, string $is_core, string $is_manual, ?string $overridden_by ): int {
		$GLOBALS['arm_test_baseline_db'][] = array(
			'id'                     => (string) ( 500 + count( $GLOBALS['arm_test_baseline_db'] ) ),
			'item_type'              => $item_type,
			'item_key'               => $item_key,
			'role_key'               => 'capability' === $item_type ? 'administrator' : null,
			'is_core'                => $is_core,
			'is_manually_overridden' => $is_manual,
			'overridden_source'      => '1' === $is_manual ? '' : null,
			'overridden_by'          => $overridden_by,
			'overridden_at'          => null,
			'captured_at'            => '2026-10-18 10:00:00',
		);
		return (int) end( $GLOBALS['arm_test_baseline_db'] )['id'];
	}

	/**
	 * Runs the real list endpoint (list_baseline()) and JSON-decodes the
	 * serialized payload, reproducing exactly what the browser receives.
	 */
	private function decoded_baseline(): array {
		$response = AttributionController::list_baseline( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$encoded = wp_json_encode( $response->get_data() );
		$this->assertIsString( $encoded );

		$decoded = json_decode( $encoded, true );
		$this->assertIsArray( $decoded );

		return $decoded;
	}

	/**
	 * Case 1: string DB values "0" are serialized as JSON numbers 0 — the
	 * UI consumer contract. Under the old code every decoded value here was
	 * the string "0", i.e. truthy in JavaScript.
	 *
	 * @covers \AdvancedRoleManager\Rest\AttributionController::list_baseline
	 */
	public function test_discovered_zero_flags_serialize_as_json_numbers_not_numeric_strings(): void {
		$this->seed_string_row( 'capability', 'edit_posts', '0', '0', null );
		$this->seed_string_row( 'role', 'editor', '0', '0', null );

		$decoded = $this->decoded_baseline();
		$this->assertCount( 2, $decoded );

		foreach ( $decoded as $row ) {
			// The exact defect regression: int 0, never the truthy string "0".
			$this->assertSame( 0, $row['is_manually_overridden'], 'A discovered, never-edited row must NOT read as manually overridden.' );
			$this->assertNotSame( '0', $row['is_manually_overridden'], 'The truthy string "0" is the exact old defect and must never appear.' );
			$this->assertSame( 0, $row['is_core'], 'A non-core row must read as 0.' );
			$this->assertNotSame( '0', $row['is_core'] );
			$this->assertNull( $row['overridden_by'], 'A never-overridden row carries no overrider.' );
			$this->assertIsInt( $row['id'], 'Row identity must arrive as a JSON number.' );
			// Non-flag columns keep their established verbatim meaning.
			$this->assertIsString( $row['item_key'] );
		}
	}

	/**
	 * Case 2: string DB values "1" serialize as JSON numbers 1, so the UI's
	 * explicit `=== 1` gates light exactly where a persisted flag exists.
	 */
	public function test_true_flags_serialize_as_json_numbers(): void {
		$this->seed_string_row( 'capability', 'manage_options', '1', '0', null );
		$this->seed_string_row(
			'capability',
			'edit_others_posts',
			'1',
			'1',
			'1' // overridden_by as the string wpdb yields for a BIGINT column.
		);

		$decoded = $this->decoded_baseline();
		$this->assertCount( 2, $decoded );

		foreach ( $decoded as $row ) {
			$this->assertSame( 1, $row['is_core'], 'A core-flagged row must read as 1.' );
			$this->assertNotSame( '1', $row['is_core'] );
		}

		$overridden = null;
		foreach ( $decoded as $row ) {
			if ( 'edit_others_posts' === $row['item_key'] ) {
				$overridden = $row;
			}
		}
		$this->assertNotNull( $overridden );
		$this->assertSame( 1, $overridden['is_manually_overridden'], 'A manually overridden row reads as overridden.' );
		$this->assertSame( 1, $overridden['overridden_by'], 'overridden_by arrives as the JSON number of the stored BIGINT identity.' );
	}

	/**
	 * Case 5: the historical record shape — a row manually corrected through
	 * the legacy path (overridden_source empty string) must remain classified
	 * as manually overridden, and its empty-source marker is preserved
	 * verbatim (no historical rewrite, per project policy).
	 */
	public function test_legacy_overridden_row_with_empty_source_stays_manually_overridden(): void {
		$this->seed_string_row( 'capability', 'unknown_cap_legacy', '1', '1', '1' );
		// Shape the seeded row into the exact legacy shape found in production:
		// overridden_source is an EMPTY STRING, overridden_at is a timestamp.
		$last_index                = count( $GLOBALS['arm_test_baseline_db'] ) - 1;
		$GLOBALS['arm_test_baseline_db'][ $last_index ]['overridden_source'] = '';
		$GLOBALS['arm_test_baseline_db'][ $last_index ]['overridden_at']     = '2026-10-17 23:03:56';

		$rows = $this->decoded_baseline();
		$this->assertCount( 1, $rows );

		$this->assertSame( 1, $rows[0]['is_manually_overridden'], 'The legacy manually-corrected row stays classified as manually overridden.' );
		$this->assertSame( '', $rows[0]['overridden_source'], 'The empty legacy source marker is preserved verbatim.' );
		$this->assertSame( '2026-10-17 23:03:56', $rows[0]['overridden_at'] );
	}

	/**
	 * Empty table still returns the established empty-array contract (and
	 * not a null/emulation error), unchanged by the type normalization.
	 */
	public function test_empty_table_contract_unchanged(): void {
		$this->assertSame( array(), CoreBaselineReferenceTestUtil::read_via_repository() );
	}
}

/**
 * Thin indirect accessor so the empty-table case exercises the reader the
 * production REST layer uses, without leaking the class import everywhere.
 */
class CoreBaselineReferenceTestUtil {
	public static function read_via_repository(): ?array {
		return \AdvancedRoleManager\Tracking\CoreBaselineReference::get_all_baseline_entries();
	}
}
