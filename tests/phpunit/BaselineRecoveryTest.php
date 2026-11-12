<?php
/**
 * Regression tests for the live combined failure fixed in v1.1.5:
 *
 * A stale arm_baseline_captured flag (set by the pre-1.1.3 unverified
 * activation era) survived while arm_core_baseline stayed EMPTY. Because
 * the flag blocks every later capture, schema recovery repaired only the
 * schema, and reconciliation seeded every role 'unknown' / 'low' from the
 * empty Layer-3 baseline (and skipped those rows forever afterwards),
 * the Role Origins page degraded to exactly the reported state: "the core
 * baseline does not exist", every role attributed to an unknown source at
 * low confidence.
 *
 * Coverage here: baseline self-heal on verified recovery (stale flag +
 * empty table; never overwriting an existing baseline; verified-flag
 * semantics; idempotence), evidence-based re-evaluation of sticky
 * unknown/layer3 rows once a baseline exists, protection of manual
 * overrides and higher-evidence layers, and REST serialization of the
 * upgraded values.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\Activator;
use AdvancedRoleManager\Core\Database;
use AdvancedRoleManager\Rest\AttributionController;
use AdvancedRoleManager\Tracking\AttributionResolver;
use AdvancedRoleManager\Tracking\CoreBaselineReference;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Activator.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/AttributionController.php';

class BaselineRecoveryTest extends TestCase {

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
	 * The exact live state: stale flag, empty baseline, drifted version.
	 * Recovery (version mismatch or missing tables) self-heals the baseline
	 * once, refreshes the flag with a REAL timestamp, and the second pass is
	 * a no-op (idempotence).
	 */
	public function test_stale_flag_with_empty_baseline_is_self_healed_by_recovery(): void {
		test_set_wp_role( 'editor', array( 'read' => true, 'upload_files' => true ) );

		// Stale flag from the pre-1.1.3 era: capture "happened", never landed.
		update_option( Activator::BASELINE_CAPTURED_OPTION, '2024-01-01 00:00:00' );
		update_option( Database::DB_VERSION_OPTION, '1.2.0' ); // Codebase-inert drift value.

		Database::reset_request_state();
		$this->assertTrue( Database::ensure_schema(), 'Recovery passes on the drifted-version trigger.' );

		// The baseline now has exactly the canonical capture output: the
		// role row plus one capability row per granted capability.
		$this->assertCount( 3, $GLOBALS['arm_test_baseline_db'] );
		$role_rows = array_values(
			array_filter( $GLOBALS['arm_test_baseline_db'], static function ( $row ) {
				return 'role' === $row['item_type'] && 'editor' === $row['item_key'];
			} )
		);
		$this->assertCount( 1, $role_rows, 'The baseline role row exists (the manual editing page can resolve it).' );

		// The success flag reflects VERIFIED data: a fresh timestamp, not
		// the stale one.
		$this->assertNotSame( '2024-01-01 00:00:00', get_option( Activator::BASELINE_CAPTURED_OPTION ) );

		// Idempotence: the second pass runs on a healthy fast path and
		// re-captures nothing.
		Database::reset_request_state();
		$rows_before = count( $GLOBALS['arm_test_baseline_db'] );
		$this->assertTrue( Database::ensure_schema() );
		$this->assertCount( $rows_before, $GLOBALS['arm_test_baseline_db'], 'Repeated recovery must not re-capture the baseline.' );
	}

	/**
	 * A real (even partial) baseline is NEVER overwritten or extended by
	 * the self-heal — reconstruction applies only to a completely empty
	 * table. No matter the flag or version drift.
	 */
	public function test_existing_baseline_is_never_overwritten_by_self_heal(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		// Partial/real baseline state: one manually established row.
		$GLOBALS['arm_test_baseline_db'] = array(
			array(
				'id'        => 1,
				'item_type' => 'role',
				'item_key'  => 'custom_role',
				'role_key'  => null,
				'is_core'   => 1,
			),
		);
		update_option( Activator::BASELINE_CAPTURED_OPTION, '2024-01-01 00:00:00' );
		update_option( Database::DB_VERSION_OPTION, '1.2.0' );

		Database::reset_request_state();
		$this->assertTrue( Database::ensure_schema() );

		$this->assertCount( 1, $GLOBALS['arm_test_baseline_db'], 'The existing baseline survived untouched.' );
		$this->assertSame( 'custom_role', $GLOBALS['arm_test_baseline_db'][0]['item_key'] );
	}

	/**
	 * Sticky rows are the reported live symptom: earlier passes seeded
	 * 'unknown'/'low' from an empty baseline and reconcile skipped them
	 * forever. Once a baseline exists, reconciliation must re-evaluate
	 * those rows through the ordinary, evidence-based upsert path
	 * (confidence upgrades, never downgrades) — while a role genuinely not
	 * in the baseline stays honestly unknown/low.
	 */
	public function test_reconcile_re_evaluates_sticky_unknown_rows_from_later_baseline(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		test_set_wp_role( 'subscriber', array( 'read' => true ) );

		// Rows as an earlier empty-baseline reconcile pass would have left them.
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                => 41,
				'item_type'         => 'role',
				'item_key'          => 'editor',
				'role_key'          => null,
				'item_hash'         => Database::item_hash( 'role', 'editor', null ),
				'source_type'       => 'unknown',
				'source_name'       => null,
				'confidence'        => 'low',
				'resolved_by_layer' => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			array(
				'id'                => 42,
				'item_type'         => 'role',
				'item_key'          => 'subscriber',
				'role_key'          => null,
				'item_hash'         => Database::item_hash( 'role', 'subscriber', null ),
				'source_type'       => 'unknown',
				'source_name'       => null,
				'confidence'        => 'low',
				'resolved_by_layer' => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		// The baseline MATERIALIZED afterwards (the self-heal's output).
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
		);

		$rows_before = count( $GLOBALS['arm_test_attribution_db'] );
		AttributionResolver::reconcile_all();

		// The re-evaluation must not delete or duplicate role rows. Reconciliation
		// may legitimately FILL missing rows (the two capability rows are absent
		// from the pre-seeded store), so the final set is the two role rows plus
		// the two honestly-seeded capability rows.
		$this->assertCount( $rows_before + 2, $GLOBALS['arm_test_attribution_db'] );
		$cap_rows = array_values(
			array_filter( $GLOBALS['arm_test_attribution_db'], static function ( $row ) {
				return 'capability' === $row['item_type'];
			} )
		);
		$this->assertCount( 2, $cap_rows );
		foreach ( $cap_rows as $cap_row ) {
			$this->assertSame( 'unknown', $cap_row['source_type'], 'Capability rows absent from the baseline are honestly unknown, never invented.' );
			$this->assertSame( 'low', $cap_row['confidence'] );
		}

		$by_key = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$by_key[ $row['item_key'] ] = $row;
		}

		// Sticky row with baseline evidence: upgraded, never fabricated.
		$this->assertSame( 'core', $by_key['editor']['source_type'], 'Baseline evidence justifies the core upgrade.' );
		$this->assertSame( 'medium', $by_key['editor']['confidence'], 'The plugin rule: baseline membership is medium confidence.' );
		$this->assertSame( 'layer3_baseline', $by_key['editor']['resolved_by_layer'] );

		// A role genuinely absent from the baseline stays honestly unknown.
		$this->assertSame( 'unknown', $by_key['subscriber']['source_type'] );
		$this->assertSame( 'low', $by_key['subscriber']['confidence'] );

		// REST serialization carries the evaluated values verbatim
		// (nothing is silently remapped to unknown/low on the way out).
		$response = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );
		$api_rows = array();
		foreach ( (array) $response->get_data() as $row ) {
			$api_rows[ $row['item_key'] ] = $row;
		}
		$this->assertSame( 'core', $api_rows['editor']['source_type'] );
		$this->assertSame( 'medium', $api_rows['editor']['confidence'] );
		$this->assertSame( 'unknown', $api_rows['subscriber']['source_type'] );
		$this->assertSame( 'low', $api_rows['subscriber']['confidence'] );
	}

	/**
	 * Manual admin decisions and rows resolved by higher-evidence layers
	 * are never re-evaluated by the Layer-3 fallback — and an empty
	 * baseline must never fabricate core for everything (a role genuinely
	 * unknown stays unknown; confidence is not inflated).
	 */
	public function test_re_evaluation_respects_overrides_and_other_layers(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		test_set_wp_role( 'subscriber', array( 'read' => true ) );

		$GLOBALS['arm_test_attribution_db'] = array(
			// Manual override with unknown source: protected forever.
			array(
				'id'                => 51,
				'item_type'         => 'role',
				'item_key'          => 'editor',
				'role_key'          => null,
				'item_hash'         => Database::item_hash( 'role', 'editor', null ),
				'source_type'       => 'unknown',
				'confidence'        => 'low',
				'resolved_by_layer' => 'layer3_baseline',
				'is_manually_overridden' => 1,
			),
			// Higher-evidence layer: not a Layer-3 row, never re-evaluated.
			array(
				'id'                => 52,
				'item_type'         => 'role',
				'item_key'          => 'subscriber',
				'role_key'          => null,
				'item_hash'         => Database::item_hash( 'role', 'subscriber', null ),
				'source_type'       => 'plugin',
				'source_name'       => 'plugin:acme',
				'confidence'        => 'high',
				'resolved_by_layer' => 'layer2_backtrace',
				'is_manually_overridden' => 0,
			),
		);

		// Baseline evidence exists for BOTH — only the eligible stale row
		// may be upgraded (here: none, because editor is manual and
		// subscriber is layer-2 evidence).
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'role', 'item_key' => 'subscriber', 'role_key' => null, 'is_core' => 1 ),
		);

		AttributionResolver::reconcile_all();

		$by_key = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$by_key[ $row['item_key'] ] = $row;
		}
		$this->assertSame( 'unknown', $by_key['editor']['source_type'], 'Manual decisions are never silently replaced.' );
		$this->assertSame( 1, (int) $by_key['editor']['is_manually_overridden'] );
		$this->assertSame( 'plugin', $by_key['subscriber']['source_type'], 'Layer-2 evidence is never rewritten by the Layer-3 fallback.' );
		$this->assertSame( 'high', $by_key['subscriber']['confidence'] );
	}

	/**
	 * Success-flag honesty on the self-heal path: the flag may only refresh
	 * when rows actually landed. A zero-row capture outcome must leave the
	 * (stale) state diagnosable instead of claiming success.
	 */
	public function test_self_heal_does_not_set_flag_when_nothing_landed(): void {
		test_set_wp_role( 'editor', array() ); // One baseline row only (the role itself).

		update_option( Activator::BASELINE_CAPTURED_OPTION, '2024-01-01 00:00:00' );

		$log_file = tempnam( sys_get_temp_dir(), 'armlog' );
		$prev_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log_file );

		try {
			$GLOBALS['arm_test_wpdb_fail_next_insert'] = true; // The only insert fails.
			$this->assertFalse(
				CoreBaselineReference::maybe_recover_baseline(),
				'A capture that wrote zero rows must not claim success.'
			);
		} finally {
			ini_set( 'error_log', $prev_log );
			$log = (string) file_get_contents( $log_file );
			unlink( $log_file );
		}

		$this->assertSame(
			'2024-01-01 00:00:00',
			get_option( Activator::BASELINE_CAPTURED_OPTION ),
			'The flag must not be refreshed for data that never landed.'
		);
		// WP-6B (DATA-007): the diagnosability wording changed from "wrote 0
		// rows" to the completeness-based outcome (expected count + rows
		// captured this pass). The semantic guarantee is unchanged: a
		// capture that wrote nothing returns false and never refreshes the
		// flag.
		$this->assertStringContainsString( 'was PARTIAL (expected 1 rows)', $log, 'The failure is diagnosable in the error log.' );
		$this->assertStringContainsString( 'captured this pass: 0', $log, 'The rows that landed (none) are stated explicitly.' );
		$this->assertStringContainsString( 'arm_baseline_captured was NOT refreshed', $log );
	}

	/**
	 * Partial capture failure: rows that DID land are preserved and the
	 * outcome stays diagnosable — but WP-6B (DATA-007) tightens the
	 * contract: a PARTIAL capture is no longer reported as success and the
	 * flag is NOT refreshed (the previous behavior treated "some rows"
	 * landed as a complete capture permanently, hiding the gap). The
	 * landed rows are preserved; the next self-heal/activation completes
	 * the missing identities (captures are identity-deduplicated, so the
	 * retry cannot stack duplicates).
	 */
	public function test_partial_capture_failure_is_logged_and_landed_rows_are_kept(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) ); // Two rows: role + cap.

		update_option( Activator::BASELINE_CAPTURED_OPTION, '2024-01-01 00:00:00' );

		$log_file = tempnam( sys_get_temp_dir(), 'armlog' );
		$prev_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log_file );

		try {
			$GLOBALS['arm_test_wpdb_fail_next_insert'] = true; // First insert fails.
			$this->assertFalse(
				CoreBaselineReference::maybe_recover_baseline(),
				'DATA-007: a PARTIAL capture must not claim a completed baseline.'
			);
		} finally {
			ini_set( 'error_log', $prev_log );
			$log = (string) file_get_contents( $log_file );
			unlink( $log_file );
		}

		$this->assertCount( 1, $GLOBALS['arm_test_baseline_db'], 'Only the row that landed is stored (the failed insert is not retried, not invented).' );
		$this->assertStringContainsString( 'Partial baseline capture: insert failed for item_type=', $log, 'Partial outcomes are explicitly diagnosable per failed item.' );
		$this->assertStringContainsString( 'was PARTIAL (expected 2 rows)', $log );
		$this->assertStringContainsString( 'arm_baseline_captured was NOT refreshed', $log );
		$this->assertSame(
			'2024-01-01 00:00:00',
			get_option( Activator::BASELINE_CAPTURED_OPTION ),
			'DATA-007: the flag stays stale-and-honest for the incomplete baseline.'
		);
	}
}
