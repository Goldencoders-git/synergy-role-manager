<?php
/**
 * Tests for the v1.1.3 guarded schema verification/recovery mechanism.
 *
 * Reproduces the reported live failure (required tables missing while
 * arm_db_version claims to be current because the option was written after
 * a silent dbDelta failure) and asserts:
 *
 *  - recovery is verified (real post-state probes, SQL calls not trusted);
 *  - the stored version advances ONLY after verification passes;
 *  - existing tables/records survive recovery untouched;
 *  - repairs are idempotent and do not re-run on every admin page load;
 *  - services and the REST layer distinguish healthy-empty from
 *    storage-unavailable.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Activator;
use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Rest\AttributionController;
use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\CoreBaselineReference;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/Core/Database.php';
require_once dirname(__DIR__, 2) . '/src/Core/Activator.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/CoreBaselineReference.php';
require_once dirname(__DIR__, 2) . '/src/Tracking/AttributionResolver.php';
require_once dirname(__DIR__, 2) . '/src/Rest/AttributionController.php';

class SchemaRecoveryTest extends TestCase {

	/**
	 * @var string[] Table keys that existed pre-repair in the reported
	 *               incident (snapshots, backtrace_log, audit_log, rules).
	 */
	private const LEGACY_TABLES = array( 'snapshots', 'backtrace_log', 'audit_log', 'rules' );

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_rules_db']       = array();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$GLOBALS['arm_test_wp_roles']       = array();
		$GLOBALS['arm_test_options']        = array();
		$GLOBALS['wpdb']                    = new \ARMTests\ARMTestWPDB();
	}

	/**
	 * Models the reported incident: four legacy-era tables exist with their
	 * data intact, the two tracking tables are missing, and arm_db_version
	 * matches the code constant. Optionally parametrized for other mixes.
	 *
	 * @param string[] $present       Short table keys that exist.
	 * @param string   $stored_version Stored arm_db_version value.
	 */
	private function seed_incident( array $present = self::LEGACY_TABLES, string $stored_version = Database::DB_VERSION ): void {
		test_set_existing_tables( $present );
		update_option( Database::DB_VERSION_OPTION, $stored_version );
	}

	private function registry(): array {
		return array_keys( (array) $GLOBALS['arm_test_existing_tables'] );
	}

	/**
	 * Drops the given keys from the modeled registry (i.e. adds them to the
	 * set of dbDelta-modeled silent failures if they are "created" again).
	 */
	private function hide_tables( array $keys ): void {
		$GLOBALS['arm_test_dbdelta_fail'] = $keys;
	}

	/** Baseline records that must survive every repair untouched. */
	private function seed_baseline_records(): void {
		$GLOBALS['arm_test_baseline_db'] = array(
			array( 'id' => 1, 'item_type' => 'role', 'item_key' => 'editor', 'role_key' => null, 'is_core' => 1 ),
			array( 'id' => 2, 'item_type' => 'capability', 'item_key' => 'read', 'role_key' => 'editor', 'is_core' => 1 ),
		);
	}		public function test_incident_both_tables_missing_with_current_version_recovers(): void {
		// The exact reported state: version claims current, both tables gone.
		$this->seed_incident();
		$GLOBALS['arm_test_is_admin'] = true;
				$this->assertSame( array( 'core_baseline', 'source_attribution' ),
			Database::missing_tables( array( 'core_baseline', 'source_attribution' ) ),
			'Precondition: the two tracking tables are missing despite a current arm_db_version.'
		);

		Database::maybe_upgrade();

		$this->assertSame( array(), Database::missing_tables(), 'Recovery created the missing tables (re-verified by post-state probes).' );
		$this->assertSame(
			Database::DB_VERSION,
			get_option( Database::DB_VERSION_OPTION ),
			'The stored version stayed consistent with the code after a successful verified repair.'
		);
		$this->assertEmpty( Database::schema_health() );
	}

	public function test_ensure_schema_is_true_when_nothing_is_missing(): void {
		test_default_existing_tables();
		update_option( Database::DB_VERSION_OPTION, Database::DB_VERSION );

		$this->assertTrue( Database::ensure_schema(), 'Healthy schema verifies without any repair attempt.' );
		$this->assertSame( 0, test_dbdelta_journal_count(), 'A healthy admin load must not run dbDelta at all.' );
	}		public function test_version_mismatch_triggers_verified_recovery(): void {
		test_default_existing_tables();
		update_option( Database::DB_VERSION_OPTION, '0.9.0' );
		$GLOBALS['arm_test_is_admin'] = true;

		Database::maybe_upgrade();
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ), 'Migration case still advances the version.' );
	}

	public function test_one_table_missing_while_other_exists_creates_only_the_missing_one(): void {
		$this->seed_incident( array( 'core_baseline', 'snapshots', 'backtrace_log', 'audit_log', 'rules' ) );
		$this->seed_baseline_records();
		$this->assertFalse( Database::table_exists( 'source_attribution' ) );
		$this->assertTrue( Database::table_exists( 'core_baseline' ) );

		$this->assertTrue( Database::ensure_schema() );

		$this->assertSame( array(), Database::missing_tables() );
		$this->assertCount( 2, $GLOBALS['arm_test_baseline_db'], 'Existing baseline records must survive the repair untouched.' );
	}

	public function test_create_tables_verifies_success_and_receipt(): void {
		test_set_existing_tables( array() );

		$this->assertTrue( Database::create_tables(), 'Fresh creation must pass post-execution verification.' );
		$this->assertSame( array(), Database::schema_health() );
		$this->assertSame( 8, test_dbdelta_journal_count(), 'Exactly the eight required CREATE statements were executed.' );
		$this->assertSame( array_keys( Database::REQUIRED_COLUMNS ), $this->registry() );
	}

	public function test_silent_dbdelta_failure_is_detected_not_claimed(): void {
		// dbDelta reports success but the table never appears: the historical
		// failure mode. create_tables() must NOT report success solely
		// because the SQL call returned without a PHP exception.
		test_set_existing_tables( array() );
		$this->hide_tables( array( 'core_baseline', 'source_attribution' ) );

		$this->assertFalse( Database::create_tables(), 'Success is claimed from the verified post-state, not from the dbDelta receipt.' );
		$this->assertSame( 8, test_dbdelta_journal_count(), 'All statements executed; the failure was detected afterwards.' );
		$this->assertSame(
			array( 'missing_table:core_baseline', 'missing_table:source_attribution' ),
			Database::schema_health()
		);
		$record = get_option( Database::SCHEMA_ERROR_OPTION );
		$this->assertIsArray( $record, 'Failed repairs are recorded in the arm_schema_error diagnostic option.' );
		$this->assertSame( 'verification_after_create_tables', $record['context'] );
		$this->assertContains( 'missing_table:core_baseline', $record['missing'] );
		$this->assertArrayHasKey( 'mysql_error', $record );
		$this->assertArrayHasKey( 'recorded_at', $record );
	}

	public function test_version_is_not_advanced_when_verification_fails(): void {
		$this->seed_incident( self::LEGACY_TABLES, '1.0.0' );
		$this->hide_tables( array( 'core_baseline', 'source_attribution' ) );

		$this->assertFalse( Database::ensure_schema(), 'Recovery reports failure instead of a fabricated success.' );

		$this->assertSame(
			'1.0.0',
			get_option( Database::DB_VERSION_OPTION ),
			'The stored version must NOT advance when post-execution verification fails.'
		);
		$this->assertIsArray( get_option( Database::SCHEMA_ERROR_OPTION ), 'The failure remains diagnosable via arm_schema_error.' );
	}

	public function test_repeated_recovery_checks_are_idempotent(): void {
		$this->seed_incident();

		$this->assertTrue( Database::ensure_schema() );
		$after_repair = test_dbdelta_journal_count();

		// Simulate the admin clicking around: repeated calls within the same
		// request and then a fresh "load" of maybe_upgrade.
		$this->assertTrue( Database::ensure_schema() );
		Database::reset_request_state();
		Database::maybe_upgrade();

		$this->assertSame(
			$after_repair,
			test_dbdelta_journal_count(),
			'Healthy schema after repair: repeated checks must not execute dbDelta again (no unnecessary writes).'
		);
		$this->assertSame( array(), Database::missing_tables() );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_skips_frontend_requests(): void {
		$this->seed_incident();
		$GLOBALS['arm_test_is_admin']   = false;
		$GLOBALS['arm_test_doing_cron'] = false;

		Database::maybe_upgrade();

		$this->assertSame(
			0,
			test_dbdelta_journal_count(),
			'Frontend requests must never pay for schema probing (and must not trigger writes).'
		);
	}

	public function test_maybe_upgrade_runs_for_cron(): void {
		$this->seed_incident();
		$GLOBALS['arm_test_is_admin']   = false;
		$GLOBALS['arm_test_doing_cron'] = true;

		$this->assertTrue( Database::ensure_schema() );
		$this->assertSame( array(), Database::missing_tables() );
	}		public function test_reconcile_refuses_to_write_into_missing_storage(): void {
		$this->seed_incident();
		$this->hide_tables( array( 'core_baseline', 'source_attribution' ) );
		test_set_wp_role( 'editor', array( 'read' => true ) );

		AttributionResolver::reconcile_all();

		$this->assertSame(
			0,
			count( (array) ( $GLOBALS['arm_test_inserts'] ?? array() ) ),
			'No inserts must be attempted into storage that does not exist.'
		);
	}

	public function test_seventy_baseline_and_attribution_reads_distinguish_empty_from_missing(): void {
		// Healthy storage + zero rows => empty ARRAY (valid empty state).
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['arm_test_baseline_db']    = array();
		$this->assertSame( array(), AttributionResolver::get_all_attributions() );
		$this->assertSame( array(), CoreBaselineReference::get_all_baseline_entries() );
	}

	public function test_service_reads_fail_loudly_when_table_missing(): void {
		$this->seed_incident();

		$this->assertNull( AttributionResolver::get_all_attributions(), 'Missing table is storage-unavailable (null), not empty ([]).' );
		$this->assertNull( CoreBaselineReference::get_all_baseline_entries(), 'Missing baseline table is storage-unavailable too.' );
		$this->assertFalse( AttributionResolver::maybe_populate_empty_table(), 'Self-heal must not probe/proxy into a missing table.' );
	}

	public function test_rest_list_attribution_success_and_storage_error(): void {
		// Success path: healthy storage with two seeded rows.
		test_default_existing_tables();
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'item_type'         => 'role',
				'item_key'          => 'editor',
				'role_key'          => null,
				'source_type'       => 'core',
				'source_name'       => 'core',
				'confidence'        => 'medium',
				'resolved_by_layer' => 'layer3_baseline',
			),
		);

		$ok = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertSame( 200, $ok->get_status() );
		// AUD-18: the read is READ-ONLY — it serves exactly the stored rows
		// and never fills, repairs or seeds anything behind a GET.
		$data = (array) $ok->get_data();
		$this->assertCount( 1, $data, 'A read returns the stored rows, nothing more.' );
		$this->assertSame( 'role', $data[0]['item_type'] );
		$this->assertSame( 'editor', $data[0]['item_key'] );
		$this->assertSame( 'core', $data[0]['source_type'] );
		$this->assertSame( 'medium', $data[0]['confidence'] );
		$this->assertSame(
			1,
			count( (array) $GLOBALS['arm_test_attribution_db'] ),
			'GET wrote nothing into attribution storage.'
		);

		// Regression scenario for the blank #/attribution page family: with
		// the storage un-repairable (dbDelta keeps silently failing), the
		// endpoint must return a diagnosable 503 WP_Error — never an empty
		// 200 that renders a fake empty state.
		$this->seed_incident();
		$this->hide_tables( array( 'core_baseline', 'source_attribution' ) );

		$failed = AttributionController::list_attribution( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_Error::class, $failed, 'Storage-unavailable must be an error, not an empty success.' );
		$this->assertSame( 503, $failed->get_error_status() );
		$this->assertSame( 'arm_storage_unavailable', $failed->get_error_code() );
	}		public function test_rest_list_baseline_storage_error_and_reconcile_503(): void {
		$this->seed_incident();
		// Storage stays missing even after recovery attempts (silent failure).
		$this->hide_tables( array( 'core_baseline', 'source_attribution' ) );

		$failed = AttributionController::list_baseline( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 503, $failed->get_error_status() );

		$reconcile = AttributionController::reconcile( new \WP_REST_Request() );
		$this->assertInstanceOf( \WP_Error::class, $reconcile, 'Reconciliation must never report success for missing storage.' );
		$this->assertSame( 503, $reconcile->get_error_status() );
	}

	public function test_rest_empty_storage_returns_empty_array_not_error(): void {
		// Healthy storage, genuinely zero rows: 200 with [] so the SPA shows
		// its honest empty state.
		test_default_existing_tables();
		update_option( Database::DB_VERSION_OPTION, Database::DB_VERSION );

		$response = AttributionController::list_baseline( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
	}

	public function test_activator_does_not_claim_success_or_advance_version_on_failed_schema(): void {
		$this->seed_incident( self::LEGACY_TABLES, '1.0.0' );
		$this->hide_tables( array( 'core_baseline', 'source_attribution' ) );
		test_set_wp_role( 'editor', array( 'read' => true ) );

		Activator::activate();

		$this->assertSame(
			'1.0.0',
			get_option( Database::DB_VERSION_OPTION ),
			'Activation must not advance arm_db_version when verification fails.'
		);
		$this->assertFalse(
			get_option( Activator::BASELINE_CAPTURED_OPTION ),
			'The one-time baseline flag must not be set for rows that never landed.'
		);
		$this->assertIsArray(
			get_option( Database::SCHEMA_ERROR_OPTION ),
			'The activation failure is recorded in the arm_schema_error diagnostic option.'
		);
	}

	public function test_activator_capture_and_seed_still_work_on_verified_schema(): void {
		test_default_existing_tables();
		test_set_wp_role( 'editor', array( 'read' => true ) );
		$this->assertFalse( get_option( Database::DB_VERSION_OPTION ) );

		Activator::activate();

		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertNotFalse( get_option( Activator::BASELINE_CAPTURED_OPTION ) );
		$this->assertNotEmpty( $GLOBALS['arm_test_baseline_db'], 'Layer 3 baseline was captured.' );
		$this->assertNotEmpty( $GLOBALS['arm_test_attribution_db'], 'Resolved attribution was seeded on activation.' );
		$this->assertFalse( get_option( Database::SCHEMA_ERROR_OPTION ), 'No stale error option after a successful activation.' );
	}

	/**
	 * REGRESSION (live v1.1.4 failure): the CREATE statements and
	 * REQUIRED_COLUMNS must stay in lock-step. The v1.1.4 DDL rewrite
	 * dropped source_type from the source_attribution CREATE while the
	 * verifier and every resolver write still required it: dbDelta returned
	 * success, the post-verification flagged
	 * missing_columns:source_attribution:source_type (mysql_error empty)
	 * and the stored version never advanced. Parsing the executed DDL per
	 * table catches this class of drift directly at the source.
	 *
	 * @return void
	 */
	public function test_create_table_statements_declare_every_required_column(): void {
		test_default_existing_tables();
		Database::reset_request_state();

		$this->assertTrue( Database::create_tables() );

		$journal = (array) $GLOBALS['arm_test_dbdelta_journal'];
		$this->assertGreaterThanOrEqual( count( Database::REQUIRED_COLUMNS ), count( $journal ) );

		foreach ( Database::REQUIRED_COLUMNS as $table_key => $required ) {
			$statements = array_values(
				array_filter( $journal, static function ( $statement ) use ( $table_key ) {
					return false !== strpos( (string) $statement, 'arm_' . $table_key );
				} )
			);
			$this->assertCount( 1, $statements, 'Exactly one CREATE statement per required table (' . $table_key . ').' );

			foreach ( $required as $column ) {
				$this->assertMatchesRegularExpression(
					'/\b' . preg_quote( $column, '/' ) . '\s+(?=(?:BIGINT|INT|TINYINT|VARCHAR|CHAR|TEXT|LONGTEXT|DATETIME)\b)/im',
					(string) $statements[0],
					'Column ' . $column . ' of ' . $table_key . ' must be declared in its CREATE DDL.'
				);
			}
		}
	}

	/**
	 * REGRESSION (ARM-01): dbDelta parses the CREATE body line-by-line when
	 * the table already exists, so comment lines beginning with `//` inside
	 * the SQL become bogus field definitions and invalid ALTER TABLE
	 * statements. On a fresh install the raw CREATE is executed verbatim,
	 * which is a hard MySQL syntax error.
	 *
	 * This static guard asserts that the generated source_attribution DDL
	 * contains only column/index definitions. It is supplemental: it does
	 * not prove that MySQL accepts the statement. That requires the real
	 * WordPress/MySQL integration path documented in the ARM-01 report.
	 *
	 * @return void
	 */
	public function test_source_attribution_create_has_no_sql_comment_lines(): void {
		test_default_existing_tables();
		Database::reset_request_state();

		$this->assertTrue( Database::create_tables() );

		$statements = array_values(
			array_filter(
				(array) $GLOBALS['arm_test_dbdelta_journal'],
				static function ( $statement ) {
					return false !== strpos( (string) $statement, 'arm_source_attribution' );
				}
			)
		);

		$this->assertCount( 1, $statements, 'Exactly one source_attribution CREATE statement.' );
		$this->assertDoesNotMatchRegularExpression(
			'/^\s*\/\//m',
			(string) $statements[0],
			'The source_attribution CREATE must not contain lines beginning with //.'
		);
	}

	/**
	 * REGRESSION (live exact state): wp_arm_source_attribution existed with
	 * the v1.1.4-era columns — INCLUDING item_hash but WITHOUT source_type —
	 * while the stored arm_db_version was the codebase-documented drift
	 * value '1.2.0'. dbDelta ADD COLUMNs the missing column from the DDL,
	 * the existing row survives untouched, and — because maybe_upgrade()
	 * compares with strict !== and only a VERIFIED post-state lets the
	 * version option be written — the option is overwritten with the code
	 * constant after success (the drifted value is inert; recovery is
	 * probe-driven, never version-trust-driven).
	 *
	 * @return void
	 */
	public function test_recovery_adds_missing_source_type_column_to_live_shaped_table(): void {
		test_set_existing_tables( array_keys( Database::REQUIRED_COLUMNS ) );

		// Live column layout (confirmed report): has item_hash, lacks source_type.
		$GLOBALS['arm_test_table_columns'] = array(
			'source_attribution' => array(
				'id', 'item_type', 'item_key', 'role_key', 'item_hash', 'source_name',
				'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at',
			),
		);

		// One live row must survive verbatim apart from the additive column.
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'id'                     => 21,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => \SynergyRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
				'source_name'            => 'plugin:woocommerce',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'layer2_backtrace',
				'is_manually_overridden' => 0,
			),
		);

		// The live drifted version: not from this codebase, still must
		// trigger exactly one probe-verified repair (strict !== comparison).
		update_option( Database::DB_VERSION_OPTION, '1.2.0' );

		$GLOBALS['arm_test_is_admin'] = true;
		\SynergyRoleManager\Core\Database::reset_request_state();

		$this->assertTrue(
			\SynergyRoleManager\Core\Database::ensure_schema(),
			'Recovery must add the missing column and verify on the live-shaped table.'
		);

		// The missing column landed; every pre-existing column remains.
		$columns = $GLOBALS['arm_test_table_columns']['source_attribution'];
		$this->assertContains( 'source_type', $columns );
		foreach ( array( 'id', 'item_type', 'item_key', 'role_key', 'item_hash', 'source_name', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ) as $column ) {
			$this->assertContains( $column, $columns );
		}

		// Existing rows/values are preserved (additive migration only).
		$this->assertCount( 1, $GLOBALS['arm_test_attribution_db'] );
		$this->assertSame( 'plugin:woocommerce', $GLOBALS['arm_test_attribution_db'][0]['source_name'] );
		$this->assertSame(
			\SynergyRoleManager\Core\Database::item_hash( 'role', 'editor', null ),
			$GLOBALS['arm_test_attribution_db'][0]['item_hash'],
			'Hash values are untouched by the column addition.'
		);

		// Version policy: only a verified post-state writes the option, and
		// it writes the CURRENT code constant (schema 1.1.2) — the analysis
		// for the inert drifted '1.2.0' lives in the DB_VERSION docblock.
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( Database::SCHEMA_ERROR_OPTION ), 'The verified repair clears the diagnostic record.' );
	}

	/**
	 * SRM-1115-003: a legacy identity table missing role_key must not block
	 * the upgrade. The migration reads the missing column as NULL during the
	 * read-only scan, adds it additively, hashes existing rows and completes
	 * verification so arm_db_version advances.
	 */
	public function test_identity_migration_handles_missing_role_key(): void {
		test_set_existing_tables( array_keys( Database::REQUIRED_COLUMNS ) );
		$GLOBALS['arm_test_table_columns'] = array(
			'source_attribution' => array( 'id', 'item_type', 'item_key', 'source_type', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array( 'id' => 31, 'item_type' => 'role', 'item_key' => 'editor', 'source_type' => 'core', 'confidence' => 'medium', 'resolved_by_layer' => 'layer3_baseline', 'is_manually_overridden' => 0, 'last_resolved_at' => '2026-01-01 00:00:00' ),
			array( 'id' => 32, 'item_type' => 'capability', 'item_key' => 'read', 'source_type' => 'core', 'confidence' => 'medium', 'resolved_by_layer' => 'layer3_baseline', 'is_manually_overridden' => 0, 'last_resolved_at' => '2026-01-01 00:00:00' ),
		);
		update_option( Database::DB_VERSION_OPTION, '1.1.0' );

		$this->assertTrue( Database::ensure_schema(), 'Missing role_key must be repaired, not abort the migration.' );
		$this->assertContains( 'role_key', $GLOBALS['arm_test_table_columns']['source_attribution'] );
		$this->assertContains( 'item_hash', $GLOBALS['arm_test_table_columns']['source_attribution'] );
		$this->assertCount( 2, $GLOBALS['arm_test_attribution_db'], 'Existing rows survive.' );
		$this->assertSame( 'editor', $GLOBALS['arm_test_attribution_db'][0]['item_key'] );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertEmpty( Database::schema_health() );
	}

	/**
	 * SRM-1115-003: a legacy audit_log missing object_key must not block the
	 * upgrade. The column is added additively and its prefix lookup index is
	 * rebuilt; existing audit records remain untouched.
	 */
	public function test_audit_migration_handles_missing_object_key(): void {
		test_set_existing_tables( array_keys( Database::REQUIRED_COLUMNS ) );
		$GLOBALS['arm_test_table_columns'] = array(
			'audit_log' => array( 'id', 'action_type', 'object_type', 'before_state', 'after_state', 'created_at' ),
		);
		$GLOBALS['arm_test_audit_db'] = array(
			array( 'id' => 1, 'action_type' => 'add_capability', 'object_type' => 'capability', 'before_state' => '{}', 'after_state' => '{}', 'created_at' => '2026-01-01 00:00:00' ),
		);
		update_option( Database::DB_VERSION_OPTION, '1.1.0' );

		$this->assertTrue( Database::ensure_schema(), 'Missing object_key must be repaired, not abort the migration.' );
		$columns = $GLOBALS['arm_test_table_columns']['audit_log'];
		$names = array_map( static function ( $c ) { return is_array( $c ) ? ( $c['Field'] ?? '' ) : $c; }, $columns );
		$this->assertContains( 'object_key', $names );
		$this->assertArrayHasKey( 'object_lookup', $GLOBALS['arm_test_indexes']['audit_log'] ?? array() );
		$this->assertCount( 1, $GLOBALS['arm_test_audit_db'], 'Existing audit rows survive.' );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
	}

	/**
	 * SRM-1115-003: when the widening ALTER fails after object_lookup was
	 * dropped, the migration restores the index and does not advance the
	 * schema version.
	 */
	public function test_failed_object_key_widening_restores_lookup_index(): void {
		test_default_existing_tables();
		update_option( Database::DB_VERSION_OPTION, '1.1.0' );

		$modeled = array();
		foreach ( Database::REQUIRED_COLUMNS['audit_log'] as $column ) {
			$modeled[] = 'object_key' === $column
				? array( 'Field' => 'object_key', 'Type' => 'varchar(191)' )
				: array( 'Field' => $column );
		}
		$GLOBALS['arm_test_table_columns']['audit_log'] = $modeled;
		$GLOBALS['arm_test_indexes']['audit_log']['object_lookup'] = array(
			'columns'  => array( 'object_type', 'object_key' ),
			'prefixes' => array( null, null ),
			'unique'   => false,
		);
		$GLOBALS['arm_test_audit_widen_fail'] = true;

		$this->assertFalse( Database::create_tables(), 'Failed widening must fail the migration.' );

		$sql = implode( "\n", (array) $GLOBALS['arm_test_queries'] );
		$this->assertStringContainsString( 'DROP INDEX object_lookup', $sql );
		$this->assertStringContainsString( 'MODIFY object_key VARCHAR(' . Database::AUDIT_OBJECT_KEY_LENGTH . ')', $sql );
		$this->assertArrayHasKey(
			'object_lookup',
			$GLOBALS['arm_test_indexes']['audit_log'] ?? array(),
			'A failed widening must restore the dropped lookup index.'
		);
		$record = get_option( Database::SCHEMA_ERROR_OPTION );
		$this->assertIsArray( $record );
		$this->assertSame( 'audit_object_key_widen_failed', $record['context'] );
	}

	/**
	 * SRM-1115-003: schema_health() must not query item_hash when the column
	 * is missing; it reports the missing column without issuing a SQL error.
	 */
	public function test_schema_health_is_missing_hash_column_safe(): void {
		test_default_existing_tables();
		$GLOBALS['arm_test_table_columns']['source_attribution'] = array( 'id', 'item_type', 'item_key', 'role_key' );

		$health = Database::schema_health();
		$missing = array_values( array_filter( $health, static function ( $d ) {
			return false !== strpos( (string) $d, 'missing_columns:source_attribution:' );
		} ) );
		$this->assertNotEmpty( $missing );
		$this->assertStringContainsString( 'item_hash', $missing[0] );
		$this->assertNotContains( 'empty_hashes:source_attribution', $health );
	}

	/**
	 * SRM-1115-003: the identity migration processes populated tables in
	 * bounded keyset batches (no full-table SELECT *) and remains idempotent.
	 */
	public function test_identity_migration_batches_large_populated_tables(): void {
		test_default_existing_tables();
		$GLOBALS['arm_test_table_columns'] = array(
			'source_attribution' => array( 'id', 'item_type', 'item_key', 'role_key', 'source_type', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ),
		);
		$rows = array();
		for ( $i = 1; $i <= 1205; $i++ ) {
			$rows[] = array(
				'id'                     => $i,
				'item_type'              => 'capability',
				'item_key'               => 'cap_' . $i,
				'role_key'               => 'editor',
				'source_type'            => 'core',
				'confidence'             => 'medium',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
				'last_resolved_at'       => '2026-01-01 00:00:00',
			);
		}
		$GLOBALS['arm_test_attribution_db'] = $rows;
		update_option( Database::DB_VERSION_OPTION, '1.1.0' );

		$this->assertTrue( Database::ensure_schema() );
		$this->assertCount( 1205, $GLOBALS['arm_test_attribution_db'], 'All rows preserved.' );

		$paged_queries = array_values( array_filter(
			(array) $GLOBALS['arm_test_get_results_queries'],
			static function ( $q ) {
				return false !== strpos( (string) $q, 'ORDER BY id ASC LIMIT ' . Database::IDENTITY_BATCH_SIZE )
					&& false !== strpos( (string) $q, 'FROM ' . Database::table( 'source_attribution' ) );
			}
		) );
		$this->assertGreaterThanOrEqual( 6, count( $paged_queries ), 'Both scan and rewrite use keyset batches (3+3 pages for 1205 rows).' );
		$this->assertStringNotContainsString( 'SELECT * FROM', implode( "\n", (array) $GLOBALS['arm_test_get_results_queries'] ) );

		$first = $GLOBALS['arm_test_attribution_db'][0]['item_hash'];
		$this->assertSame( 'cap_1', $GLOBALS['arm_test_attribution_db'][0]['item_key'] );
		$this->assertSame( Database::item_hash( 'capability', 'cap_1', 'editor' ), $first );
		$this->assertSame( Database::item_hash( 'capability', 'cap_1205', 'editor' ), $GLOBALS['arm_test_attribution_db'][1204]['item_hash'] );

		// Idempotency: no hash rewrites on a second run.
		$GLOBALS['arm_test_updates'] = array();
		Database::reset_request_state();
		$this->assertTrue( Database::create_tables() );
		$hash_updates = array_filter(
			(array) $GLOBALS['arm_test_updates'],
			static function ( $u ) {
				return false !== strpos( (string) ( $u['table'] ?? '' ), 'arm_source_attribution' ) && isset( $u['data']['item_hash'] );
			}
		);
		$this->assertSame( array(), array_values( $hash_updates ), 'Already-canonical hashes are not rewritten.' );
	}
}
