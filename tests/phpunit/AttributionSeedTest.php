<?php
/**
 * Regression tests for the Role Origins (source attribution) empty-page fix:
 *
 *  - Activator::activate() must seed the resolved attribution table right
 *    after capturing the core baseline (the manual test found the Role
 *    Origins page stayed empty on fresh installs until the daily cron or a
 *    manual reconcile ran).
 *  - AttributionResolver::maybe_populate_empty_table() must self-heal
 *    installs activated before that seeding existed, must classify from the
 *    Layer 3 baseline WITHOUT inventing attribution (baseline miss =>
 *    'unknown' / low confidence), must never overwrite manual overrides,
 *    and must be a no-op when the table is already populated or the site
 *    has no registered roles.
 *  - AttributionController::reconcile() must surface the self-heal
 *    on its REST read path.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Activator;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Tracking\AttributionResolver;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/Activator.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/AttributionController.php';

class AttributionSeedTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$this->reset_db_double();
	}

	private function reset_db_double(): void {
		$GLOBALS['arm_test_rules_db']       = [];
		$GLOBALS['arm_test_attribution_db'] = [];
		$GLOBALS['arm_test_baseline_db']    = [];
		$GLOBALS['arm_test_wp_roles']       = [];
		$GLOBALS['arm_test_options']        = [];
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
	}

	/**
	 * Two registered roles: one inside the Layer 3 baseline (should resolve
	 * to core/medium) and one that only exists now (must stay honest:
	 * unknown/low, never fabricated attribution).
	 */
	private function seed_roles_and_baseline(): void {
		$this->seed_roles_only();

		$GLOBALS['arm_test_baseline_db'] = [
			[ 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ],
			[ 'id' => 2, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'editor', 'is_core' => 1 ],
			[ 'id' => 3, 'item_type' => 'capability', 'item_key' => 'edit_posts', 'role_key' => 'editor', 'is_core' => 1 ],
		];
	}

	/** @return array Full rows from the resolved attribution table. */
	private function attributions(): array {
		return (array) AttributionResolver::get_all_attributions();
	}

	private function find_row( array $rows, string $item_type, string $item_key, ?string $role_key ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['item_type'] === $item_type
				&& $row['item_key'] === $item_key
				&& ( $row['role_key'] ?? null ) === $role_key ) {
				return $row;
			}
		}
		return null;
	}

	private function count_attribution_inserts(): int {
		$n = 0;
		foreach ( (array) ( $GLOBALS['arm_test_inserts'] ?? [] ) as $insert ) {
			if ( false !== strpos( (string) $insert['table'], 'arm_source_attribution' ) ) {
				++$n;
			}
		}
		return $n;
	}

	public function test_self_heal_seeds_empty_table_from_baseline_once(): void {
		$this->seed_roles_and_baseline();
		$this->assertSame( [], $this->attributions(), 'Precondition: table starts empty.' );

		$this->assertTrue( AttributionResolver::maybe_populate_empty_table(), 'First call on an empty table with registered roles must reconcile.' );

		$rows = $this->attributions();
		$this->assertCount( 5, $rows, '2 roles + editor(read, edit_posts) + subscriber(read) = 5 attribution rows.' );

		$editor_role = $this->find_row( $rows, 'role', 'editor', null );
		$this->assertNotNull( $editor_role );
		$this->assertSame( 'core', $editor_role['source_type'], 'Baseline hit resolves to core.' );
		$this->assertSame( 'medium', $editor_role['confidence'] );
		$this->assertSame( 'layer3_baseline', $editor_role['resolved_by_layer'] );
		// The reconsiled insert relies on the DB default (0); the column may
		// be absent from the insert payload depending on the layer used.
		$this->assertSame( 0, (int) ( $editor_role['is_manually_overridden'] ?? 0 ) );

		$subscriber_role = $this->find_row( $rows, 'role', 'subscriber', null );
		$this->assertNotNull( $subscriber_role );
		$this->assertSame( 'unknown', $subscriber_role['source_type'], 'Baseline miss must stay unknown, never attributed to a guessed plugin.' );
		$this->assertSame( 'unknown', ( $subscriber_role['source_name'] ?? '' ) === '' ? 'unknown' : ( $subscriber_role['source_name'] ?? '' ) );
		$this->assertSame( 'low', $subscriber_role['confidence'] );

		$editor_cap = $this->find_row( $rows, 'capability', 'edit_posts', 'editor' );
		$this->assertNotNull( $editor_cap );
		$this->assertSame( 'core', $editor_cap['source_type'] );

		$sub_cap = $this->find_row( $rows, 'capability', 'read', 'subscriber' );
		$this->assertNotNull( $sub_cap );
		$this->assertSame( 'unknown', $sub_cap['source_type'], 'The same cap held by two roles is attributed per (cap, role) pair.' );

		$this->assertSame( 5, $this->count_attribution_inserts() );

		$this->assertFalse( AttributionResolver::maybe_populate_empty_table(), 'Second call must be a no-op once the table is populated.' );
		$this->assertCount( 5, $this->attributions(), 'No duplicate rows on repeated self-heal.' );
		$this->assertSame( 5, $this->count_attribution_inserts(), 'No additional inserts on repeated self-heal.' );
	}

	public function test_self_heal_is_noop_when_table_already_populated(): void {
		$this->seed_roles_and_baseline();
		$GLOBALS['arm_test_attribution_db'] = [
			[
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'source_type'            => 'manual',
				'source_name'            => 'manual',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'manual_override',
				'is_manually_overridden' => 1,
			],
		];

		$this->assertFalse( AttributionResolver::maybe_populate_empty_table(), 'A populated table must never trigger reconciliation.' );
		$this->assertSame( 0, $this->count_attribution_inserts() );
		$this->assertCount( 1, $this->attributions(), 'Existing rows (including the manual override) are untouched.' );
		$this->assertSame( 1, (int) $this->find_row( $this->attributions(), 'role', 'editor', null )['is_manually_overridden'] );
	}

	public function test_self_heal_is_noop_when_no_roles_registered(): void {
		$this->assertFalse( AttributionResolver::maybe_populate_empty_table(), 'A genuinely empty site has nothing to attribute: empty state is correct.' );
		$this->assertSame( [], $this->attributions() );
		$this->assertSame( 0, $this->count_attribution_inserts() );
	}

	public function test_rest_reconcile_self_heals_and_is_idempotent(): void {
		$this->seed_roles_and_baseline();

		// AUD-18: the population work runs on the explicit reconcile action.
		$response = AttributionController::reconcile( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );

		$list = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $list->get_status() );
		$this->assertCount( 5, (array) $list->get_data(), 'The reconciled state must be visible instead of a permanent empty table.' );

		AttributionController::reconcile( new \WP_REST_Request() );
		$second = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertCount( 5, (array) $second->get_data(), 'Repeated reconciles do not duplicate rows.' );
		$this->assertSame( 5, $this->count_attribution_inserts() );
	}

	private function seed_roles_only(): void {
		test_set_wp_role( 'editor', [ 'read' => true, 'edit_posts' => true ] );
		test_set_wp_role( 'subscriber', [ 'read' => true ] );
	}

	public function test_activator_activate_seeds_baseline_and_attribution(): void {
		$this->seed_roles_only();
		$this->assertFalse( \get_option( 'arm_baseline_captured' ), 'Precondition: fresh install.' );

		Activator::activate();

		$this->assertCount( 5, $GLOBALS['arm_test_baseline_db'], 'capture_initial_baseline recorded the Layer 3 snapshot.' );
		$this->assertCount( 5, $this->attributions(), 'Activation now seeds the resolved attribution table (Role Origins no longer empty).' );
		$this->assertNotFalse( \get_option( 'arm_baseline_captured' ) );
		$this->assertNotEmpty( \get_option( 'arm_settings' ) );
		$this->assertArrayHasKey( 'backtrace_log_retention_days', \get_option( 'arm_settings' ) );

		$editor_role = $this->find_row( $this->attributions(), 'role', 'editor', null );
		$this->assertNotNull( $editor_role );
		$this->assertSame( 'core', $editor_role['source_type'] );

		// Re-activation (deactivate/reactivate cycle) must be idempotent: the
		// one-time baseline is never recaptured and the seeded table neither
		// grows nor distinguishes from the first pass.
		Activator::activate();
		$this->assertCount( 5, $GLOBALS['arm_test_baseline_db'], 'Baseline is captured exactly once, even across reactivations.' );
		$this->assertCount( 5, $this->attributions(), 'Seeding on reactivation stays idempotent.' );
	}

	public function test_activator_activate_on_reactivate_still_seeds_missing_rows(): void {
		// Simulate an install that was activated before the seeding fix:
		// baseline captured but the resolved table never populated. A legacy
		// activation starts from registered roles only - no pre-seeded fake.
		$this->seed_roles_only();
		$this->assertFalse( \get_option( 'arm_baseline_captured' ) );

		// Run the OLD activation behavior by hand: baseline only.
		\SynergyRoleManager\Tracking\CoreBaselineReference::capture_initial_baseline();
		\update_option( 'arm_baseline_captured', gmdate( 'Y-m-d H:i:s' ) );
		$this->assertCount( 0, $this->attributions(), 'Legacy activation left the attribution table empty.' );

		// Deactivate/reactivate with the fixed plugin: the seeding step runs.
		Activator::activate();
		$this->assertCount( 5, $this->attributions(), 'Reactivation self-heals the empty attribution table.' );
		$this->assertCount( 5, $GLOBALS['arm_test_baseline_db'], 'Baseline is not recaptured on reactivation.' );
	}

	/**
	 * SRM-1115-024: when schema verification fails, activation must skip
	 * reconciliation even if other tables (source_attribution) exist.
	 */
	public function test_activator_skips_reconciliation_when_schema_fails(): void {
		$this->seed_roles_only();
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'role', 'item_key' => 'subscriber', 'role_key' => null, 'is_core' => 1 ),
		);

		// Unset one required table and make dbDelta claim it was created
		// without creating it (verified schema check therefore fails), while
		// source_attribution remains modeled and writable.
		unset( $GLOBALS['arm_test_existing_tables']['backtrace_log'] );
		$GLOBALS['arm_test_dbdelta_fail'] = array( 'backtrace_log' );

		Activator::activate();

		$this->assertCount( 0, $this->attributions(), 'Reconciliation must be skipped on a failed schema check.' );
		$this->assertFalse(
			\get_option( \SynergyRoleManager\Core\Database::DB_VERSION_OPTION ),
			'The schema version must not advance after a failed schema check.'
		);
	}
}
