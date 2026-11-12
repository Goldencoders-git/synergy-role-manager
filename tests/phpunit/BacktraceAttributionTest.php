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
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Tracking\AttributionResolver;
use AdvancedRoleManager\Tracking\BacktraceTracker;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/BacktraceTracker.php';

class BacktraceAttributionTest extends TestCase {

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

	/** Removals never create attribution (unchanged), but the log row exists. */
	public function test_removal_is_logged_without_attribution(): void {
		$this->record_mutation( 'remove_role', 'temp_role', null, WP_PLUGIN_DIR . '/teamworks/boot.php', 'plugin:teamworks' );

		$this->assertCount( 1, $this->backtrace_inserts() );
		$this->assertCount( 0, $this->attribution_rows() );
	}
}
