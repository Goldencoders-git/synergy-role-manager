<?php
/**
 * WP-6E (H2 / Fix 4): legacy-shaped baseline records must be handled
 * EXACTLY by the established manual-correction workflow — never by a
 * silent automatic migration.
 *
 * Fixture reproduces the historical defect shape (documented in
 * AUDIT_BEFORE_FIXES.md: the pre-1.1.6 capture semantics stamped
 * `is_core = 1` on every captured item, so non-canonical roles such as
 * third-party "shop_manager" exist in real baselines as core-flagged
 * rows with no manual override):
 *
 *   - item_type = role, non-canonical item_key, is_core = 1,
 *     is_manually_overridden = 0, overridden_source = NULL.
 *
 * Contract under test:
 *  1. NO automatic bulk repair: reconciliation must leave the legacy
 *     classification untouched (no-historical-rewrite policy), and the
 *     attribution projection must stay honestly unknown/low because the
 *     item is outside the canonical core set regardless of the stale flag.
 *  2. An explicit, valid non-core override on the individual record DID
 *     correct it: the baseline row flips, the manual provenance is locked,
 *     the Origins projection reflects it immediately, and the corrected
 *     state survives a subsequent reconciliation (override protection).
 *
 * This test intentionally does NOT demand a migration workflow. If the
 * legacy shape needs a bulk maintenance path on the owner's site, that is
 * a separate, owner-gated, auditable task (WP-6D SRC-4) — the actual
 * presence of such rows on the owner's install remains UNVERIFIED because
 * no database was accessed.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\AttributionController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/AttributionController.php';

class LegacyBaselineOverrideContractTest extends TestCase {

	/** @var array The modeled legacy baseline row (string DB wire shape). */
	private $legacy_row;

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';
		$GLOBALS['arm_test_wp_roles']         = array();

		$this->seed_legacy_state();
	}

	private function seed_legacy_state(): void {
		// The third-party role exists in WordPress but predates ARM.
		test_set_wp_role( 'shop_manager', array( 'manage_woocommerce' => true ) );

		// LEGACY SHAPE: captured by the pre-1.1.6 semantics as "core".
		$this->legacy_row = array(
			'id'                     => '900',
			'item_type'              => 'role',
			'item_key'               => 'shop_manager',
			'role_key'               => null,
			'is_core'                => '1',
			'is_manually_overridden' => '0',
			'overridden_source'      => null,
			'overridden_by'          => null,
			'overridden_at'          => null,
			'captured_at'            => '2025-01-01 00:00:00',
		);
		$GLOBALS['arm_test_baseline_db'][] = $this->legacy_row;

		// The projection reconciled this identity as honestly unknown: the
		// canonical gate ignores the stale legacy is_core flag.
		$GLOBALS['arm_test_attribution_db'][] = array(
			'id'                     => 901,
			'item_type'              => 'role',
			'item_key'               => 'shop_manager',
			'role_key'               => null,
			'item_hash'              => \AdvancedRoleManager\Core\Database::item_hash( 'role', 'shop_manager', null ),
			'source_type'            => 'unknown',
			'source_name'            => 'unknown',
			'confidence'             => 'low',
			'resolved_by_layer'      => 'layer3_baseline',
			'is_manually_overridden' => 0,
		);
	}

	private function baseline_row(): array {
		foreach ( (array) $GLOBALS['arm_test_baseline_db'] as $row ) {
			if ( 900 === (int) ( $row['id'] ?? 0 ) ) {
				return $row;
			}
		}
		$this->fail( 'The legacy baseline row vanished — historical rewrite detected by the fixture.' );
		return array();
	}

	private function attribution_row(): array {
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'role' === ( $row['item_type'] ?? '' ) && 'shop_manager' === ( $row['item_key'] ?? '' ) ) {
				return $row;
			}
		}
		$this->fail( 'The attribution projection row vanished.' );
		return array();
	}

	// ----- C1: no automatic repair of the legacy shape ---------------------

	public function test_reconciliation_does_not_auto_repair_legacy_shape(): void {
		$response = AttributionController::reconcile( new \WP_REST_Request() );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		// Historical rows are never rewritten by reconciliation.
		$row = $this->baseline_row();
		$this->assertSame( '1', (string) $row['is_core'], 'No silent legacy migration: the stale flag stays verbatim.' );
		$this->assertSame( '0', (string) $row['is_manually_overridden'] );
		$this->assertNull( $row['overridden_source'] );
		$this->assertNull( $row['overridden_at'] );

		// The projection stays honestly unknown: the legacy is_core=1 flag
		// on a non-canonical identity grants no evidence beyond itself.
		$attr = $this->attribution_row();
		$this->assertSame( 'unknown', $attr['source_type'] );
		$this->assertSame( 'low', $attr['confidence'] );
		$this->assertSame( 'layer3_baseline', $attr['resolved_by_layer'] );
		$this->assertSame( 0, (int) $attr['is_manually_overridden'] );
	}

	// ----- C2: explicit manual correction works and survives reconcile ------

	public function test_explicit_noncore_override_corrects_legacy_record(): void {
		$response = AttributionController::override_baseline_entry(
			new \WP_REST_Request( array(
				'id'      => 900,
				'is_core' => false,
				'source'  => 'plugin:acme',
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status(), 'A valid override on a legacy-shaped record must succeed.' );

		// The individual record is corrected (no bulk rewrite involved).
		$row = $this->baseline_row();
		$this->assertSame( 0, (int) $row['is_core'] );
		$this->assertSame( 1, (int) $row['is_manually_overridden'] );
		$this->assertSame( 'plugin:acme', $row['overridden_source'] );
		$this->assertNotEmpty( (string) $row['overridden_at'] );

		// The Origins projection reflects the correction immediately and
		// marks it as a manual decision, not as manufactured certainty
		// about what created the role.
		$attr = $this->attribution_row();
		$this->assertSame( 'plugin', $attr['source_type'] );
		$this->assertSame( 'plugin:acme', $attr['source_name'] );
		$this->assertSame( 'high', $attr['confidence'] );
		$this->assertSame( 'manual_override', $attr['resolved_by_layer'] );
		$this->assertSame( 1, (int) $attr['is_manually_overridden'] );

		// The corrected record is protected: a later reconciliation must
		// not silently regress it to the legacy classification.
		$response = AttributionController::reconcile( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );

		$row = $this->baseline_row();
		$this->assertSame( 0, (int) $row['is_core'], 'Manual correction survives reconciliation.' );
		$this->assertSame( 1, (int) $row['is_manually_overridden'] );
		$this->assertSame( 'plugin:acme', $row['overridden_source'] );

		$attr = $this->attribution_row();
		$this->assertSame( 'plugin:acme', $attr['source_name'], 'Override protection: reconcile must not overwrite manual provenance.' );
		$this->assertSame( 'manual_override', $attr['resolved_by_layer'] );
	}
}
