<?php
/**
 * Real-MySQL migration matrix for SRM-1115 remediation (disposable DB only).
 * Usage: SRM_ISO_DB=srm_mig_1115 php migration-scenarios.php <scenario>
 */

$iso = getenv( 'SRM_ISO_ABS' ) ?: 'C:/Users/Synergy/AppData/Local/Temp/opencode/srm-wp-remediation-1115';
require $iso . '/wp-load.php';
require_once $iso . '/wp-content/plugins/synergy-role-manager/synergy-role-manager.php';

use SynergyRoleManager\Core\Activator;
use SynergyRoleManager\Core\Database;

global $wpdb;

$scenario = isset( $argv[1] ) ? (string) $argv[1] : '';
$result   = array(
	'scenario'  => $scenario,
	'database'  => DB_NAME,
	'started'   => gmdate( 'c' ),
	'checks'    => array(),
	'details'   => array(),
);
$failures = 0;

function srm_check( string $name, bool $pass, $detail = null ): void {
	global $result, $failures;
	$result['checks'][] = array( 'name' => $name, 'pass' => $pass, 'detail' => $detail );
	if ( ! $pass ) {
		$failures++;
	}
}

function srm_sql( string $sql ) {
	global $wpdb;
	$res = $wpdb->query( $sql );
	if ( false === $res ) {
		throw new RuntimeException( 'SQL failed: ' . $sql . ' :: ' . $wpdb->last_error );
	}
	return $res;
}

function srm_reset_all(): void {
	global $wpdb;
	foreach ( array_keys( Database::REQUIRED_COLUMNS ) as $key ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Database::table( $key ) );
	}
	$option_names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'arm\\_%'" );
	foreach ( $option_names as $option_name ) {
		delete_option( $option_name );
	}
	Database::reset_request_state();
}

function srm_existing_arm_tables(): array {
	global $wpdb;
	$rows = $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}arm\\_%'" );
	sort( $rows );
	return $rows;
}

function srm_columns( string $key ): array {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_results( 'SHOW COLUMNS FROM ' . Database::table( $key ), ARRAY_A ) as $row ) {
		$out[ $row['Field'] ] = $row['Type'] . ( isset( $row['Null'] ) ? ' null=' . $row['Null'] : '' );
	}
	return $out;
}

function srm_indexes( string $key ): array {
	global $wpdb;
	$out = array();
	foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . Database::table( $key ), ARRAY_A ) as $row ) {
		$name = $row['Key_name'];
		if ( ! isset( $out[ $name ] ) ) {
			$out[ $name ] = array( 'unique' => 0 === (int) $row['Non_unique'], 'cols' => array() );
		}
		$out[ $name ]['cols'][ (int) $row['Seq_in_index'] ] = $row['Column_name'] . ( null === $row['Sub_part'] ? '' : '(' . $row['Sub_part'] . ')' );
	}
	foreach ( $out as &$idx ) {
		ksort( $idx['cols'] );
		$idx['cols'] = array_values( $idx['cols'] );
	}
	return $out;
}

function srm_checksum( string $key ): string {
	global $wpdb;
	$row = $wpdb->get_row( 'CHECKSUM TABLE ' . Database::table( $key ), ARRAY_N );
	return (string) ( $row[1] ?? '' );
}

function srm_count( string $key ): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table( $key ) );
}

$collate = $wpdb->get_charset_collate();

try {
	switch ( $scenario ) {

		case 'fresh_activation':
			srm_reset_all();
			Activator::activate();
			$tables = srm_existing_arm_tables();
			$result['details']['tables'] = $tables;
			$result['details']['db_version'] = get_option( Database::DB_VERSION_OPTION );
			$result['details']['baseline_captured'] = get_option( Activator::BASELINE_CAPTURED_OPTION );
			$result['details']['schema_health'] = Database::schema_health();
			$result['details']['baseline_rows'] = srm_count( 'core_baseline' );
			$result['details']['attribution_rows'] = srm_count( 'source_attribution' );
			$result['details']['source_attribution_columns'] = srm_columns( 'source_attribution' );
			$result['details']['source_attribution_indexes'] = srm_indexes( 'source_attribution' );
			$result['details']['core_baseline_indexes'] = srm_indexes( 'core_baseline' );
			$result['details']['audit_log_indexes'] = srm_indexes( 'audit_log' );
			$result['details']['audit_log_columns'] = srm_columns( 'audit_log' );

			srm_check( 'eight required tables exist', 8 === count( $tables ), $tables );
			srm_check( 'arm_db_version is 1.1.6', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ), get_option( Database::DB_VERSION_OPTION ) );
			srm_check( 'baseline captured flag set', false !== get_option( Activator::BASELINE_CAPTURED_OPTION ), get_option( Activator::BASELINE_CAPTURED_OPTION ) );
			srm_check( 'schema_health empty', array() === Database::schema_health(), Database::schema_health() );
			srm_check( 'no arm_schema_error', false === get_option( Database::SCHEMA_ERROR_OPTION ), get_option( Database::SCHEMA_ERROR_OPTION ) );
			srm_check( 'baseline rows captured', srm_count( 'core_baseline' ) > 0, srm_count( 'core_baseline' ) );
			srm_check( 'attribution rows seeded', srm_count( 'source_attribution' ) > 0, srm_count( 'source_attribution' ) );
			srm_check( 'unique canonical hash index on source_attribution', isset( srm_indexes( 'source_attribution' )['item_hash_unique'] ) && srm_indexes( 'source_attribution' )['item_hash_unique']['unique'] );
			srm_check( 'unique canonical hash index on core_baseline', isset( srm_indexes( 'core_baseline' )['item_hash_unique'] ) && srm_indexes( 'core_baseline' )['item_hash_unique']['unique'] );
			$audit_cols = srm_columns( 'audit_log' );
			srm_check( 'audit object_key widened to varchar(420)', isset( $audit_cols['object_key'] ) && 0 === stripos( $audit_cols['object_key'], 'varchar(420)' ), $audit_cols['object_key'] ?? null );
			$audit_idx = srm_indexes( 'audit_log' );
			srm_check( 'audit object_lookup prefix(200)', isset( $audit_idx['object_lookup'] ) && in_array( 'object_key(200)', $audit_idx['object_lookup']['cols'], true ), $audit_idx['object_lookup'] ?? null );
			srm_check( 'audit list indexes exist', isset( $audit_idx['rolled_back_lookup'], $audit_idx['user_lookup'], $audit_idx['created_lookup'] ), array_keys( $audit_idx ) );
			break;

		case 'upgrade_missing_columns':
			srm_reset_all();
			// Legacy source_attribution: missing role_key AND item_hash.
			srm_sql( "CREATE TABLE " . Database::table( 'source_attribution' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_type VARCHAR(20) NOT NULL,
				item_key VARCHAR(191) NOT NULL,
				source_type VARCHAR(20) NOT NULL,
				source_name VARCHAR(191) DEFAULT NULL,
				confidence VARCHAR(20) NOT NULL DEFAULT 'medium',
				resolved_by_layer VARCHAR(20) NOT NULL,
				is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
				last_resolved_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$collate}" );
			srm_sql( "INSERT INTO " . Database::table( 'source_attribution' ) . " (item_type,item_key,source_type,confidence,resolved_by_layer,last_resolved_at) VALUES
				('role','editor','core','medium','layer3_baseline','2026-01-01 00:00:00'),
				('capability','read','core','medium','layer3_baseline','2026-01-01 00:00:00')" );
			// Legacy audit_log: missing object_key everywhere.
			srm_sql( "CREATE TABLE " . Database::table( 'audit_log' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				action_type VARCHAR(30) NOT NULL,
				object_type VARCHAR(20) NOT NULL,
				before_state LONGTEXT DEFAULT NULL,
				after_state LONGTEXT DEFAULT NULL,
				user_id BIGINT UNSIGNED DEFAULT NULL,
				user_login VARCHAR(60) DEFAULT NULL,
				ip_address VARCHAR(45) DEFAULT NULL,
				is_rolled_back TINYINT(1) NOT NULL DEFAULT 0,
				rolled_back_at DATETIME DEFAULT NULL,
				rolled_back_by BIGINT UNSIGNED DEFAULT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$collate}" );
			srm_sql( "INSERT INTO " . Database::table( 'audit_log' ) . " (action_type,object_type,before_state,after_state,created_at) VALUES ('add_cap','capability','{}','{}','2026-01-01 00:00:00')" );
			update_option( Database::DB_VERSION_OPTION, '1.1.0' );
			Database::reset_request_state();

			$ok = Database::ensure_schema();
			$result['details']['ensure_schema'] = $ok;
			$result['details']['schema_health'] = Database::schema_health();
			$result['details']['source_attribution_columns'] = srm_columns( 'source_attribution' );
			$result['details']['source_attribution_rows'] = $wpdb->get_results( 'SELECT id,item_type,item_key,role_key,item_hash FROM ' . Database::table( 'source_attribution' ) . ' ORDER BY id', ARRAY_A );
			$result['details']['audit_log_columns'] = srm_columns( 'audit_log' );
			$result['details']['audit_log_rows'] = $wpdb->get_results( 'SELECT * FROM ' . Database::table( 'audit_log' ) . ' ORDER BY id', ARRAY_A );
			$result['details']['audit_log_indexes'] = srm_indexes( 'audit_log' );
			$result['details']['schema_error'] = get_option( Database::SCHEMA_ERROR_OPTION );
			$result['details']['db_version'] = get_option( Database::DB_VERSION_OPTION );

			srm_check( 'ensure_schema true', true === $ok );
			srm_check( 'schema_health empty after upgrade', array() === Database::schema_health(), Database::schema_health() );
			$cols = srm_columns( 'source_attribution' );
			srm_check( 'role_key added', isset( $cols['role_key'] ) );
			srm_check( 'item_hash added as CHAR(64)', isset( $cols['item_hash'] ) && 0 === stripos( $cols['item_hash'], 'char(64)' ), $cols['item_hash'] ?? null );
			$rows = $wpdb->get_results( 'SELECT * FROM ' . Database::table( 'source_attribution' ) . ' ORDER BY id', ARRAY_A );
			srm_check( 'both legacy attribution rows preserved', 2 === count( $rows ) );
			srm_check( 'row hashes canonical', 2 === count( $rows ) && Database::item_hash( 'role', 'editor', null ) === $rows[0]['item_hash'] && Database::item_hash( 'capability', 'read', null ) === $rows[1]['item_hash'] );
			srm_check( 'unique hash index created on source_attribution', isset( srm_indexes( 'source_attribution' )['item_hash_unique'] ) );
			$acols = srm_columns( 'audit_log' );
			srm_check( 'audit object_key added as varchar(420)', isset( $acols['object_key'] ) && 0 === stripos( $acols['object_key'], 'varchar(420)' ), $acols['object_key'] ?? null );
			$aidx = srm_indexes( 'audit_log' );
			srm_check( 'audit lookup prefix index created', isset( $aidx['object_lookup'] ) && in_array( 'object_key(200)', $aidx['object_lookup']['cols'], true ), $aidx['object_lookup'] ?? null );
			srm_check( 'audit list indexes created', isset( $aidx['rolled_back_lookup'], $aidx['user_lookup'], $aidx['created_lookup'] ), array_keys( $aidx ) );
			srm_check( 'audit row preserved', 1 === srm_count( 'audit_log' ) );
			srm_check( 'version advanced to 1.1.6', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ), get_option( Database::DB_VERSION_OPTION ) );
			srm_check( 'schema_error cleared', false === get_option( Database::SCHEMA_ERROR_OPTION ), get_option( Database::SCHEMA_ERROR_OPTION ) );
			break;

		case 'populated_legacy_batch':
			srm_reset_all();
			// Legacy populated source_attribution with CHAR(32) hash and NO unique index;
			// every row carries the same (colliding) legacy md5 value.
			srm_sql( "CREATE TABLE " . Database::table( 'source_attribution' ) . " (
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
				PRIMARY KEY (id)
			) {$collate}" );
			$values = array();
			for ( $i = 1; $i <= 1205; $i++ ) {
				$values[] = sprintf( "('capability','cap_%d','editor','d41d8cd98f00b204e9800998ecf8427e','core','legacy','medium','layer3_baseline',0,'2026-01-01 00:00:00')", $i );
			}
			foreach ( array_chunk( $values, 200 ) as $chunk ) {
				srm_sql( "INSERT INTO " . Database::table( 'source_attribution' ) . " (item_type,item_key,role_key,item_hash,source_type,source_name,confidence,resolved_by_layer,is_manually_overridden,last_resolved_at) VALUES " . implode( ',', $chunk ) );
			}
			// Legacy populated core_baseline with CHAR(32) hash and no unique index.
			srm_sql( "CREATE TABLE " . Database::table( 'core_baseline' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_type VARCHAR(20) NOT NULL,
				item_key VARCHAR(191) NOT NULL,
				role_key VARCHAR(191) DEFAULT NULL,
				item_hash CHAR(32) NOT NULL,
				is_core TINYINT(1) NOT NULL DEFAULT 1,
				is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
				overridden_source VARCHAR(191) DEFAULT NULL,
				overridden_by BIGINT UNSIGNED DEFAULT NULL,
				overridden_at DATETIME DEFAULT NULL,
				captured_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$collate}" );
			$bvalues = array();
			for ( $i = 1; $i <= 620; $i++ ) {
				$bvalues[] = sprintf( "('role','role_%d',NULL,'d41d8cd98f00b204e9800998ecf8427e',1,0,'2026-01-01 00:00:00')", $i );
			}
			foreach ( array_chunk( $bvalues, 200 ) as $chunk ) {
				srm_sql( "INSERT INTO " . Database::table( 'core_baseline' ) . " (item_type,item_key,role_key,item_hash,is_core,is_manually_overridden,captured_at) VALUES " . implode( ',', $chunk ) );
			}
			// Legacy audit_log: narrow object_key + full-column object_lookup index, 300 rows.
			srm_sql( "CREATE TABLE " . Database::table( 'audit_log' ) . " (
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
				PRIMARY KEY (id),
				KEY object_lookup (object_type, object_key)
			) {$collate}" );
			$avalues = array();
			for ( $i = 1; $i <= 300; $i++ ) {
				$key = 'capability|cap_' . $i . '|editor';
				$avalues[] = sprintf( "('add_cap','capability','%s','{}','{}',1,'admin','127.0.0.1',0,'2026-01-01 00:00:00')", $key );
			}
			foreach ( array_chunk( $avalues, 100 ) as $chunk ) {
				srm_sql( "INSERT INTO " . Database::table( 'audit_log' ) . " (action_type,object_type,object_key,before_state,after_state,user_id,user_login,ip_address,is_rolled_back,created_at) VALUES " . implode( ',', $chunk ) );
			}
			update_option( Database::DB_VERSION_OPTION, '1.1.2' );
			Database::reset_request_state();
			$before = array(
				'source_attribution' => srm_checksum( 'source_attribution' ),
				'core_baseline'      => srm_checksum( 'core_baseline' ),
				'audit_log'          => srm_checksum( 'audit_log' ),
			);
			$t0 = microtime( true );
			$ok = Database::ensure_schema();
			$elapsed = round( microtime( true ) - $t0, 3 );
			$result['details']['ensure_schema'] = $ok;
			$result['details']['elapsed_s'] = $elapsed;
			$result['details']['schema_health'] = Database::schema_health();
			$result['details']['counts'] = array(
				'source_attribution' => srm_count( 'source_attribution' ),
				'core_baseline'      => srm_count( 'core_baseline' ),
				'audit_log'          => srm_count( 'audit_log' ),
			);
			$result['details']['source_attribution_indexes'] = srm_indexes( 'source_attribution' );
			$result['details']['core_baseline_indexes'] = srm_indexes( 'core_baseline' );
			$result['details']['audit_log_columns'] = srm_columns( 'audit_log' );
			$result['details']['audit_log_indexes'] = srm_indexes( 'audit_log' );
			$result['details']['db_version'] = get_option( Database::DB_VERSION_OPTION );
			$result['details']['schema_error'] = get_option( Database::SCHEMA_ERROR_OPTION );
			$result['details']['first_last_hashes'] = array(
				$wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'source_attribution' ) . ' WHERE id=1' ),
				$wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'source_attribution' ) . ' WHERE id=1205' ),
				$wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'core_baseline' ) . ' WHERE id=620' ),
			);
			$result['details']['audit_sample'] = $wpdb->get_row( 'SELECT id,object_key FROM ' . Database::table( 'audit_log' ) . ' WHERE id IN (1,300) ORDER BY id', ARRAY_A );

			srm_check( 'ensure_schema true on populated legacy tables', true === $ok );
			srm_check( 'all 1205 source_attribution rows preserved', 1205 === srm_count( 'source_attribution' ) );
			srm_check( 'all 620 core_baseline rows preserved', 620 === srm_count( 'core_baseline' ) );
			srm_check( 'all 300 audit rows preserved', 300 === srm_count( 'audit_log' ) );
			srm_check( 'source_attribution item_hash widened to CHAR(64)', 0 === stripos( srm_columns( 'source_attribution' )['item_hash'], 'char(64)' ), srm_columns( 'source_attribution' )['item_hash'] );
			srm_check( 'canonical hash row 1', Database::item_hash( 'capability', 'cap_1', 'editor' ) === $wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'source_attribution' ) . ' WHERE id=1' ) );
			srm_check( 'canonical hash row 1205', Database::item_hash( 'capability', 'cap_1205', 'editor' ) === $wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'source_attribution' ) . ' WHERE id=1205' ) );
			srm_check( 'canonical baseline hash row 620', Database::item_hash( 'role', 'role_620', null ) === $wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'core_baseline' ) . ' WHERE id=620' ) );
			srm_check( 'unique index created after rewrite on source_attribution', isset( srm_indexes( 'source_attribution' )['item_hash_unique'] ) && srm_indexes( 'source_attribution' )['item_hash_unique']['unique'] );
			srm_check( 'unique index created after rewrite on core_baseline', isset( srm_indexes( 'core_baseline' )['item_hash_unique'] ) && srm_indexes( 'core_baseline' )['item_hash_unique']['unique'] );
			$audit_cols = srm_columns( 'audit_log' );
			$audit_idx  = srm_indexes( 'audit_log' );
			srm_check( 'audit object_key widened to varchar(420)', 0 === stripos( $audit_cols['object_key'], 'varchar(420)' ), $audit_cols['object_key'] );
			srm_check( 'audit object_lookup rebuilt as prefix(200)', isset( $audit_idx['object_lookup'] ) && in_array( 'object_key(200)', $audit_idx['object_lookup']['cols'], true ), $audit_idx['object_lookup'] ?? null );
			srm_check( 'audit list indexes added', isset( $audit_idx['rolled_back_lookup'], $audit_idx['user_lookup'], $audit_idx['created_lookup'] ), array_keys( $audit_idx ) );
			srm_check( 'audit object_key values preserved', 'capability|cap_1|editor' === $wpdb->get_var( 'SELECT object_key FROM ' . Database::table( 'audit_log' ) . ' WHERE id=1' ) );
			srm_check( 'schema_health empty', array() === Database::schema_health(), Database::schema_health() );
			srm_check( 'version advanced to 1.1.6', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ) );
			srm_check( 'schema_error clear', false === get_option( Database::SCHEMA_ERROR_OPTION ), get_option( Database::SCHEMA_ERROR_OPTION ) );

			// Idempotent repeat: second pass preserves data/checksums and schema.
			$after_hash_checksums = array(
				'source_attribution' => srm_checksum( 'source_attribution' ),
				'core_baseline'      => srm_checksum( 'core_baseline' ),
				'audit_log'          => srm_checksum( 'audit_log' ),
			);
			Database::reset_request_state();
			$ok2 = Database::ensure_schema();
			$result['details']['repeat_ensure_schema'] = $ok2;
			$result['details']['repeat_checksums_equal'] = $after_hash_checksums === array(
				'source_attribution' => srm_checksum( 'source_attribution' ),
				'core_baseline'      => srm_checksum( 'core_baseline' ),
				'audit_log'          => srm_checksum( 'audit_log' ),
			);
			$ok3 = Database::create_tables();
			$result['details']['repeat_create_tables'] = $ok3;
			$result['details']['repeat_counts'] = array( srm_count( 'source_attribution' ), srm_count( 'core_baseline' ), srm_count( 'audit_log' ) );
			srm_check( 'repeat ensure_schema true', true === $ok2 );
			srm_check( 'repeat passes do not change data', $result['details']['repeat_checksums_equal'] && $after_hash_checksums === array(
				'source_attribution' => srm_checksum( 'source_attribution' ),
				'core_baseline'      => srm_checksum( 'core_baseline' ),
				'audit_log'          => srm_checksum( 'audit_log' ),
			) );
			srm_check( 'repeat create_tables true', true === $ok3 );
			srm_check( 'repeat create_tables preserves counts', 1205 === srm_count( 'source_attribution' ) && 620 === srm_count( 'core_baseline' ) && 300 === srm_count( 'audit_log' ) );
			break;

		case 'interrupted_partial':
			srm_reset_all();
			// Simulate an interrupted prior migration: columns half-added, some hashes
			// rewritten, no unique indexes, audit column already widened but lookup
			// index/indexes missing, version still old.
			srm_sql( "CREATE TABLE " . Database::table( 'source_attribution' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_type VARCHAR(20) NOT NULL,
				item_key VARCHAR(191) NOT NULL,
				role_key VARCHAR(191) DEFAULT NULL,
				item_hash CHAR(64) NOT NULL DEFAULT '',
				source_type VARCHAR(20) NOT NULL,
				source_name VARCHAR(191) DEFAULT NULL,
				confidence VARCHAR(20) NOT NULL DEFAULT 'medium',
				resolved_by_layer VARCHAR(20) NOT NULL,
				is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
				last_resolved_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$collate}" );
			$idx_hash = Database::item_hash( 'capability', 'half_done', 'editor' );
			$vals = array(
				"('capability','already_done','editor','" . $idx_hash . "','core','x','medium','layer3_baseline',0,'2026-01-01 00:00:00')",
				"('capability','half_done','editor','','core','x','medium','layer3_baseline',0,'2026-01-01 00:00:00')",
				"('capability','not_done','editor','d41d8cd98f00b204e9800998ecf8427e','core','x','medium','layer3_baseline',0,'2026-01-01 00:00:00')",
			);
			srm_sql( "INSERT INTO " . Database::table( 'source_attribution' ) . " (item_type,item_key,role_key,item_hash,source_type,source_name,confidence,resolved_by_layer,is_manually_overridden,last_resolved_at) VALUES " . implode( ',', $vals ) );
			srm_sql( "CREATE TABLE " . Database::table( 'core_baseline' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_type VARCHAR(20) NOT NULL,
				item_key VARCHAR(191) NOT NULL,
				role_key VARCHAR(191) DEFAULT NULL,
				item_hash CHAR(32) NOT NULL,
				is_core TINYINT(1) NOT NULL DEFAULT 1,
				is_manually_overridden TINYINT(1) NOT NULL DEFAULT 0,
				overridden_source VARCHAR(191) DEFAULT NULL,
				overridden_by BIGINT UNSIGNED DEFAULT NULL,
				overridden_at DATETIME DEFAULT NULL,
				captured_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$collate}" );
			srm_sql( "INSERT INTO " . Database::table( 'core_baseline' ) . " (item_type,item_key,role_key,item_hash,is_core,is_manually_overridden,captured_at) VALUES ('role','editor',NULL,'d41d8cd98f00b204e9800998ecf8427e',1,0,'2026-01-01 00:00:00')" );
			srm_sql( "CREATE TABLE " . Database::table( 'audit_log' ) . " (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				action_type VARCHAR(30) NOT NULL,
				object_type VARCHAR(20) NOT NULL,
				object_key VARCHAR(420) NOT NULL,
				before_state LONGTEXT DEFAULT NULL,
				after_state LONGTEXT DEFAULT NULL,
				user_id BIGINT UNSIGNED DEFAULT NULL,
				user_login VARCHAR(60) DEFAULT NULL,
				ip_address VARCHAR(45) DEFAULT NULL,
				is_rolled_back TINYINT(1) NOT NULL DEFAULT 0,
				rolled_back_at DATETIME DEFAULT NULL,
				rolled_back_by BIGINT UNSIGNED DEFAULT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) {$collate}" );
			srm_sql( "INSERT INTO " . Database::table( 'audit_log' ) . " (action_type,object_type,object_key,before_state,after_state,created_at) VALUES ('add_cap','capability','capability|halted|editor','{}','{}','2026-01-01 00:00:00')" );
			update_option( Database::DB_VERSION_OPTION, '1.1.3' );
			Database::reset_request_state();

			$ok = Database::ensure_schema();
			$result['details']['ensure_schema'] = $ok;
			$result['details']['schema_health'] = Database::schema_health();
			$result['details']['rows'] = $wpdb->get_results( 'SELECT item_key,item_hash FROM ' . Database::table( 'source_attribution' ) . ' ORDER BY id', ARRAY_A );
			$result['details']['baseline_rows'] = $wpdb->get_results( 'SELECT item_key,item_hash FROM ' . Database::table( 'core_baseline' ) . ' ORDER BY id', ARRAY_A );
			$result['details']['source_attribution_indexes'] = srm_indexes( 'source_attribution' );
			$result['details']['core_baseline_indexes'] = srm_indexes( 'core_baseline' );
			$result['details']['audit_log_indexes'] = srm_indexes( 'audit_log' );
			$result['details']['db_version'] = get_option( Database::DB_VERSION_OPTION );
			$result['details']['schema_error'] = get_option( Database::SCHEMA_ERROR_OPTION );

			srm_check( 'ensure_schema resumes interrupted migration', true === $ok );
			srm_check( 'schema healthy after resumption', array() === Database::schema_health(), Database::schema_health() );
			srm_check( '3 attribution rows preserved', 3 === srm_count( 'source_attribution' ) );
			srm_check( 'core_baseline row preserved', 1 === srm_count( 'core_baseline' ) );
			srm_check( 'audit row preserved', 1 === srm_count( 'audit_log' ) );
			$rows = $wpdb->get_results( 'SELECT item_key,item_hash FROM ' . Database::table( 'source_attribution' ) . ' ORDER BY id', ARRAY_A );
			srm_check( 'all partial hashes canonical after resume', Database::item_hash( 'capability', 'already_done', 'editor' ) === $rows[0]['item_hash'] && Database::item_hash( 'capability', 'half_done', 'editor' ) === $rows[1]['item_hash'] && Database::item_hash( 'capability', 'not_done', 'editor' ) === $rows[2]['item_hash'] );
			srm_check( 'core_baseline hash rewritten', Database::item_hash( 'role', 'editor', null ) === $wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'core_baseline' ) . ' WHERE id=1' ) );
			srm_check( 'unique indexes created on resume', isset( srm_indexes( 'source_attribution' )['item_hash_unique'], srm_indexes( 'core_baseline' )['item_hash_unique'] ) );
			$aidx = srm_indexes( 'audit_log' );
			srm_check( 'audit indexes rebuilt on resume', isset( $aidx['object_lookup'], $aidx['rolled_back_lookup'], $aidx['user_lookup'], $aidx['created_lookup'] ), array_keys( $aidx ) );
			srm_check( 'version advanced', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ) );
			srm_check( 'schema_error cleared', false === get_option( Database::SCHEMA_ERROR_OPTION ), get_option( Database::SCHEMA_ERROR_OPTION ) );
			break;

		case 'duplicate_stop_recovery':
			srm_reset_all();
			srm_sql( "CREATE TABLE " . Database::table( 'source_attribution' ) . " (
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
				PRIMARY KEY (id)
			) {$collate}" );
			srm_sql( "INSERT INTO " . Database::table( 'source_attribution' ) . " (item_type,item_key,role_key,item_hash,source_type,confidence,resolved_by_layer,last_resolved_at) VALUES
				('capability','edit_posts','editor','d41d8cd98f00b204e9800998ecf8427e','core','medium','layer3_baseline','2026-01-01 00:00:00'),
				('capability','edit_posts','editor','d41d8cd98f00b204e9800998ecf8427e','core','medium','layer3_baseline','2026-01-01 00:00:00'),
				('capability','read','editor','d41d8cd98f00b204e9800998ecf8427e','core','medium','layer3_baseline','2026-01-01 00:00:00')" );
			update_option( Database::DB_VERSION_OPTION, '1.1.0' );
			Database::reset_request_state();

			$ok = Database::ensure_schema();
			$after_fail_cols = srm_columns( 'source_attribution' );
			$after_fail_idx  = srm_indexes( 'source_attribution' );
			$after_fail_rows = $wpdb->get_results( 'SELECT * FROM ' . Database::table( 'source_attribution' ) . ' ORDER BY id', ARRAY_A );
			$after_fail_err  = get_option( Database::SCHEMA_ERROR_OPTION );
			$after_fail_ver  = get_option( Database::DB_VERSION_OPTION );
			$result['details']['stop_result'] = $ok;
			$result['details']['stop_columns'] = $after_fail_cols;
			$result['details']['stop_indexes'] = $after_fail_idx;
			$result['details']['stop_row_count'] = count( $after_fail_rows );
			$result['details']['stop_schema_error'] = $after_fail_err;
			$result['details']['stop_version'] = $after_fail_ver;

			srm_check( 'duplicate scan stops migration (returns false)', false === $ok );
			srm_check( 'no rows deleted on duplicate stop', 3 === count( $after_fail_rows ) );
			srm_check( 'no column mutation before duplicate stop', ! isset( $after_fail_cols['item_hash'] ) || 0 === stripos( $after_fail_cols['item_hash'], 'char(32)' ), $after_fail_cols['item_hash'] ?? null );
			srm_check( 'no unique index created on duplicate stop', ! isset( $after_fail_idx['item_hash_unique'] ) );
			srm_check( 'duplicate error recorded', is_array( $after_fail_err ) && 'duplicate_identities_source_attribution' === ( $after_fail_err['context'] ?? null ), $after_fail_err );
			srm_check( 'version not advanced on stop', '1.1.0' === $after_fail_ver, $after_fail_ver );

			// Remove the duplicate manually and retry -> recovers.
			$dup_id = (int) $wpdb->get_var( 'SELECT id FROM ' . Database::table( 'source_attribution' ) . ' WHERE item_key=\'edit_posts\' ORDER BY id DESC LIMIT 1' );
			srm_sql( 'DELETE FROM ' . Database::table( 'source_attribution' ) . ' WHERE id=' . $dup_id );
			Database::reset_request_state();
			$ok2 = Database::ensure_schema();
			$result['details']['retry_result'] = $ok2;
			$result['details']['retry_rows'] = $wpdb->get_results( 'SELECT id,item_key,item_hash FROM ' . Database::table( 'source_attribution' ) . ' ORDER BY id', ARRAY_A );
			$result['details']['retry_version'] = get_option( Database::DB_VERSION_OPTION );
			$result['details']['retry_schema_error'] = get_option( Database::SCHEMA_ERROR_OPTION );
			$result['details']['retry_schema_health'] = Database::schema_health();
			srm_check( 'retry succeeds after resolving duplicate', true === $ok2 );
			srm_check( 'surviving rows preserved', 2 === srm_count( 'source_attribution' ) );
			srm_check( 'surviving rows canonical hashes', Database::item_hash( 'capability', 'edit_posts', 'editor' ) === $wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'source_attribution' ) . ' WHERE item_key=\'edit_posts\'' ) && Database::item_hash( 'capability', 'read', 'editor' ) === $wpdb->get_var( 'SELECT item_hash FROM ' . Database::table( 'source_attribution' ) . ' WHERE item_key=\'read\'' ) );
			srm_check( 'unique index created after recovery', isset( srm_indexes( 'source_attribution' )['item_hash_unique'] ) );
			srm_check( 'version advanced after recovery', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ) );
			srm_check( 'schema_error cleared after recovery', false === get_option( Database::SCHEMA_ERROR_OPTION ), get_option( Database::SCHEMA_ERROR_OPTION ) );
			srm_check( 'schema healthy after recovery', array() === Database::schema_health(), Database::schema_health() );
			break;

		case 'audit_widen_failure_recovery':
			srm_reset_all();
			srm_sql( "CREATE TABLE " . Database::table( 'audit_log' ) . " (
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
				PRIMARY KEY (id),
				KEY object_lookup (object_type, object_key),
				KEY user_lookup (user_id),
				KEY rolled_back_lookup (is_rolled_back, created_at),
				KEY created_lookup (created_at)
			) {$collate}" );
			srm_sql( "INSERT INTO " . Database::table( 'audit_log' ) . " (action_type,object_type,object_key,before_state,after_state,created_at) VALUES ('add_cap','capability','capability|x|editor','{}','{}','2026-01-01 00:00:00')" );
			// Force the widening ALTER to be refused by this engine's 1000-byte
			// composite-index ceiling: the extra index fits at 191 chars
			// (191*4 + 30*4 = 884 bytes) but not at 420 chars
			// (420*4 + 30*4 = 1800 bytes). The migration must restore the
			// dropped lookup index when the widening ALTER is refused.
			srm_sql( 'ALTER TABLE ' . Database::table( 'audit_log' ) . ' ADD COLUMN wide_a VARCHAR(30) DEFAULT NULL' );
			srm_sql( 'ALTER TABLE ' . Database::table( 'audit_log' ) . ' ADD KEY blocking_idx (object_key, wide_a)' );
			update_option( Database::DB_VERSION_OPTION, '1.1.2' );
			Database::reset_request_state();
			$err_before = $wpdb->last_error;
			$ok = Database::create_tables();
			$failure_error = $wpdb->last_error;
			$result['details']['failure_result'] = $ok;
			$result['details']['mysql_error'] = $failure_error;
			$result['details']['columns_after_failure'] = srm_columns( 'audit_log' );
			$result['details']['indexes_after_failure'] = srm_indexes( 'audit_log' );
			$result['details']['schema_error_after_failure'] = get_option( Database::SCHEMA_ERROR_OPTION );
			$result['details']['rows_after_failure'] = $wpdb->get_results( 'SELECT id,object_key FROM ' . Database::table( 'audit_log' ) . ' ORDER BY id', ARRAY_A );
			$result['details']['version_after_failure'] = get_option( Database::DB_VERSION_OPTION );

			srm_check( 'widening failure returns false', false === $ok );
			srm_check( 'audit object_key remains varchar(191) after failure', 0 === stripos( srm_columns( 'audit_log' )['object_key'], 'varchar(191)' ), srm_columns( 'audit_log' )['object_key'] );
			srm_check( 'dropped object_lookup restored on failure', isset( srm_indexes( 'audit_log' )['object_lookup'] ) && in_array( 'object_key', srm_indexes( 'audit_log' )['object_lookup']['cols'], true ), srm_indexes( 'audit_log' )['object_lookup'] ?? null );
			srm_check( 'failure recorded in arm_schema_error', is_array( get_option( Database::SCHEMA_ERROR_OPTION ) ) && 'audit_object_key_widen_failed' === ( get_option( Database::SCHEMA_ERROR_OPTION )['context'] ?? null ), get_option( Database::SCHEMA_ERROR_OPTION ) );
			srm_check( 'audit row preserved after failure', 1 === srm_count( 'audit_log' ) );
			srm_check( 'version not advanced after failure', '1.1.2' === get_option( Database::DB_VERSION_OPTION ) );

			// Remove the artificial blocker and retry -> recovers cleanly.
			srm_sql( 'ALTER TABLE ' . Database::table( 'audit_log' ) . ' DROP INDEX blocking_idx, DROP COLUMN wide_a' );
			Database::reset_request_state();
			$ok2 = Database::ensure_schema();
			$result['details']['retry_result'] = $ok2;
			$result['details']['columns_after_retry'] = srm_columns( 'audit_log' );
			$result['details']['indexes_after_retry'] = srm_indexes( 'audit_log' );
			$result['details']['version_after_retry'] = get_option( Database::DB_VERSION_OPTION );
			$result['details']['schema_error_after_retry'] = get_option( Database::SCHEMA_ERROR_OPTION );
			$result['details']['schema_health_after_retry'] = Database::schema_health();
			srm_check( 'retry succeeds after blocker removed', true === $ok2 );
			srm_check( 'audit object_key widened to varchar(420)', 0 === stripos( srm_columns( 'audit_log' )['object_key'], 'varchar(420)' ), srm_columns( 'audit_log' )['object_key'] );
			srm_check( 'audit object_lookup now prefix(200)', isset( srm_indexes( 'audit_log' )['object_lookup'] ) && in_array( 'object_key(200)', srm_indexes( 'audit_log' )['object_lookup']['cols'], true ), srm_indexes( 'audit_log' )['object_lookup'] ?? null );
			srm_check( 'audit row preserved after retry', 1 === srm_count( 'audit_log' ) );
			srm_check( 'version advanced on retry', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ) );
			srm_check( 'schema healthy after retry', array() === Database::schema_health(), Database::schema_health() );
			srm_check( 'schema_error cleared on retry', false === get_option( Database::SCHEMA_ERROR_OPTION ), get_option( Database::SCHEMA_ERROR_OPTION ) );
			break;

		case 'current_version_missing_tables':
			srm_reset_all();
			Activator::activate();
			// Seed data in a table that must survive.
			srm_sql( "INSERT INTO " . Database::table( 'audit_log' ) . " (action_type,object_type,object_key,before_state,after_state,created_at) VALUES ('add_cap','capability','capability|keepme|editor','{}','{}','2026-01-01 00:00:00')" );
			$audit_before = srm_count( 'audit_log' );
			// Simulate incident: version says current but both tracking tables vanish.
			srm_sql( 'DROP TABLE ' . Database::table( 'core_baseline' ) );
			srm_sql( 'DROP TABLE ' . Database::table( 'source_attribution' ) );
			Database::reset_request_state();
			$ok = Database::ensure_schema();
			$result['details']['ensure_schema'] = $ok;
			$result['details']['schema_health'] = Database::schema_health();
			$result['details']['tables'] = srm_existing_arm_tables();
			$result['details']['audit_rows'] = srm_count( 'audit_log' );
			$result['details']['audit_before'] = $audit_before;
			$result['details']['version'] = get_option( Database::DB_VERSION_OPTION );
			$result['details']['baseline_rows'] = srm_count( 'core_baseline' );
			srm_check( 'ensure_schema repairs missing tables when version claims current', true === $ok );
			srm_check( 'all required tables exist after repair', 8 === count( srm_existing_arm_tables() ) );
			srm_check( 'schema_health empty after repair', array() === Database::schema_health(), Database::schema_health() );
			srm_check( 'existing audit rows survived repair', $audit_before === srm_count( 'audit_log' ) );
			srm_check( 'version remains current', Database::DB_VERSION === get_option( Database::DB_VERSION_OPTION ) );
			break;

		default:
			throw new InvalidArgumentException( 'Unknown scenario: ' . $scenario );
	}
} catch ( Throwable $e ) {
	$result['exception'] = get_class( $e ) . ': ' . $e->getMessage();
	srm_check( 'scenario completed without exception', false, $result['exception'] );
}

$result['finished'] = gmdate( 'c' );
$result['passed'] = 0 === $failures;
$result['failed_checks'] = $failures;
echo json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
exit( 0 === $failures ? 0 : 1 );
