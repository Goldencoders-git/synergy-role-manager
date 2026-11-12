<?php
/**
 * AF-08 regression (Phase 3): the schema RECOVERY FAST PATHS must verify
 * required columns, not only table existence.
 *
 * Contract enforced here:
 *  - Complete schema   → the healthy fast path stays cheap (no recovery).
 *  - Missing tables    → recovery triggers (pre-existing contract intact).
 *  - Tables present but required columns missing → ensure_schema() AND
 *    maybe_upgrade() both trigger one verified, ADDITIVE recovery pass
 *    (dbDelta adds columns, data is preserved) and then verify.
 *  - The repair is idempotent: a second healthy call performs NO work.
 *  - Frontend requests never pay for schema probing (maybe_upgrade).
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\Database;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';

class SchemaColumnGuardTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		update_option( Database::DB_VERSION_OPTION, Database::DB_VERSION );
		$GLOBALS['arm_test_is_admin']  = true;
		$GLOBALS['arm_test_doing_cron'] = false;
		Database::reset_request_state();
	}

	/** A complete + current schema keeps the healthy verdict with no recovery work. */
	public function test_complete_schema_stays_healthy_without_recovery(): void {
		$journal_before = test_dbdelta_journal_count();

		$this->assertTrue( Database::ensure_schema() );

		$this->assertSame( $journal_before, test_dbdelta_journal_count(), 'No dbDelta work for a healthy schema.' );
	}

	/** Missing TABLES keep triggering recovery (pre-existing contract, unchanged). */
	public function test_missing_tables_still_trigger_recovery(): void {
		unset( $GLOBALS['arm_test_existing_tables']['rules'] );

		$this->assertTrue( Database::ensure_schema(), 'Recovery re-creates the missing table.' );
		Database::reset_request_state();
		$this->assertTrue( Database::schema_ok() );
	}

	/** Tables present, one required column missing → ensure_schema heals once, then verifies. */
	public function test_missing_columns_trigger_recovery_via_ensure_schema(): void {
		$GLOBALS['arm_test_table_columns'] = array(
			'rules' => array_filter(
				Database::REQUIRED_COLUMNS['rules'],
				static function ( string $column ): bool {
					return 'conditions_json' !== $column;
				}
			),
		);

		$this->assertNotSame( array(), Database::missing_columns( 'rules' ), 'Precondition: the modeled layout lacks a required column.' );

		$this->assertTrue( Database::ensure_schema(), 'The healthy fast path must detect and heal the column defect.' );

		// Post-state verified: the column landed, the schema is complete.
		$this->assertContains( 'conditions_json', $GLOBALS['arm_test_table_columns']['rules'] );
		$this->assertSame( array(), Database::missing_columns( 'rules' ) );
		Database::reset_request_state();
		$this->assertTrue( Database::schema_ok() );
	}

	/** The healed schema is idempotent: a second call performs no dbDelta work. */
	public function test_recovery_from_missing_columns_is_idempotent(): void {
		$GLOBALS['arm_test_table_columns'] = array(
			'audit_log' => array_filter(
				Database::REQUIRED_COLUMNS['audit_log'],
				static function ( string $column ): bool {
					return 'after_state' !== $column;
				}
			),
		);

		Database::ensure_schema();
		Database::reset_request_state();
		$journal_after_first = test_dbdelta_journal_count();

		$this->assertTrue( Database::ensure_schema(), 'The healed schema verifies healthy.' );
		$this->assertSame( $journal_after_first, test_dbdelta_journal_count(), 'No repeated repair work on the healthy path.' );
	}

	/** maybe_upgrade (admin context) detects missing columns on its healthy path too. */
	public function test_maybe_upgrade_detects_missing_columns(): void {
		$GLOBALS['arm_test_table_columns'] = array(
			'source_attribution' => array_filter(
				Database::REQUIRED_COLUMNS['source_attribution'],
				static function ( string $column ): bool {
					return 'is_manually_overridden' !== $column;
				}
			),
		);

		Database::maybe_upgrade();

		$this->assertContains( 'is_manually_overridden', $GLOBALS['arm_test_table_columns']['source_attribution'], 'The maybe_upgrade healthy path probes and heals columns.' );
		Database::reset_request_state();
		$this->assertTrue( Database::schema_ok() );
	}

	/** Frontend requests must never pay for schema probing (preserved). */
	public function test_maybe_upgrade_skips_frontend_requests(): void {
		$GLOBALS['arm_test_is_admin']  = false;
		$GLOBALS['arm_test_doing_cron'] = false;

		$GLOBALS['arm_test_table_columns'] = array(
			'rules' => array(), // even a catastrophic layout must be ignored here
		);

		Database::maybe_upgrade();

		$this->assertNotContains(
			'conditions',
			(array) ( $GLOBALS['arm_test_table_columns']['rules'] ),
			'No repair executed outside admin/cron.'
		);
	}

	/** Missing DATA can never be "repaired" destructively: rows are preserved verbatim. */
	public function test_column_recovery_preserves_existing_rows(): void {
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 3,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => Database::item_hash( 'role', 'editor', null ),
				'source_type'            => 'plugin',
				'source_name'            => 'plugin:keepme',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'layer2_backtrace',
				'is_manually_overridden' => 1,
				'last_resolved_at'       => '2026-10-18 10:00:00',
			),
		);
		$GLOBALS['arm_test_table_columns']  = array(
			'source_attribution' => array_filter(
				Database::REQUIRED_COLUMNS['source_attribution'],
				static function ( string $column ): bool {
					return 'source_type' !== $column;
				}
			),
		);

		Database::ensure_schema();

		$this->assertCount( 1, $GLOBALS['arm_test_attribution_db'], 'The recovery is additive: no row dropped.' );
		$this->assertSame( 'plugin:keepme', $GLOBALS['arm_test_attribution_db'][0]['source_name'], 'Stored values untouched.' );
		$this->assertContains( 'source_type', $GLOBALS['arm_test_table_columns']['source_attribution'], 'The missing column was added.' );
	}
}
