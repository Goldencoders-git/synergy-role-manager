<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

use SynergyRoleManager\Tracking\CoreBaselineReference;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Database {

	const DB_VERSION_OPTION = 'arm_db_version';

		const DB_VERSION = '1.1.4';

	const MIGRATION_LOCK_NAME = 'arm_identity_migration';

	const AUDIT_OBJECT_KEY_LENGTH = 420;

	const AUDIT_OBJECT_KEY_INDEX_PREFIX = 200;

	const SCHEMA_ERROR_OPTION = 'arm_schema_error';

	const REQUIRED_COLUMNS = array(
		'core_baseline'      => array( 'item_type', 'item_key', 'role_key', 'item_hash', 'is_core', 'captured_at' ),
		'snapshots'          => array( 'snapshot_type', 'trigger_event', 'roles_data', 'created_at' ),
		'source_attribution' => array( 'item_type', 'item_key', 'role_key', 'item_hash', 'source_type', 'confidence', 'resolved_by_layer', 'is_manually_overridden', 'last_resolved_at' ),
		'backtrace_log'      => array( 'action_type', 'role_key', 'capability_key', 'created_at' ),
		'audit_log'          => array( 'action_type', 'object_type', 'object_key', 'before_state', 'after_state', 'created_at' ),
		'rules'              => array( 'rule_name', 'conditions_json', 'match_logic', 'rule_action', 'is_active', 'created_at', 'updated_at' ),
	);

	/**
 * @var bool
 */
	private static $request_checked = false;

	/**
 * @var bool
 */
	private static $request_ok = false;

	/**
 * @param string $key e.g. 'core_baseline', 'snapshots', 'source_attribution',
 * 'backtrace_log', 'audit_log', 'rules'.
 * @return string
 */
	public static function table( string $key ): string {
		global $wpdb;
		return $wpdb->prefix . ARM_TABLE_PREFIX . $key;
	}

	/**
 * @param string      $item_type 'role' | 'capability' | …
 * @param string      $item_key  Role/capability key.
 * @param string|null $role_key  Role for capability rows; null for roles.
 * @return string 64-char lowercase hex hash (never null/empty).
 */
	public static function item_hash( string $item_type, string $item_key, ?string $role_key ): string {

		return Identity::item_hash( $item_type, $item_key, $role_key );
	}

	/**
 * @param string $key Short table key (e.g. 'source_attribution').
 * @return bool
 */
	public static function table_exists( string $key ): bool {
		global $wpdb;
		$name = self::table( $key );
		return null !== $wpdb->get_var( "SHOW TABLES LIKE '{$name}'" );
	}

	/**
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
 * @return bool
 */
	public static function schema_ok(): bool {
		return array() === self::schema_health();
	}

	/**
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

			if ( 'source_attribution' === $key || 'core_baseline' === $key ) {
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
 * @return bool True when identity storage is verified ready.
 */
	private static function migrate_identity_storage(): bool {
		global $wpdb;

		if ( ! self::table_exists( 'source_attribution' ) && ! self::table_exists( 'core_baseline' ) ) {
			return true;
		}

		if ( ! self::acquire_migration_lock() ) {

			self::record_schema_error( 'migration_lock_unavailable' );
			return false;
		}

		try {

			$pending = array();
			foreach ( array( 'source_attribution', 'core_baseline' ) as $key ) {
				if ( ! self::table_exists( $key ) ) {
					continue;
				}

				$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table( $key ), ARRAY_A );
				if ( ! is_array( $rows ) ) {
					self::record_schema_error( 'migration_read_failed_' . $key );
					return false;
				}

				$duplicates = self::identity_duplicate_groups( $rows );
				if ( array() !== $duplicates ) {
					self::report_identity_duplicates( $key, $duplicates );
					self::record_schema_error( 'duplicate_identities_' . $key, $duplicates );
					return false;
				}

				$pending[ $key ] = $rows;
			}

			foreach ( $pending as $key => $rows ) {
				if ( ! self::migrate_identity_table( $key, $rows ) ) {
					return false;
				}
			}
			return true;
		} finally {
			self::release_migration_lock();
		}
	}

	/**
 * @param string                          $key  Short table key.
 * @param array<int,array<string,mixed>>  $rows Rows read during the scan phase.
 * @return bool
 */
	private static function migrate_identity_table( string $key, array $rows ): bool {
		global $wpdb;

		if ( ! self::table_exists( $key ) ) {
			return true;
		}

		$table = self::table( $key );

		$columns = self::columns_from_show( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ) );
		$sql     = in_array( 'item_hash', $columns, true )
			? "ALTER TABLE {$table} MODIFY item_hash CHAR(64) NOT NULL DEFAULT ''"
			: "ALTER TABLE {$table} ADD COLUMN item_hash CHAR(64) NOT NULL DEFAULT '' AFTER role_key";
		if ( false === $wpdb->query( $sql ) ) {
			self::record_schema_error( 'item_hash_column_failed_' . $key );
			return false;
		}

		$rewritten = 0;
		foreach ( $rows as $row ) {
			if ( ! isset( $row['id'] ) ) {
				continue;
			}
			$identity_hash = self::item_hash(
				(string) ( $row['item_type'] ?? '' ),
				(string) ( $row['item_key'] ?? '' ),
				self::stored_role_component( $row )
			);
			if ( Identity::is_canonical_hash( $row['item_hash'] ?? null ) && (string) $row['item_hash'] === $identity_hash ) {
				continue;
			}
			if ( false === $wpdb->update( $table, array( 'item_hash' => $identity_hash ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) ) ) {
				self::record_schema_error( 'item_hash_write_failed_' . $key );
				return false;
			}
			++$rewritten;
		}

		if ( ! self::ensure_unique_identity_index( $key ) ) {
			return false;
		}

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

			self::record_schema_error( 'unique_index_failed_' . $key );
			return false;
		}

		return self::has_unique_index( $key, 'item_hash_unique' );
	}

	/**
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
 * @return bool
 */
	private static function migrate_audit_object_key(): bool {
		global $wpdb;

		if ( ! self::table_exists( 'audit_log' ) ) {
			return true;
		}

		if ( ! self::acquire_migration_lock() ) {
			self::record_schema_error( 'audit_key_lock_unavailable' );
			return false;
		}

		try {
			$table = self::table( 'audit_log' );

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
				self::record_schema_error( 'audit_object_key_missing' );
				return false;
			}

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
			$lookup_covers_full_column = $has_lookup && $prefix_known && 0 === $prefix;
			if ( $lookup_covers_full_column ) {
				if ( false === $wpdb->query( "ALTER TABLE {$table} DROP INDEX object_lookup" ) ) {
					self::record_schema_error( 'audit_object_lookup_drop_failed' );
					return false;
				}
				$has_lookup = false;
			}

			if ( null !== $width && $width < self::AUDIT_OBJECT_KEY_LENGTH ) {
				$result = $wpdb->query( "ALTER TABLE {$table} MODIFY object_key VARCHAR(" . self::AUDIT_OBJECT_KEY_LENGTH . ") NOT NULL" );
				if ( false === $result ) {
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
 * @return bool True when every required table/column survived verification.
 */
	public static function create_tables(): bool {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset_collate = $wpdb->get_charset_collate();

		$sql = array();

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

		if ( ! self::migrate_identity_storage() ) {
			return false;
		}
		if ( ! self::migrate_audit_object_key() ) {
			return false;
		}

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		$ok = self::schema_ok();
		if ( ! $ok ) {
			self::record_schema_error( 'verification_after_create_tables', self::schema_health() );
			return false;
		}

		self::clear_schema_error();
		return true;
	}

	/**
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
 * @param string $trigger Why the pass ran (diagnostics only).
 * @return bool
 */
	private static function run_recovery( string $trigger ): bool {
		$pre_defects = self::schema_health();

		$repaired = self::create_tables();
		if ( ! $repaired ) {

			return false;
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		self::clear_schema_error();
		if ( array() !== $pre_defects ) {
			error_log(
				'[synergy-role-manager] Schema recovery succeeded (trigger: ' . $trigger
				. '; repaired: ' . implode( ', ', $pre_defects ) . ').'
				);
		}

		CoreBaselineReference::maybe_recover_baseline();

		return true;
	}

	/**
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

		if ( array() !== self::missing_tables() ) {
			self::run_recovery( 'tables_missing' );
			return;
		}

		if ( array() !== self::missing_required_columns() ) {
			self::run_recovery( 'columns_missing' );
		}
	}

	/**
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
 * @return void
 */
	private static function clear_schema_error(): void {
		if ( get_option( self::SCHEMA_ERROR_OPTION ) !== false ) {
			delete_option( self::SCHEMA_ERROR_OPTION );
		}
	}

	/**
 * @return void
 */
	public static function reset_request_state(): void {
		self::$request_checked = false;
		self::$request_ok      = false;
	}
}
