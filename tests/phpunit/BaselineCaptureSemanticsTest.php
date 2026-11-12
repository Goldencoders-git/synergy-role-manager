<?php
/**
 * Regression tests for the Phase-1 provenance-semantics correction to
 * baseline capture.
 *
 * The corrected rule: capture_initial_baseline() records the COMPLETE
 * state snapshot (every present item, plugins included), but the row flag
 * is_core now means "verified member of the canonical WordPress-core
 * sets" (AttributionResolver::is_canonical_core_item()) instead of
 * "present at capture". Present-but-non-canonical roles/capabilities are
 * therefore stored with is_core = 0 and can no longer inherit a claim
 * that WordPress core created them.
 *
 * Backward compatibility is deliberate: rows captured by earlier versions
 * (everything is_core = 1) are NOT rewritten here in any scope — these
 * tests only pin the values NEW captures write and the honest
 * classification that follows in reconciliation.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\Activator;
use AdvancedRoleManager\Tracking\AttributionResolver;
use AdvancedRoleManager\Tracking\CoreBaselineReference;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Activator.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';

class BaselineCaptureSemanticsTest extends TestCase {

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
	 * A mixed live-shaped site: canonical core roles (editor, author) plus
	 * third-party roles present at capture time.
	 */
	private function seed_mixed_site(): void {
		test_set_wp_role( 'editor', array( 'read' => true, 'edit_posts' => true ) );
		test_set_wp_role( 'author', array( 'upload_files' => true ) );
		test_set_wp_role( 'partner_admin', array( 'read' => true ) );
		test_set_wp_role( 'shop_manager', array( 'read' => true, 'manage_woocommerce' => true ) );
	}

	private function baseline_rows( ?string $item_type = null ): array {
		$rows = array();
		foreach ( (array) $GLOBALS['arm_test_baseline_db'] as $row ) {
			if ( null === $item_type || $item_type === $row['item_type'] ) {
				$rows[ $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' ) ] = $row;
			}
		}
		return $rows;
	}

	private function by_key(): array {
		$out = array();
		foreach ( (array) AttributionResolver::get_all_attributions() as $row ) {
			$out[ 'role|' . $row['item_key'] ] = $row;
			if ( 'capability' === $row['item_type'] ) {
				$out[ 'cap|' . $row['item_key'] . '|' . $row['role_key'] ] = $row;
			}
		}
		return $out;
	}

	/** Capture still records the COMPLETE state snapshot, third-party items included. */
	public function test_capture_records_complete_state_snapshot_including_plugin_roles(): void {
		$this->seed_mixed_site();

		CoreBaselineReference::capture_initial_baseline();

		// 4 role rows + 2 + 1 + 1 + 2 capability rows = 10.
		$this->assertCount( 10, $this->baseline_rows(), 'The snapshot is complete: every present role and capability is recorded, plugin items included.' );

		$rows = $this->baseline_rows();
		foreach ( array( 'role|partner_admin|', 'role|shop_manager|', 'capability|manage_woocommerce|shop_manager' ) as $key ) {
			$this->assertArrayHasKey( $key, $rows, 'Third-party items remain part of the recorded state.' );
		}
	}

	/** The corrected is_core semantics: canonical membership, not mere presence. */
	public function test_capture_flags_canonical_items_core_only(): void {
		$this->seed_mixed_site();

		CoreBaselineReference::capture_initial_baseline();

		$rows    = $this->baseline_rows();
		$checked = array(
			'role|editor|'                                      => 1,
			'role|author|'                                      => 1,
			'role|partner_admin|'                               => 0,
			'role|shop_manager|'                                => 0,
			'capability|read|editor'                            => 1,
			'capability|edit_posts|editor'                      => 1,
			'capability|upload_files|author'                    => 1,
			'capability|read|partner_admin'                     => 0,
			'capability|read|shop_manager'                      => 0,
			'capability|manage_woocommerce|shop_manager'        => 0,
		);

		foreach ( $checked as $key => $expected ) {
			$this->assertArrayHasKey( $key, $rows );
			$this->assertSame(
				$expected,
				(int) $rows[ $key ]['is_core'],
				sprintf( 'Baseline row %1$s must be captured with is_core = %2$s (canonical membership, not presence).', $key, $expected )
			);
		}
	}

	/** End-to-end honesty: after capture and reconciliation, only canonical items with baseline presence classify core. */
	public function test_reconcile_after_capture_reports_honest_values(): void {
		$this->seed_mixed_site();

		CoreBaselineReference::capture_initial_baseline();
		AttributionResolver::reconcile_all();

		$by = $this->by_key();
		$this->assertSame( 'core', $by['role|editor']['source_type'] );
		$this->assertSame( 'medium', $by['role|editor']['confidence'] );
		$this->assertSame( 'core', $by['cap|read|editor']['source_type'] );

		$this->assertSame( 'unknown', $by['role|partner_admin']['source_type'], 'A captured third-party role is never claimed as core.' );
		$this->assertSame( 'low', $by['role|partner_admin']['confidence'] );
		$this->assertSame( 'unknown', $by['cap|read|partner_admin']['source_type'] );
		$this->assertSame( 'unknown', $by['role|shop_manager']['source_type'] );
		$this->assertSame( 'unknown', $by['cap|manage_woocommerce|shop_manager']['source_type'] );
	}

	/** The v1.1.5 self-heal re-capture uses the same service and now writes the corrected flags. */
	public function test_self_heal_re_capture_writes_honest_flags(): void {
		$this->seed_mixed_site();
		// Stale flag from the pre-1.1.3 era, with a (simulated) empty baseline.
		update_option( Activator::BASELINE_CAPTURED_OPTION, '2024-01-01 00:00:00' );

		$this->assertTrue( CoreBaselineReference::maybe_recover_baseline(), 'The self-heal recaptures the baseline exactly as documented.' );

		$rows = $this->baseline_rows();
		$this->assertSame( 1, (int) $rows['role|editor|']['is_core'] );
		$this->assertSame( 0, (int) $rows['role|partner_admin|']['is_core'], 'The self-heal must not manufacture core provenance for third-party roles.' );
		$this->assertSame( 1, (int) $rows['capability|read|editor']['is_core'] );
		$this->assertSame( 0, (int) $rows['capability|read|partner_admin']['is_core'] );

		$this->assertNotSame( '2024-01-01 00:00:00', get_option( Activator::BASELINE_CAPTURED_OPTION ), 'The flag is refreshed because rows actually landed.' );

		AttributionResolver::reconcile_all();
		$by = $this->by_key();
		$this->assertSame( 'core', $by['role|editor']['source_type'] );
		$this->assertSame( 'unknown', $by['role|partner_admin']['source_type'] );
	}

	/** The admin manual-override flow records exact provenance and the reconciliation must leave it intact. */
	public function test_override_entry_locks_manual_provenance_against_reconciliation(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		CoreBaselineReference::capture_initial_baseline();

		$rows = $this->baseline_rows();
		$this->assertArrayHasKey( 'role|editor|', $rows );
		$entry_id = (int) $rows['role|editor|']['id'];

		$this->assertTrue(
			CoreBaselineReference::override_entry( $entry_id, false, 'plugin:acme', 42 ),
			'A valid override on an existing baseline row is accepted.'
		);

		$row = $this->by_key()['role|editor'];
		$this->assertSame( 'plugin', $row['source_type'], 'The asserted label "plugin:acme" yields the plugin source type.' );
		$this->assertSame( 'plugin:acme', $row['source_name'] );
		$this->assertSame( 'high', $row['confidence'], 'The admin assertion is the highest-evidence row.' );
		$this->assertSame( 'manual_override', $row['resolved_by_layer'] );
		$this->assertSame( 1, (int) $row['is_manually_overridden'] );

		AttributionResolver::reconcile_all();

		$row = $this->by_key()['role|editor'];
		$this->assertSame( 'plugin', $row['source_type'], 'Reconciliation never rewrites the manual override.' );
		$this->assertSame( 1, (int) $row['is_manually_overridden'], 'The override flag survives reconciliation.' );
	}

	/** Manual baseline additions land untouched and stay honest in reconciliation. */
	public function test_manual_baseline_addition_records_admin_assertion_and_reconciles_honestly(): void {
		test_set_wp_role( 'vendor_admin', array( 'read' => true ) );

		CoreBaselineReference::add_manual_entry( 'role', 'vendor_admin', null, false, 'manual:procurement-note', 42 );

		$rows = $this->baseline_rows();
		$this->assertArrayHasKey( 'role|vendor_admin|', $rows, 'The manually added item is present in the baseline.' );
		$this->assertSame( 0, (int) $rows['role|vendor_admin|']['is_core'] );
		$this->assertSame( 'manual:procurement-note', $rows['role|vendor_admin|']['overridden_source'] );

		AttributionResolver::reconcile_all();

		$row = $this->by_key()['role|vendor_admin'];
		$this->assertSame( 'unknown', $row['source_type'], 'A recorded admin assertion is conservative: recognition stays unknown pending override evidence.' );
		$this->assertSame( 'low', $row['confidence'] );
	}

	/**
	 * WP-6B (DATA-007, activation gate): when an insert fails during the
	 * one-time capture, the baseline is PARTIAL and arm_baseline_captured
	 * must NOT be set — a flag over an incomplete baseline permanently hid
	 * the gap (no later activation retried while the flag stood). The next
	 * activation completes the missing rows (identity dedupe) and only
	 * then claims completion.
	 */
	public function test_activation_with_failed_insert_leaves_flag_unset_and_retry_completes(): void {
		$this->seed_mixed_site();
		$expected = count( CoreBaselineReference::baseline_plan() );
		$this->assertGreaterThan( 0, $expected );

		// The FIRST baseline insert fails during activation (a real storage
		// hiccup): one planned identity never lands.
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;
		Activator::activate();

		$this->assertCount( $expected - 1, $GLOBALS['arm_test_baseline_db'], 'Exactly one baseline insert failed.' );
		$this->assertFalse(
			get_option( Activator::BASELINE_CAPTURED_OPTION ),
			'arm_baseline_captured must NOT be set for a partial capture.'
		);

		// Re-activation retries: identities already present are skipped,
		// the missing one lands, and completion is claimed honestly.
		Activator::activate();

		$this->assertCount( $expected, $GLOBALS['arm_test_baseline_db'], 'The retry completed the baseline without duplicates.' );
		$this->assertNotFalse( get_option( Activator::BASELINE_CAPTURED_OPTION ), 'A now-complete capture sets the flag.' );
	}

	/**
	 * WP-6B (DATA-007, complete-capture pin): a healthy activation sets the
	 * flag exactly once and re-activation performs no writes at all — the
	 * one-time snapshot (possibly manually corrected by the admin) is never
	 * rebuilt from scratch.
	 */
	public function test_successful_activation_sets_captured_flag_exactly_once(): void {
		$this->seed_mixed_site();

		Activator::activate();
		$flag_first = get_option( Activator::BASELINE_CAPTURED_OPTION );
		$this->assertNotFalse( $flag_first );
		$expected = count( CoreBaselineReference::baseline_plan() );
		$this->assertCount( $expected, $GLOBALS['arm_test_baseline_db'] );
		$updates_before = count( (array) $GLOBALS['arm_test_inserts'] );

		Activator::activate();

		$this->assertSame( $flag_first, get_option( Activator::BASELINE_CAPTURED_OPTION ), 'The flag is never rewritten on re-activation.' );
		$this->assertCount( $expected, $GLOBALS['arm_test_baseline_db'], 'No duplicate baseline rows on re-activation.' );
		// No NEW baseline inserts after the first activation.
		$baseline_inserts_after = 0;
		foreach ( $GLOBALS['arm_test_inserts'] as $i => $ins ) {
			if ( false !== strpos( (string) $ins['table'], 'arm_core_baseline' ) && $i >= $updates_before ) {
				$baseline_inserts_after++;
			}
		}
		$this->assertSame( 0, $baseline_inserts_after, 'Re-activation inserts no baseline rows.' );
	}
}
