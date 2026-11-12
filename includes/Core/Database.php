<?php
/**
 * Handles creation and versioning of all custom database tables used by the plugin.
 *
 * SCHEMA RECOVERY (v1.1.3): a live activation had silently failed to create
 * two required tables while `arm_db_version` was written as current anyway,
 * which permanently disabled `maybe_upgrade()`. All schema work here is now
 * VERIFY-then-WRITE: the actual table/column state is checked with plain SQL
 * probes independent of the stored version, the stored version option is only
 * written AFTER post-execution verification passes, and a failed repair is
 * recorded in `arm_schema_error` + PHP error log for diagnosability.
 *
 * @package AdvancedRoleManager\Core
 */

namespace AdvancedRoleManager\Core;

use AdvancedRoleManager\Tracking\CoreBaselineReference;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Database {

	/**
	 * Option key holding the currently installed DB schema version.
	 */
	const DB_VERSION_OPTION = 'arm_db_version';

	/**
	 * Bump this whenever the schema in create_tables() changes,
	 * so dbDelta() can apply the migration on next load.
	 *
	 * 1.1.0: added the guarded schema-verification/recovery mechanism below.
	 * Bumping the constant is intentional: installs whose stored version
	 * ('1.0.0') never matches it will get exactly one verified repair pass
	 * on the next admin load, which reproduces-and-heals the reported
	 * missing-table state instead of being skipped forever.
	 *		 * 1.1.1: composite indexes were resized for engines with a 1000-byte
		 * composite-index ceiling (“Specified key was too long; max key length is
		 * 1000 bytes”). The source-attribution unique key became a hash-based one
		 * (see item_hash()); the schema version bump triggers one verified
		 * recovery pass for every install, and the legacy-hash migration inside
		 * create_tables() upgrades pre-1.1.4 populated tables in place.
		 *
		 * 1.1.2: re-added the source_type column to the source_attribution DDL.
		 * The v1.1.4 DDL rewrite accidentally dropped it while
		 * REQUIRED_COLUMNS and every resolver write still used it, so fresh
		 * v1.1.4-era installs (including the reported live site) got a table
		 * WITHOUT source_type and every recovery failed post-verification with
		 * missing_columns:source_attribution:source_type (mysql_error empty:
		 * dbDelta succeeded, the verifier caught the drift).
		 *
		 * Version policy note: the live arm_db_version was found at '1.2.0',
		 * which this codebase has never written (no '1.2.0' exists anywhere in
		 * source or tests). The stored option is NOT an ordinal ladder here:
		 * maybe_upgrade() compares with strict !== (see below), so any value
		 * different from the constant fires exactly one probe-verified repair;
		 * the actual gate is the physical SHOW TABLES/SHOW COLUMNS state. A
		 * verified recovery therefore always overwrites the option with the
		 * code constant — the drifted '1.2.0' needs no preserving, and the
		 * value is never changed merely to make verification pass.
		 */
		const DB_VERSION = '1.1.2';

	/**
	 * Option key for the last failed schema-repair diagnostic record.
	 */
	const SCHEMA_ERROR_OPTION = 'arm_schema_error';

	/**
	 * Short table keys the plugin requires, mapped to the columns the
	 * plugin's code READS. Only presence is verified here (dbDelta never
	 * drops columns, and the plugin never issues DROPs either).
	 */
	const REQUIRED_COLUMNS = array(
		'core_baseline'      => array( 'item_type', 'item_key', 'role_key', 'is_core', 'captured_at' ),
		'snapshots'          => array( 'snapshot_type', 'trigger_event', 'roles_data', 'created_at' ),
		'source_attribution' => array( 'item_type', 'item_key', 'role_key', 'item_hash', 'source_type', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ),
		'backtrace_log'      => array( 'action_type', 'role_key', 'capability_key', 'created_at' ),
		'audit_log'          => array( 'action_type', 'object_type', 'object_key', 'before_state', 'after_state', 'created_at' ),
		'rules'              => array( 'rule_name', 'conditions_json', 'match_logic', 'rule_action', 'is_active', 'created_at', 'updated_at' ),
	);

	/**
	 * Per-request guard state. Recovery must not re-attempt (and re-execute
	 * writes) on every admin page load; one verified repair per request.
	 *
	 * @var bool
	 */
	private static $request_checked = false;

	/**
	 * @var bool
	 */
	private static $request_ok = false;

	/**
	 * Returns the full table name (with $wpdb prefix) for a given short table key.
	 *
	 * @param string $key e.g. 'core_baseline', 'snapshots', 'source_attribution',
	 *                    'backtrace_log', 'audit_log', 'rules'.
	 * @return string
	 */
	public static function table( string $key ): string {
		global $wpdb;
		return $wpdb->prefix . ARM_TABLE_PREFIX . $key;
	}

	/**
	 * Deterministic full-identity hash for a source_attribution row
	 * (v1.1.4 / schema 1.1.1). Computed at WRITE TIME in PHP from the exact
	 * stored triplet; the empty-string sentinel represents a NULL role_key.
	 * The 128-bit hash is the unique index payload on engines with a
	 * 1000-byte composite-index ceiling; lookups still verify the full
	 * stored values afterwards (collision-safe), and the stored columns keep
	 * their original VARCHAR(191) values.
	 *
	 * @param string      $item_type 'role' | 'capability' | …
	 * @param string      $item_key  Role/capability key.
	 * @param string|null $role_key  Role for capability rows; null for roles.
	 * @return string 32-char lowercase hex hash (never null/empty).
	 */
	public static function item_hash( string $item_type, string $item_key, ?string $role_key ): string {
		return md5( $item_type . '|' . $item_key . '|' . ( null === $role_key ? '' : $role_key ) );
	}

	/**
	 * True when the underlying table physically exists in the database.
	 * Plain `SHOW TABLES` probe: intentionally independent of arm_db_version.
	 *
	 * @param string $key Short table key (e.g. 'source_attribution').
	 * @return bool
	 */
	public static function table_exists( string $key ): bool {
		global $wpdb;
		$name = self::table( $key );
		return null !== $wpdb->get_var( "SHOW TABLES LIKE '{$name}'" );
	}

	/**
	 * Keys of required tables (subset of $keys when given) missing from the
	 * database.
	 *
	 * @param array|null $keys Restrict the check to these table keys.
	 * @return array<string>
	 */
	public static function missing_tables( ?array $keys = null ): array {
		$missing = array();
		foreach ( ( null !== $keys ? $keys : array_keys( self::REQUIRED_COLUMNS ) ) as $key ) {
			if ( ! self::table_exists( $key ) ) {
				$missing[] = $key;
			}
		}
		return $missing;
	}

	/**
	 * AF-08: tables that EXIST but lack required columns. This is the
	 * repairable defect class (dbDelta re-creation adds missing columns
	 * without touching data); the health report's empty-hash findings are
	 * intentionally NOT included here — they are reportable, not
	 * automatically repairable.
	 *
	 * @return array<string,array<string>> table key => missing column names.
	 */
	public static function missing_required_columns(): array {
		$defects = array();
		foreach ( array_keys( self::REQUIRED_COLUMNS ) as $key ) {
			if ( self::table_exists( $key ) ) {
				$missing = self::missing_columns( $key );
				if ( array() !== $missing ) {
					$defects[ $key ] = $missing;
				}
			}
		}
		return $defects;
	}

	/**
	 * True when every required table exists AND carries every column the
	 * plugin reads.
	 *
	 * @return bool
	 */
	public static function schema_ok(): bool {
		return array() === self::schema_health();
	}

	/**
	 * Independent verification of the ACTUAL database state (existence +
	 * required columns), regardless of the stored arm_db_version value.
	 *
	 * @return array<string> Human-readable defect descriptions; empty = healthy.
	 */
	public static function schema_health(): array {
		$defects = array();
		foreach ( self::REQUIRED_COLUMNS as $key => $required ) {
			if ( ! self::table_exists( $key ) ) {
				$defects[] = 'missing_table:' . $key;
				continue;
			}
			$missing_columns = self::missing_columns( $key );
			if ( array() !== $missing_columns ) {
				$defects[] = 'missing_columns:' . $key . ':' . implode( ',', $missing_columns );
			}
			// Hash availability is part of schema health: legacy tables or
			// failed migrations must not let an all-empty hash column count as
			// "ready" (lookups would misbehave and the unique index would be
			// impossible to use).
			if ( 'source_attribution' === $key ) {
				global $wpdb;
				$table = self::table( 'source_attribution' );
				$empty_hashes = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE item_hash = ''" );
				if ( $empty_hashes > 0 ) {
					$defects[] = 'empty_hashes:source_attribution';
				}
			}
		}
		return $defects;
	}

	/**
	 * Columns a table key reads but the physical table does not have.
	 *
	 * @param string $key Short table key.
	 * @return array<string>
	 */
	public static function missing_columns( string $key ): array {
		global $wpdb;

		if ( ! isset( self::REQUIRED_COLUMNS[ $key ] ) ) {
			return array();
		}

		$table  = self::table( $key );
		$fields = $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A );			$actual = is_array( $fields ) ? self::columns_from_show( $fields ) : array();
		$def    = array();
		foreach ( self::REQUIRED_COLUMNS[ $key ] as $column ) {
			if ( ! in_array( $column, $actual, true ) ) {
				$def[] = $column;
			}
		}
		return $def;
	}

	/**
	 * In-place migration for tables created before the hash-based unique
	 * index existed (schema 1.1.0): adds the item_hash column, backfills it
	 * from the FULL stored values in PHP (single hash implementation, no
	 * MySQL/PHP encoding divergence), and adds the hash-unique index.
	 * Idempotent on every axis; never alters or drops any other column,
	 * index, or row. Failures surface through wpdb error state and are then
	 * caught by the ordinary post-verification in create_tables().
	 *
	 * @return void
	 */
	private static function migrate_source_attribution_hashes(): void {
		global $wpdb;

		$table = self::table( 'source_attribution' );

		if ( ! self::table_exists( 'source_attribution' ) ) {
			return; // Fresh-create path: dbDelta creates the table complete.
		}

		// 1) Column first (plain, nullable-free, MySQL-appropriate default).
		$existing_columns = is_array( $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) )
			? array_map(
				static function ( $row ) {
					return is_array( $row ) && isset( $row['Field'] ) ? $row['Field'] : ( is_object( $row ) ? $row->Field : null );
				},
				(array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A )
			)
			: array();

		if ( ! in_array( 'item_hash', $existing_columns, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN item_hash CHAR(32) NOT NULL DEFAULT '' AFTER role_key" );
		}

		// 2) Backfill only empty hashes (idempotent; never rewrites real data).
		$backfill_rows = $wpdb->get_results( "SELECT id, item_type, item_key, role_key FROM {$table} WHERE item_hash = ''", ARRAY_A );
		if ( is_array( $backfill_rows ) ) {
			foreach ( $backfill_rows as $row ) {
				if ( ! isset( $row['id'] ) ) {
					continue; // Cannot be addressed: skip (modeled rows only).
				}
				$wpdb->update(
					$table,
					array( 'item_hash' => self::item_hash( (string) $row['item_type'], (string) $row['item_key'], ( null !== $row['role_key'] && '' !== $row['role_key'] ) ? (string) $row['role_key'] : null ) ),
					array( 'id' => (int) $row['id'] ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}

		// 3) The unique index, added only when absent (idempotent).
		$existing_indexes = is_array( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) )
			? array_map(
				static function ( $row ) {
					return is_array( $row ) && isset( $row['Key_name'] ) ? $row['Key_name'] : ( is_object( $row ) ? $row->Key_name : null );
				},
				(array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A )
			)
			: array();

		if ( ! in_array( 'item_hash_unique', $existing_indexes, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY item_hash_unique (item_hash)" );
		}
	}

	/**
	 * Maps rows returned by `SHOW COLUMNS ...` (ARRAY_A or objects) to their
	 * Field names.
	 *
	 * @param array $rows SHOW COLUMNS rows.
	 * @return array<string>
	 */
	private static function columns_from_show( array $rows ): array {
		$fields = array();
		foreach ( $rows as $row ) {
			$field = is_array( $row ) && isset( $row['Field'] )
				? $row['Field']
				: ( is_object( $row ) && isset( $row->Field ) ? $row->Field : null );
			if ( null !== $field ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}

	/**
	 * Creates (or updates, via dbDelta) all custom tables required by the
	 * plugin, then independently VERIFIES the result.
	 *
	 * The dbDelta() return value is advisory (it lists what it *attempted*)
	 * and errors only surface through $wpdb error state, so success here is
	 * never reported on the SQL call "not throwing" — the post-state probes
	 * decide. The stored DB version is NOT written here; callers must only
	 * advance `arm_db_version` when this returns true.
	 *
	 * @return bool True when every required table/column survived verification.
	 */
	public static function create_tables(): bool {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset_collate = $wpdb->get_charset_collate();

		$sql = array();

		// ---------------------------------------------------------------
		// 1) Core baseline: snapshot of roles/caps taken at the moment THIS
		//    plugin was first activated. Acts as the "ground truth" reference
		//    for Layer 3 of the attribution system. Supports manual admin
		//    overrides for cases where the baseline was captured on a site
		//    that already had other plugins active.
		// ---------------------------------------------------------------
		// v1.1.4 (schema 1.1.1) — composite-index byte budget:
		// utf8mb4 costs 4 bytes/char and the affected engine enforces a
		// 1000-byte composite-key ceiling (“max key length is 1000 bytes”).
		//item_lookup (item_type(20) + item_key(150) + role_key(50)) =
		// (20+150+50) × 4 = 880 bytes ≤ 1000. Prefix indexes keep the exact
		// WHERE-equality semantics: only the pruning precision shrinks; the
		// queries still compare FULL stored values, which stay VARCHAR(191)
		// and are never truncated.
		$table = self::table( 'core_baseline' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			item_type VARCHAR(20) NOT NULL,
			item_key VARCHAR(191) NOT NULL,
			role_key VARCHAR(191) DEFAULT NULL,
			is_core TINYINT(1) NOT NULL DEFAULT 1,
			is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
			overridden_source VARCHAR(191) DEFAULT NULL,
			overridden_by BIGINT UNSIGNED DEFAULT NULL,
			overridden_at DATETIME DEFAULT NULL,
			captured_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY item_lookup (item_type(20), item_key(150), role_key(50))
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 2) Snapshots: full role/capability state captured before & after
		//    every plugin activation/deactivation event (Layer 1).
		// ---------------------------------------------------------------
		$table = self::table( 'snapshots' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			snapshot_type VARCHAR(20) NOT NULL,
			trigger_event VARCHAR(50) NOT NULL,
			trigger_plugin VARCHAR(191) DEFAULT NULL,
			roles_data LONGTEXT NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY trigger_lookup (trigger_event, trigger_plugin)
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 3) Source attribution: the final resolved "who added this"
		//    answer for every role / capability, combining all 3 layers.
		//    v1.1.4 (schema 1.1.1): the original 1608-byte composite UNIQUE
		//    KEY (item_type+item_key+role_key = 402 chars × 4) exceeds the
		//    1000-byte ceiling, so uniqueness moved to item_hash
		//    (CHAR(32) × 4 = 128 bytes ≤ 1000): a deterministic full-identity
		//    hash of (type|key|role), lossless over the stored values, with
		//    collision-safe full-value verification at lookup time
		//    (AttributionResolver::get_attribution_row()). NULL role_key is
		//    handled inside the hash (sentinel ''), so the engine NULL
		//    non-deduplication quirk in MyISAM-family UNIQUE indexes cannot
		//    produce duplicate item rows. A lossy prefix UNIQUE was
		//    explicitly rejected: it would silently reject distinct items
		//    sharing a prefix and therefore NOT enforce value-level
		//    uniqueness. item_hash CAN be NULL never (computed at write time),
		//    so the index fully participates in the unique constraint.
		// ---------------------------------------------------------------
		// v1.1.2 (schema 1.1.2): source_type was re-added — dropped by
		// mistake in the 1.1.1 DDL rewrite while every resolver write still
		// sets it and the matrix/REST output reads it.
		$table = self::table( 'source_attribution' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			item_type VARCHAR(20) NOT NULL,
			item_key VARCHAR(191) NOT NULL,
			role_key VARCHAR(191) DEFAULT NULL,
			item_hash CHAR(32) NOT NULL,
			source_type VARCHAR(20) NOT NULL,
			source_name VARCHAR(191) DEFAULT NULL,
			confidence VARCHAR(20) NOT NULL DEFAULT 'medium',
			resolved_by_layer VARCHAR(20) NOT NULL,
			is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
			last_resolved_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY item_hash_unique (item_hash),
			KEY item_lookup (item_type(20), item_key(150), role_key(50))
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 4) Backtrace log: raw debug_backtrace captures whenever add_role /
		//    add_cap / remove_cap / remove_role fire (Layer 2). This table
		//    can grow quickly, so it is pruned periodically.
		// ---------------------------------------------------------------
		$table = self::table( 'backtrace_log' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			action_type VARCHAR(20) NOT NULL,
			role_key VARCHAR(191) DEFAULT NULL,
			capability_key VARCHAR(191) DEFAULT NULL,
			caller_file VARCHAR(500) DEFAULT NULL,
			caller_plugin VARCHAR(191) DEFAULT NULL,
			backtrace_data LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY role_lookup (role_key),
			KEY cap_lookup (capability_key)
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 5) Audit log: admin-facing log of role/capability changes made
		//    through this plugin's UI, with rollback support.
		// ---------------------------------------------------------------
		$table = self::table( 'audit_log' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			action_type VARCHAR(30) NOT NULL,
			object_type VARCHAR(20) NOT NULL,
			object_key VARCHAR(191) NOT NULL,
			before_state LONGTEXT DEFAULT NULL,
			after_state LONGTEXT DEFAULT NULL,
			user_id BIGINT UNSIGNED DEFAULT NULL,
			user_login VARCHAR(60) DEFAULT NULL,
			ip_address VARCHAR(45) DEFAULT NULL,
			is_rolled_back TINYINT(1) NOT NULL DEFAULT 0,
			rolled_back_at DATETIME DEFAULT NULL,
			rolled_back_by BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY object_lookup (object_type, object_key),
			KEY user_lookup (user_id),
			KEY created_lookup (created_at)
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 6) Rules: conditional access rules created via the Rule Builder.
		// ---------------------------------------------------------------
		$table = self::table( 'rules' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			rule_name VARCHAR(191) NOT NULL,
			description TEXT DEFAULT NULL,
			role_key VARCHAR(191) DEFAULT NULL,
			capability_key VARCHAR(191) DEFAULT NULL,
			conditions_json LONGTEXT NOT NULL,
			match_logic VARCHAR(10) NOT NULL DEFAULT 'AND',
			rule_action VARCHAR(10) NOT NULL DEFAULT 'deny',
			is_active TINYINT(1) NOT NULL DEFAULT 1,
			priority INT NOT NULL DEFAULT 10,
			created_by BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY cap_lookup (capability_key),
			KEY role_lookup (role_key),
			KEY active_lookup (is_active)
		) {$charset_collate};";

		// In-place upgrade for pre-1.1.4 populated tables (large-index-limit
		// engines that created the old wide UNIQUE key): add/backfill the
		// computed hash column BEFORE dbDelta, so the new unique index can
		// build without duplicate-key failures. Idempotent and never touches
		// existing non-hash values. Skipped for fresh creates.
		self::migrate_source_attribution_hashes();

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		// Trust nothing about what dbDelta() just "did": verify the actual
		// post-state (existence + required columns) before claiming success
		// or letting a caller advance the stored version.
		$ok = self::schema_ok();
		if ( ! $ok ) {
			self::record_schema_error( 'verification_after_create_tables', self::schema_health() );
			return false;
		}

		self::clear_schema_error();
		return true;
	}

	/**
	 * Lifecycle guard used on the documented hooks (see maybe_upgrade()).
	 *
	 * Verified, idempotent schema repair:
	 *  - cheap when healthy (SHOW TABLES probes only);
	 *  - one repair attempt per request (no repeated writes page after page);
	 *  - recovers even when the stored version CLAIMS to be current while
	 *    required tables/columns are actually missing (the reported failure);
	 *  - never writes `arm_db_version` unless post-service verification passed;
	 *  - never drops or truncates anything: dbDelta only ADDs missing
	 *    tables/columns, so existing records survive unchanged.
	 *
	 * @return bool True when required storage is verified ready.
	 */
	public static function ensure_schema(): bool {
		if ( self::$request_checked ) {
			return self::$request_ok;
		}
		self::$request_checked = true;

		$version_current = get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION;
		$missing_tables  = self::missing_tables();

		if ( $version_current && array() === $missing_tables ) {
			// AF-08: table existence alone was the old "healthy" verdict,
			// which declared the schema current even after a silent
			// partial dbDelta left required columns missing (reads then
			// fail with real SQL errors). Probe the columns too — the
			// guard runs once per request, so this costs one SHOW COLUMNS
			// per table on a healthy request and heals only repairable,
			// additive defects through the usual recovery pass.
			if ( array() === self::missing_required_columns() ) {
				self::$request_ok = true;
				return true;
			}
			self::$request_ok = self::run_recovery( 'columns_missing' );
			return self::$request_ok;
		}

		self::$request_ok = self::run_recovery( $version_current ? 'tables_missing' : 'version_mismatch' );
		return self::$request_ok;
	}

	/**
	 * One verified repair pass. Called by ensure_schema() and, in the
	 * migration case (code schema version newer than the stored one), also
	 * directly enough from maybe_upgrade().
	 *
	 * @param string $trigger Why the pass ran (diagnostics only).
	 * @return bool
	 */
	private static function run_recovery( string $trigger ): bool {
		$pre_defects = self::schema_health();

		$repaired = self::create_tables();
		if ( ! $repaired ) {
			// Diagnostics already recorded by create_tables(); the system
			// stays readable and the version option stays untouched.
			return false;
		}

		// Only NOW is the stored version allowed to advance.
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		self::clear_schema_error();
		if ( array() !== $pre_defects ) {
			error_log(
				'[advanced-role-manager] Schema recovery succeeded (trigger: ' . $trigger
				. '; repaired: ' . implode( ', ', $pre_defects ) . ').'
				);
		}

		// v1.1.5: verified storage can still hide a stale arm_baseline_captured
		// flag from the pre-1.1.3 unverified era, with an EMPTY baseline table
		// behind it (flag set while the capture never landed). The one-shot
		// conservative self-heal repairs exactly that state — only for a fully
		// empty table, only with the canonical capture service, and it is
		// silent no-op for a healthy site.
		CoreBaselineReference::maybe_recover_baseline();

		return true;
	}

	/**
	 * Checks the stored DB version against the current plugin code and runs
	 * the verified repair path when they differ (handles future migrations).
	 *
	 * Guarded to admin + cron so frontend requests never pay for schema
	 * probing; REST endpoints that want storage explicitly call
	 * ensure_schema() themselves.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}

		$installed = get_option( self::DB_VERSION_OPTION );
		if ( $installed !== self::DB_VERSION ) {
			self::run_recovery( 'version_mismatch' );
			return;
		}

		// Version claims current: verify the tables really exist (the
		// historical failure mode where the version was written despite a
		// silent dbDelta failure) and recover once if they do not.
		if ( array() !== self::missing_tables() ) {
			self::run_recovery( 'tables_missing' );
			return;
		}

		// AF-08: existing tables can still lack required columns (silent
		// partial migration). Same verified, additive-only repair path.
		if ( array() !== self::missing_required_columns() ) {
			self::run_recovery( 'columns_missing' );
		}
	}

	/**
	 * Records a meaningful, diagnosable failure in the project's established
	 * way: a stable option + the PHP error log (no user-data is captured).
	 *
	 * @param string         $context Where the failure was detected.
	 * @param array|null     $defects Output of schema_health() relevant to it.
	 * @return void
	 */
	private static function record_schema_error( string $context, ?array $defects = null ): void {
		global $wpdb;

		$detail = array(
			'context'       => $context,
			'recorded_at'   => gmdate( 'Y-m-d H:i:s' ),
			'missing'       => null !== $defects ? $defects : self::schema_health(),
			'mysql_error'   => isset( $wpdb->last_error ) ? $wpdb->last_error : '',
		);

		update_option( self::SCHEMA_ERROR_OPTION, $detail, false );

		error_log(
			'[advanced-role-manager] Database schema recovery FAILED (' . $context . '): '
			. implode( ', ', $detail['missing'] ) . '. MySQL: '
			. ( $detail['mysql_error'] !== '' ? $detail['mysql_error'] : '(no wpdb error string)' )
			. ' — stored arm_db_version was NOT advanced; inspect arm_schema_error and retry.'
		);
	}

	/**
	 * Clears the diagnostic option once verification passes.
	 *
	 * @return void
	 */
	private static function clear_schema_error(): void {
		if ( get_option( self::SCHEMA_ERROR_OPTION ) !== false ) {
			delete_option( self::SCHEMA_ERROR_OPTION );
		}
	}

	/**
	 * Test/lifecycle aid: forgets the once-per-request guard so long-running
	 * workers (and the test suite) start a fresh check on the next call.
	 *
	 * @return void
	 */
	public static function reset_request_state(): void {
		self::$request_checked = false;
		self::$request_ok      = false;
	}
}
