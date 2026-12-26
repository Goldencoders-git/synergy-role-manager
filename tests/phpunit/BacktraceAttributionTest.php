<?php
/**
 * Regression tests for AF-12: unresolved file paths and the literal
 * 'unknown' must never become protected high-confidence Layer 2 evidence.
 *
 * Before the fix: resolve_plugin_from_file() returned the truthy 'unknown'
 * for paths outside the plugin/theme/mu-plugin roots, which flowed through
 * record_mutation()'s truthy gate into apply_backtrace_hint() and was
 * stored as 'unknown' + 'high' + 'layer2_backtrace' — permanently excluded
 * from later correction by apply_layer3_classification's protection.
 *
 * After the fix: unresolved paths resolve to NULL; the mutation is still
 * logged in backtrace_log (diagnosis) but no attribution row is written;
 * and even a future caller passing an unrecognized label cannot produce a
 * high-confidence unknown row (recognized-label gate).
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\BacktraceTracker;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/BacktraceTracker.php';

class BacktraceAttributionTest extends TestCase {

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
	 * record_mutation() is private; this helper exercises it directly so
	 * the gate behavior is testable without WordPress option plumbing.
	 */
	private function record_mutation( string $action, ?string $role_key, ?string $cap_key, ?string $caller_file, ?string $caller_plugin ): void {
		$method = new \ReflectionMethod( BacktraceTracker::class, 'record_mutation' );
		$method->setAccessible( true );
		$method->invoke( null, $action, $role_key, $cap_key, $caller_file, $caller_plugin, array() );
	}

	private function backtrace_inserts(): array {
		return array_values(
			array_filter(
				(array) $GLOBALS['arm_test_inserts'],
				static function ( $entry ) {
					return false !== strpos( (string) $entry['table'], 'arm_backtrace_log' );
				}
			)
		);
	}

	private function attribution_rows(): array {
		return array_values( (array) $GLOBALS['arm_test_attribution_db'] );
	}

	/** Deterministic: an unresolvable path resolves to NULL, never 'unknown'. */
	public function test_unresolved_file_resolves_to_null_not_unknown(): void {
		$this->assertNull(
			BacktraceTracker::resolve_plugin_from_file( 'D:/some/other/place/lib.php' ),
			"A path outside the plugin/theme/mu-plugin roots must not become the truthy literal 'unknown'."
		);
		$this->assertNull( BacktraceTracker::resolve_plugin_from_file( null ) );
		$this->assertNull(
			BacktraceTracker::resolve_plugin_from_file( WP_PLUGIN_DIR ),
			'A degenerate root-level path with no plugin segment is unresolved, not attributed.'
		);
	}

	/** Known origins still resolve to their document labels. */
	public function test_known_origins_still_resolve(): void {
		$this->assertSame( 'plugin:acme-tools', BacktraceTracker::resolve_plugin_from_file( WP_PLUGIN_DIR . '/acme-tools/inc/loader.php' ) );
		$this->assertSame( 'theme:twentyx', BacktraceTracker::resolve_plugin_from_file( get_theme_root() . '/twentyx/functions.php' ) );
		$this->assertSame( 'mu-plugin', BacktraceTracker::resolve_plugin_from_file( ABSPATH . 'wp-content/mu-plugins/guard.php' ) );
	}

	/** THE AF-12 regression: an unresolved caller logs the event but writes NO attribution row. */
	public function test_unresolved_caller_logs_mutation_but_writes_no_attribution(): void {
		$this->record_mutation( 'add_role', 'mystery_role', null, 'D:/some/other/place/lib.php', 'unknown' );

		$this->assertCount( 1, $this->backtrace_inserts(), 'The mutation stays diagnosable in backtrace_log.' );
		$this->assertSame( 'unknown', $this->backtrace_inserts()[0]['data']['caller_plugin'] );

		$this->assertCount( 0, $this->attribution_rows(), 'No attribution row may be produced from an unresolved caller — the old unknown/high/layer2 row is forbidden.' );
	}

	/** A resolved caller still produces the documented Layer-2 high-confidence row. */
	public function test_resolved_caller_still_attributes_with_high_confidence(): void {
		$this->record_mutation( 'add_role', 'team_admin', null, WP_PLUGIN_DIR . '/teamworks/boot.php', 'plugin:teamworks' );

		$rows = $this->attribution_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'plugin', $rows[0]['source_type'] );
		$this->assertSame( 'plugin:teamworks', $rows[0]['source_name'] );
		$this->assertSame( 'high', $rows[0]['confidence'] );
		$this->assertSame( 'layer2_backtrace', $rows[0]['resolved_by_layer'] );
	}

	/** Defense in depth: even a truthy but UNRECOGNIZED label cannot become a high-confidence row. */
	public function test_unrecognized_label_is_gated_out_of_layer2_attribution(): void {
		$this->record_mutation( 'add_cap', 'shop_manager', 'manage_woocommerce', 'D:/weird/file.php', 'mystery-caller' );

		$this->assertCount( 1, $this->backtrace_inserts(), 'The event itself is still logged.' );
		$this->assertCount( 0, $this->attribution_rows(), 'Unrecognized provenance must not be stored as Layer-2 evidence.' );
	}

	/**
	 * SRM-1115-020: evidence is recorded only after the roles option write
	 * actually persisted. A failed update_option must produce neither a
	 * backtrace row nor attribution; the successful retry records it.
	 */
	public function test_failed_roles_option_write_records_no_evidence(): void {
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			$this->markTestSkipped( 'Layer-2 tracking is license-gated (inactive in this suite).' );
		}

		$old = array(
			'subscriber' => array( 'name' => 'Subscriber', 'capabilities' => array( 'read' => true ) ),
		);
		$new = $old;
		$new['subscriber']['capabilities']['edit_posts'] = true;

		$GLOBALS['arm_test_options']['wp_user_roles'] = $old;
		$GLOBALS['arm_test_inserts']                  = array();
		BacktraceTracker::init();

		$GLOBALS['arm_test_update_option_fail_next'] = true;
		$this->assertFalse( update_option( 'wp_user_roles', $new ), 'The modeled write fails.' );
		$this->assertSame( $old, $GLOBALS['arm_test_options']['wp_user_roles'], 'The option was not persisted.' );
		$this->assertCount( 0, $this->backtrace_inserts(), 'A failed write must not record backtrace evidence.' );
		$this->assertCount( 0, $this->attribution_rows(), 'A failed write must not record attribution.' );

		$this->assertTrue( update_option( 'wp_user_roles', $new ), 'The retry persists.' );
		$inserts = $this->backtrace_inserts();
		$this->assertCount( 1, $inserts, 'The persisted write records exactly one observed mutation.' );
		$this->assertSame( 'add_cap', $inserts[0]['data']['action_type'] );
		$this->assertSame( 'edit_posts', $inserts[0]['data']['capability_key'] );
	}

	/** SRM-1115-020: first-time add_option persistence is observed too. */
	public function test_add_roles_option_write_records_evidence(): void {
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			$this->markTestSkipped( 'Layer-2 tracking is license-gated (inactive in this suite).' );
		}

		$GLOBALS['arm_test_options'] = array();
		$GLOBALS['arm_test_inserts'] = array();
		BacktraceTracker::init();

		$this->assertTrue(
			add_option( 'wp_user_roles', array( 'shop' => array( 'name' => 'Shop', 'capabilities' => array( 'read' => true ) ) ) )
		);
		$inserts = $this->backtrace_inserts();
		$actions = array_map( static function ( $entry ) { return $entry['data']['action_type']; }, $inserts );
		$this->assertContains( 'add_role', $actions );
		$this->assertContains( 'add_cap', $actions );
	}

	/** Removals never create attribution (unchanged), but the log row exists. */
	public function test_removal_is_logged_without_attribution(): void {
		$this->record_mutation( 'remove_role', 'temp_role', null, WP_PLUGIN_DIR . '/teamworks/boot.php', 'plugin:teamworks' );

		$this->assertCount( 1, $this->backtrace_inserts() );
		$this->assertCount( 0, $this->attribution_rows() );
	}
}
