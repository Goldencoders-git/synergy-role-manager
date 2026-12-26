<?php
/**
 * Regression tests for the v1.1.6 attribution-accuracy correction.
 *
 * The v1.1.6 fix removes the state/provenance conflation that the v1.1.5
 * self-heal materialized on the live site: baseline membership alone was
 * mapped to source 'core' with 'medium' confidence, so third-party roles
 * that existed at capture time were displayed as "WordPress Core / Medium".
 *
 * The corrected rule: 'core' / 'medium' requires BOTH canonical
 * WordPress-core evidence AND baseline presence; baseline membership alone
 * is honest 'unknown' / 'low'; manual overrides and Layer 1/2 records are
 * irrevocably protected.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\CoreBaselineReference;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/Activator.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/AttributionController.php';

class AttributionEvidenceTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_wp_roles']       = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
	}

	/**
	 * A mixed live-shaped site: canonical core roles (editor) plus a
	 * third-party role (shop_manager-style) present at capture time, plus a
	 * third-party role registered AFTER the baseline.
	 */
	private function seed_mixed_site(): void {
		test_set_wp_role( 'editor', array( 'read' => true, 'edit_posts' => true ) );
		test_set_wp_role( 'shop_manager', array( 'read' => true, 'manage_woocommerce' => true ) );
		test_set_wp_role( 'late_plugin_role', array( 'read' => true ) );

		// Baseline captured while shop_manager already existed (the state
		// snapshot the v1.1.5 self-heal produced); late_plugin_role missing.
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'role', 'item_key' => 'shop_manager', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 3, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'editor', 'is_core' => 1 ),
			array( 'id' => 4, 'item_type' => 'capability', 'item_key' => 'edit_posts', 'role_key' => 'editor', 'is_core' => 1 ),
			array( 'id' => 5, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'shop_manager', 'is_core' => 1 ),
			array( 'id' => 6, 'item_type' => 'capability', 'item_key' => 'manage_woocommerce', 'role_key' => 'shop_manager', 'is_core' => 1 ),
			array( 'id' => 7, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'late_plugin_role', 'is_core' => 1 ),
		);
	}

	private function by_key(): array {
		$out = array();
		foreach ( (array) AttributionResolver::get_all_attributions() as $row ) {
			$out[ 'role|' . $row['item_key'] ]             = $row;
			if ( 'capability' === $row['item_type'] ) {
				$out[ 'cap|' . $row['item_key'] . '|' . $row['role_key'] ] = $row;
			}
		}
		return $out;
	}

	/** Scenario 1: canonical core role, present in the baseline, is core/medium. */
	public function test_canonical_core_role_in_baseline_is_core(): void {
		$this->seed_mixed_site();
		AttributionResolver::reconcile_all();

		$editor = $this->by_key()['role|editor'];
		$this->assertSame( 'core', $editor['source_type'] );
		$this->assertSame( 'medium', $editor['confidence'] );
		$this->assertSame( 'layer3_baseline', $editor['resolved_by_layer'] );
	}

	/**
	 * Scenario 2 + 5: a third-party role in the baseline is NOT core
	 * (baseline presence is not provenance), and a suggestive name is not
	 * evidence either — the classification never invents plugin ownership
	 * from role names.
	 */
	public function test_baseline_presence_alone_is_not_core_evidence(): void {
		$this->seed_mixed_site();
		AttributionResolver::reconcile_all();

		$shop_manager = $this->by_key()['role|shop_manager'];
		$this->assertSame( 'unknown', $shop_manager['source_type'], 'A third-party role in the baseline must stay unknown (state is not provenance).' );
		$this->assertSame( 'low', $shop_manager['confidence'] );

		// Suggestive-but-inconclusive: manage_woocommerce on a canonical-core
		// role would be plugin-supplied; here it is on a non-core role and
		// must in no case become 'core'.
		$cap = $this->by_key()['cap|manage_woocommerce|shop_manager'];
		$this->assertSame( 'unknown', $cap['source_type'] );
	}

	/**
	 * Scenario 3: a plugin role with reliable prior provenance (Layer 2
	 * record) keeps it after reconciliation.
	 */
	public function test_layer2_provenance_survives_reconciliation(): void {
		$this->seed_mixed_site();
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 61,
				'item_type'              => 'role',
				'item_key'               => 'shop_manager',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'shop_manager', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:woocommerce',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'layer2_backtrace',
				'is_manually_overridden' => 0,
			),
		);

		AttributionResolver::reconcile_all();

		$this->assertCount( 1, array_filter( $GLOBALS['arm_test_attribution_db'], static function ( $row ) {
			return 'role' === $row['item_type'] && 'shop_manager' === $row['item_key'];
		} ), 'No duplicate row is created for an already-attributed role.' );

		$row = $this->by_key()['role|shop_manager'];
		$this->assertSame( 'plugin', $row['source_type'] );
		$this->assertSame( 'plugin:woocommerce', $row['source_name'] );
		$this->assertSame( 'high', $row['confidence'], 'Reliable provenance is never downgraded by the Layer-3 path.' );
		$this->assertSame( 'layer2_backtrace', $row['resolved_by_layer'] );
	}

	/**
	 * Scenario 4: a plugin-created role with no reliable provenance stays
	 * unknown — including roles WITHOUT baseline membership.
	 */
	public function test_unproven_roles_stay_unknown(): void {
		$this->seed_mixed_site();
		AttributionResolver::reconcile_all();

		$late = $this->by_key()['role|late_plugin_role'];
		$this->assertSame( 'unknown', $late['source_type'] );
		$this->assertSame( 'low', $late['confidence'] );

		// Scenario 6: low (not medium) is the default for non-evidence rows.
		$this->assertSame( 'low', $this->by_key()['cap|read|late_plugin_role']['confidence'] );
	}

	/**
	 * Scenario 6 (negative): canonical membership alone (no baseline) must
	 * not produce core/medium for a row seeded earlier — the re-evaluation
	 * is evidence-cross-joined, not name-based.
	 */
	public function test_canonical_role_without_baseline_row_is_not_core(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		// No baseline rows at all.
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 71,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'editor', null ),
				'source_type'            => 'core',
				'source_name'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		AttributionResolver::reconcile_all();

		$row = $this->by_key()['role|editor'];
		$this->assertSame( 'unknown', $row['source_type'], 'Canonical name alone with no baseline record is insufficient evidence.' );
		$this->assertSame( 'low', $row['confidence'] );
	}

	/**
	 * Scenario 6b: a canonical core role IS correctly classified even when
	 * it was previously seeded 'unknown' from an empty baseline — the
	 * upgrade comes from cross-joined evidence, not from a default.
	 */
	public function test_canonical_role_upgrade_uses_cross_evidence(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'editor', 'is_core' => 1 ),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 81,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'editor', null ),
				'source_type'            => 'unknown',
				'source_name'            => null,
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		AttributionResolver::reconcile_all();

		$row = $this->by_key()['role|editor'];
		$this->assertSame( 'core', $row['source_type'] );
		$this->assertSame( 'medium', $row['confidence'] );

		// The role row is re-evaluated IN PLACE; the registered capability
		// (baseline-present canonical pair) is legitimately filled in as a
		// new row — exactly two rows total, no identity duplication.
		$this->assertCount( 2, $GLOBALS['arm_test_attribution_db'] );
		$cap = $this->by_key()['cap|read|editor'];
		$this->assertSame( 'core', $cap['source_type'] );
		$this->assertSame( 'medium', $cap['confidence'] );
	}

	/**
	 * Scenario 7 (live regression repair): wrong Layer-3 'core'/'medium'
	 * claims from the v1.1.5 era are corrected to the honest evidence
	 * state. Scenario 3's protection means this applies ONLY to rows whose
	 * entire evidence is Layer 3.
	 */
	public function test_unsupported_core_claims_are_corrected_and_origins_claimed_by_evidence_are_kept(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		test_set_wp_role( 'crm_admin', array( 'read' => true ) );

		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'role', 'item_key' => 'crm_admin', 'role_key' => null, 'is_core' => 1 ),
		);

		$GLOBALS['arm_test_attribution_db'] = array(
			// v1.1.5-era wrong claim: third-party role classified core.
			array(
				'id'                     => 91,
				'item_type'              => 'role',
				'item_key'               => 'crm_admin',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'crm_admin', null ),
				'source_type'            => 'core',
				'source_name'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			// Layer-1 record with genuine provenance: untouchable.
			array(
				'id'                     => 92,
				'item_type'              => 'role',
				'item_key'               => 'late_plugin_role',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'late_plugin_role', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:crm',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer1_snapshot',
				'is_manually_overridden' => 0,
			),
		);
		test_set_wp_role( 'late_plugin_role', array( 'read' => true ) );

		AttributionResolver::reconcile_all();

		$by = $this->by_key();
		$this->assertSame( 'unknown', $by['role|crm_admin']['source_type'], 'The unsupported core claim is corrected to the honest evidence state.' );
		$this->assertSame( 'low', $by['role|crm_admin']['confidence'] );

		$this->assertSame( 'plugin', $by['role|late_plugin_role']['source_type'], 'Layer-1 provenance is never overwritten by unrelated corrections.' );
		$this->assertSame( 'layer1_snapshot', $by['role|late_plugin_role']['resolved_by_layer'] );
	}

	/**
	 * Scenario 8: manual overrides survive reconciliation regardless of
	 * baseline or canonical values.
	 */
	public function test_manual_overrides_survive_reconciliation(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 101,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'editor', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:acme',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'manual_override',
				'is_manually_overridden' => 1,
			),
		);

		AttributionResolver::reconcile_all();

		$row = $this->by_key()['role|editor'];
		$this->assertSame( 'plugin', $row['source_type'], 'Manual overrides are never rewritten.' );
		$this->assertSame( 1, (int) $row['is_manually_overridden'] );
	}

	/**
	 * Scenario 9: baseline CAPTURE itself must not manufacture provenance —
	 * after capture (third-party roles included) reconciliation still
	 * reports honest unknowns for non-canonical items.
	 */
	public function test_baseline_capture_does_not_manufacture_core_provenance(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		test_set_wp_role( 'partner_admin', array( 'read' => true ) );

		CoreBaselineReference::capture_initial_baseline();
		$this->assertGreaterThan( 1, count( $GLOBALS['arm_test_baseline_db'] ), 'Capture records the state snapshot (third-party role included).' );

		AttributionResolver::reconcile_all();

		$by = $this->by_key();
		$this->assertSame( 'core', $by['role|editor']['source_type'], 'The canonical core role is core via cross-joined evidence.' );
		$this->assertSame( 'unknown', $by['role|partner_admin']['source_type'], 'The captured third-party role is NOT claimed as core by the capture.' );
		$this->assertSame( 'unknown', $by['cap|read|partner_admin']['source_type'] );
	}

	/**
	 * Scenario 10: repeated reconciliation is idempotent — no changed
	 * values, no duplicate rows, no write churn.
	 */
	public function test_repeated_reconciliation_is_idempotent(): void {
		$this->seed_mixed_site();

		AttributionResolver::reconcile_all();
		$after_first = $GLOBALS['arm_test_attribution_db'];

		$update_journal_before = count( (array) $GLOBALS['arm_test_updates'] );
		AttributionResolver::reconcile_all();
		$after_second = $GLOBALS['arm_test_attribution_db'];

		$this->assertSame( count( $after_first ), count( $after_second ), 'No duplicate rows across passes.' );
		$this->assertSame( $after_first, $after_second, 'Row values are byte-identical across passes (no churn).' );
		$this->assertSame(
			$update_journal_before,
			count( (array) $GLOBALS['arm_test_updates'] ),
			'An already-correct state triggers no update writes.'
		);
	}

	/**
	 * Scenario 11: the REST API surfaces the backend's evaluated values
	 * verbatim (core stays core, unknown stays unknown on the wire).
	 */
	public function test_rest_surfaces_evaluated_values(): void {
		$this->seed_mixed_site();

		// AUD-18: population is a WRITE action; the GET only reads.
		AttributionController::reconcile( new \WP_REST_Request() );

		$response = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );

		$api = array();
		foreach ( (array) $response->get_data() as $row ) {
			$api[ 'role|' . $row['item_key'] ] = $row;
		}
		$this->assertSame( 'core', $api['role|editor']['source_type'] );
		$this->assertSame( 'medium', $api['role|editor']['confidence'] );
		$this->assertSame( 'unknown', $api['role|shop_manager']['source_type'] );
		$this->assertSame( 'low', $api['role|shop_manager']['confidence'] );
		$this->assertSame( 'unknown', $api['role|late_plugin_role']['source_type'] );
	}

	/**
	 * A plain WP core capability pair (default template + baseline) is
	 * classified core, while the identical cap on a non-core role stays
	 * unknown (scenario 1 + 2 for capabilities).
	 */
	public function test_capability_pair_classification_follows_the_same_rule(): void {
		$this->seed_mixed_site();
		AttributionResolver::reconcile_all();

		$by = $this->by_key();
		$this->assertSame( 'core', $by['cap|read|editor']['source_type'], 'Default core capability on a canonical core role, present in the baseline.' );
		$this->assertSame( 'core', $by['cap|edit_posts|editor']['source_type'] );
		$this->assertSame( 'unknown', $by['cap|manage_woocommerce|shop_manager']['source_type'] );
		$this->assertSame( 'unknown', $by['cap|read|shop_manager']['source_type'], 'The same cap attributed per (cap, role) pair with sufficient evidence only.' );
	}

	private function capture_error_log( callable $callback ): string {
		$log_file = tempnam( sys_get_temp_dir(), 'armlog' );
		$prev_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log_file );
		try {
			$callback();
		} finally {
			ini_set( 'error_log', $prev_log );
			$log = (string) file_get_contents( $log_file );
			unlink( $log_file );
		}
		return $log;
	}

	/**
	 * SRM-1115-020: a failed attribution UPDATE in upsert_attribution() is
	 * logged and reported; the stored row is not claimed as updated.
	 */
	public function test_failed_upsert_update_is_surfaced_and_row_unchanged(): void {
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 91,
				'item_type'              => 'role',
				'item_key'               => 'arm_fail_role',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'arm_fail_role', null ),
				'source_type'            => 'unknown',
				'source_name'            => 'unknown',
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);
		$GLOBALS['arm_test_wpdb_fail_next_attribution_update'] = true;

		$log = $this->capture_error_log( static function (): void {
			AttributionResolver::record_arm_created_role( 'arm_fail_role' );
		} );

		$this->assertStringContainsString( 'source_attribution: UPDATE failed for item_type=role item_key=arm_fail_role', $log );
		$row = $GLOBALS['arm_test_attribution_db'][0];
		$this->assertSame( 'unknown', $row['source_type'], 'The failed update leaves the stored row unchanged.' );
		$this->assertSame( 'low', $row['confidence'] );
		$this->assertSame( 'layer3_baseline', $row['resolved_by_layer'] );
	}

	/**
	 * SRM-1115-020: a failed Layer-3 re-classification UPDATE must not be
	 * logged as corrected; the row keeps its previous claim and the failure
	 * is diagnosable.
	 */
	public function test_failed_layer3_reclassification_update_is_surfaced(): void {
		test_set_wp_role( 'shop_manager', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'shop_manager', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'shop_manager', 'is_core' => 1 ),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 92,
				'item_type'              => 'role',
				'item_key'               => 'shop_manager',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'shop_manager', null ),
				'source_type'            => 'core',
				'source_name'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			array(
				'id'                     => 93,
				'item_type'              => 'capability',
				'item_key'               => 'read',
				'role_key'               => 'shop_manager',
				'item_hash'              => Database::item_hash( 'capability', 'read', 'shop_manager' ),
				'source_type'            => 'core',
				'source_name'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);
		$GLOBALS['arm_test_wpdb_fail_next_attribution_update'] = true;

		$log = $this->capture_error_log( static function (): void {
			AttributionResolver::reconcile_all();
		} );

		$this->assertStringContainsString( 'layer-3 re-classification UPDATE failed for row role|shop_manager|', $log );
		$this->assertStringNotContainsString( 'row role|shop_manager| re-classified', $log );
		$role_row = null;
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'role' === $row['item_type'] && 'shop_manager' === $row['item_key'] ) {
				$role_row = $row;
			}
		}
		$this->assertNotNull( $role_row );
		$this->assertSame( 'core', $role_row['source_type'], 'The failed correction leaves the previous value.' );
		$this->assertSame( 'medium', $role_row['confidence'] );
	}
}
