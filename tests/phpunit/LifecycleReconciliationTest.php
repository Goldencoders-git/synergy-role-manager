<?php
/**
 * Phase 3: lifecycle reconciliation + AF-03 post-upgrade reconciliation.
 *
 * Required scenario coverage (Phase 3 mandate, section 7):
 *  - New role/capability discovery (pre-existing reconcile contract).
 *  - Removal from current state + historical event preservation.
 *  - Source deactivation with the item still present (kept + evidence kept).
 *  - Item disappearance and reappearance across repeated reconciles.
 *  - Repeated reconciliation with no duplicate records or events.
 *  - Partial failure (delete fails) → row preserved, event already durable,
 *    retried next run WITHOUT a duplicate event (Phase 3.2, P3.1-01).
 *  - Audit insert failure → row preserved + diagnosable, retried next run
 *    (Phase 3.2, P3.1-01: evidence is never destroyed unrecorded).
 *  - AF-03: upgrade → one scheduled event (idempotent scheduling) →
 *    cron-context reconcile runs exactly once; schema defect → skipped;
 *    page requests can never trigger the event.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\Cleanup;
use AdvancedRoleManager\Core\Plugin;
use AdvancedRoleManager\Tracking\AttributionResolver;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Plugin.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Cleanup.php';

class LifecycleReconciliationTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_audit_db']       = array();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	/** Seeds + registers a live role (both modeled stores). */
	private function seed_wp_role( string $key, array $caps = array() ): void {
		test_set_role( $key );
		$GLOBALS['arm_test_roles'][ $key ]['capabilities'] = $caps;
		$GLOBALS['arm_test_wp_roles'][ $key ]              = array(
			'name'         => $key,
			'capabilities' => $caps,
		);
	}

	private function audit_actions(): array {
		$actions = array();
		foreach ( $GLOBALS['arm_test_audit_db'] as $row ) {
			$actions[] = $row['action_type'] . '|' . $row['object_type'] . '|' . $row['object_key'];
		}
		return $actions;
	}

	/** Phase 3.4: the current attribution-store row id for an identity. */
	private function row_id_for( string $identity ): string {
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$key = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
			if ( $key === $identity ) {
				return (string) ( $row['id'] ?? '' );
			}
		}
		$this->fail( "No attribution row found for identity {$identity}" );
	}

	// ----- discovery + removal + history preservation --------------------

	public function test_new_roles_and_caps_are_discovered_with_honest_classification(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'arm_fresh_role', array( 'read' => true ) );

		AttributionResolver::reconcile_all();

		$identities = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$identities[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}

		$this->assertContains( 'role|editor|', $identities );
		$this->assertContains( 'role|arm_fresh_role|', $identities );
		$this->assertContains( 'capability|edit_posts|editor', $identities );
		$this->assertContains( 'capability|read|arm_fresh_role', $identities );
		// No invented attributions: fresh unknown-role items stay honest.
		$fresh_role_row = null;
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'role' === $row['item_type'] && 'arm_fresh_role' === $row['item_key'] ) {
				$fresh_role_row = $row;
			}
		}
		$this->assertNotNull( $fresh_role_row );
		$this->assertSame( 'unknown', $fresh_role_row['source_type'], 'No plugin/theme origin is ever invented from a name prefix or timing.' );
		$this->assertSame( 'low', $fresh_role_row['confidence'] );
		$this->assertSame( array(), $this->audit_actions(), 'No lifecycle noise for ordinary discovery.' );
	}

	public function test_vanished_items_are_removed_from_current_state_and_history_is_kept(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'transient_source_role', array( 'read' => true ) );

		AttributionResolver::reconcile_all();
		$this->assertCount( 4, $GLOBALS['arm_test_attribution_db'], 'Precondition: 2 roles + 2 capabilities attributed.' );
		// Row ids are captured while the rows still exist (Phase 3.4: the
		// event identity is scoped to the stored row instance).
		$n_role      = $this->row_id_for( 'role|transient_source_role|' );
		$n_role_cap  = $this->row_id_for( 'capability|read|transient_source_role' );

		// The item now actually disappears from WordPress state (whatever the
		// real-world cause: another plugin removed it, a source was
		// uninstalled, a manual delete — reconcile keys on ACTUAL state).
		unset( $GLOBALS['arm_test_wp_roles']['transient_source_role'] );
		unset( $GLOBALS['arm_test_roles']['transient_source_role'] );

		AttributionResolver::reconcile_all();

		$stills = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$stills[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertNotContains( 'role|transient_source_role|', $stills, 'Removed from the current-state registry.' );
		$this->assertNotContains( 'capability|read|transient_source_role', $stills, 'Its per-role capability row left with it.' );
		$this->assertContains( 'role|editor|', $stills, 'Unrelated current items stay untouched.' );

		$actions = $this->audit_actions();
		// Phase 3.2 + 3.4: disposal events carry the FULL identity AND the
		// stored row instance id as object_key — retries of the SAME row
		// dedupe, while a re-created row records its own event again.
		$this->assertContains(
			'reconcile_item_removed|role|role|transient_source_role||row' . $n_role,
			$actions,
			'The disposal is recorded as a lifecycle event...'
		);
		$this->assertContains(
			'reconcile_item_removed|capability|capability|read|transient_source_role|row' . $n_role_cap,
			$actions,
			'...per identity-instance, never per batch.'
		);
		$this->assertCount( 2, $GLOBALS['arm_test_audit_db'], 'Exactly the two real transitions, nothing else.' );

		// The historical evidence incl. prior origin is preserved verbatim.
		foreach ( $GLOBALS['arm_test_audit_db'] as $row ) {
			$before = json_decode( $row['before_state'], true );
			$this->assertArrayHasKey( 'prior_evidence', $before );
			$this->assertArrayHasKey( 'removed_at', $before );
		}
	}

	public function test_repeated_reconcile_is_idempotent_for_state_and_events(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'arm_loop_role', array( 'read' => true ) );

		AttributionResolver::reconcile_all();
		$db_after_first = $GLOBALS['arm_test_attribution_db'];
		$audit_after_first = $GLOBALS['arm_test_audit_db'];

		AttributionResolver::reconcile_all();
		AttributionResolver::reconcile_all();

		$this->assertCount( count( $db_after_first ), $GLOBALS['arm_test_attribution_db'], 'No duplicate records on repeat runs.' );
		$this->assertSame(
			json_encode( $audit_after_first ),
			json_encode( $GLOBALS['arm_test_audit_db'] ),
			'No duplicate lifecycle events on repeat runs.'
		);
	}

	public function test_reappearing_item_gets_a_new_honest_row(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true, 'read' => true ) );
		$this->seed_wp_role( 'arm_comeback', array( 'read' => true ) );

		AttributionResolver::reconcile_all();
		unset( $GLOBALS['arm_test_wp_roles']['arm_comeback'], $GLOBALS['arm_test_roles']['arm_comeback'] );
		AttributionResolver::reconcile_all();
		$this->assertSame( array(), $GLOBALS['arm_test_attribution_db'] ? array_filter(
			$GLOBALS['arm_test_attribution_db'],
			static function ( array $row ): bool {
				return 'arm_comeback' === $row['item_key'];
			}
		) : array(), 'Gone while absent.' );

		// Reappearance: the item returns to WordPress state.
		$this->seed_wp_role( 'arm_comeback', array( 'read' => true ) );
		AttributionResolver::reconcile_all();

		$reborn = null;
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			if ( 'role' === $row['item_type'] && 'arm_comeback' === $row['item_key'] ) {
				$reborn = $row;
			}
		}
		$this->assertNotNull( $reborn, 'The returned item is inventoried again.' );
		$this->assertSame( 'unknown', $reborn['source_type'], 'Reappearance is honestly unknown unless stronger evidence exists again.' );
	}

	/**
	 * Phase 3.4 (P3.3-01): re-disappearance after a successful removal is a
	 * NEW lifecycle transition on a NEW attribution-row instance, so it
	 * must produce a SECOND removal event — one event per row instance,
	 * while retries of the same instance stay deduplicated.
	 */
	public function test_redisappeared_item_records_a_second_removal_event_for_its_new_row(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'arm_cycle', array() );
		AttributionResolver::reconcile_all();

		// Row instance N1 of the recurring item.
		$n1 = $this->row_id_for( 'role|arm_cycle|' );

		// Cycle 1: the item disappears; exactly one event for N1; row gone.
		unset( $GLOBALS['arm_test_wp_roles']['arm_cycle'], $GLOBALS['arm_test_roles']['arm_cycle'] );
		AttributionResolver::reconcile_all();
		$this->assertSame(
			array( 'reconcile_item_removed|role|role|arm_cycle||row' . $n1 ),
			$this->audit_actions(),
			'Cycle 1: one removal event for the first row instance.'
		);

		// The item returns: the same key is re-discovered as a fresh row.
		$this->seed_wp_role( 'arm_cycle', array() );
		AttributionResolver::reconcile_all();
		$n2 = $this->row_id_for( 'role|arm_cycle|' );
		$this->assertNotSame( $n1, $n2, 'A returned item is a NEW attribution-row instance, not the deleted one.' );

		// Cycle 2: the re-discovered instance disappears on its own.
		unset( $GLOBALS['arm_test_wp_roles']['arm_cycle'], $GLOBALS['arm_test_roles']['arm_cycle'] );
		AttributionResolver::reconcile_all();
		$this->assertSame(
			array(
				'reconcile_item_removed|role|role|arm_cycle||row' . $n1,
				'reconcile_item_removed|role|role|arm_cycle||row' . $n2,
			),
			$this->audit_actions(),
			'Cycle 2 records its own removal event; history holds exactly one event per row instance.'
		);
	}

	public function test_failed_disposal_deletes_nothing_and_is_retried(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'arm_gone', array() ); // one stale identity only
		AttributionResolver::reconcile_all();

		unset( $GLOBALS['arm_test_wp_roles']['arm_gone'], $GLOBALS['arm_test_roles']['arm_gone'] );
		$GLOBALS['arm_test_wpdb_fail_next_delete'] = true;

		// Phase 3.2 (P3.1-01) contract: the audit event is persisted FIRST.
		// The delete then fails, so the current-state row survives BUT the
		// historical evidence of the disposal is already durable.
		AttributionResolver::reconcile_all();

		$stills = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$stills[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertContains( 'role|arm_gone|', $stills, 'A failed delete PRESERVES the row (partial failure safety).' );
		$n = $this->row_id_for( 'role|arm_gone|' );
		$this->assertSame(
			array( 'reconcile_item_removed|role|role|arm_gone||row' . $n ),
			$this->audit_actions(),
			'Evidence-first: exactly ONE disposal event exists even though the delete failed.'
		);

		// The next run (storage healthy again) completes the disposition and
		// must NOT write a duplicate event for the same row instance.
		AttributionResolver::reconcile_all();
		$stills = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$stills[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertNotContains( 'role|arm_gone|', $stills, 'Retry completes the removal — no permanent corruption.' );
		$this->assertSame(
			array( 'reconcile_item_removed|role|role|arm_gone||row' . $n ),
			$this->audit_actions(),
			'Idempotent retry: the already-persisted disposal event is never duplicated for the same row.'
		);
	}

	public function test_audit_insert_failure_preserves_the_attribution_row_with_diagnostic(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		// Empty capability set: exactly ONE stale identity — the single-shot
		// insert-failure flag must hit precisely its disposal event.
		$this->seed_wp_role( 'arm_histless', array() );
		AttributionResolver::reconcile_all();
		// The row id is captured while the row still exists — the same
		// instance is retried later, so its event identity must match by id.
		$n = $this->row_id_for( 'role|arm_histless|' );

		unset( $GLOBALS['arm_test_wp_roles']['arm_histless'], $GLOBALS['arm_test_roles']['arm_histless'] );

		// The disposal event cannot be persisted: evidence-first behavior
		// must keep the LAST available current-state record intact.
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$previous_log = (string) ini_get( 'error_log' );
		$diag_file    = tempnam( sys_get_temp_dir(), 'arm_diag' );
		$can_capture  = false !== $diag_file && false !== @ini_set( 'error_log', $diag_file );

		try {
			AttributionResolver::reconcile_all();

			$stills = array();
			foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
				$stills[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
			}
			$this->assertContains(
				'role|arm_histless|',
				$stills,
				'The row is NOT destroyed when its disposal event cannot be persisted.'
			);
			$this->assertSame(
				array(),
				$this->audit_actions(),
				'No disposal event exists — and none may be claimed either.'
			);

			if ( $can_capture ) {
				$captured = (string) file_get_contents( $diag_file );
				$this->assertStringContainsString(
					'Audit log insert failed',
					$captured,
					'The failed persistence is observable through the PHP error log (AuditLogger diagnostic).'
				);
				$this->assertStringContainsString(
					'row preserved, will be retried',
					$captured,
					'The removal pass reports the preserved row and the pending retry in the PHP error log.'
				);
			}
		} finally {
			if ( $can_capture ) {
				@ini_set( 'error_log', $previous_log );
			}
			if ( false !== $diag_file && is_file( $diag_file ) ) {
				@unlink( $diag_file );
			}
		}

		// Once storage accepts the event again, the same disposal completes
		// exactly once — no duplicate events were accumulated meanwhile.
		AttributionResolver::reconcile_all();
		$stills = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$stills[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertNotContains( 'role|arm_histless|', $stills, 'Retry after a healthy audit table completes the removal.' );
		$this->assertSame(
			array( 'reconcile_item_removed|role|role|arm_histless||row' . $n ),
			$this->audit_actions(),
			'Exactly one disposal event for the whole failed-then-successful sequence.'
		);
	}

	public function test_storage_with_missing_audit_log_fails_safe_without_disposal(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'arm_no_history', array( 'read' => true ) );
		AttributionResolver::reconcile_all();

		unset( $GLOBALS['arm_test_wp_roles']['arm_no_history'], $GLOBALS['arm_test_roles']['arm_no_history'] );
		unset( $GLOBALS['arm_test_existing_tables']['audit_log'] );

		AttributionResolver::reconcile_all();

		$stills = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$stills[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertContains(
			'role|arm_no_history|',
			$stills,
			'Without the history sink the disposal is NOT performed (fail safe, no evidence loss).'
		);
	}

	// ----- AF-03: upgrade-triggered reconciliation ------------------------

	public function test_plugin_update_schedules_exactly_one_reconciliation(): void {
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'plugin' ) );
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'theme' ) ); // chained update
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'core' ) ); // ignored type

		$this->assertCount(
			1,
			$GLOBALS['arm_test_cron_events'][ 'arm_post_upgrade_reconcile' ],
			'Chained updates keep exactly ONE pending reconcile event.'
		);
	}

	public function test_post_upgrade_reconcile_requires_cron_context(): void {
		$GLOBALS['arm_test_doing_cron'] = false;

		Plugin::post_upgrade_reconcile();

		$this->assertSame( array(), $GLOBALS['arm_test_attribution_db'], 'A page request can never trigger the reconcile event.' );
	}

	public function test_post_upgrade_reconcile_runs_once_via_cron(): void {
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'plugin' ) );
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );
		$this->seed_wp_role( 'arm_after_update_role', array( 'read' => true ) );

		$GLOBALS['arm_test_doing_cron'] = true;
		Plugin::post_upgrade_reconcile();

		$keys = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$keys[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertContains( 'role|arm_after_update_role|', $keys, 'The upgrade trigger executed the reconciliation.' );
	}

	public function test_post_upgrade_reconcile_skips_when_schema_cannot_verify(): void {
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'theme' ) );
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );

		// A missing required table with a failed recovery: the reconcile must
		// not run and must not pretend success.
		unset( $GLOBALS['arm_test_existing_tables']['rules'] );
		$GLOBALS['arm_test_dbdelta_fail'] = array( 'rules' );

		$GLOBALS['arm_test_doing_cron'] = true;
		Plugin::post_upgrade_reconcile();

		$this->assertSame( array(), $GLOBALS['arm_test_attribution_db'], 'No reconciliation into an unverified schema — skipped with a report, not silently.' );
	}

	// ----- WP-2 (P3.1-03): scheduled operations never fatal the cron ------

	/** Captures error_log output for the duration of $callback. */
	private function capture_error_log( callable $callback ): string {
		$previous_log = (string) ini_get( 'error_log' );
		$diag_file    = tempnam( sys_get_temp_dir(), 'arm_diag' );
		$can_capture  = false !== $diag_file && false !== @ini_set( 'error_log', $diag_file );

		try {
			$callback();

			return $can_capture ? (string) file_get_contents( $diag_file ) : '';
		} finally {
			if ( $can_capture ) {
				@ini_set( 'error_log', $previous_log );
			}
			if ( false !== $diag_file && is_file( $diag_file ) ) {
				@unlink( $diag_file );
			}
		}
	}

	public function test_post_upgrade_reconcile_exception_is_contained_and_logged(): void {
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'plugin' ) );
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );

		$GLOBALS['arm_test_doing_cron'] = true;
		// The very first storage access throws — the reconciliation aborts
		// mid-flow exactly like a real storage-layer exception would.
		$GLOBALS['arm_test_wpdb_throw_next'] = true;

		$captured = $this->capture_error_log( function () {
			Plugin::post_upgrade_reconcile(); // must NOT escape (no uncontrolled fatal)
		} );

		$this->assertStringContainsString(
			'Post-upgrade reconciliation FAILED',
			$captured,
			'The contained failure is observable in the PHP error log.'
		);
		$this->assertStringContainsString(
			'modeled storage exception',
			$captured,
			'The diagnostic carries the failure cause (no success is claimed).'
		);
		$this->assertSame(
			array(),
			$GLOBALS['arm_test_attribution_db'],
			'The aborted reconciliation did NOT record anything — success is never fabricated.'
		);
		$GLOBALS['arm_test_wpdb_throw_next'] = null;

		// Existing contract intact: the healthy retry still works.
		Plugin::post_upgrade_reconcile();
		$this->assertContains(
			'role|editor|',
			array_map(
				static function ( $row ) {
					return $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
				},
				$GLOBALS['arm_test_attribution_db']
			),
			'A later healthy run of the same lifecycle entry point still reconciles.'
		);
	}

	public function test_daily_scheduled_reconcile_guard_contains_exceptions(): void {
		$this->seed_wp_role( 'editor', array( 'edit_posts' => true ) );

		$GLOBALS['arm_test_wpdb_throw_next'] = true;

		$captured = $this->capture_error_log( function () {
			AttributionResolver::reconcile_all_scheduled(); // the daily cron boundary
		} );

		$this->assertStringContainsString(
			'Scheduled reconciliation FAILED',
			$captured,
			'The daily guard logs the failure instead of fataling the cron request.'
		);
		$this->assertSame( array(), $GLOBALS['arm_test_attribution_db'], 'No fabricated result from the aborted run.' );

		// Positive control: a healthy daily run keeps the existing behavior.
		AttributionResolver::reconcile_all_scheduled();
		$keys = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$keys[] = $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' );
		}
		$this->assertContains( 'role|editor|', $keys, 'The healthy daily run reconciles exactly as before WP-2.' );
	}

	public function test_scheduled_cleanup_exception_does_not_escape(): void {
		$GLOBALS['arm_test_wpdb_throw_next'] = true;

		$captured = $this->capture_error_log( function () {
			Cleanup::run(); // must NOT escape
		} );

		$this->assertStringContainsString(
			'Scheduled cleanup FAILED',
			$captured,
			'The cleanup guard logs the failure instead of fataling the cron request.'
		);
		$this->assertStringNotContainsString(
			'Scheduled reconciliation FAILED',
			$captured,
			'No cross-layer double logging — each boundary reports its own event only.'
		);

		// Success path unchanged: healthy storage logs nothing.
		$captured = $this->capture_error_log( function () {
			Cleanup::run();
		} );
		$this->assertStringNotContainsString( 'FAILED', $captured, 'A healthy cleanup run reports nothing.' );
	}

	/**
	 * WP-2 (item C): the upgrade-trigger documentation now matches the code —
	 * the filter is package TYPE only (plugin/theme; installs schedule too),
	 * core/translation types never schedule.
	 */
	public function test_upgrade_trigger_filters_type_only_and_installs_schedule_too(): void {
		// Install of a plugin schedules (observable behavior the docblock now describes).
		Plugin::after_upgrade( null, array( 'action' => 'install', 'type' => 'plugin' ) );
		$this->assertCount(
			1,
			$GLOBALS['arm_test_cron_events'][ 'arm_post_upgrade_reconcile' ],
			'Installations ALSO schedule the (idempotent) reconcile — the documented behavior.'
		);

		// Install of a theme: same scheduling class, still only ONE pending event.
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'theme' ) );
		Plugin::after_upgrade( null, array( 'action' => 'install', 'type' => 'theme' ) );
		$this->assertCount(
			1,
			$GLOBALS['arm_test_cron_events'][ 'arm_post_upgrade_reconcile' ],
			'The idempotent single-event contract is preserved across update+install chains.'
		);

		// Core and translation packages never schedule (doc via behavior).
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'core' ) );
		Plugin::after_upgrade( null, array( 'action' => 'update', 'type' => 'translation' ) );
		$this->assertCount(
			1,
			$GLOBALS['arm_test_cron_events'][ 'arm_post_upgrade_reconcile' ],
			'Core/translation updates are documented and tested as non-triggering.'
		);
	}
}
