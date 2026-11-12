<?php
/**
 * WP-6H: manual-only origin display + legacy Core display — data contracts.
 *
 * The UI renders a REGISTered origin only when an administrator explicitly
 * registered one (manual override), and the localized "Not registered"
 * label otherwise. The classification display in the Baseline panel is
 * derived from the trusted canonical Core sets instead of rendering the
 * stored (possibly legacy-polluted) is_core flag as-is.
 *
 * These tests lock the SERVER side of that presentation: the additive,
 * read-only derived fields on the serving readers
 * (AttributionResolver::get_all_attributions() and
 * CoreBaselineReference::get_all_baseline_entries()):
 *
 *   - origin_is_manual / origin_registered_label for manually registered
 *     origins vs. inferred, baseline-derived or weak evidence;
 *   - canonical_is_core alongside the stored is_core snapshot flag;
 *   - no write ever happens on a read (no silent baseline rewrite);
 *   - raw identity/response columns remain intact (additive-only change);
 *   - the existing classification, override-protection and
 *     discovery/role-capability behavior is untouched.
 *
 * The exact localized display copy ("Not registered" / «ثبت نشده») and the
 * component-level display rules are locked in TranslationContractsTest.
 *
 * All tests run on the hermetic ARM_TestWPDB storage — no database, no
 * network, no WordPress lifecycle.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\AttributionController;
use AdvancedRoleManager\Tracking\AttributionResolver;
use AdvancedRoleManager\Tracking\CoreBaselineReference;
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

class OriginDisplayContractTest extends TestCase {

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
	}

	// ------------------------------------------------------------- helpers

	private static function hash( string $type, string $key, ?string $role_key ): string {
		return \AdvancedRoleManager\Core\Database::item_hash( $type, $key, $role_key );
	}

	private function find_row( array $rows, string $item_type, string $item_key, ?string $role_key ): ?array {
		foreach ( $rows as $row ) {
			if ( ( $row['item_type'] ?? '' ) === $item_type
				&& ( $row['item_key'] ?? '' ) === $item_key
				&& ( $row['role_key'] ?? null ) === $role_key ) {
				return $row;
			}
		}
		return null;
	}

	/** Registers the roles the tests reconcile against. */
	private function seed_roles(): void {
		// Canonical core role + two third-party roles that predate ARM.
		test_set_wp_role( 'editor', array( 'read' => true ) );
		test_set_wp_role( 'shop_manager', array( 'manage_woocommerce' => true ) );
		// Same key string as the role below: identity disambiguation case.
		test_set_wp_role( 'acme_manager', array( 'read' => true ) );
	}

	/** Legit legacy-shaped baseline row (pre-1.1.6 "everything is core"). */
	private function legacy_baselines(): void {
		$GLOBALS['arm_test_baseline_db'] = array(
			array(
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
			),
			array(
				'id'                     => '910',
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'is_core'                => '1',
				'is_manually_overridden' => '0',
				'overridden_source'      => null,
				'overridden_by'          => null,
				'overridden_at'          => null,
				'captured_at'            => '2025-01-01 00:00:00',
			),
		);
	}

	// ---- 1) A manually registered origin serves its registration data ----

	public function test_manual_override_rows_report_the_registered_origin(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		// The admin explicitly corrects the legacy record via the supported
		// manual override mechanism.
		$response = AttributionController::override_baseline_entry(
			new \WP_REST_Request( array(
				'id'      => 900,
				'is_core' => false,
				'source'  => 'plugin:acme',
			) )
		);
		$this->assertSame( 200, $response->get_status() );

		$rows = AttributionResolver::get_all_attributions();
		$row  = $this->find_row( $rows, 'role', 'shop_manager', null );
		$this->assertNotNull( $row );

		// The data the new display binds to: automatically the UI shows the
		// saved label verbatim ("displays that registered origin").
		$this->assertSame( 1, (int) $row['origin_is_manual'] );
		$this->assertSame( 'plugin:acme', $row['origin_registered_label'] );
		// The raw classification is untouched by the derived fields.
		$this->assertSame( 'plugin', $row['source_type'] );
		$this->assertSame( 'plugin:acme', $row['source_name'] );
		$this->assertSame( 'high', $row['confidence'] );
		$this->assertSame( 'manual_override', $row['resolved_by_layer'] );
		$this->assertSame( 1, (int) $row['is_manually_overridden'] );
	}

	public function test_manual_core_assertion_with_empty_label_reports_core(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		// Core assertion with an empty label: the registered provenance
		// defaults to the bare 'core' literal (established AF-02 behavior).
		$response = AttributionController::override_baseline_entry(
			new \WP_REST_Request( array(
				'id'      => 910,
				'is_core' => true,
				'source'  => '',
			) )
		);
		$this->assertSame( 200, $response->get_status() );

		$attr = AttributionResolver::get_all_attributions();
		$row  = $this->find_row( $attr, 'role', 'editor', null );
		$this->assertNotNull( $row );
		$this->assertSame( 1, (int) $row['origin_is_manual'] );
		$this->assertSame( 'core', $row['origin_registered_label'] );
		$this->assertSame( 'core', $row['source_type'] );
		// The endpoint asserts the bare 'core' literal for an empty label
		// (AF-02): the registration wholesale is the stored verbatim label.
		$this->assertSame( 'core', $row['source_name'] );
	}

	// ---- 2/3/4/6) Everything non-manual stays honest "Not registered" -----

	public function test_inferred_weak_and_unknown_rows_never_report_a_registered_origin(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		$GLOBALS['arm_test_attribution_db'] = array(
			// Layer-1 automatic evidence (strong, still NOT registered).
			array(
				'id'                     => 41,
				'item_type'              => 'role',
				'item_key'               => 'acme_manager',
				'role_key'               => null,
				'item_hash'              => self::hash( 'role', 'acme_manager', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:crm',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'layer1_snapshot',
				'is_manually_overridden' => 0,
			),
			// Baseline-derived canonical core classification.
			array(
				'id'                     => 42,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => self::hash( 'role', 'editor', null ),
				'source_type'            => 'core',
				'source_name'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			// Legacy unknown / low row (pre-ARM origin, honest no-evidence).
			array(
				'id'                     => 43,
				'item_type'              => 'role',
				'item_key'               => 'shop_manager',
				'role_key'               => null,
				'item_hash'              => self::hash( 'role', 'shop_manager', null ),
				'source_type'            => 'unknown',
				'source_name'            => 'unknown',
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		$rows = AttributionResolver::get_all_attributions();

		$by = array();
		foreach ( $rows as $row ) {
			$by[ (string) $row['item_key'] ] = $row;
		}

		foreach ( array( 'acme_manager', 'editor', 'shop_manager' ) as $key ) {
			$this->assertSame(
				0,
				(int) $by[ $key ]['origin_is_manual'],
				"$key: automatic/baseline/weak evidence must never be presented as a manually registered origin."
			);
			$this->assertNull(
				$by[ $key ]['origin_registered_label'],
				"$key: no registered label is exposed for non-manual rows."
			);
		}
	}

	// ---- 5) Manual registration survives reconciliation ------------------

	public function test_manual_registration_display_data_survive_reconciliation(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		$response = AttributionController::override_baseline_entry(
			new \WP_REST_Request( array(
				'id'      => 900,
				'is_core' => false,
				'source'  => 'plugin:acme',
			) )
		);
		$this->assertSame( 200, $response->get_status(), 'Precondition: override lands.' );

		$reconciled = AttributionController::reconcile( new \WP_REST_Request() );
		$this->assertSame( 200, $reconciled->get_status() );

		$row = $this->find_row( AttributionResolver::get_all_attributions(), 'role', 'shop_manager', null );
		$this->assertNotNull( $row );
		$this->assertSame( 1, (int) $row['origin_is_manual'], 'Override survives reconciliation.' );
		$this->assertSame( 'plugin:acme', $row['origin_registered_label'], 'Registered label survives reconciliation.' );
		$this->assertSame( 'manual_override', $row['resolved_by_layer'] );
	}

	// ---- Legacy Core display derivation (read-only) -----------------------

	public function test_baseline_reads_derive_canonical_state_without_rewriting_storage(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		// Snapshot the raw storage exactly as it stands (string wire shape
		// included) so a silent rewrite of ANY stored value fails the test.
		$before = var_export( $GLOBALS['arm_test_baseline_db'], true );

		$rows  = CoreBaselineReference::get_all_baseline_entries();
		$again = CoreBaselineReference::get_all_baseline_entries();

		$by = array();
		foreach ( $rows as $row ) {
			$by[ (string) $row['item_key'] ] = $row;
		}

		// Legacy non-canonical flag: stored 1, canonical 0 — the UI can now
		// label "Core (legacy flag)" instead of presenting it as Core truth.
		$this->assertSame( 1, (int) $by['shop_manager']['is_core'], 'Stored legacy flag is passed through verbatim.' );
		$this->assertSame( 0, (int) $by['shop_manager']['canonical_is_core'] );
		$this->assertSame( 0, (int) $by['shop_manager']['is_manually_overridden'] );

		// Canonical core role: stored 1, canonical 1 — consistent truth.
		$this->assertSame( 1, (int) $by['editor']['is_core'] );
		$this->assertSame( 1, (int) $by['editor']['canonical_is_core'] );

		// Derivation is a pure function of the rows: two reads agree.
		foreach ( $rows as $i => $row ) {
			$this->assertSame( (int) $row['canonical_is_core'], (int) $again[ $i ]['canonical_is_core'], 'Repeat read gives the same derived state (idempotent derivation).' );
		}

		$this->assertSame( $before, var_export( $GLOBALS['arm_test_baseline_db'], true ), 'Reads must never rewrite stored baseline values (string shapes included).' );
	}

	// ---- Legacy is_core=1 cannot manufacture a core attribution ----------

	public function test_legacy_is_core_flag_still_cannot_create_core_attribution(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		$response = AttributionController::reconcile( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );

		$row = $this->find_row( AttributionResolver::get_all_attributions(), 'role', 'shop_manager', null );
		$this->assertNotNull( $row, 'Reconciliation must not invent a core rule for the legacy identity.' );
		$this->assertSame( 'unknown', $row['source_type'], 'A stale legacy is_core=1 flag grants no classification evidence.' );
		$this->assertSame( 'low', $row['confidence'] );
		$this->assertSame( 'layer3_baseline', $row['resolved_by_layer'] );
		$this->assertSame( 0, (int) $row['origin_is_manual'] );
		$this->assertNull( $row['origin_registered_label'] );
	}

	// ---- Canonical core classification keeps working ----------------------

	public function test_canonical_core_classification_still_resolves_and_displays_flag(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		$response = AttributionController::reconcile( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );

		$row = $this->find_row( AttributionResolver::get_all_attributions(), 'role', 'editor', null );
		$this->assertNotNull( $row );
		$this->assertSame( 'core', $row['source_type'] );
		$this->assertSame( 'medium', $row['confidence'] );
		$this->assertSame( 'layer3_baseline', $row['resolved_by_layer'] );
		// Machine truth: machine-classified core is NOT a manual registration.
		$this->assertSame( 0, (int) $row['origin_is_manual'] );
		$this->assertNull( $row['origin_registered_label'] );

		// And the baseline display derivation agrees with the classification.
		foreach ( CoreBaselineReference::get_all_baseline_entries() as $entry ) {
			if ( 'editor' === $entry['item_key'] ) {
				$this->assertSame( 1, (int) $entry['canonical_is_core'] );
			}
		}
	}

	// ---- Role/capability identity separation stays intact ----------------

	public function test_same_string_role_and_capability_identities_stay_separate(): void {
		$this->seed_roles();
		$GLOBALS['arm_test_baseline_db'] = array();

		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 71,
				'item_type'              => 'role',
				'item_key'               => 'vendor_manage',
				'role_key'               => null,
				'item_hash'              => self::hash( 'role', 'vendor_manage', null ),
				'source_type'            => 'unknown',
				'source_name'            => 'unknown',
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			array(
				'id'                     => 72,
				'item_type'              => 'capability',
				'item_key'               => 'vendor_manage',
				'role_key'               => 'shop_manager',
				'item_hash'              => self::hash( 'capability', 'vendor_manage', 'shop_manager' ),
				'source_type'            => 'unknown',
				'source_name'            => 'unknown',
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		$rows = AttributionResolver::get_all_attributions();

		$this->assertCount( 2, $rows, 'The two identities remain two rows.' );
		$role_row = $this->find_row( $rows, 'role', 'vendor_manage', null );
		$cap_row  = $this->find_row( $rows, 'capability', 'vendor_manage', 'shop_manager' );
		$this->assertNotNull( $role_row );
		$this->assertNotNull( $cap_row );
		$this->assertNotSame( $role_row['item_hash'], $cap_row['item_hash'], 'Identity hashes must differ (role/capability separation intact).' );

		// Derived fields exist on BOTH identity types and are additive only —
		// the raw relationship columns (item_type / role_key) are untouched.
		foreach ( array( $role_row, $cap_row ) as $row ) {
			$this->assertArrayHasKey( 'origin_is_manual', $row );
			$this->assertArrayHasKey( 'origin_registered_label', $row );
			$this->assertSame( 0, (int) $row['origin_is_manual'] );
			$this->assertNull( $row['origin_registered_label'] );
		}
		$this->assertSame( 'role', $role_row['item_type'] );
		$this->assertSame( 'capability', $cap_row['item_type'] );
		$this->assertSame( 'shop_manager', $cap_row['role_key'] );
	}

	// ---- REST serving keeps the additive contract ------------------------

	public function test_rest_list_attribution_and_baseline_serve_display_fields(): void {
		$this->seed_roles();
		$this->legacy_baselines();

		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 81,
				'item_type'              => 'role',
				'item_key'               => 'shop_manager',
				'role_key'               => null,
				'item_hash'              => self::hash( 'role', 'shop_manager', null ),
				'source_type'            => 'unknown',
				'source_name'            => 'unknown',
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		$attr_response = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $attr_response->get_status() );
		$attr_rows = (array) $attr_response->get_data();
		$this->assertNotEmpty( $attr_rows );
		$first = $attr_rows[0];
		// Additive: the raw contract columns stay; the derived display fields
		// ride along for the SPA's manual-only origin display.
		foreach ( array( 'item_type', 'item_key', 'role_key', 'source_type', 'source_name', 'confidence', 'resolved_by_layer', 'is_manually_overridden' ) as $raw ) {
			$this->assertArrayHasKey( $raw, $first, "Raw column $raw must remain in the REST response." );
		}
		foreach ( array( 'origin_is_manual', 'origin_registered_label' ) as $derived ) {
			$this->assertArrayHasKey( $derived, $first, "Derived display field $derived must be present for the SPA." );
		}

		$baseline_response = AttributionController::list_baseline( new \WP_REST_Request() );
		$this->assertSame( 200, $baseline_response->get_status() );
		$baseline_rows = (array) $baseline_response->get_data();
		$this->assertNotEmpty( $baseline_rows );
		$entry = $baseline_rows[0];
		$this->assertArrayHasKey( 'is_core', $entry, 'Raw stored flag stays in the response.' );
		$this->assertArrayHasKey( 'canonical_is_core', $entry, 'Canonical display state is served for the Baseline panel.' );
		$this->assertSame( 1, (int) $entry['is_core'] );
		$this->assertSame( 0, (int) $entry['canonical_is_core'] );
	}
}
