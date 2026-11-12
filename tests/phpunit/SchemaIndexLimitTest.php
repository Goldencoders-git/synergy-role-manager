<?php
/**
 * Regression tests for the v1.1.4 composite-index redesign (schema 1.1.1).
 *
 * The live engine enforces “Specified key was too long; max key length is
 * 1000 bytes”, which made both 1608-byte composite keys (item_type(20) +
 * item_key(191) + role_key(191), utf8mb4) impossible to create. The new
 * design keeps every stored value whole (VARCHAR(191) columns unchanged),
 * replaces the uniqueness anchor with a deterministic full-identity hash
 * (Database::item_hash(), 128 bytes), and resizes the non-unique lookup
 * keys to an 880-byte prefix budget that preserves WHERE-equality
 * semantics (prefixes prune candidates; the queries still compare the
 * full stored values).
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\Activator;
use AdvancedRoleManager\Core\Database;
use AdvancedRoleManager\Rest\AttributionController;
use AdvancedRoleManager\Tracking\AttributionResolver;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/Activator.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/CoreBaselineReference.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/AttributionController.php';

class SchemaIndexLimitTest extends TestCase {

	/** utf8mb4 byte cost of the OLD three-column composite keys (20+191+191). */
	private const LEGACY_WIDE_BYTES = 402 * 4;

	/**
	 * Verbatim legacy schema of wp_arm_source_attribution (the failing
	 * statement from the reported live error log).
	 */
	private const LEGACY_SOURCE_ATTRIBUTION_SQL
		= "CREATE TABLE wp_arm_source_attribution (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			item_type VARCHAR(20) NOT NULL,
			item_key VARCHAR(191) NOT NULL,
			role_key VARCHAR(191) DEFAULT NULL,
			source_type VARCHAR(20) NOT NULL,
			source_name VARCHAR(191) DEFAULT NULL,
			confidence VARCHAR(20) NOT NULL DEFAULT 'medium',
			resolved_by_layer VARCHAR(20) NOT NULL,
			is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
			last_resolved_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY item_unique (item_type, item_key, role_key)
		) DEFAULT CHARACTER SET utf8mb4;";

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_rules_db']       = array();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_wp_roles']       = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
	}

	public function test_legacy_wide_keys_exceed_engine_limit_and_algo_fails(): void {
		// Prove the arithmetic behind the live failure text.
		$this->assertGreaterThan(
			1000,
			\arm_model_key_bytes( self::LEGACY_SOURCE_ATTRIBUTION_SQL ),
			'Legacy composite key must exceed the 1000-byte ceiling (402 chars × 4).'
		);
		$this->assertSame(
			self::LEGACY_WIDE_BYTES,
			\arm_model_key_bytes( self::LEGACY_SOURCE_ATTRIBUTION_SQL )
		);

		// Reproduce the live engine behavior verbatim: the CREATE fails, the
		// table stays missing, wpdb records the exact error message.
		$GLOBALS['arm_test_existing_tables'] = array();
		$GLOBALS['arm_test_mysql_key_limit'] = 1000;

		dbDelta( self::LEGACY_SOURCE_ATTRIBUTION_SQL );
		$this->assertArrayNotHasKey( 'source_attribution', $GLOBALS['arm_test_existing_tables'] );
		$this->assertStringContainsString(
			'Specified key was too long; max key length is 1000 bytes',
			$GLOBALS['wpdb']->last_error
		);
	}

	public function test_corrected_statements_fit_1000_byte_limit(): void {
		// Fresh install on the affected engine: empty registry + limit 1000.
		$GLOBALS['arm_test_existing_tables'] = array();
		$GLOBALS['arm_test_mysql_key_limit'] = 1000;
		Database::reset_request_state();

		$this->assertTrue( Database::create_tables(), 'All six statements must succeed under the 1000-byte ceiling now.' );
		$this->assertSame( array(), Database::schema_health() );
		$this->assertSame(
			array_keys( Database::REQUIRED_COLUMNS ),
			array_keys( $GLOBALS['arm_test_existing_tables'] ),
			'Exactly the six required tables were created with the resized indexes.'
		);

		// The per-statement byte budgets, asserted directly.
		foreach ( $GLOBALS['arm_test_dbdelta_journal'] as $statement ) {
			$this->assertLessThanOrEqual(
				1000,
				\arm_model_key_bytes( $statement ),
				'Every index of the statement must fit: ' . substr( $statement, 0, 44 )
			);
		}
		// And the engine error from the failed legacy statement is gone:
		// the corrected statements never trigger the too-long-key failure.
		$this->assertStringNotContainsString(
			'Specified key was too long',
			$GLOBALS['wpdb']->last_error
		);
	}

	public function test_recovery_is_complete_and_fails_loud_on_limited_engine(): void {
		// The exact reported live state, now on a 1000-byte engine: four
		// legacy tables exist, both tracking tables missing, version current.
		$GLOBALS['arm_test_existing_tables'] = array_flip( array( 'snapshots', 'backtrace_log', 'audit_log', 'rules' ) );
		$GLOBALS['arm_test_mysql_key_limit'] = 1000;
		update_option( Database::DB_VERSION_OPTION, Database::DB_VERSION );
		$GLOBALS['arm_test_is_admin'] = true;

		$this->assertTrue( Database::ensure_schema(), 'Repaired schemas must now land on the limited engine too.' );
		$this->assertSame( array(), Database::missing_tables() );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( Database::SCHEMA_ERROR_OPTION ), 'No failure diagnostics after a verified repair.' );

		// Fail-loudly contract stays: if the engine STILL refuses, the
		// version must not advance and the error must be recorded.
		$GLOBALS['arm_test_existing_tables'] = array_flip( array( 'snapshots', 'backtrace_log', 'audit_log', 'rules' ) );
		Database::reset_request_state();
		update_option( Database::SCHEMA_ERROR_OPTION, '__probe_removed_below__' );
		$GLOBALS['arm_test_dbdelta_fail'] = array( 'core_baseline', 'source_attribution' );

		$this->assertFalse( Database::ensure_schema(), 'Unrepairable storage keeps failing loudly.' );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertIsArray( get_option( Database::SCHEMA_ERROR_OPTION ), 'Diagnostics recorded for the failed repair.' );
	}

	public function test_upsert_never_duplicates_identity_rows_and_hash_lookup_roundtrips(): void {
		test_default_existing_tables();
		test_set_wp_role( 'editor', array( 'read' => true ) );

		AttributionResolver::reconcile_all();
		$rows_before = count( $GLOBALS['arm_test_attribution_db'] );
		$this->assertGreaterThan( 0, $rows_before );

		// Second pass must find every existing row by hash and change nothing.
		AttributionResolver::reconcile_all();
		$this->assertCount( $rows_before, $GLOBALS['arm_test_attribution_db'], 'No duplicate rows on repeated reconciliation.' );
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$this->assertSame(
				Database::item_hash( $row['item_type'], $row['item_key'], ( '' !== $row['role_key'] && null !== $row['role_key'] ) ? $row['role_key'] : null ),
				$row['item_hash'],
				'Every stored row carries the deterministic full-identity hash.'
			);
		}

		// REST read returns the same rows (no growth, no fabrication).
		$response = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( $rows_before, (array) $response->get_data() );
	}

	public function test_unique_index_rejects_true_duplicates_at_engine_level(): void {
		test_default_existing_tables();

		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->prefix . ARM_TABLE_PREFIX . 'source_attribution',
			array(
				'item_type' => 'role',
				'item_key'  => 'editor',
				'role_key'  => null,
				'item_hash' => Database::item_hash( 'role', 'editor', null ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		$before = count( $GLOBALS['arm_test_attribution_db'] );

		// A second row with the SAME hash must collide exactly like the real
		// engine's UNIQUE (item_hash) index.
		$ok = $GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->prefix . ARM_TABLE_PREFIX . 'source_attribution',
			array(
				'item_type' => 'role',
				'item_key'  => 'editor',
				'role_key'  => null,
				'item_hash' => Database::item_hash( 'role', 'editor', null ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		$this->assertFalse( $ok, 'The modeled UNIQUE (item_hash) applies.' );
		$this->assertStringContainsString("Duplicate entry", $GLOBALS['wpdb']->last_error);
		$this->assertSame( $before, count( $GLOBALS['arm_test_attribution_db'] ), 'No second row for an identical identity was stored.' );
	}

	public function test_null_vs_role_keys_coexist_via_distinct_hashes(): void {
		test_default_existing_tables();

		// Same item key, different (null vs editor) role anchor: MUST both
		// exist — the hash sentinel preserves this distinction, unlike an
		// engine that treats NULLs as non-comparable in old UNIQUE indexes.
		\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'capability', 'read', null, 'manual', 'manual' );
		\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'capability', 'read', 'editor', 'manual', 'plugin:editor' );

		$hash_null  = Database::item_hash( 'capability', 'read', null );
		$hash_role  = Database::item_hash( 'capability', 'read', 'editor' );
		$this->assertNotSame( $hash_null, $hash_role, 'NULL role_key must hash differently from any role anchor.' );

		$stored_hashes = array_column( $GLOBALS['arm_test_attribution_db'], 'item_hash' );
		$this->assertContains( $hash_null, $stored_hashes );
		$this->assertContains( $hash_role, $stored_hashes );
	}

	public function test_hash_hit_with_different_full_identity_is_rejected(): void {
		test_default_existing_tables();

		// Seed a modeled hash-collision row: hash of editor/role stored in a
		// line row whose FULL identity is subscriber/. A lossy design would
		// return this row for editor; the verified design must not.
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                => 7,
				'item_type'         => 'role',
				'item_key'          => 'subscriber',
				'role_key'          => null,
				'item_hash'         => Database::item_hash( 'role', 'editor', null ),
				'source_type'       => 'core',
				'source_name'       => 'core',
				'confidence'        => 'medium',
				'resolved_by_layer' => 'layer3_baseline',
			),
		);

		static $method = null;
		if ( null === $method ) {
			$ref = new \ReflectionMethod( AttributionResolver::class, 'get_attribution_row' );
			$ref->setAccessible( true );
			$method = $ref; // phpcs:ignore — shared reflection handle.
		}

		$this->assertNull(
			$method->invoke( null, 'role', 'editor', null ),
			'A hash hit with different full values must NOT be treated as this item.'
		);
		$this->assertNull(
			$method->invoke( null, 'role', 'subscriber', null ),
			'The colliding row is equally unusable for its stored identity (hash does not match it).'
		);

		// A correctly stored row roundtrips fine.
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'        => 8,
				'item_type' => 'role',
				'item_key'  => 'editor',
				'role_key'  => null,
				'item_hash' => Database::item_hash( 'role', 'editor', null ),
			),
		);
		$found = $method->invoke( null, 'role', 'editor', null );
		$this->assertIsArray( $found );
		$this->assertSame( 'editor', $found['item_key'] );
	}

	public function test_legacy_populated_table_is_hash_migrated_without_data_loss(): void {
		// Model a pre-1.1.4 populated table (large-index-limit engine):
		// source_attribution exists WITHOUT the hash column.
		$GLOBALS['arm_test_existing_tables'] = array_flip( array_merge(
			array( 'core_baseline', 'snapshots', 'backtrace_log', 'audit_log', 'rules' ),
			array( 'source_attribution' )
		) );
		$GLOBALS['arm_test_table_columns'] = array(
			'source_attribution' => array( 'id', 'item_type', 'item_key', 'role_key', 'source_type', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ),
		);
		$GLOBALS['arm_test_mysql_key_limit'] = 1000;

		// Two legacy rows (no hashes yet) that MUST survive untouched apart
		// from getting their computed hash backfilled.
		$GLOBALS['arm_test_attribution_db'] = array(
			array( 'id' => 11, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'source_type' => 'core' ),
			array( 'id' => 12, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'editor', 'source_type' => 'core' ),
		);

		Database::reset_request_state();
		update_option( Database::DB_VERSION_OPTION, '1.1.0' ); // Pre-hash schema version.
		$GLOBALS['arm_test_is_admin'] = true;

		$this->assertTrue( Database::ensure_schema(), 'Migration + repair must succeed on the limited engine.' );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );

		// Rows preserved 1:1; only hashes were written; values unchanged.
		$this->assertCount( 2, $GLOBALS['arm_test_attribution_db'] );
		$hashes = array();
		foreach ( $GLOBALS['arm_test_attribution_db'] as $row ) {
			$this->assertSame( 'core', $row['source_type'], 'Original non-hash values are untouched.' );
			$hashes[] = $row['item_hash'];
		}
		$this->assertSame(
			Database::item_hash( 'role', 'editor', null ),
			$hashes[0]
		);
		$this->assertSame(
			Database::item_hash( 'capability', 'read', 'editor' ),
			$hashes[1]
		);
		$this->assertContains( 'item_hash', $GLOBALS['arm_test_table_columns']['source_attribution'], 'The hash column was added in place.' );
		$this->assertArrayHasKey( 'item_hash_unique', $GLOBALS['arm_test_indexes']['source_attribution'], 'The hash-unique index was added in place.' );

		// Idempotency: a second request must find everything already fine.
		Database::reset_request_state();
		$hash_values_before = array_column( $GLOBALS['arm_test_attribution_db'], 'item_hash' );
		$this->assertTrue( Database::ensure_schema() );
		$this->assertSame(
			$hash_values_before,
			array_column( $GLOBALS['arm_test_attribution_db'], 'item_hash' ),
			'Repeated recovery must not rewrite already-migrated hashes.'
		);
	}

	public function test_activation_on_limited_engine_lands_complete_schema(): void {
		$GLOBALS['arm_test_existing_tables'] = array();
		$GLOBALS['arm_test_mysql_key_limit'] = 1000;
		test_set_wp_role( 'editor', array( 'read' => true ) );

		Activator::activate();

		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertNotEmpty( $GLOBALS['arm_test_baseline_db'] );
		$this->assertNotEmpty( $GLOBALS['arm_test_attribution_db'] );
		$this->assertSame( array_keys( Database::REQUIRED_COLUMNS ), array_keys( $GLOBALS['arm_test_existing_tables'] ) );
		$this->assertLessThanOrEqual( 1000, \arm_model_key_bytes( $GLOBALS['arm_test_dbdelta_journal'][0] ?? 'KEY x (fail_me)' ) );
		foreach ( (array) $GLOBALS['arm_test_dbdelta_journal'] as $statement ) {
			$this->assertLessThanOrEqual( 1000, \arm_model_key_bytes( $statement ) );
		}
	}

	/**
	 * REGRESSION (final review, wpdb positional format zip): real wpdb
	 * consumes the insert() format list POSITIONALLY
	 * (wpdb::process_field_formats() does array_shift() on the format array
	 * for each data key, resetting to the first format when exhausted). The
	 * force_override payload has 10 keys — an earlier 9-entry list formatted
	 * item_key with '%d', which a real engine stores as the INTEGER CAST of
	 * the item key (silently destroying the identity it meant to record).
	 * The shim's strict format-count guard + the journaled format list let
	 * this test pin the exact alignment.
	 */
	public function test_force_override_insert_formats_are_positionally_aligned(): void {
		test_default_existing_tables();
		test_set_wp_role( 'editor', array( 'read' => true ) );

		\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'capability', 'read', 'editor', 'manual', 'plugin:manual-tool' );

		$entry = null;
		foreach ( (array) $GLOBALS['arm_test_inserts'] as $insert ) {
			if ( false !== strpos( (string) $insert['table'], 'arm_source_attribution' ) ) {
				$entry = $insert;
			}
		}

		$this->assertIsArray( $entry, 'The force-override insert must succeed on the modeled engine.' );
		$data   = $entry['data'];
		$format = (array) $entry['format'];

		// Data identity survived intact (the symptom of the %d misformat was
		// item_key stored as an integer cast).
		$this->assertSame( 'capability', $data['item_type'] );
		$this->assertSame( 'read', $data['item_key'] );
		$this->assertSame( 'editor', $data['role_key'] );
		$this->assertSame( Database::item_hash( 'capability', 'read', 'editor' ), $data['item_hash'] );

		// Format list length and per-column alignment, 1:1 by position.
		$this->assertCount( count( (array) $data ), $format, 'wpdb consumes formats positionally; counts must match.' );
		$data_keys = array_keys( (array) $data );
		$this->assertSame( '%d', $format[ array_search( 'is_manually_overridden', $data_keys, true ) ], 'The boolean column carries the integer format.' );
		$this->assertSame( '%s', $format[ array_search( 'item_key', $data_keys, true ) ], 'The identity key must never be integer-cast.' );
		$this->assertSame( '%s', $format[ array_search( 'item_hash', $data_keys, true ) ] );
	}

	/**
	 * NULL-vs-role-key semantics, traced end-to-end (final review items 2-3):
	 *
	 * - The LEGACY schema's UNIQUE(item_type, item_key, role_key) with a
	 *   nullable role_key permitted two otherwise identical rows with
	 *   role_key = NULL: MySQL unique indexes treat NULL entries as
	 *   DISTINCT. (We cannot execute MySQL here; the legacy DDL constant
	 *   plus the declared NULL default pin the inputs the engine would
	 *   have applied its distinct-NULL rule to.)
	 * - The NEW hash design intentionally TIGHTENS this: item_hash() maps
	 *   the (item_type, item_key, NULL) identity to one deterministic hash,
	 *   so the engine's UNIQUE(item_hash) accepts exactly ONE row per NULL
	 *   identity. That state was never producible through the resolver
	 *   (upserts converge on one row and duplicate NULL rows would make
	 *   any single-row hash lookup ambiguous), so the tightening preserves
	 *   application correctness while changing the old engine quirk.
	 */
	public function test_identical_null_identities_converge_to_one_row(): void {
		test_default_existing_tables();
		test_set_wp_role( 'editor', array( 'read' => true ) );

		// Legacy inputs: the old UNIQUE index column list contains the
		// nullable role_key column that made distinct-NULL duplicates legal.
		$this->assertMatchesRegularExpression(
			'/UNIQUE\s+KEY\s+item_unique\s*\(\s*item_type\s*,\s*item_key\s*,\s*role_key\s*\)/i',
			self::LEGACY_SOURCE_ATTRIBUTION_SQL
		);
		$this->assertMatchesRegularExpression(
			'/role_key\s+VARCHAR\(191\)\s+DEFAULT\s+NULL/i',
			self::LEGACY_SOURCE_ATTRIBUTION_SQL
		);

		// Identity-input trace: two NULL identities of the same item hash
		// identically — they CANNOT coexist under UNIQUE(item_hash).
		$h1 = Database::item_hash( 'role', 'editor', null );
		$h2 = Database::item_hash( 'role', 'editor', null );
		$this->assertSame( $h1, $h2, 'Identical identity inputs produce one canonical hash.' );
		$this->assertNotSame( $h1, Database::item_hash( 'role', 'editor', 'x' ), 'A role-anchored identity stays distinct from the NULL identity.' );

		// Through the resolver write path: two force-overrides of the SAME
		// NULL identity converge on one canonical row (one insert, one
		// id-based update), never a second row.
		\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'role', 'editor', null, 'manual', 'manual' );
		\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'role', 'editor', null, 'core', 'core' );

		$this->assertCount( 1, $GLOBALS['arm_test_attribution_db'], 'Duplicate NULL identities converge instead of colliding into a second row.' );
		$this->assertSame( 1, $this->attribution_inserts(), 'Exactly one insert: the second write updated the canonical row.' );

		$upsert_updates = array();
		foreach ( (array) ( $GLOBALS['arm_test_updates'] ?? array() ) as $update ) {
			if ( false !== strpos( (string) $update['table'], 'arm_source_attribution' ) && isset( $update['data']['source_name'] ) ) {
				$upsert_updates[] = $update['data'];
			}
		}
		$this->assertCount( 1, $upsert_updates );
		$this->assertSame( 'core', $upsert_updates[0]['source_name'], 'The row is the exact identity (role, editor, NULL).' );
	}

	/**
	 * A hash hit with a DIFFERENT full identity means the engine rejected
	 * our insert (or we hit a real MD5 collision). The rejected write must
	 * not silently disappear and must not inherit the colliding row:
	 * logged with the exact identity, and no data written.
	 */
	public function test_rejected_attribution_write_is_logged_and_never_misattributed(): void {
		test_default_existing_tables();

		// A modeled hash collision: the subscriber identity carries the
		// editor identity's hash, so the resolver's hash lookup for
		// (role, editor, NULL) hits a row it must NOT trust.
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                => 7,
				'item_type'         => 'role',
				'item_key'          => 'subscriber',
				'role_key'          => null,
				'item_hash'         => Database::item_hash( 'role', 'editor', null ),
				'source_type'       => 'core',
				'source_name'       => 'core',
				'confidence'        => 'medium',
				'resolved_by_layer' => 'layer3_baseline',
			),
		);

		$log_file = tempnam( sys_get_temp_dir(), 'armlog' );
		$prev_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log_file );

		try {
			\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'role', 'editor', null, 'manual', 'manual' );
		} finally {
			ini_set( 'error_log', $prev_log );
			$log = (string) file_get_contents( $log_file );
			unlink( $log_file );
		}

		// The write went through the insert_attribution_row fallback: no row
		// with the FULL (role, editor, NULL) identity exists, so nothing was
		// written or misattributed.
		$this->assertCount( 1, $GLOBALS['arm_test_attribution_db'], 'A rejected write must not create or mutate rows.' );
		$this->assertSame( 'subscriber', $GLOBALS['arm_test_attribution_db'][0]['item_key'], 'The colliding row keeps its own full identity.' );
		$this->assertSame( 'core', $GLOBALS['arm_test_attribution_db'][0]['source_type'], 'The colliding row keeps its own attribution.' );
		$this->assertSame( 0, $this->attribution_inserts(), 'A rejected insert must never be journaled or stored.' );

		// The failure was reported loudly, with the exact identity + hash.
		$this->assertStringContainsString( 'item_type=role', $log );
		$this->assertStringContainsString( 'item_key=editor', $log );
		$this->assertStringContainsString( 'role_key=NULL', $log );
		$this->assertStringContainsString( 'hash=' . Database::item_hash( 'role', 'editor', null ), $log );
	}

	/**
	 * When an insert is rejected while a row with the SAME full identity
	 * exists under a stale/empty stored hash (an interrupted backfill, an
	 * earlier partially-migrated row), the fallback must self-heal that
	 * row in place — overlay the payload, repair the hash, produce no
	 * duplicate identity row.
	 */
	public function test_rejected_insert_selfheals_the_full_identity_row(): void {
		test_default_existing_tables();

		// Legacy-shaped row: the full identity exists, its stored hash is
		// EMPTY — the hash-indexed lookup cannot find it, and the modeled
		// engine rejects our insert (failure flag models a transient error;
		// with an empty stored hash there is no hash collision).
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 3,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => '',
				'source_type'            => 'unknown',
				'source_name'            => null,
				'confidence'             => 'low',
				'resolved_by_layer'      => 'unknown',
				'is_manually_overridden' => 0,
			),
		);

		$GLOBALS['arm_test_wpdb_fail_next_insert'] = true;

		\AdvancedRoleManager\Tracking\AttributionResolver::force_override_attribution( 'role', 'editor', null, 'manual', 'manual' );

		// No duplicate rows: the fallback found the row by FULL identity.
		$this->assertCount( 1, $GLOBALS['arm_test_attribution_db'], 'The self-heal must not create a second row for the same identity.' );

		// The stored hash was repaired in place (the modeled engine applies
		// single-column item_hash updates to the in-memory store).
		$this->assertSame(
			Database::item_hash( 'role', 'editor', null ),
			$GLOBALS['arm_test_attribution_db'][0]['item_hash'],
			'The stale/empty hash was self-healed on the existing row.'
		);

		// The payload overlay was journaled for the same row id.
		$overlay_updates = array();
		foreach ( (array) ( $GLOBALS['arm_test_updates'] ?? array() ) as $update ) {
			if ( false !== strpos( (string) $update['table'], 'arm_source_attribution' )
				&& isset( $update['where']['id'], $update['data']['is_manually_overridden'] ) ) {
				$overlay_updates[] = $update;
			}
		}
		$this->assertCount( 1, $overlay_updates, 'Exactly one payload overlay for the self-healed row.' );
		$this->assertSame( 3, (int) $overlay_updates[0]['where']['id'] );
		$this->assertSame( 1, (int) $overlay_updates[0]['data']['is_manually_overridden'] );
	}

	/**
	 * @return int Number of successful source_attribution inserts in this test.
	 */
	private function attribution_inserts(): int {
		$count = 0;
		foreach ( (array) ( $GLOBALS['arm_test_inserts'] ?? array() ) as $insert ) {
			if ( false !== strpos( (string) ( $insert['table'] ?? '' ), 'arm_source_attribution' ) ) {
				++$count;
			}
		}
		return $count;
	}
}
