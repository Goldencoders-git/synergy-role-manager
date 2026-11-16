<?php
/**
 * WP-6E (H5) coverage, AUD-18 ownership: the Origins view must be complete
 * for every identity currently registered in WordPress, and the pass that
 * guarantees it must never run behind a GET.
 *
 * Safety contract of the coverage mechanism under test:
 *  - ADDITIVE ONLY: fills ONLY identities that exist in WordPress but have
 *    no attribution row, using the same layer-3 evidence rule as the daily
 *    reconciliation (canonical set x baseline presence; never invented).
 *  - ZERO destructive effect: nothing is deleted, no lifecycle event is
 *    written, existing rows — manual overrides and layer-1/2 evidence
 *    included — are never touched.
 *  - OWNED BY THE WRITE PATH (AUD-18): the fill runs on the explicit
 *    reconcile action and on activation/cron. GET /attribution is
 *    READ-ONLY and is asserted to perform no write at all.
 *  - Idempotent: a repeated pass fills nothing.
 *  - Honest on failure: a failed fill is logged and never fabricated.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Rest\AttributionController;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/RestServer.php';
require_once dirname(__DIR__, 2) . '/src/Rest/AttributionController.php';

class AttributionCoverageContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';
	}

	/**
	 * AUD-18: the coverage fill is a WRITE and belongs to the explicit
	 * reconcile path, never to the GET. These tests exercise the fill
	 * mechanism through that path, then read the rows back.
	 *
	 * @return \WP_REST_Response
	 */
	private function fill_coverage(): \WP_REST_Response {
		$this->run_coverage();
		return new \WP_REST_Response( \SynergyRoleManager\Tracking\AttributionResolver::get_all_attributions() ?? array(), 200 );
	}

	/**
	 * AUD-18: the write pass itself, exactly as the reconcile action runs it.
	 */
	private function run_coverage(): void {
		\SynergyRoleManager\Tracking\AttributionResolver::ensure_coverage();
	}

	/**
	 * AUD-18 (read-only GET): the Origins read must not write anything.
	 *
	 * A role registered after the last reconciliation has no attribution row;
	 * reading the list must NOT create it, must not repair the schema and
	 * must not touch existing rows. It must simply return what exists.
	 */
	public function test_get_is_read_only_and_creates_no_rows(): void {
		$this->seed_partial_state();

		$before = $GLOBALS['arm_test_attribution_db'];
		$before_inserts = count( (array) $GLOBALS['arm_test_inserts'] );

		$response = AttributionController::list_attribution( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$this->assertSame( $before, $GLOBALS['arm_test_attribution_db'], 'GET must not mutate attribution storage.' );
		$this->assertSame(
			$before_inserts,
			count( (array) $GLOBALS['arm_test_inserts'] ),
			'GET must issue no INSERT at all.'
		);
		$this->assertCount( 0, $this->rows_for_role( 'shop_manager' ), 'A GET never fabricates the missing identity; the reconcile action does.' );

		// The explicit write path still provides the coverage.
		$this->run_coverage();
		$this->assertCount( 1, $this->rows_for_role( 'shop_manager' ) );
	}

	private function rows_for_role( string $role_key ): array {
		$found = array();
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'role' === ( $row['item_type'] ?? '' ) && $role_key === ( $row['item_key'] ?? '' ) ) {
				$found[] = $row;
			}
		}
		return $found;
	}

	/**
	 * Registers two WordPress identities: a canonical core role with an
	 * attribution row from a previous reconciliation, and a third-party
	 * role registered afterwards with NO attribution row (the H5 gap).
	 */
	private function seed_partial_state(): void {
		test_set_wp_role( 'editor', array( 'read' => true, 'edit_posts' => true ) );
		test_set_wp_role( 'shop_manager', array( 'manage_woocommerce' => true ) );

		// Baseline: editor was present at capture.
		$GLOBALS['arm_test_baseline_db'][] = array(
			'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1,
		);

		// Only editor has an attribution row (previous reconciliation pass).
		$GLOBALS['arm_test_attribution_db'][] = array(
			'id'                      => 51,
			'item_type'               => 'role',
			'item_key'                => 'editor',
			'role_key'                => null,
			'item_hash'               => \SynergyRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
			'source_type'             => 'core',
			'source_name'             => 'core',
			'confidence'              => 'medium',
			'resolved_by_layer'       => 'layer3_baseline',
			'is_manually_overridden'  => 0,
		);
	}

	// ----- B1: a role registered after the last reconcile appears now ------

	public function test_partially_populated_state_gains_additive_coverage(): void {
		$this->seed_partial_state();

		$response = $this->fill_coverage();

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$shop_rows = $this->rows_for_role( 'shop_manager' );
		$this->assertCount( 1, $shop_rows, 'A registered role must not be silently absent from the Origins view.' );
		$row = $shop_rows[0];
		// Honest evidence only: non-canonical identity stays unknown/low,
		// never manufactured certainty, never ARM-owned.
		$this->assertSame( 'unknown', $row['source_type'] );
		$this->assertSame( 'low', $row['confidence'] );
		$this->assertSame( 'layer3_baseline', $row['resolved_by_layer'] );

		// The pre-existing row is untouched (no churn, no re-classification).
		$editor_rows = $this->rows_for_role( 'editor' );
		$this->assertCount( 1, $editor_rows );
		$this->assertSame( 'core', $editor_rows[0]['source_type'] );
		$this->assertSame( 'medium', $editor_rows[0]['confidence'] );
	}

	// ----- B2: repeated reads are idempotent -------------------------------

	public function test_repeated_reads_fill_nothing_and_keep_shape(): void {
		$this->seed_partial_state();

		$this->fill_coverage();
		$after_first = $GLOBALS['arm_test_attribution_db'];

		$response = $this->fill_coverage();
		$this->assertSame( 200, $response->get_status() );

		$this->assertSame( count( $after_first ), count( $GLOBALS['arm_test_attribution_db'] ), 'A repeated read must not create duplicate identity rows.' );
		$this->assertCount( 1, $this->rows_for_role( 'shop_manager' ) );
		$this->assertCount( 1, $this->rows_for_role( 'editor' ) );
	}

	// ----- B3: coverage never disturbs trusted or manual evidence ----------

	public function test_manual_override_row_is_preserved_by_coverage(): void {
		test_set_wp_role( 'partner_editor', array( 'read' => true ) );
		test_set_wp_role( 'late_role', array( 'late_cap' => true ) );

		$GLOBALS['arm_test_attribution_db'][] = array(
			'id'                      => 71,
			'item_type'               => 'role',
			'item_key'                => 'partner_editor',
			'role_key'                => null,
			'item_hash'               => \SynergyRoleManager\Core\Database::item_hash( 'role', 'partner_editor', null ),
			'source_type'             => 'plugin',
			'source_name'             => 'plugin:acme',
			'confidence'              => 'high',
			'resolved_by_layer'       => 'manual_override',
			'is_manually_overridden'  => 1,
		);

		$response = $this->fill_coverage();
		$this->assertSame( 200, $response->get_status() );

		// The manual override row is byte-for-byte intact.
		$rows = $this->rows_for_role( 'partner_editor' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'plugin', $rows[0]['source_type'] );
		$this->assertSame( 'plugin:acme', $rows[0]['source_name'] );
		$this->assertSame( 'high', $rows[0]['confidence'] );
		$this->assertSame( 'manual_override', $rows[0]['resolved_by_layer'] );
		$this->assertSame( 1, (int) $rows[0]['is_manually_overridden'] );

		// Coverage still fills the genuinely missing identity.
		$this->assertCount( 1, $this->rows_for_role( 'late_role' ) );
	}

	// ----- B4: capability identities are covered too -------------------------

	public function test_missing_capability_rows_are_filled_additively(): void {
		$this->seed_partial_state();

		$response = $this->fill_coverage();
		$this->assertSame( 200, $response->get_status() );

		$cap_rows = array();
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'capability' === ( $row['item_type'] ?? '' ) && 'manage_woocommerce' === ( $row['item_key'] ?? '' ) && 'shop_manager' === ( $row['role_key'] ?? '' ) ) {
				$cap_rows[] = $row;
			}
		}
		$this->assertCount( 1, $cap_rows, 'Capabilities unique to non-core roles must be covered on read as well.' );
		$this->assertSame( 'unknown', $cap_rows[0]['source_type'] );
	}

	// ----- B5: a failed fill stays honest, never fabricated -------------------

	public function test_failed_coverage_fill_returns_current_rows_without_fabrication(): void {
		$this->seed_partial_state();

		// The one-shot flag consumes the FIRST coverage attempt. Coverage
		// order is deterministic (role iteration, then each role's missing
		// capability rows): 'editor' HAS a role row, so the first attempt
		// in this state is editor's missing 'read' capability row, and the
		// failure must leave exactly that identity absent — no fabricated
		// replacement, no fabricated role row, and everything else still
		// filled.
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$response = $this->fill_coverage();

		$this->assertInstanceOf( \WP_REST_Response::class, $response, 'A failed fill must not crash the read.' );
		$this->assertSame( 200, $response->get_status() );

		$rows = array();
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			$rows[ ( $row['item_type'] ?? '' ) . '|' . ( $row['item_key'] ?? '' ) . '|' . ( $row['role_key'] ?? '' ) ] = $row;
		}

		$this->assertArrayNotHasKey( 'capability|read|editor', $rows, 'A failed write must not be reported as landed (no fabricated row).' );
		$this->assertArrayHasKey( 'capability|edit_posts|editor', $rows, 'Fills after the failed one are not aborted.' );
		$this->assertArrayHasKey( 'role|shop_manager|', $rows, 'The genuinely missing role identity is still filled.' );
		$this->assertSame( 'unknown', $rows['role|shop_manager|']['source_type'] );
		$this->assertSame( 'low', $rows['role|shop_manager|']['confidence'] );

		// The next request retries exactly the missing identity.
		$response = $this->fill_coverage();
		$this->assertSame( 200, $response->get_status() );

		$rows = array();
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			$identity = ( $row['item_type'] ?? '' ) . '|' . ( $row['item_key'] ?? '' ) . '|' . ( $row['role_key'] ?? '' );
			$rows[ $identity ][] = $row;
		}
		$this->assertArrayHasKey( 'capability|read|editor', $rows, 'Coverage retries are safe and complete.' );
		$this->assertCount( 1, $rows['capability|read|editor'], 'No duplicate identity row on retry.' );

		$gui_identities = array( 'role|editor|', 'role|shop_manager|', 'capability|read|editor', 'capability|edit_posts|editor', 'capability|manage_woocommerce|shop_manager' );
		foreach ( $gui_identities as $identity ) {
			$this->assertCount( 1, $rows[ $identity ] ?? array(), "Identity {$identity} must exist exactly once." );
		}
	}
}
