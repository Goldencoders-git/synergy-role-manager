<?php
/**
 * WP-6A DATA-001 regression tests: the Rule Engine must distinguish a
 * failed rules-table read (wpdb null) from a successful zero-row read,
 * surface the failure through the error log exactly once per request,
 * never cache the failure as real rule data, and enforce freshly loaded
 * rules again as soon as storage recovers.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rules\RuleEngine;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';

class RuleEngineStorageFailureTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		RuleEngine::invalidate_rules_cache();
	}

	/** Marks the modeled rules table as missing: the wpdb double returns null. */
	private function fail_rules_table(): void {
		unset( $GLOBALS['arm_test_existing_tables']['rules'] );
	}

	private function read_flag(): bool {
		$prop = new \ReflectionProperty( RuleEngine::class, 'rules_load_failed' );
		$prop->setAccessible( true );
		return (bool) $prop->getValue();
	}

	private function read_cache() {
		$prop = new \ReflectionProperty( RuleEngine::class, 'rules_cache' );
		$prop->setAccessible( true );
		return $prop->getValue();
	}

	/** Builds a rule row exactly as the repository would return it from the DB. */
	private function rule( array $overrides = [] ): array {
		return array_merge(
			[
				'id'              => 1,
				'rule_name'       => 'Deny rule',
				'role_key'        => null,
				'capability_key'  => 'edit_posts',
				'conditions_json' => wp_json_encode( [ [ 'type' => 'time', 'value' => [ 'start_time' => '00:00', 'end_time' => '23:59' ] ] ] ),
				'match_logic'     => 'AND',
				'rule_action'     => 'deny',
				'is_active'       => 1,
				'priority'        => 10,
			],
			$overrides
		);
	}

	/** Captures error_log output for the duration of $callback (BaselineRecoveryTest pattern). */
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

	public function test_failed_rules_read_is_logged_and_decides_nothing(): void {
		// Rules exist in the store, but the table read itself fails (null).
		$this->fail_rules_table();
		$GLOBALS['arm_test_rules_db'] = [ $this->rule() ];

		$log = $this->capture_error_log( function (): void {
			RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );
		} );

		$this->assertStringContainsString( '[advanced-role-manager] RuleEngine::load_all_active_rules()', $log, 'The storage failure is surfaced in the error log (never silent).' );
		$this->assertStringContainsString( 'rules storage read failed', $log, 'The log names the failure, not just the component.' );

		$this->assertTrue( $this->read_flag(), 'The degraded state is explicit, not silently swallowed.' );
		$this->assertSame( [], $this->read_cache(), 'A failed read must not be cached as if it were real rule data.' );
	}

	public function test_failed_read_logs_exactly_once_and_does_not_requery(): void {
		$this->fail_rules_table();

		$log = $this->capture_error_log( function (): void {
			$first  = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );
			$second = RuleEngine::filter_map_meta_cap( [ 'manage_options' ], 'manage_options', 1, [] );
			$this->assertSame( [ 'edit_posts' ], $first, 'A failed read decides nothing: caps pass through unchanged.' );
			$this->assertSame( [ 'manage_options' ], $second, 'The empty-cache state avoids hammering broken storage on every later check.' );
		} );

		$this->assertSame( 1, substr_count( $log, 'rules storage read failed' ), 'Exactly one error record per request, never a flood.' );
	}

	public function test_successful_empty_read_is_not_logged_as_failure(): void {
		$GLOBALS['arm_test_rules_db'] = []; // Table exists, zero active rows.

		$log = $this->capture_error_log( function (): void {
			$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );
			$this->assertSame( [ 'edit_posts' ], $result );
		} );

		$this->assertStringNotContainsString( 'rules storage read failed', $log, 'A successful zero-row read is a normal state, never an error.' );
		$this->assertFalse( $this->read_flag() );
		$this->assertSame( [], $this->read_cache() );
	}

	public function test_populated_read_enforces_rules_again(): void {
		$GLOBALS['arm_test_rules_db'] = [ $this->rule() ];

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts', 'edit_others_posts' ], 'edit_post', 1, [ 42 ] );

		$this->assertSame( [ 'do_not_allow' ], $result, 'A healthy storage read keeps enforcing deny rules.' );
		$this->assertFalse( $this->read_flag() );
	}

	public function test_recovery_after_failure_reads_fresh_rules(): void {
		$this->fail_rules_table();
		RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );
		$this->assertTrue( $this->read_flag(), 'Precondition: the failed load is flagged.' );

		// Storage recovers and a rule changes; the mutation path calls
		// invalidate_rules_cache(), so the next check must read fresh data.
		test_default_existing_tables();
		$GLOBALS['arm_test_rules_db'] = [ $this->rule() ];
		RuleEngine::invalidate_rules_cache();

		$this->assertFalse( $this->read_flag(), 'Invalidation resets the degraded state.' );
		$this->assertNull( $this->read_cache(), 'Invalidation clears the failed cache so the next check re-queries.' );

		$result = RuleEngine::filter_map_meta_cap( [ 'edit_posts' ], 'edit_posts', 1, [] );
		$this->assertSame( [ 'do_not_allow' ], $result, 'After recovery the freshly loaded rule is enforced again.' );
		$this->assertFalse( $this->read_flag() );
	}

	/** Flattens the capability-keyed rules cache back into one ordered list. */
	private function read_cache_flat(): array {
		$cache = $this->read_cache();
		$flat  = [];
		foreach ( (array) $cache as $rows ) {
			foreach ( (array) $rows as $rule ) {
				$flat[] = $rule;
			}
		}
		return $flat;
	}

	// ---- WP-6B (DATA-013): deterministic same-priority ordering -----------

	public function test_same_priority_rules_are_ordered_by_id_asc_deterministically(): void {
		// Seeded in load order 3, 11, 2 — the modeled engine must still
		// return them in (priority, id) order. Without the id tiebreaker the
		// order between equal priorities was engine-resolved and unstable.
		$GLOBALS['arm_test_rules_db'] = [
			$this->rule( [ 'id' => 3, 'rule_name' => 'Rule C' ] ),
			$this->rule( [ 'id' => 11, 'rule_name' => 'Rule K' ] ),
			$this->rule( [ 'id' => 2, 'rule_name' => 'Rule B' ] ),
		];

		$prop = new \ReflectionMethod( RuleEngine::class, 'load_all_active_rules' );
		$prop->setAccessible( true );
		$prop->invoke( null );

		$ids   = array_map( static function ( $r ) { return (int) $r['id']; }, $this->read_cache_flat() );
		$this->assertSame( [ 2, 3, 11 ], $ids, 'priority ASC, id ASC — the tiebreaker produces engine-independent order.' );
	}

	public function test_priority_major_beats_the_tiebreaker(): void {
		$GLOBALS['arm_test_rules_db'] = [
			$this->rule( [ 'id' => 9, 'priority' => 20, 'rule_name' => 'Low prio, big id' ] ),
			$this->rule( [ 'id' => 4, 'priority' => 5, 'rule_name' => 'High prio, small id' ] ),
		];

		$prop = new \ReflectionMethod( RuleEngine::class, 'load_all_active_rules' );
		$prop->setAccessible( true );
		$prop->invoke( null );

		$names   = array_map( static function ( $r ) { return $r['rule_name']; }, $this->read_cache_flat() );
		$this->assertSame( [ 'High prio, small id', 'Low prio, big id' ], $names, 'priority still dominates the ordering.' );
	}
}
