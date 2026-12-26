<?php
/**
 * Records every role/capability change made through this plugin's REST API
 * (i.e. admin-driven changes), capturing a before/after snapshot of the
 * specific item changed, so it can later be rolled back.
 *
 * Scope (per product decision): rollback applies ONLY to role/capability
 * changes - NOT to Rule Builder changes, which are tracked for visibility
 * but are simply re-editable/deletable through their own UI instead.
 *
 * @package SynergyRoleManager\Audit
 */

namespace SynergyRoleManager\Audit;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\IpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AuditLogger {

	/**
	 * DATA-005: the action types the RollbackService can actually restore.
	 * Everything else (rule-builder events, 'rollback' records, lifecycle
	 * disposal events) is tracked for visibility only — offering a rollback
	 * control for them would invite an always-refused action. The Auditor
	 * response contract annotates entries with `rollbackable` so the UI can
	 * reflect the real capability server-side instead of guessing.
	 */
	const ROLLBACKABLE_ACTION_TYPES = array(
		'create_role',
		'delete_role',
		'rename_role',
		'update_role_caps',
		'add_capability',
		'remove_capability',
		'bulk_update_matrix',
	);

	/**
	 * Whether a recorded action type can be rolled back through the
	 * RollbackService contract.
	 */
	public static function is_rollbackable_action( string $action_type ): bool {
		return in_array( $action_type, self::ROLLBACKABLE_ACTION_TYPES, true );
	}

	public static function init(): void {
		// No WordPress hooks needed here directly; this class is invoked
		// explicitly by the REST controllers whenever they perform a
		// role/capability mutation, since we need precise before/after
		// state that core hooks don't reliably provide.
	}

	/**
	 * Logs a single audit entry.
	 *
	 * @param string $action_type 'create_role' | 'delete_role' | 'rename_role' |
	 *                            'add_capability' | 'remove_capability' | 'bulk_update_matrix' | 'delete_rule'
	 * @param string $object_type 'role' | 'capability'
	 * @param string $object_key  The role key or capability key affected.
	 * @param mixed  $before_state Arbitrary serializable state before the change.
	 * @param mixed  $after_state  Arbitrary serializable state after the change.
	 * @return int   Insert ID of the created audit log row, or 0 when the
	 *               insert FAILED. The wpdb insert result and error state are
	 *               inspected directly: insert_id alone is NOT proof of
	 *               success (on failure wpdb keeps its previous insert_id),
	 *               so callers must treat 0 as "not persisted".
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
	 * Whether an identical durable event already exists in the audit log.
	 *
	 * Phase 3.2 (P3.1-01): the lifecycle removal pass records the disposal
	 * event BEFORE deleting the current-state attribution row (evidence is
	 * never destroyed unrecorded), so a run whose DELETE fails leaves the
	 * row for a retry. This lookup makes that retry IDEMPOTENT: when the
	 * exact event (same action type + object type + object key) is already
	 * persisted, the retry deletes without writing a duplicate event.
	 *
	 * object_key must be the full disposal identity string (e.g.
	 * "role|key|" or "capability|cap|role"), not a bare item key, so the
	 * match is exact even for capability keys shared across roles.
	 *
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
	 * Returns paginated audit log entries, optionally filtered.
	 *
	 * DATA-010: null means the audit STORAGE failed (missing table / failed
	 * COUNT or SELECT). The previous behavior returned a success-shaped
	 * empty page { items: [], total: 0 } on storage failure — indistinguishable
	 * from a genuinely empty audit log over REST, which is exactly the
	 * "failed read masquerades as no data" defect class AF-06 fixed for the
	 * physical null list but not for the HTTP contract. Callers (the REST
	 * controller) must turn null into a diagnosable error response, never
	 * into empty-200.
	 *
	 * DATA-009: the listing is deterministic — ORDER BY created_at DESC, then
	 * id DESC as the stable tiebreaker (created_at has second granularity,
	 * so same-second entries previously came back in engine-resolved,
	 * potentially unstable order).
	 *
	 * @return array|null Array contract on success; null ONLY on storage failure.
	 */
	public static function get_entries( int $page = 1, int $per_page = 20, array $filters = array() ): ?array {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		// PAGINATION GUARD: this is a public read used by the REST layer (which
		// clamps) and by direct callers. A non-positive per_page previously
		// reached `$total / $per_page` as a DivisionByZeroError fatal (a
		// negative value meanwhile produced a "LIMIT -5" which fails on a real
		// engine and read as a storage error). The page echo is clamped with
		// it so the reported page always describes the rows actually read.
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

		// DATA-015: the is_rolled_back filter supports BOTH states (0 = pending,
		// 1 = rolled back). The previous `! empty()` guard silently dropped a
		// filter value of 0 — PHP's falsy empty — making "show only entries
		// whose rollback is pending" unreachable from the REST contract.
		// Presence (not truthiness) now decides whether the filter applies;
		// value validation happens at the REST boundary.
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

		// DATA-010: a failed COUNT is a storage failure, not "total = 0".
		// (int) null === 0 previously manufactured a valid-looking empty page.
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

		// DATA-010: a failed read is also a storage failure — surface it the
		// same way (never masquerade as a valid empty page).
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
	 * Single-entry read with an explicit three-state contract (DATA-010 /
	 * DATA-004): the REST rollback flows need to distinguish a genuinely
	 * missing record (404, retryable nothing) from a storage failure (500,
	 * transient infrastructure problem). get_entry()'s nullable contract
	 * collapsed both into null.
	 *
	 * @return array{status:'found'|'missing'|'error', entry:?array}
	 */
	public static function get_entry_status( int $id ): array {
		global $wpdb;
		$table = Database::table( 'audit_log' );

		// The error slot must describe THIS query, not a previous one: both
		// real wpdb and the test double keep the previous error text until
		// something overwrites it. Clearing it first makes the
		// missing-vs-error distinction below trustworthy.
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
	 * Marks an audit entry as rolled back — CONDITIONALLY (DATA-004). The
	 * write only matches rows that are STILL unmarked (is_rolled_back = 0),
	 * which turns the check-then-act window between rollback()'s early
	 * return and this write into a single atomic compare-and-set: a second
	 * actor marking the same entry can never double-count, and the caller
	 * always learns the real outcome from the returned row count.
	 *
	 * @return int Number of rows actually updated (1 on success, 0 when the
	 *             entry was already marked/vanished), or -1 on a database
	 *             write failure (wpdb update() returned false).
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

		// DATA-004: a false update result is never reported as a successful
		// marking (the previous void signature discarded it entirely).
		if ( false === $updated ) {
			return -1;
		}

		return (int) $updated;
	}

	private static function get_client_ip(): string {
		// Centralized resolution: REMOTE_ADDR by default; spoofable forwarding
		// headers are only honored when the peer is an explicitly trusted
		// proxy (see IpHelper). Keeps audit records consistent with IP-based
		// rule decisions.
		return IpHelper::get_client_ip();
	}
}
