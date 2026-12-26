<?php
/**
 * WP-6B (DATA-008): snapshot persistence + snapshot-diff honesty tests.
 *
 * Contracts enforced here (SnapshotManager):
 *  - Every before/after lifecycle hook persists its snapshot row in the
 *    snapshots store; the store's own failure paths are diagnosable, not
 *    silently discarded:
 *    * a failed "after" insert defers finalization (the pending transient
 *      survives, the diff is NOT computed) and logs the gap;
 *    * a missing pending "before" state (e.g. activation that skipped the
 *      early hook) stays fail-open BY DESIGN but is no longer SILENT: the
 *      diagnostic logs that no diff could be computed for the event.
 *  - ARM's own activation events are never snapshotted (no useful signal).
 *  - diff_states is the pure semantics engine for added/removed roles and
 *    capabilities and is pinned against exact shapes (the evidence-chain
 *    consumers depend on these keys).
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Tracking\SnapshotManager;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/IpHelper.php';
require_once dirname(__DIR__, 2) . '/src/Rules/RuleRepository.php';
require_once dirname(__DIR__, 2) . '/src/Audit/AuditLogger.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/SnapshotManager.php';

class SnapshotManagerTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_snapshot_db'] = array();
		$GLOBALS['wpdb']                 = new \ARMTests\ARMTestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	/** Captures error_log output for the duration of $callback (RuleEngineStorageFailureTest pattern). */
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

	private function transient_key( string $plugin, string $event ): string {
		return SnapshotManager::PENDING_SNAPSHOT_TRANSIENT . md5( $plugin . $event );
	}

	private function snapshot_types(): array {
		$types = array();
		foreach ( (array) $GLOBALS['arm_test_snapshot_db'] as $row ) {
			$types[] = $row['snapshot_type'];
		}
		return $types;
	}

	/** A role/caps state change between before and after simulate the plugin's effect. */
	private function state_change(): void {
		// Add a new role as the activated plugin would.
		$GLOBALS['arm_test_wp_roles']['plugin_customer'] = array( 'name' => 'Customer', 'capabilities' => array( 'read' => true ) );
	}

	public function test_before_and_after_hooks_persist_both_snapshots_and_diff_fires(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array( 'name' => 'Editor', 'capabilities' => array( 'read' => true ) );
		$plugin = 'acme/acme.php';

		SnapshotManager::before_plugin_activate( $plugin, false );

		// The "before" state is stored BOTH in the transient and permanently.
		$this->assertSame(
			array( 'editor' => array( 'read' => true ) ),
			get_transient( $this->transient_key( $plugin, 'activate' ) ),
			'The pending "before" snapshot is stashed for the same request lifecycle.'
		);
		$this->assertSame( array( 'before' ), $this->snapshot_types() );

		$this->state_change();
		SnapshotManager::after_plugin_activate( $plugin, false );

		// Both legs landed; the transient was consumed.
		$this->assertSame( array( 'before', 'after' ), $this->snapshot_types() );
		$this->assertFalse( get_transient( $this->transient_key( $plugin, 'activate' ) ), 'One-shot transient is deleted after finalization.' );

		// The persisted rows carry the exact states (audit evidence).
		$rows = (array) $GLOBALS['arm_test_snapshot_db'];
		$this->assertSame( $plugin, $rows[0]['trigger_plugin'] );
		$this->assertSame( 'activate', $rows[0]['trigger_event'] );
		$this->assertStringContainsString( 'plugin_customer', (string) $rows[1]['roles_data'], 'The after snapshot records the post-activation state.' );
	}

	public function test_missing_before_state_is_diagnosed_not_silent(): void {
		// No before_plugin_activate() ever ran (e.g. WP-CLI activation path
		// skipping the early hook).
		$GLOBALS['arm_test_wp_roles']['editor'] = array( 'name' => 'Editor', 'capabilities' => array( 'read' => true ) );

		$log = $this->capture_error_log( function (): void {
			SnapshotManager::after_plugin_activate( 'acme/acme.php', false );
		} );

		// The "after" state is still persisted honestly.
		$this->assertSame( array( 'after' ), $this->snapshot_types() );

		// DATA-008: the gap is diagnosed, not silent.
		$this->assertStringContainsString( 'no pending "before" snapshot', $log );
		$this->assertStringContainsString( 'acme/acme.php', $log );
	}

	public function test_failed_after_snapshot_insert_defers_processing_diagnosed(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array( 'name' => 'Editor', 'capabilities' => array( 'read' => true ) );
		$plugin = 'acme/acme.php';
		SnapshotManager::before_plugin_activate( $plugin, false );
		$this->state_change();

		// The "after" insert fails (one-shot injection, same convention as
		// the other write-failure flags).
		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		$log = $this->capture_error_log( function () use ( $plugin ): void {
			SnapshotManager::after_plugin_activate( $plugin, false );
		} );

		// The gap is diagnosable.
		$this->assertStringContainsString( 'failed to persist the after snapshot', $log );

		// Finalization did NOT proceed: no "after" row landed, the pending
		// transient survives for a later finalize attempt.
		$this->assertSame( array( 'before' ), $this->snapshot_types() );
		$this->assertNotFalse(
			get_transient( $this->transient_key( $plugin, 'activate' ) ),
			'The pending "before" state outlives the failed finalization.'
		);
	}

	public function test_arm_self_activation_is_never_snapshotted(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array( 'name' => 'Editor', 'capabilities' => array( 'read' => true ) );

		SnapshotManager::before_plugin_activate( 'synergy-role-manager/synergy-role-manager.php', false );
		SnapshotManager::after_plugin_activate( 'synergy-role-manager/synergy-role-manager.php', false );

		$this->assertSame( array(), (array) $GLOBALS['arm_test_snapshot_db'], 'ARM itself never produces snapshot rows.' );
		$this->assertSame( array(), (array) $GLOBALS['arm_test_transients'], 'And no pending transient is stashed either.' );
	}

	public function test_diff_states_precompute_exact_shapes(): void {
		// Pure-function pin on the evidence-chain producer.
		$before = array(
			'editor' => array( 'read' => true, 'edit_posts' => true ),
		);
		$after = array(
			'editor'          => array( 'read' => true, 'new_cap' => true ),
			'plugin_customer' => array( 'read' => true ),
		);

		$diff = SnapshotManager::diff_states( $before, $after );

		$this->assertSame( array( 'plugin_customer' ), $diff['added_roles'] );
		$this->assertSame( array(), $diff['removed_roles'] );
		// A NEW role's capabilities are individually reported as added caps
		// for that role (batch order: role keys in $after order).
		$this->assertSame(
			array(
				array( 'role' => 'editor', 'cap' => 'new_cap' ),
				array( 'role' => 'plugin_customer', 'cap' => 'read' ),
			),
			$diff['added_caps']
		);
		$this->assertSame( array( array( 'role' => 'editor', 'cap' => 'edit_posts' ) ), $diff['removed_caps'] );
	}

	/**
	 * SRM-1115-020: diff_states must compare capability VALUES, not key
	 * presence alone. absent->false is not a grant, false->true is an
	 * addition, true->false is a removal, and true->absent is a removal
	 * while false->absent is not.
	 */
	public function test_diff_states_compares_capability_values(): void {
		$before = array(
			'reviewer' => array(
				'read'           => true,
				'edit_posts'     => true,
				'publish_posts'  => false,
				'denied_future'  => false,
			),
		);
		$after = array(
			'reviewer' => array(
				'read'           => true,
				'edit_posts'     => false,
				'publish_posts'  => true,
				'added_future'   => false,
				'granted_new'    => true,
			),
		);

		$diff = SnapshotManager::diff_states( $before, $after );

		$this->assertSame( array(), $diff['added_roles'] );
		$this->assertSame( array(), $diff['removed_roles'] );
		$this->assertSame(
			array(
				array( 'role' => 'reviewer', 'cap' => 'publish_posts' ),
				array( 'role' => 'reviewer', 'cap' => 'granted_new' ),
			),
			$diff['added_caps'],
			'false->true and a new truthy cap are additions; absent->false is NOT added.'
		);
		$this->assertSame(
			array(
				array( 'role' => 'reviewer', 'cap' => 'edit_posts' ),
			),
			$diff['removed_caps'],
			'true->false is a removal; false->absent is NOT a removal.'
		);
	}

	public function test_plugin_label_extracts_directory_component(): void {
		$this->assertSame( 'acme', SnapshotManager::plugin_label( 'acme/acme.php' ) );
		$this->assertSame( 'standalone.php', SnapshotManager::plugin_label( 'standalone.php' ) );
	}
}
