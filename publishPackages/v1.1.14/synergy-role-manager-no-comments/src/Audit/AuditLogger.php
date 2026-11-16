<?php
/**
 * @package SynergyRoleManager\Audit
 */

namespace SynergyRoleManager\Audit;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\IpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AuditLogger {

	const ROLLBACKABLE_ACTION_TYPES = array(
		'create_role',
		'delete_role',
		'rename_role',
		'update_role_caps',
		'add_capability',
		'remove_capability',
		'bulk_update_matrix',
	);

	public static function is_rollbackable_action( string $action_type ): bool {
		return in_array( $action_type, self::ROLLBACKABLE_ACTION_TYPES, true );
	}

	public static function init(): void {

	}

	/**
 * @param string $action_type 'create_role' | 'delete_role' | 'rename_role' |
 * 'add_capability' | 'remove_capability' | 'bulk_update_matrix' | 'delete_rule'
 * @param string $object_type 'role' | 'capability'
 * @param string $object_key  The role key or capability key affected.
 * @param mixed  $before_state Arbitrary serializable state before the change.
 * @param mixed  $after_state  Arbitrary serializable state after the change.
 * @return int   Insert ID of the created audit log row, or 0 when the
 * insert FAILED. The wpdb insert result and error state are
 * inspected directly: insert_id alone is NOT proof of
 * success (on failure wpdb keeps its previous insert_id),
 * so callers must treat 0 as "not persisted".
 */
	public static function log( string $action_type, string $object_type, string $object_key, $before_state, $after_state ): int {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		$user = wp_get_current_user();

		$result = $wpdb->insert(
			$table,
			array(
				'action_type'   => $action_type,
				'object_type'   => $object_type,
				'object_key'    => $object_key,
				'before_state'  => wp_json_encode( $before_state ),
				'after_state'   => wp_json_encode( $after_state ),
				'user_id'       => $user && $user->ID ? $user->ID : null,
				'user_login'    => $user && $user->ID ? $user->user_login : null,
				'ip_address'    => self::get_client_ip(),
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $result ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Audit log insert failed (action "%s", object "%s"): %s',
					$action_type,
					$object_key,
					isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? $wpdb->last_error : 'unknown database error'
				)
			);
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
 * @param string $action_type Exact action type.
 * @param string $object_type Exact object type.
 * @param string $object_key   Exact object key (identity string for disposals).
 * @return bool True when at least one such event row exists.
 */
	public static function event_exists( string $action_type, string $object_type, string $object_key ): bool {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE action_type = %s AND object_type = %s AND object_key = %s ORDER BY id DESC LIMIT 1",
				$action_type,
				$object_type,
				$object_key
			),
			ARRAY_A
		);

		return is_array( $row ) && array_key_exists( 'id', $row );
	}

	/**
 * @return array|null Array contract on success; null ONLY on storage failure.
 */
	public static function get_entries( int $page = 1, int $per_page = 20, array $filters = array() ): ?array {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		// reached `$total / $per_page` as a DivisionByZeroError fatal (a

		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $filters['object_type'] ) ) {
			$where[]  = 'object_type = %s';
			$params[] = $filters['object_type'];
		}

		if ( ! empty( $filters['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $filters['user_id'];
		}

		if ( array_key_exists( 'is_rolled_back', $filters ) && null !== $filters['is_rolled_back'] && '' !== $filters['is_rolled_back'] && is_numeric( (string) $filters['is_rolled_back'] ) ) {
			$where[]  = 'is_rolled_back = %d';
			$params[] = (int) $filters['is_rolled_back'];
		}

		$where_sql = implode( ' AND ', $where );
		$offset    = max( 0, ( $page - 1 ) * $per_page );

		$count_sql  = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total_raw  = $params
			? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
			: $wpdb->get_var( $count_sql );

		if ( null === $total_raw ) {
			error_log(
				'[synergy-role-manager] AuditLogger::get_entries(): audit storage COUNT failed (last_error: '
				. ( isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? $wpdb->last_error : '(none)' )
				. '). Reporting the read as a storage failure, NOT an empty log.'
			);
			return null;
		}
		$total = (int) $total_raw;

		$sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
		$query_params = array_merge( $params, array( $per_page, $offset ) );

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ), ARRAY_A );

		if ( null === $rows ) {
			error_log(
				'[synergy-role-manager] AuditLogger::get_entries(): audit storage read failed (last_error: '
				. ( isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? $wpdb->last_error : '(none)' )
				. '). Reporting the read as a storage failure, NOT an empty log.'
			);
			return null;
		}

		return array(
			'items'      => is_array( $rows ) ? $rows : array(),
			'total'      => $total,
			'page'       => $page,
			'per_page'   => $per_page,
			'total_pages'=> (int) ceil( $total / $per_page ),
		);
	}

	/**
 * @return array{status:'found'|'missing'|'error', entry:?array}
 */
	public static function get_entry_status( int $id ): array {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		if ( is_array( $row ) ) {
			return array( 'status' => 'found', 'entry' => $row );
		}

		return array(
			'status' => isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ? 'error' : 'missing',
			'entry'  => null,
		);
	}

	public static function get_entry( int $id ): ?array {
		$found = self::get_entry_status( $id );
		return 'found' === $found['status'] ? $found['entry'] : null;
	}

	/**
 * @return int Number of rows actually updated (1 on success, 0 when the
 * entry was already marked/vanished), or -1 on a database
 * write failure (wpdb update() returned false).
 */
	public static function mark_rolled_back( int $id, int $user_id ): int {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		$updated = $wpdb->update(
			$table,
			array(
				'is_rolled_back' => 1,
				'rolled_back_at' => gmdate( 'Y-m-d H:i:s' ),
				'rolled_back_by' => $user_id,
			),
			array(
				'id'             => $id,
				'is_rolled_back' => 0,
			),
			array( '%d', '%s', '%d' ),
			array( '%d', '%d' )
		);

		if ( false === $updated ) {
			return -1;
		}

		return (int) $updated;
	}

	private static function get_client_ip(): string {

		return IpHelper::get_client_ip();
	}
}
