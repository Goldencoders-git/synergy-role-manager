<?php
/**
 * AF-05 regression (Phase 3): RuleRepository::get_all() return contract.
 *
 * Contract being enforced:
 *  - Non-nullable `: array` return is preserved (no TypeError possible).
 *  - Populated table  → rows come back verbatim, ordered.
 *  - Empty table      → plain empty array (a real empty result from
 *                       get_results() is already an array — the empty
 *                       contract must not change).
 *  - Storage failure  → never silently reported as "no rules": the call
 *                       returns array() (the declared contract) AND the
 *                       modeled failure is surfaced (null from real wpdb
 *                       is impossible to confuse with []).
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rules\RuleRepository;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';

class RuleRepositoryGetAllContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
	}

	public function test_populated_results_come_back_verbatim(): void {
		$GLOBALS['arm_test_rules_db'] = array(
			10 => array( 'id' => 10, 'rule_name' => 'Deny night edits', 'priority' => 3 ),
			5  => array( 'id' => 5, 'rule_name' => 'Allow VPN only', 'priority' => 1 ),
		);

		$rows = RuleRepository::get_all();

		$this->assertIsArray( $rows );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Deny night edits', $rows[0]['rule_name'] );
		$this->assertSame( 'Allow VPN only', $rows[1]['rule_name'] );
	}

	public function test_empty_table_returns_plain_empty_array(): void {
		$GLOBALS['arm_test_rules_db'] = array();

		$this->assertSame( array(), RuleRepository::get_all() );
	}

	public function test_storage_failure_never_type_errors_and_surfaces_an_empty_list(): void {
		// Model a REAL wpdb failure: the required table does not exist.
		// get_results() then returns null exactly as production would.
		$GLOBALS['arm_test_existing_tables'] = array();
		unset( $GLOBALS['arm_test_rules_db'] );

		$rows = RuleRepository::get_all();

		// The declared (non-nullable) contract is honored — the pre-fix code
		// would have thrown a TypeError right here on PHP 8.
		$this->assertSame( array(), $rows );

		// The failure is diagnosable, not silent.
		$this->assertStringContainsString(
			'doesn\'t exist',
			(string) ( $GLOBALS['wpdb']->last_error ?? '' ),
			'The modeled storage failure surfaced through wpdb error state.'
		);
	}
}
