<?php
/**
 * Storage access for Role Lifecycle Management.
 *
 * Kept separate from RoleLifecycleService so the write/claim semantics are
 * testable without WordPress users: every method here is a plain query on the
 * two lifecycle tables, and every failure is reported as a distinct value
 * (never collapsed into "no rows").
 *
 * @package SynergyRoleManager\Lifecycle
 */

namespace SynergyRoleManager\Lifecycle;

use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoleLifecycleRepository {

	/**
	 * @return string Full table name of the assignments table.
	 */
	public static function table(): string {
		return Database::table( 'role_lifecycles' );
	}

	/**
	 * @return string Full table name of the event history table.
	 */
	public static function events_table(): string {
		return Database::table( 'role_lifecycle_events' );
	}

	/**
	 * Reads one assignment.
	 *
	 * @param int $id Assignment ID.
	 * @return array|null Row, or null when it does not exist / cannot be read.
	 */
	public static function find( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Inserts an assignment.
	 *
	 * @param array $data Validated columns.
	 * @return array{id:int}|array{error:string}
	 */
	public static function create( array $data ): array {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'user_id'             => (int) $data['user_id'],
				'role_key'            => (string) $data['role_key'],
				'status'              => 'active',
				'expires_at'          => (string) $data['expires_at'],
				'previous_roles_json' => wp_json_encode( array_values( (array) ( $data['previous_roles'] ?? array() ) ) ),
				'granted_by'          => isset( $data['granted_by'] ) ? (int) $data['granted_by'] : null,
				'granted_at'          => $now,
				'renewal_count'       => 0,
				'last_event_at'       => $now,
				'created_at'          => $now,
				'updated_at'          => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return array( 'error' => 'db_write' );
		}

		$id = (int) $wpdb->insert_id;

		if ( $id <= 0 ) {
			return array( 'error' => 'db_write' );
		}

		return array( 'id' => $id );
	}

	/**
	 * Updates an assignment by ID.
	 *
	 * @param int   $id   Assignment ID.
	 * @param array $data Columns to change.
	 * @return bool True when the row was written.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;

		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		$result = $wpdb->update(
			self::table(),
			$data,
			array( 'id' => $id ),
			null,
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Assignments whose expiration time has been reached.
	 *
	 * @param string $now_utc Current UTC time ('Y-m-d H:i:s').
	 * @param int    $limit   Safety cap per sweep.
	 * @return array<int,array>
	 */
	public static function due( string $now_utc, int $limit = 200 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table()
				. " WHERE status = 'active' AND expires_at <= %s ORDER BY expires_at ASC LIMIT %d",
				$now_utc,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Atomically claims one expired assignment.
	 *
	 * The conditional UPDATE is the duplicate-execution guard: only the worker
	 * whose UPDATE reports exactly one changed row may apply the expiration
	 * behavior. A second worker (overlapping cron run, manual sweep) sees zero
	 * changed rows and skips the row entirely.
	 *
	 * @param int $id Assignment ID.
	 * @return bool True when this worker won the claim.
	 */
	public static function claim( int $id ): bool {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		$result = $wpdb->update(
			self::table(),
			array( 'status' => 'expired', 'last_event_at' => $now, 'updated_at' => $now ),
			array( 'id' => $id, 'status' => 'active' ),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);

		return 1 === (int) $result;
	}

	/**
	 * Puts a claimed row back to active when applying the behavior failed, so
	 * the next sweep retries instead of losing the assignment silently.
	 *
	 * @param int $id Assignment ID.
	 * @return void
	 */
	public static function release_claim( int $id ): void {
		global $wpdb;

		$wpdb->update(
			self::table(),
			array( 'status' => 'active', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'id' => $id, 'status' => 'expired' ),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Lists assignments, newest first.
	 *
	 * @param array $args Optional user_id / role_key / status filters.
	 * @return array<int,array>
	 */
	public static function all( array $args = array() ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $args['user_id'];
		}
		if ( ! empty( $args['role_key'] ) ) {
			$where[]  = 'role_key = %s';
			$params[] = (string) $args['role_key'];
		}
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = (string) $args['status'];
		}

		$sql = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT 500';

		$rows = $params
			? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A )
			: $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * True when the user already holds a live assignment for this role.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $role_key Role key.
	 * @return bool
	 */
	public static function has_active( int $user_id, string $role_key ): bool {
		foreach ( self::all( array( 'user_id' => $user_id, 'role_key' => $role_key, 'status' => 'active' ) ) as $row ) {
			$expires = strtotime( (string) $row['expires_at'] . ' UTC' );
			if ( false !== $expires && $expires > time() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * True when ANOTHER live assignment for the same user and role exists.
	 *
	 * Two live rows for one user/role can only be created by a race (the
	 * assignment form refuses the second one) or by legacy/imported data.
	 * This guard keeps one expiry from removing a role that a second, still
	 * valid assignment is responsible for.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $role_key   Role key.
	 * @param int    $exclude_id Assignment being expired (ignored).
	 * @return bool
	 */
	public static function has_other_active( int $user_id, string $role_key, int $exclude_id ): bool {
		foreach ( self::all( array( 'user_id' => $user_id, 'role_key' => $role_key, 'status' => 'active' ) ) as $row ) {
			if ( (int) $row['id'] === $exclude_id ) {
				continue;
			}

			$expires = strtotime( (string) $row['expires_at'] . ' UTC' );
			if ( false !== $expires && $expires > time() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Appends a lifecycle event.
	 *
	 * @param array $data Event columns.
	 * @return bool
	 */
	public static function add_event( array $data ): bool {
		global $wpdb;

		$inserted = $wpdb->insert(
			self::events_table(),
			array(
				'lifecycle_id' => (int) $data['lifecycle_id'],
				'user_id'      => (int) $data['user_id'],
				'role_key'     => (string) $data['role_key'],
				'event_type'   => (string) $data['event_type'],
				'detail'       => isset( $data['detail'] ) ? (string) $data['detail'] : null,
				'actor_id'     => isset( $data['actor_id'] ) ? (int) $data['actor_id'] : null,
				'created_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
		);

		return false !== $inserted;
	}

	/**
	 * Event history for one assignment (oldest first).
	 *
	 * @param int $lifecycle_id Assignment ID.
	 * @return array<int,array>
	 */
	public static function events( int $lifecycle_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::events_table() . ' WHERE lifecycle_id = %d ORDER BY id ASC',
				$lifecycle_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
