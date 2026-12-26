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
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

use SynergyRoleManager\Tracking\CoreBaselineReference;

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
		 *
		 * 1.1.3 (AUD-19): the composite identity hash moved from md5() over a
		 * '|'-delimited string (ambiguous: ("a|b","c") and ("a","b|c")
		 * collide) to a length-prefixed canonical encoding hashed with
		 * SHA-256 (Core\Identity); item_hash widened CHAR(32) → CHAR(64).
		 *
		 * 1.1.4 (AUD-09 + F-02A):
		 *  - core_baseline gains the SAME canonical identity column and
		 *    UNIQUE constraint source_attribution has (the original AUD-09
		 *    finding: one logical identity per baseline row, enforced by the
		 *    database);
		 *  - duplicates STOP the migration instead of being collapsed. The
		 *    previous 1.1.3 pass selected a winner and DELETED the losing
		 *    rows, which the owner explicitly rejected (F-02A items 6/7).
		 *    Detection now runs before any ALTER, under a MySQL advisory
		 *    lock, and a duplicate leaves every row, value and index intact
		 *    while failing the schema pass (the stored version is never
		 *    advanced);
		 *  - audit_log.object_key widens to VARCHAR(420) (F-02B/AUD-11) with
		 *    a prefix index that keeps the composite key under 1000 bytes.
		 *
		 * Version history, for the AUD-21 drift question: this codebase has
		 * only ever written 1.1.0 → 1.1.1 → 1.1.2 → 1.1.3 → 1.1.4. The
		 * '1.2.0' found on the live site was never emitted by any released
		 * build (an out-of-band write), and because the comparison below is a
		 * strict !==, it triggers exactly one probe-verified repair instead
		 * of being treated as "newer, do nothing".
		 *
		 * 1.1.6 (content access expansion):
		 *  - arm_rules gains target_type / target_value / action_config so one
		 *    rule model addresses capabilities AND content (post type, single
		 *    item, taxonomy, media) with allow / deny / redirect / message;
		 *  - every column is NULLABLE with a default, and dbDelta only ADDS
		 *    columns, so existing rules keep their exact stored meaning
		 *    (target_type defaults to 'capability').
		 */
		const DB_VERSION = '1.1.6';

	/**
	 * MySQL advisory lock name guarding the identity migration (F-02A 13).
	 * Prefix-based per site so a multisite network does not serialize
	 * unrelated schemas; the connection is always the same $wpdb.
	 */
	const MIGRATION_LOCK_NAME = 'arm_identity_migration';

	/**
	 * F-02B/AUD-11: widened audit_log.object_key length.
	 *
	 * The format is unchanged (`item_type|item_key|role_key`, plus the
	 * `|row<id>` reconciliation suffix). The maximum VALUE the plugin can
	 * generate is bounded by the real storage types, not guessed:
	 *   'capability' (10) + '|' (1) + item_key VARCHAR(191) (191)
	 *   + '|' (1) + role_key VARCHAR(191) (191)
	 *   + '|row' (4) + BIGINT UNSIGNED id (20 digits) = 418.
	 * 420 therefore holds the worst case with a 2-character margin (measured
	 * by test_object_key_length_covers_the_maximum_generated_identity).
	 */
	const AUDIT_OBJECT_KEY_LENGTH = 420;

	/**
	 * Prefix width used by audit_log object_lookup so the composite index
	 * stays at 80 + 800 = 880 bytes (utf8mb4) under the 1000-byte ceiling.
	 */
	const AUDIT_OBJECT_KEY_INDEX_PREFIX = 200;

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
		'core_baseline'      => array( 'item_type', 'item_key', 'role_key', 'item_hash', 'is_core', 'captured_at' ),
		'snapshots'          => array( 'snapshot_type', 'trigger_event', 'roles_data', 'created_at' ),
		'source_attribution' => array( 'item_type', 'item_key', 'role_key', 'item_hash', 'source_type', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ),
		'backtrace_log'      => array( 'action_type', 'role_key', 'capability_key', 'created_at' ),
		'audit_log'          => array( 'action_type', 'object_type', 'object_key', 'before_state', 'after_state', 'created_at' ),
		// 1.1.6: target_type/target_value/action_config extend the same rule
		// model to content targets and redirect/message actions.
		'rules'              => array( 'rule_name', 'conditions_json', 'match_logic', 'rule_action', 'is_active', 'target_type', 'target_value', 'action_config', 'created_at', 'updated_at' ),
		// 1.1.5: Role Lifecycle Management (time-limited role assignments).
		'role_lifecycles'       => array( 'user_id', 'role_key', 'status', 'expires_at', 'previous_roles_json', 'granted_at', 'renewal_count', 'created_at' ),
		'role_lifecycle_events' => array( 'lifecycle_id', 'user_id', 'role_key', 'event_type', 'detail', 'created_at' ),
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
	 * Deterministic full-identity hash for a source_attribution row.
	 * Computed at WRITE TIME in PHP from the exact stored triplet. Delegates
	 * to Core\Identity (AUD-09/AUD-19): length-prefixed canonical encoding
	 * plus SHA-256, so distinct component combinations can never share a
	 * hash even when a key contains the delimiter. The 256-bit digest is a
	 * small, fixed-size unique-index payload on engines with a 1000-byte
	 * composite-index ceiling; lookups still verify the full stored values
	 * afterwards (collision-safe).
	 *
	 * @param string      $item_type 'role' | 'capability' | …
	 * @param string      $item_key  Role/capability key.
	 * @param string|null $role_key  Role for capability rows; null for roles.
	 * @return string 64-char lowercase hex hash (never null/empty).
	 */
	public static function item_hash( string $item_type, string $item_key, ?string $role_key ): string {
		// AUD-09/AUD-19: one canonical implementation for every identity in
		// the plugin (length-prefixed encoding + SHA-256). The previous
		// delimiter-based md5() was ambiguous for keys containing '|'.
		return Identity::item_hash( $item_type, $item_key, $role_key );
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
			// impossible to use). AUD-09: core_baseline carries the same
			// identity column and is verified identically.
			//
			// SRM-1115-003: only query item_hash when the column actually
			// exists. Probing it on a legacy/partial table without the column
			// produced a raw SQL error and a misleading health verdict.
			if ( ( 'source_attribution' === $key || 'core_baseline' === $key )
				&& ! in_array( 'item_hash', $missing_columns, true ) ) {
				global $wpdb;
				$table = self::table( $key );
				$empty_hashes = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE item_hash = ''" );
				if ( $empty_hashes > 0 ) {
					$defects[] = 'empty_hashes:' . $key;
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
	 * Identity storage migration for both identity-bearing tables
	 * (source_attribution and core_baseline) — schema 1.1.4
	 * (AUD-09 + F-02A).
	 *
	 * Owner contract implemented here verbatim:
	 *  - identity = item_type + item_key + role_key, SHA-256 over the
	 *    canonical length-prefixed encoding (Core\Identity);
	 *  - DUPLICATES STOP THE MIGRATION. Detection runs on stored values
	 *    for BOTH tables BEFORE any ALTER (the whole scan completes before
	 *    the first mutation); two rows for one logical identity — including
	 *    byte-identical rows — abort the whole pass;
	 *  - nothing is deleted, merged, collapsed, re-pointed or "won". The
	 *    only row value ever written is the derived item_hash column, and
	 *    only after every table's duplicate scan passed under the lock;
	 *  - the UNIQUE index is created AFTER the hash rewrite (a legacy table
	 *    can hold distinct identities whose old md5 values collided, so the
	 *    engine would refuse the index first), and the resulting constraint
	 *    is verified; if a concurrent writer inserted a duplicate in
	 *    between, the index creation is refused and the pass stops;
	 *  - any failure (duplicate, busy lock, refused index, read error)
	 *    returns false, so create_tables() reports failure and the stored
	 *    schema version is never advanced.
	 *
	 * @return bool True when identity storage is verified ready.
	 */
	const IDENTITY_BATCH_SIZE = 500;

	private static function migrate_identity_storage(): bool {
		global $wpdb;

		if ( ! self::table_exists( 'source_attribution' ) && ! self::table_exists( 'core_baseline' ) ) {
			return true; // Fresh install: dbDelta creates the tables complete.
		}

		if ( ! self::acquire_migration_lock() ) {
			// Never run two passes concurrently, never mutate without the
			// lock (F-02A item 13).
			self::record_schema_error( 'migration_lock_unavailable' );
			return false;
		}

		try {
			// PHASE 1 — SCAN EVERY IDENTITY TABLE (pure reads). Both tables are
			// checked for duplicates BEFORE either is mutated, so a duplicate
			// found in core_baseline cannot leave source_attribution already
			// re-hashed (F-02A: "no partial mutation before a duplicate is
			// discovered").
			//
			// SRM-1115-003: the scan is keyset-paginated and reads only the
			// columns the identity needs instead of loading the whole table
			// with SELECT * — populated tables no longer risk upgrade-time
			// memory/timeouts. Missing legacy columns are read as their
			// empty/NULL default here and created (guarded, additive) in
			// phase 2, so a missing role_key can never block the upgrade.
			foreach ( array( 'source_attribution', 'core_baseline' ) as $key ) {
				if ( ! self::table_exists( $key ) ) {
					continue;
				}

				$duplicates = self::scan_identity_duplicates( $key );
				if ( null === $duplicates ) {
					self::record_schema_error( 'migration_read_failed_' . $key );
					return false;
				}

				if ( array() !== $duplicates ) {
					self::report_identity_duplicates( $key, $duplicates );
					self::record_schema_error( 'duplicate_identities_' . $key, $duplicates );
					return false;
				}
			}

			// PHASE 2 — APPLY (still under the same lock).
			foreach ( array( 'source_attribution', 'core_baseline' ) as $key ) {
				if ( ! self::migrate_identity_table( $key ) ) {
					return false;
				}
			}
			return true;
		} finally {
			self::release_migration_lock();
		}
	}

	/**
	 * Scans one identity table for duplicate logical identities using
	 * keyset pagination. PURE READ: no row or schema mutation happens here.
	 *
	 * @param string $key Short table key.
	 * @return array<int,string>|null Duplicate descriptions, or null on read error.
	 */
	private static function scan_identity_duplicates( string $key ): ?array {
		global $wpdb;

		$table   = self::table( $key );
		$select  = self::identity_select( self::table_columns( $key ), false );
		$grouped = array();
		$last_id = 0;
		$batch   = self::IDENTITY_BATCH_SIZE;

		while ( true ) {
			$before = $last_id;
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$select} FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d",
					$last_id,
					$batch
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				return null;
			}

			foreach ( $rows as $row ) {
				$id = (int) ( $row['id'] ?? 0 );
				if ( $id > $last_id ) {
					$last_id = $id;
				}
				$identity = self::item_hash(
					(string) ( $row['item_type'] ?? '' ),
					(string) ( $row['item_key'] ?? '' ),
					self::stored_role_component( $row )
				);
				$grouped[ $identity ][] = $id;
			}

			if ( count( $rows ) < $batch || $last_id <= $before ) {
				break;
			}
		}

		$duplicates = array();
		foreach ( $grouped as $identity => $ids ) {
			if ( count( $ids ) > 1 ) {
				$duplicates[] = $identity . ' (ids: ' . implode( ',', $ids ) . ')';
			}
		}
		return $duplicates;
	}

	/**
	 * Builds the minimal identity projection, substituting safe defaults for
	 * columns a legacy/partial table does not have yet.
	 *
	 * @param array<string> $columns   Columns present on the physical table.
	 * @param bool          $with_hash Include item_hash.
	 * @return string
	 */
	private static function identity_select( array $columns, bool $with_hash ): string {
		$parts   = array(
			'id',
			in_array( 'item_type', $columns, true ) ? 'item_type' : "'' AS item_type",
			in_array( 'item_key', $columns, true ) ? 'item_key' : "'' AS item_key",
			in_array( 'role_key', $columns, true ) ? 'role_key' : 'NULL AS role_key',
		);
		if ( $with_hash ) {
			$parts[] = in_array( 'item_hash', $columns, true ) ? 'item_hash' : "'' AS item_hash";
		}
		return implode( ', ', $parts );
	}

	/**
	 * Physical column names of a modeled table.
	 *
	 * @param string $key Short table key.
	 * @return array<string>
	 */
	private static function table_columns( string $key ): array {
		global $wpdb;
		$table = self::table( $key );
		return self::columns_from_show( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) );
	}

	/**
	 * Adds any missing identity columns with additive, data-preserving DDL.
	 * Runs under the migration lock; existing rows keep their values.
	 *
	 * @param string $key   Short table key.
	 * @param string $table Full table name.
	 * @return bool
	 */
	private static function ensure_identity_columns( string $key, string $table ): bool {
		global $wpdb;

		$columns = self::table_columns( $key );
		$had_hash = in_array( 'item_hash', $columns, true );

		$wanted = array(
			'item_type' => "ADD COLUMN item_type VARCHAR(20) NOT NULL DEFAULT ''",
			'item_key'  => "ADD COLUMN item_key VARCHAR(191) NOT NULL DEFAULT ''",
			'role_key'  => 'ADD COLUMN role_key VARCHAR(191) DEFAULT NULL',
			'item_hash' => "ADD COLUMN item_hash CHAR(64) NOT NULL DEFAULT ''",
		);
		foreach ( $wanted as $column => $ddl ) {
			if ( in_array( $column, $columns, true ) ) {
				continue;
			}
			if ( false === $wpdb->query( "ALTER TABLE {$table} {$ddl}" ) ) {
				self::record_schema_error( 'identity_column_failed_' . $key . '_' . $column );
				return false;
			}
			$columns[] = $column;
		}

		// Legacy hash column (CHAR(32)) widens to the canonical SHA-256 width.
		if ( $had_hash && false === $wpdb->query( "ALTER TABLE {$table} MODIFY item_hash CHAR(64) NOT NULL DEFAULT ''" ) ) {
			self::record_schema_error( 'item_hash_column_failed_' . $key );
			return false;
		}

		return true;
	}

	/**
	 * One table's Stop-All identity migration — applies to a row set that
	 * migrate_identity_storage() already scanned for duplicates.
	 *
	 * @param string $key Short table key.
	 * @return bool
	 */
	private static function migrate_identity_table( string $key ): bool {
		global $wpdb;

		if ( ! self::table_exists( $key ) ) {
			return true;
		}

		$table = self::table( $key );

		// 2) Ensure the identity columns exist before reading/using them. A
		//    legacy table missing role_key used to fail ADD COLUMN ... AFTER
		//    role_key and abort the whole upgrade before dbDelta could run.
		if ( ! self::ensure_identity_columns( $key, $table ) ) {
			return false;
		}

		// 3) Re-hash rows whose stored hash is not the canonical one, BEFORE
		//    the UNIQUE index exists. This order is required, not stylistic:
		//    a legacy table can hold DISTINCT logical identities whose OLD
		//    ambiguous md5 values collide (the exact defect AUD-09 fixes),
		//    so creating the index first would be refused by the engine and
		//    the migration could never repair those rows. Only the derived
		//    column is written; no row is removed or re-pointed, and the
		//    step-1 pre-flight guarantees the canonical values are distinct.
		//
		//    Keyset pagination keeps memory bounded on large populated tables
		//    while guaranteeing every row is visited exactly once.
		$rewritten = 0;
		$last_id   = 0;
		$batch     = self::IDENTITY_BATCH_SIZE;
		$columns   = self::table_columns( $key );
		$select    = self::identity_select( $columns, true );

		while ( true ) {
			$before = $last_id;
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$select} FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d",
					$last_id,
					$batch
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				self::record_schema_error( 'migration_read_failed_' . $key );
				return false;
			}

			foreach ( $rows as $row ) {
				$id = (int) ( $row['id'] ?? 0 );
				if ( $id > $last_id ) {
					$last_id = $id;
				}
				if ( ! isset( $row['id'] ) ) {
					continue;
				}
				$identity_hash = self::item_hash(
					(string) ( $row['item_type'] ?? '' ),
					(string) ( $row['item_key'] ?? '' ),
					self::stored_role_component( $row )
				);
				if ( Identity::is_canonical_hash( $row['item_hash'] ?? null ) && (string) ( $row['item_hash'] ?? '' ) === $identity_hash ) {
					continue;
				}
				if ( false === $wpdb->update( $table, array( 'item_hash' => $identity_hash ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ) ) {
					self::record_schema_error( 'item_hash_write_failed_' . $key );
					return false;
				}
				++$rewritten;
			}

			if ( count( $rows ) < $batch || $last_id <= $before ) {
				break;
			}
		}

		// 4) The UNIQUE index, now that the column holds distinct canonical
		//    values. From here the database itself refuses a second row for
		//    one identity; a refusal means a row appeared concurrently, so
		//    the pass STOPS and reports (no row deleted, merged or collapsed).
		if ( ! self::ensure_unique_identity_index( $key ) ) {
			return false;
		}

		// 5) Verify the constraint that now exists on the real schema.
		if ( ! self::has_unique_index( $key, 'item_hash_unique' ) ) {
			self::record_schema_error( 'item_hash_unique_missing_' . $key );
			return false;
		}

		if ( $rewritten > 0 ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Identity migration: re-hashed %d rows in %s from their stored values; no row was deleted, merged or collapsed.',
					$rewritten,
					$table
				)
			);
		}

		return true;
	}

	/**
	 * Duplicate identity groups in a row set — PURE READ (F-02A items 6/7).
	 *
	 * Identity is compared on the three logical fields through the canonical
	 * hash, so byte-identical duplicates are found exactly like legacy
	 * delimiter collisions. Nothing is selected, ranked or preferred: a
	 * group of two or more rows is simply reported.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with id/item_type/item_key/role_key.
	 * @return array<int,string> One "identity (ids: 1,2)" description per duplicate group.
	 */
	private static function identity_duplicate_groups( array $rows ): array {
		$grouped = array();
		foreach ( $rows as $row ) {
			$identity = self::item_hash(
				(string) ( $row['item_type'] ?? '' ),
				(string) ( $row['item_key'] ?? '' ),
				self::stored_role_component( $row )
			);
			$grouped[ $identity ][] = (int) ( $row['id'] ?? 0 );
		}

		$duplicates = array();
		foreach ( $grouped as $identity => $ids ) {
			if ( count( $ids ) > 1 ) {
				$duplicates[] = $identity . ' (ids: ' . implode( ',', $ids ) . ')';
			}
		}
		return $duplicates;
	}

	/**
	 * The role_key component of an identity EXACTLY as stored (F-02A items
	 * 3/4).
	 *
	 * A stored NULL stays NULL and a stored empty string stays the empty
	 * string: no trimming, no case folding, no normalization. Mapping them
	 * together here would make a `role_key = ''` row and a `role_key IS
	 * NULL` row look like one identity, which the owner's contract
	 * explicitly forbids.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @return string|null
	 */
	private static function stored_role_component( array $row ): ?string {
		if ( ! array_key_exists( 'role_key', $row ) || null === $row['role_key'] ) {
			return null;
		}

		return (string) $row['role_key'];
	}

	/**
	 * Reports a Stop-All duplicate finding. Diagnostics only — this method
	 * never writes, deletes or re-points anything.
	 *
	 * @param string             $key        Short table key.
	 * @param array<int,string>  $duplicates Duplicate descriptions.
	 * @return void
	 */
	private static function report_identity_duplicates( string $key, array $duplicates ): void {
		error_log(
			sprintf(
				'[synergy-role-manager] Identity migration STOPPED for %s: %d duplicate logical identity group(s) found — %s. No row was deleted, merged, collapsed or modified; resolve the duplicates manually, then re-run the migration. See the arm_schema_error option.',
				$key,
				count( $duplicates ),
				implode( '; ', $duplicates )
			)
		);
	}

	/**
	 * MySQL advisory lock around the whole migration (F-02A item 13).
	 *
	 * The lock is connection-scoped and released in a finally block; a
	 * server without GET_LOCK support returns null, which fails closed (the
	 * migration refuses to run unprotected rather than mutating concurrently).
	 *
	 * @return bool
	 */
	private static function acquire_migration_lock(): bool {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', self::MIGRATION_LOCK_NAME ) );

		return null !== $result && '1' === (string) $result;
	}

	/**
	 * @return void
	 */
	private static function release_migration_lock(): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::MIGRATION_LOCK_NAME ) );
	}

	/**
	 * Creates the UNIQUE identity index when absent and verifies it.
	 *
	 * @param string $key Short table key.
	 * @return bool
	 */
	private static function ensure_unique_identity_index( string $key ): bool {
		global $wpdb;

		if ( self::has_unique_index( $key, 'item_hash_unique' ) ) {
			return true;
		}

		$table  = self::table( $key );
		$result = $wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY item_hash_unique (item_hash)" );

		if ( false === $result ) {
			// The engine refused (duplicates appeared, or the key is too
			// wide). Either way the migration stops; no row was touched.
			self::record_schema_error( 'unique_index_failed_' . $key );
			return false;
		}

		return self::has_unique_index( $key, 'item_hash_unique' );
	}

	/**
	 * Whether a named UNIQUE index exists on the real table.
	 *
	 * @param string $key        Short table key.
	 * @param string $index_name Index name.
	 * @return bool
	 */
	private static function has_unique_index( string $key, string $index_name ): bool {
		global $wpdb;

		$table = self::table( $key );
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $row ) {
			if ( ( $row['Key_name'] ?? null ) === $index_name ) {
				return 0 === (int) ( $row['Non_unique'] ?? 0 );
			}
		}
		return false;
	}

	/**
	 * F-02B / AUD-11 — widens the EXISTING audit_log.object_key column.
	 *
	 * The object_key format is unchanged and nothing is hashed or moved to a
	 * replacement column: the format is
	 * `item_type|item_key|role_key` (with a trailing `|` for roles and the
	 * `|row<digits>` disambiguator used by the reconciliation audit), so the
	 * maximum generated value is 418 characters:
	 *   `capability` (10) + `|` + 191 (item_key) + `|` + 191 (role_key)
	 *   + `|row` + a 20-digit BIGINT UNSIGNED row id.
	 * 191 would clip it; the EXISTING column is widened to 420 (a 2-character
	 * margin over the proven worst case) — no replacement column, no hashing.
	 *
	 * Index sizing (utf8mb4 = 4 bytes/char): object_lookup is
	 * object_type(20) + object_key(200) = 80 + 800 = 880 bytes, under the
	 * 1000-byte ceiling every engine this plugin supports must honour; the
	 * stored value stays VARCHAR(420) and is compared in full, so only index
	 * pruning precision is bounded (exactly like item_lookup elsewhere).
	 *
	 * Idempotent: the column is only modified when narrower, the index only
	 * rebuilt when it still indexes the full column, and the is_rolled_back
	 * index only added when absent. Existing rows are never rewritten.
	 *
	 * @return bool
	 */
	private static function migrate_audit_object_key(): bool {
		global $wpdb;

		if ( ! self::table_exists( 'audit_log' ) ) {
			return true; // Fresh install: dbDelta creates it complete.
		}

		if ( ! self::acquire_migration_lock() ) {
			self::record_schema_error( 'audit_key_lock_unavailable' );
			return false;
		}

		try {
			$table = self::table( 'audit_log' );

			// 1) Inspect the existing column and its lookup index up front.
			//    A catalog that reports the column but not its type (test
			//    doubles) is treated as "already wide enough": the widening is
			//    a real-server operation, and guessing a width from an absent
			//    type would re-issue the ALTER on every pass.
			$found_column = false;
			$width        = null;
			foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) as $column ) {
				if ( 'object_key' === ( $column['Field'] ?? '' ) ) {
					$found_column = true;
					if ( preg_match( '/varchar\((\d+)\)/i', (string) ( $column['Type'] ?? '' ), $m ) ) {
						$width = (int) $m[1];
					}
				}
			}
			if ( ! $found_column ) {
				// SRM-1115-003: a partially created legacy table may lack the
				// column entirely. Add it additively (existing rows get the
				// empty-string default) instead of failing the upgrade before
				// dbDelta has a chance to run.
				if ( false === $wpdb->query( "ALTER TABLE {$table} ADD COLUMN object_key VARCHAR(" . self::AUDIT_OBJECT_KEY_LENGTH . ") NOT NULL DEFAULT ''" ) ) {
					self::record_schema_error( 'audit_object_key_missing' );
					return false;
				}
				$found_column = true;
				$width        = self::AUDIT_OBJECT_KEY_LENGTH;
			}
			// 2) object_lookup must index only a prefix of the wider column.
			//    On engines with the 1000-byte composite-key ceiling, an
			//    EXISTING full-column index on the old VARCHAR(191) cannot be
			//    carried through the widening ALTER (191×4 + 20×4 = 844 bytes
			//    today, but 420×4 + 80 = 1760 would be refused), so the index
			//    is dropped FIRST and rebuilt on a 200-character prefix. Only
			//    index metadata changes; no row is read or rewritten.
			//
			//    SRM-1115-003: if the widening ALTER fails, the dropped index
			//    is restored (original definition) before returning false —
			//    a failed migration must never leave the lookup index lost.
			$has_lookup   = false;
			$prefix_known = false;
			$prefix       = 0;
			foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $index ) {
				if ( 'object_lookup' !== ( $index['Key_name'] ?? '' ) ) {
					continue;
				}
				$has_lookup = true;
				if ( isset( $index['Column_name'] ) && 'object_key' === $index['Column_name'] ) {
					$prefix_known = true;
					$prefix       = null === ( $index['Sub_part'] ?? null ) ? 0 : (int) $index['Sub_part'];
				}
			}
			$needs_widen               = null !== $width && $width < self::AUDIT_OBJECT_KEY_LENGTH;
			$lookup_covers_full_column = $has_lookup && $prefix_known && 0 === $prefix;
			$index_dropped             = false;
			if ( $needs_widen && $lookup_covers_full_column ) {
				if ( false === $wpdb->query( "ALTER TABLE {$table} DROP INDEX object_lookup" ) ) {
					self::record_schema_error( 'audit_object_lookup_drop_failed' );
					return false;
				}
				$has_lookup    = false;
				$index_dropped = true;
			}

			// 3) Column width (data-preserving widening only). A catalog that
			//    reports the column but not its type (test doubles) is treated
			//    as "already wide enough": the widening is a real-server
			//    operation, and guessing a width from an absent type would
			//    re-issue the ALTER on every pass.
			if ( $needs_widen ) {
				$result = $wpdb->query( "ALTER TABLE {$table} MODIFY object_key VARCHAR(" . self::AUDIT_OBJECT_KEY_LENGTH . ") NOT NULL" );
				if ( false === $result ) {
					if ( $index_dropped ) {
						// Restore the original full-column lookup index so a
						// failed widening leaves the schema no worse than it
						// was found.
						if ( false === $wpdb->query( "ALTER TABLE {$table} ADD KEY object_lookup (object_type, object_key)" ) ) {
							self::record_schema_error( 'audit_object_lookup_restore_failed' );
						}
					}
					self::record_schema_error( 'audit_object_key_widen_failed' );
					return false;
				}
			}

			if ( ! $has_lookup ) {
				if ( false === $wpdb->query( "ALTER TABLE {$table} ADD KEY object_lookup (object_type, object_key(" . self::AUDIT_OBJECT_KEY_INDEX_PREFIX . "))" ) ) {
					self::record_schema_error( 'audit_object_lookup_rebuild_failed' );
					return false;
				}
			}

			// 4) AUD-22: the indexes the REST list actually uses. A migrated
			//    table must end up with the SAME indexes a fresh install gets —
			//    before this, the widening path only added rolled_back_lookup
			//    and left `user_id` (a documented filter, full-scanned) and
			//    `created_at` (the default listing order) unindexed.
			//
			//    Evidence (EXPLAIN, 5,000 seeded rows, MySQL 9.1.0):
			//      · is_rolled_back = 0      → rolled_back_lookup (ref)
			//      · object_type = 'x'       → object_lookup prefix (ref)
			//      · user_id = 7             → ALL (5,000 rows) without an index
			//      · no filter, ORDER BY     → ALL + filesort (the optimizer
			//        does not use created_at alone for the DESC,id DESC order,
			//        so no extra/duplicate index is invented here)
			//    Object_type is already served by the object_lookup prefix, so
			//    no third index is added for it.
			$indexes = self::indexes_from_show( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) );
			$wanted  = array(
				'rolled_back_lookup' => 'ADD KEY rolled_back_lookup (is_rolled_back, created_at)',
				'user_lookup'        => 'ADD KEY user_lookup (user_id)',
				'created_lookup'     => 'ADD KEY created_lookup (created_at)',
			);
			foreach ( $wanted as $index_name => $clause ) {
				if ( in_array( $index_name, $indexes, true ) ) {
					continue;
				}
				if ( false === $wpdb->query( "ALTER TABLE {$table} {$clause}" ) ) {
					self::record_schema_error( 'audit_' . $index_name . '_failed' );
					return false;
				}
			}

			return true;
		} finally {
			self::release_migration_lock();
		}
	}

	/**
	 * Maps rows returned by `SHOW INDEX ...` to their key names.
	 *
	 * @param array $rows SHOW INDEX rows.
	 * @return array<string>
	 */
	private static function indexes_from_show( array $rows ): array {
		$names = array();
		foreach ( $rows as $row ) {
			$name = is_array( $row ) && isset( $row['Key_name'] )
				? $row['Key_name']
				: ( is_object( $row ) && isset( $row->Key_name ) ? $row->Key_name : null );
			if ( null !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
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
			item_hash CHAR(64) NOT NULL,
			is_core TINYINT(1) NOT NULL DEFAULT 1,
			is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
			overridden_source VARCHAR(191) DEFAULT NULL,
			overridden_by BIGINT UNSIGNED DEFAULT NULL,
			overridden_at DATETIME DEFAULT NULL,
			captured_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY item_hash_unique (item_hash),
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
			item_hash CHAR(64) NOT NULL,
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
			object_key VARCHAR(" . self::AUDIT_OBJECT_KEY_LENGTH . ") NOT NULL,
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
			KEY object_lookup (object_type, object_key(" . self::AUDIT_OBJECT_KEY_INDEX_PREFIX . ")),
			KEY user_lookup (user_id),
			KEY rolled_back_lookup (is_rolled_back, created_at),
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
			target_type VARCHAR(24) NOT NULL DEFAULT 'capability',
			target_value VARCHAR(191) DEFAULT NULL,
			action_config TEXT DEFAULT NULL,
			created_by BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY cap_lookup (capability_key),
			KEY role_lookup (role_key),
			KEY active_lookup (is_active),
			KEY target_lookup (target_type, target_value)
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 7) Role Lifecycle: a time-limited role assignment. Separate from the
		//    Rule Builder on purpose: a RULE answers "when is this rule active",
		//    an ASSIGNMENT answers "how long does this user keep this role".
		//
		//    previous_roles_json is the user's complete role set at grant time.
		//    It is only used by the opt-in "restore previous roles" expiration
		//    behavior, and even then only when the role set has not been changed
		//    by anyone else since the grant (see
		//    RoleLifecycleService::apply_expiration()).
		// ---------------------------------------------------------------
		$table = self::table( 'role_lifecycles' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			role_key VARCHAR(191) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			expires_at DATETIME NOT NULL,
			previous_roles_json LONGTEXT DEFAULT NULL,
			granted_by BIGINT UNSIGNED DEFAULT NULL,
			granted_at DATETIME NOT NULL,
			renewal_count INT NOT NULL DEFAULT 0,
			last_event_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY user_lookup (user_id, status),
			KEY expiry_lookup (status, expires_at),
			KEY role_lookup (role_key)
		) {$charset_collate};";

		// ---------------------------------------------------------------
		// 8) Role Lifecycle events: assignment, renewal, expiration,
		//    restoration and cancellation history. Append-only.
		// ---------------------------------------------------------------
		$table = self::table( 'role_lifecycle_events' );
		$sql[] = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			lifecycle_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			role_key VARCHAR(191) NOT NULL,
			event_type VARCHAR(20) NOT NULL,
			detail TEXT DEFAULT NULL,
			actor_id BIGINT UNSIGNED DEFAULT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY lifecycle_lookup (lifecycle_id, created_at),
			KEY type_lookup (event_type)
		) {$charset_collate};";

		// In-place upgrades for populated tables, run BEFORE dbDelta and
		// BEFORE anything else touches data:
		//  - identity storage (F-02A): STOP-ALL duplicate detection, then the
		//    canonical hash column/index for source_attribution AND
		//    core_baseline;
		//  - audit_log.object_key widening (F-02B/AUD-11).
		// A failure here is a real stop: dbDelta is not run, the stored
		// version is not advanced, and nothing was deleted.
		if ( ! self::migrate_identity_storage() ) {
			return false;
		}
		if ( ! self::migrate_audit_object_key() ) {
			return false;
		}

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
				'[synergy-role-manager] Schema recovery succeeded (trigger: ' . $trigger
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
			'[synergy-role-manager] Database schema recovery FAILED (' . $context . '): '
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
