<?php
/**
 * REST contract tests for the manual baseline / override endpoints
 * (Phase 2: AF-01, AF-02, AF-11).
 *
 * Contracts enforced here:
 *  - AF-11: identifiers are validated against RuleRepository::IDENTIFIER_PATTERN
 *    and stored VERBATIM; invalid identifiers are HTTP 400 with an explicit
 *    error, never silently rewritten by sanitize_key().
 *  - AF-02: only recognized source labels may be stored as manual overrides;
 *    invalid/empty labels for non-core assertions are HTTP 400 — the
 *    old behavior (storing free text as 'unknown' + 'high' + 'manual_override')
 *    is the exact regression this suite forbids.
 *  - AF-01: the add endpoint refuses to announce success for a failed
 *    insert and runs the documented reconciliation after a successful one;
 *    items not currently registered never receive an invented attribution.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Rest\AttributionController;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/Activator.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/RestServer.php';
require_once dirname(__DIR__, 2) . '/src/Rest/AttributionController.php';

class AttributionRestContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_wp_roles']       = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
	}

	private function request( array $params ): \WP_REST_Request {
		return new \WP_REST_Request( $params );
	}

	private function baseline_rows(): array {
		return array_values( (array) $GLOBALS['arm_test_baseline_db'] );
	}

	/**
	 * AF-11: a VALID mixed-case/dotted identifier is stored VERBATIM —
	 * the historical sanitize_key() rewrite ("EditPosts.v2" ->
	 * "editposts.v2") would have corrupted the identity silently.
	 */
	public function test_add_entry_accepts_and_preserves_valid_mixed_case_identifier(): void {
		test_set_wp_role( 'Vendor_Manage.v2', array( 'read' => true ) );

		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'Vendor_Manage.v2',
				'is_core'      => false,
				'source_label' => 'plugin:acme-tools',
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertGreaterThan( 0, $response->get_data()['id'] ?? 0, 'A successful insert reports its row id.' );

		$rows = $this->baseline_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Vendor_Manage.v2', $rows[0]['item_key'], 'The identifier is stored exactly as submitted.' );
		$this->assertSame( 'plugin:acme-tools', $rows[0]['overridden_source'], 'The label is stored verbatim (trimmed only).' );

		// AF-01: a successful manual add reconciles immediately; the
		// classification is honest evidence (non-canonical -> unknown/low),
		// never the admin's label.
		$row = null;
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $attr ) {
			if ( 'role' === $attr['item_type'] && 'Vendor_Manage.v2' === $attr['item_key'] ) {
				$row = $attr;
			}
		}
		$this->assertNotNull( $row, 'The manual add is reflected for currently-registered items.' );
		$this->assertSame( 'unknown', $row['source_type'] );
		$this->assertSame( 'low', $row['confidence'] );
	}

	/** AF-11: invalid identifiers are rejected with 400 and nothing is stored. */
	public function test_add_entry_rejects_invalid_identifier_with_400(): void {
		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'bad key!',
				'is_core'      => false,
				'source_label' => 'plugin:acme-tools',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_identifier', $response->get_error_code() );
		$this->assertCount( 0, $this->baseline_rows(), 'A rejected payload writes nothing.' );
	}

	/** AF-11: the 191-char identifier ceiling is enforced (192 chars = 400). */
	public function test_add_entry_rejects_overlong_identifier(): void {
		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => str_repeat( 'a', 192 ),
				'is_core'      => false,
				'source_label' => 'plugin:acme-tools',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_identifier', $response->get_error_code() );
	}

	/** AF-11: an unknown item_type is a 400, not a sanitized guess. */
	public function test_add_entry_rejects_unknown_item_type(): void {
		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'widget',
				'item_key'     => 'fine_key',
				'is_core'      => false,
				'source_label' => 'plugin:acme-tools',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_identifier', $response->get_error_code() );
	}

	/** AF-11/contract: capabilities require a role anchor, and it must be valid. */
	public function test_add_entry_capability_requires_valid_role_anchor(): void {
		$missing = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'capability',
				'item_key'     => 'edit_posts',
				'role_key'     => '',
				'is_core'      => false,
				'source_label' => 'plugin:acme-tools',
			) )
		);
		$this->assertInstanceOf( \WP_Error::class, $missing );
		$this->assertSame( 400, $missing->get_error_status() );

		$bad = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'capability',
				'item_key'     => 'edit_posts',
				'role_key'     => 'bad role',
				'is_core'      => false,
				'source_label' => 'plugin:acme-tools',
			) )
		);
		$this->assertInstanceOf( \WP_Error::class, $bad );
		$this->assertSame( 400, $bad->get_error_status() );
		$this->assertSame( 'arm_invalid_identifier', $bad->get_error_code() );
	}

	/** AF-02: an empty label for a NON-core assertion is refused: blank "unknown" overrides are exactly the corruption. */
	public function test_add_entry_without_label_for_non_core_is_refused(): void {
		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'partner_admin',
				'is_core'      => false,
				'source_label' => '',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_label', $response->get_error_code() );
		$this->assertCount( 0, $this->baseline_rows() );
	}

	/** AF-02 regression: the unrecognized free-text label must NOT be stored as a high-confidence override. */
	public function test_add_entry_rejects_unrecognized_label(): void {
		test_set_wp_role( 'rule_test_user', array( 'read' => true ) );

		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'rule_test_user',
				'is_core'      => false,
				'source_label' => 'random text from the user',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_label', $response->get_error_code() );
		$this->assertCount( 0, $this->baseline_rows(), 'An invalid label never reaches storage.' );

		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $attr ) {
			$this->assertNotSame(
				'high',
				$attr['confidence'] ?? '',
				'No high-confidence row may exist with unrecognized provenance.'
			);
		}
	}

	/** AF-02: every documented label class is accepted, with the slug/note preserved verbatim. */
	public function test_add_entry_accepts_each_documented_label_class(): void {
		$cases = array(
			'core'                  => 'core',
			'manual'                => 'manual',
			'manual:ایجاد توسط ادمین' => 'manual',
			'mu-plugin'             => 'mu-plugin',
			'mu-plugin:guard'       => 'mu-plugin',
			'plugin:ACME-Tools'     => 'plugin',
			'theme:twentyx'         => 'theme',
		);

		foreach ( $cases as $label => $expected_type ) {
			$key = 'role_' . preg_replace( '/[^A-Za-z0-9]/', '_', $label );
			test_set_wp_role( $key, array() );

			$response = AttributionController::add_baseline_entry(
				$this->request( array(
					'item_type'    => 'role',
					'item_key'     => $key,
					'is_core'      => false,
					'source_label' => $label,
				) )
			);

			$this->assertInstanceOf( \WP_REST_Response::class, $response, "Label '$label' must be accepted." );
			$this->assertSame( 201, $response->get_status() );

			$rows = $this->baseline_rows();
			$last = end( $rows );
			$this->assertSame( 'plugin:ACME-Tools' === $label ? 'plugin:ACME-Tools' : $label, $last['overridden_source'], "Label '$label' is stored verbatim." );
		}
	}

	/** AF-01: a failed insert is reported (503), not a fictitious 201. */
	public function test_add_entry_reports_insert_failure(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'editor',
				'is_core'      => true,
				'source_label' => '',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 503, $response->get_error_status() );
		$this->assertSame( 'arm_baseline_add_failed', $response->get_error_code() );
	}

	/**
	 * F-02A (Phase 4): the PRODUCTION duplicate-write path for a baseline row.
	 *
	 * The unique identity index on core_baseline.item_hash is what stops a
	 * second row for one logical identity; the endpoint must then fail loudly
	 * (503 arm_baseline_add_failed) rather than report a fictitious 201, and it
	 * must leave the existing row — and its provenance — untouched. The
	 * modeled engine rejection (mode 'duplicate', i.e. the real 1062 outcome)
	 * is injected because the wpdb double does not itself enforce the unique
	 * index on arm_core_baseline.
	 */
	public function test_duplicate_identity_add_is_refused_without_second_row_or_overlay(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );

		$first = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'editor',
				'is_core'      => false,
				'source_label' => 'manual:first assertion',
			) )
		);
		$this->assertInstanceOf( \WP_REST_Response::class, $first );
		$this->assertSame( 201, $first->get_status() );
		$this->assertCount( 1, $this->baseline_rows(), 'Precondition: one baseline row for this identity.' );

		$before = $this->baseline_rows();

		// The engine rejects the second insert for the same item_hash (1062).
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = 'duplicate';

		$second = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'editor',
				'is_core'      => true,
				'source_label' => 'manual:conflicting assertion',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $second, 'A refused duplicate is never reported as a created entry.' );
		$this->assertSame( 503, $second->get_error_status() );
		$this->assertSame( 'arm_baseline_add_failed', $second->get_error_code() );

		$this->assertCount( 1, $this->baseline_rows(), 'No second row for the same identity.' );
		$this->assertSame( $before, $this->baseline_rows(), 'The existing row is not rewritten or re-adopted.' );
	}

	/** AF-01: a manual add for an item that is NOT registered records the baseline row but invents no attribution. */
	public function test_add_entry_for_unregistered_item_creates_no_attribution(): void {
		$response = AttributionController::add_baseline_entry(
			$this->request( array(
				'item_type'    => 'role',
				'item_key'     => 'legacy_role_gone',
				'is_core'      => false,
				'source_label' => 'manual:removed long ago',
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertCount( 1, $this->baseline_rows() );
		$this->assertCount( 0, (array) $GLOBALS['arm_test_attribution_db'], 'Nothing is invented for unregistered items.' );
	}

	/**
	 * AF-02: a recognized override label locks manual provenance on the
	 * matching attribution row (kept from Phase 1's override contract).
	 */
	public function test_override_with_recognized_label_records_manual_provenance(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
		);

		$response = AttributionController::override_baseline_entry(
			$this->request( array(
				'id'      => 1,
				'is_core' => false,
				'source'  => 'plugin:acme',
			) )
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'success' => true ), $response->get_data(), 'Response shape: {success:true}.' );

		$row = null;
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $attr ) {
			if ( 'role' === $attr['item_type'] && 'editor' === $attr['item_key'] ) {
				$row = $attr;
			}
		}
		$this->assertNotNull( $row );
		$this->assertSame( 'plugin', $row['source_type'] );
		$this->assertSame( 'plugin:acme', $row['source_name'] );
		$this->assertSame( 'high', $row['confidence'] );
		$this->assertSame( 'manual_override', $row['resolved_by_layer'] );
		$this->assertSame( 1, (int) $row['is_manually_overridden'] );
	}

	/** AF-02 regression: an invalid override label is rejected BEFORE any write. */
	public function test_override_with_invalid_label_rejects_and_writes_nothing(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id' => 51,
				'item_type' => 'role',
				'item_key' => 'editor',
				'role_key' => null,
				'item_hash' => \SynergyRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
				'source_type' => 'core',
				'source_name' => 'core',
				'confidence' => 'medium',
				'resolved_by_layer' => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);

		$response = AttributionController::override_baseline_entry(
			$this->request( array(
				'id'      => 1,
				'is_core' => false,
				'source'  => 'whatever the admin typed',
			) )
		);

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_status() );
		$this->assertSame( 'arm_invalid_label', $response->get_error_code() );

		$this->assertCount( 0, (array) $GLOBALS['arm_test_updates'], 'No row is touched by a rejected override.' );
		$row = $GLOBALS['arm_test_attribution_db'][0];
		$this->assertSame( 'core', $row['source_type'], 'The existing row is untouched.' );
		$this->assertSame( 0, (int) $row['is_manually_overridden'] );
	}

	/** Contract: empty label + a CORE assertion defaults to the bare 'core' provenance; empty label + non-core is refused. */
	public function test_override_empty_label_semantics(): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'role', 'item_key' => 'partner_admin', 'role_key' => null, 'is_core' => 0 ),
		);

		$core_ok = AttributionController::override_baseline_entry(
			$this->request( array( 'id' => 1, 'is_core' => true, 'source' => '' ) )
		);
		$this->assertInstanceOf( \WP_REST_Response::class, $core_ok );
		$this->assertSame( 200, $core_ok->get_status() );

		$non_core_refused = AttributionController::override_baseline_entry(
			$this->request( array( 'id' => 2, 'is_core' => false, 'source' => '' ) )
		);
		$this->assertInstanceOf( \WP_Error::class, $non_core_refused );
		$this->assertSame( 400, $non_core_refused->get_error_status() );
		$this->assertSame( 'arm_invalid_label', $non_core_refused->get_error_code() );
	}

	// -------------------------------------------------------------------
	// WP-6B (DATA-006): the override endpoint may never report success for
	// an operation whose persistence did not provably land. Pre-fix,
	// force_override_attribution() ignored the attribution update result
	// and the insert path was believed on faith — a silently failed
	// projection still returned 200 {success:true}, desynchronizing the
	// baseline and the attribution table. Each failing leg now returns
	// failure to the controller, which answers 500 arm_override_failed.
	// -------------------------------------------------------------------

	private function seed_overridable_baseline( int $id ): void {
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => $id, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id' => 51,
				'item_type' => 'role',
				'item_key' => 'editor',
				'role_key' => null,
				'item_hash' => \SynergyRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
				'source_type' => 'core',
				'source_name' => 'core',
				'confidence' => 'medium',
				'resolved_by_layer' => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
		);
	}

	private function override_request( int $id ): \WP_REST_Request {
		return $this->request( array( 'id' => $id, 'is_core' => false, 'source' => 'plugin:acme' ) );
	}

	private function attribution_row(): array {
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $attr ) {
			if ( 'role' === $attr['item_type'] && 'editor' === $attr['item_key'] ) {
				return $attr;
			}
		}
		$this->fail( 'attribution row missing' );
	}

	/**
	 * DATA-006 (1/3): a nonexistent baseline ID is a failure, never a fake
	 * success. AUD-05/AUD-16 map a missing target to 404 (missing resource),
	 * not to a 500 internal failure — the two causes stay distinguishable.
	 */
	public function test_override_nonexistent_baseline_id_is_failure_not_success(): void {
		$this->seed_overridable_baseline( 1 );

		$response = AttributionController::override_baseline_entry( $this->override_request( 7 ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_baseline_not_found', $response->get_error_code() );
		$this->assertSame( 404, $response->get_error_status() );

		// Nothing was written for a phantom request.
		$this->assertCount( 0, (array) $GLOBALS['arm_test_updates'], 'No baseline or attribution write was attempted for a nonexistent id.' );
		$this->assertSame( 'core', $this->attribution_row()['source_type'] );
	}

	/** DATA-006 (2/3): a failed baseline-table update is a failure response, and the attribution row stays untouched. */
	public function test_override_baseline_update_failure_reports_failure(): void {
		$this->seed_overridable_baseline( 1 );
		$GLOBALS['arm_test_wpdb_update_result'] = false; // The baseline write fails (one-shot, consumed there).

		$response = AttributionController::override_baseline_entry( $this->override_request( 1 ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_override_failed', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );

		// The projection leg never ran: the attribution row must be untouched.
		$row = $this->attribution_row();
		$this->assertSame( 'core', $row['source_type'], 'No half-applied override downstream of a failed baseline write.' );
		$this->assertSame( 0, (int) $row['is_manually_overridden'] );
	}

	/**
	 * DATA-006 (3/3): when the attribution projection write FAILS after the
	 * baseline write succeeded, the endpoint must report failure AND the
	 * inconsistent state must be honestly observable: the baseline leg did
	 * land (journaled update) while the attribution row was refused.
	 * The operation is deliberately NOT claimed atomic: the endpoint
	 * returns 500 so the operator retries; the retry is idempotent (the
	 * baseline update writes the same values, the projection re-attempts).
	 */
	public function test_projection_failure_after_baseline_success_reports_failure(): void {
		$this->seed_overridable_baseline( 1 );
		$GLOBALS['arm_test_wpdb_fail_next_attribution_update'] = true; // The projection leg fails.

		$response = AttributionController::override_baseline_entry( $this->override_request( 1 ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_override_failed', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );

		// Honest partial-write visibility: the baseline leg was attempted
		// (a real DB would have applied it) and the attribution row is
		// unchanged — exactly one leg landed before the failure.
		$baseline_writes = 0;
		foreach ( (array) $GLOBALS['arm_test_updates'] as $u ) {
			if ( false !== strpos( (string) $u['table'], 'arm_core_baseline' ) ) {
				$baseline_writes++;
			}
		}
		$this->assertSame( 1, $baseline_writes, 'The baseline leg DID run before the projection failed (not atomic, not hidden).' );
		$row = $this->attribution_row();
		$this->assertSame( 'core', $row['source_type'], 'The refused projection must not have mutated the attribution row.' );
		$this->assertSame( 0, (int) $row['is_manually_overridden'] );
	}

	/**
	 * DATA-006 (insert path): when NO attribution row exists yet, the
	 * projection inserts one — and only a PROVABLE post-insert re-read
	 * counts as success. A failed insert (or a row that still cannot be
	 * re-read) is a failure, not a fictitious 200.
	 */
	public function test_projection_insert_failure_reports_failure(): void {
		// Baseline exists; NO attribution row for the item.
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
		);
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true; // The attribution insert fails.

		$response = AttributionController::override_baseline_entry( $this->override_request( 1 ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 'arm_override_failed', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_status() );
		$this->assertCount( 0, (array) $GLOBALS['arm_test_attribution_db'], 'No invented row for a failed projection.' );
	}
}
