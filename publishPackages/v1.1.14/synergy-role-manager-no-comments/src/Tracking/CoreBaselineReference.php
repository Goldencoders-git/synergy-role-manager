<?php
/**
 * @package SynergyRoleManager\Tracking
 */

namespace SynergyRoleManager\Tracking;

use SynergyRoleManager\Core\Activator;
use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CoreBaselineReference {

	/**
 * @return array<int, array{item_type:string, item_key:string, role_key:?string, is_core:int, captured_at:string}>
 */
	public static function baseline_plan(): array {
		$now     = gmdate( 'Y-m-d H:i:s' );
		$wp_roles = wp_roles();

		$rows = array();

		foreach ( $wp_roles->roles as $role_key => $role_data ) {

			$rows[] = array(
				'item_type'  => 'role',
				'item_key'   => $role_key,
				'role_key'   => null,
				'is_core'    => AttributionResolver::is_canonical_core_item( 'role', $role_key, null ) ? 1 : 0,
				'captured_at'=> $now,
			);

			if ( ! empty( $role_data['capabilities'] ) && is_array( $role_data['capabilities'] ) ) {
				foreach ( $role_data['capabilities'] as $cap_key => $granted ) {
					$rows[] = array(
						'item_type'  => 'capability',
						'item_key'   => $cap_key,
						'role_key'   => $role_key,
						'is_core'    => AttributionResolver::is_canonical_core_item( 'capability', $cap_key, $role_key ) ? 1 : 0,
						'captured_at'=> $now,
					);
				}
			}
		}

		return $rows;
	}

	private static function plan_identity( array $row ): string {
		return (string) ( $row['item_type'] ?? '' )
			. '|' . (string) ( $row['item_key'] ?? '' )
			. '|' . (string) ( isset( $row['role_key'] ) ? $row['role_key'] : '' );
	}

	public static function is_baseline_complete(): bool {
		global $wpdb;

		$table = Database::table( 'core_baseline' );

		$rows = $wpdb->get_results( "SELECT item_type, item_key, role_key FROM {$table}", ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return false;
		}

		$existing = array();
		foreach ( $rows as $row ) {
			$existing[ self::plan_identity( $row ) ] = true;
		}

		foreach ( self::baseline_plan() as $row ) {
			if ( ! isset( $existing[ self::plan_identity( $row ) ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
 * @return int Number of baseline rows that were written successfully
 * (used by callers to judge how much of the plan landed).
 */
	public static function capture_initial_baseline(): int {
		global $wpdb;

		$table = Database::table( 'core_baseline' );

		$rows = self::baseline_plan();

		$existing_rows = $wpdb->get_results( "SELECT item_type, item_key, role_key FROM {$table}", ARRAY_A );
		$existing      = array();
		if ( is_array( $existing_rows ) ) {
			foreach ( $existing_rows as $row ) {
				$existing[ self::plan_identity( $row ) ] = true;
			}
		}

		$captured = 0;
		foreach ( $rows as $row ) {
			if ( isset( $existing[ self::plan_identity( $row ) ] ) ) {
				continue;
			}
			$ok = $wpdb->insert(
				$table,
				array(
					'item_type'   => $row['item_type'],
					'item_key'    => $row['item_key'],
					'role_key'    => $row['role_key'],

					'item_hash'   => Database::item_hash( (string) $row['item_type'], (string) $row['item_key'], $row['role_key'] ),
					'is_core'     => $row['is_core'],
					'captured_at' => $row['captured_at'],
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s' )
			);
			if ( false !== $ok ) {
				++$captured;
			} else {
				error_log(
					sprintf(
						'[synergy-role-manager] Partial baseline capture: insert failed for item_type=%s item_key=%s (role_key=%s, wpdb: %s) — the baseline stays partial; existing rows are preserved.',
						(string) $row['item_type'],
						(string) $row['item_key'],
						var_export( $row['role_key'], true ),
						(string) $wpdb->last_error
					)
				);
			}
		}

		return $captured;
	}

	/**
 * @return bool True when a baseline re-capture was performed (rows
 * landed and the flag was refreshed).
 */
	public static function maybe_recover_baseline(): bool {

		if ( ! get_option( Activator::BASELINE_CAPTURED_OPTION ) ) {
			return false;
		}

		if ( ! Database::table_exists( 'core_baseline' ) ) {
			return false;
		}

		global $wpdb;
		$table = Database::table( 'core_baseline' );

		if ( 0 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ) {
			return false;
		}

		$wp_roles = wp_roles();
		if ( 0 === count( (array) $wp_roles->roles ) ) {
			return false;
		}

		$captured = self::capture_initial_baseline();

		if ( ! self::is_baseline_complete() ) {
			error_log(
				'[synergy-role-manager] Baseline re-capture after self-heal was PARTIAL (expected '
				. count( self::baseline_plan() ) . ' rows); arm_baseline_captured was NOT refreshed '
				. '(captured this pass: ' . $captured . ') — check the wpdb error state for the failing inserts; re-activation or another self-heal attempt completes the missing rows.'
			);
			return false;
		}

		update_option( Activator::BASELINE_CAPTURED_OPTION, gmdate( 'Y-m-d H:i:s' ) );

		error_log(
			'[synergy-role-manager] Core baseline self-heal: the arm_baseline_captured flag predated healthy storage and the baseline table was empty; '
			. $captured . ' rows landed from ' . count( (array) $wp_roles->roles ) . ' registered roles.'
		);
		return true;
	}

	public static function is_role_in_baseline( string $role_key ): bool {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE item_type = 'role' AND item_key = %s AND is_core = 1",
				$role_key
			)
		);

		return $count > 0;
	}

	public static function is_capability_in_baseline( string $cap_key, ?string $role_key = null ): bool {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		if ( null !== $role_key ) {
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE item_type = 'capability' AND item_key = %s AND role_key = %s AND is_core = 1",
					$cap_key,
					$role_key
				)
			);
		} else {
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE item_type = 'capability' AND item_key = %s AND is_core = 1",
					$cap_key
				)
			);
		}

		return $count > 0;
	}

	/**
 * @param int $entry_id Baseline row ID.
 * @return array{status:'found'|'missing'|'error', entry:?array}
 */
	public static function get_baseline_entry( int $entry_id ): array {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $entry_id ), ARRAY_A );

		if ( is_array( $row ) ) {
			return array( 'status' => 'found', 'entry' => $row );
		}

		return array(
			'status' => ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) ? 'error' : 'missing',
			'entry'  => null,
		);
	}

	/**
 * @return array|null
 */
	public static function get_all_baseline_entries(): ?array {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		if ( ! Database::table_exists( 'core_baseline' ) ) {
			return null;
		}

		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY item_type, item_key ASC", ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return null;
		}

		foreach ( $rows as $i => $row ) {
			if ( isset( $row['id'] ) ) {
				$rows[ $i ]['id'] = (int) $row['id'];
			}
			if ( isset( $row['is_core'] ) ) {
				$rows[ $i ]['is_core'] = (int) $row['is_core'];
			}
			if ( isset( $row['is_manually_overridden'] ) ) {
				$rows[ $i ]['is_manually_overridden'] = (int) $row['is_manually_overridden'];
			}
			if ( array_key_exists( 'overridden_by', $row ) && null !== $row['overridden_by'] ) {
				$rows[ $i ]['overridden_by'] = (int) $row['overridden_by'];
			}

			$rows[ $i ]['canonical_is_core'] = AttributionResolver::is_canonical_core_item(
				(string) ( $row['item_type'] ?? '' ),
				(string) ( $row['item_key'] ?? '' ),
				isset( $row['role_key'] ) && '' !== $row['role_key'] ? (string) $row['role_key'] : null
			) ? 1 : 0;
		}

		return $rows;
	}

	/**
 * @return array<string, true>
 */
	public static function get_baseline_map(): array {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		$map = array();
		foreach ( (array) $wpdb->get_results( "SELECT item_type, item_key, role_key FROM {$table} WHERE is_core = 1", ARRAY_A ) as $row ) {
			$map[ $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' ) ] = true;
		}

		return $map;
	}

	/**
 * @param int    $entry_id        Row ID in arm_core_baseline.
 * @param bool   $is_core         New is_core value the admin is asserting.
 * @param string $overridden_source Free-text label, e.g. "plugin:woocommerce".
 * @param int    $user_id         Admin user performing the override.
 */
	public static function override_entry( int $entry_id, bool $is_core, string $overridden_source, int $user_id ): bool {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		$existing_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $entry_id ), ARRAY_A );

		if ( ! $existing_row ) {
			return false;
		}

		$updated = $wpdb->update(
			$table,
			array(
				'is_core'                => $is_core ? 1 : 0,
				'is_manually_overridden'  => 1,
				'overridden_source'       => $overridden_source,
				'overridden_by'           => $user_id,
				'overridden_at'           => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $entry_id ),
			array( '%d', '%d', '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( false !== $updated ) {

			$projected = AttributionResolver::force_override_attribution(
				$existing_row['item_type'],
				$existing_row['item_key'],
				$existing_row['role_key'],
				$is_core ? 'core' : $overridden_source,
				$overridden_source
			);
			if ( ! $projected ) {
				error_log(
					sprintf(
						'[synergy-role-manager] override_entry: baseline row %d was updated but the source_attribution projection failed — the override is incomplete and a retry is required.',
						(int) $entry_id
					)
				);
				return false;
			}
			return true;
		}

		return false;
	}

	/**
 * @return int New baseline row ID, or 0 when the insert failed.
 */
	public static function add_manual_entry( string $item_type, string $item_key, ?string $role_key, bool $is_core, string $source_label, int $user_id ): int {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		$ok = $wpdb->insert(
			$table,
			array(
				'item_type'               => $item_type,
				'item_key'                => $item_key,
				'role_key'                => $role_key,

				'item_hash'               => Database::item_hash( $item_type, $item_key, $role_key ),
				'is_core'                 => $is_core ? 1 : 0,
				'is_manually_overridden'  => 1,
				'overridden_source'       => $source_label,
				'overridden_by'           => $user_id,
				'overridden_at'           => gmdate( 'Y-m-d H:i:s' ),
				'captured_at'             => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s' )
		);

		if ( false === $ok ) {
			return 0;
		}

		AttributionResolver::invalidate_cache();

		AttributionResolver::reconcile_all();

		return (int) $wpdb->insert_id;
	}
}
