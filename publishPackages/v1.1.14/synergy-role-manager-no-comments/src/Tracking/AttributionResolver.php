<?php
/**
 * @package SynergyRoleManager\Tracking
 */

namespace SynergyRoleManager\Tracking;

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Core\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AttributionResolver {

	private static $cache_invalidated = false;

	public static function init(): void {

		add_action( 'arm_daily_cleanup', array( __CLASS__, 'reconcile_all_scheduled' ) );
	}

	/**
 * @return void
 */
	public static function reconcile_all_scheduled(): void {
		try {
			self::reconcile_all();
		} catch ( \Throwable $e ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Scheduled reconciliation FAILED: %s: %s — the next daily run attempts it again.',
					get_class( $e ),
					(string) $e->getMessage()
				)
			);
		}
	}

	/**
 * @param array  $diff   Output of SnapshotManager::diff_states().
 * @param string $source e.g. "plugin:woocommerce".
 */
	public static function apply_snapshot_diff( array $diff, string $source ): void {
		foreach ( $diff['added_roles'] as $role_key ) {
			self::upsert_attribution( 'role', $role_key, null, $source, 'medium', 'layer1_snapshot' );
		}

		foreach ( $diff['added_caps'] as $entry ) {
			self::upsert_attribution( 'capability', $entry['cap'], $entry['role'], $source, 'medium', 'layer1_snapshot' );
		}
	}

	public static function apply_backtrace_hint( string $action_type, ?string $role_key, ?string $capability_key, string $caller_plugin ): void {
		if ( in_array( $action_type, array( 'add_role' ), true ) && $role_key ) {
			self::upsert_attribution( 'role', $role_key, null, $caller_plugin, 'high', 'layer2_backtrace' );
		}

		if ( in_array( $action_type, array( 'add_cap' ), true ) && $capability_key && $role_key ) {
			self::upsert_attribution( 'capability', $capability_key, $role_key, $caller_plugin, 'high', 'layer2_backtrace' );
		}

	}

	/**
 * @return void
 */
	public static function record_arm_created_role( string $role_key ): void {
		$source = 'plugin:synergy-role-manager';

		if ( ! self::is_recognized_source_label( $source ) ) {

			error_log(
				sprintf(
					'[synergy-role-manager] record_arm_created_role: ARM\'s own label "%s" is not recognized by the current grammar — no attribution row was written (the next reconciliation will report the origin honestly as unknown).',
					$source
				)
			);
			return;
		}

		self::upsert_attribution( 'role', $role_key, null, $source, 'high', 'layer2_backtrace' );
	}

	/**
 * @return bool True when the row was written; false when the label was
 * rejected (no write performed, nothing else modified).
 */
	public static function force_override_attribution( string $item_type, string $item_key, ?string $role_key, string $source, string $source_label ): bool {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		if ( ! self::is_recognized_source_label( $source ) ) {
			return false;
		}

		$existing = self::get_attribution_row( $item_type, $item_key, $role_key );

		$row_data = array(
			'source_type'             => self::source_type_from_label( $source ),
			'source_name'             => $source_label,
			'confidence'              => 'high',
			'resolved_by_layer'       => 'manual_override',
			'is_manually_overridden'  => 1,
			'last_resolved_at'        => gmdate( 'Y-m-d H:i:s' ),
		);

		if ( $existing ) {

			$updated = $wpdb->update(
				$table,
				$row_data,
				array( 'id' => $existing['id'] ),
				array( '%s', '%s', '%s', '%s', '%d', '%s' ),
				array( '%d' )
			);
			if ( false === $updated ) {
				error_log(
					sprintf(
						'[synergy-role-manager] force_override_attribution: failed to update attribution row id=%s (item_type=%s, item_key=%s, role_key=%s, wpdb: %s). No override was recorded.',
						var_export( $existing['id'], true ),
						$item_type,
						$item_key,
						var_export( $role_key, true ),
						(string) $wpdb->last_error
					)
				);
				return false;
			}
		} else {
			$row_data['item_type'] = $item_type;
			$row_data['item_key']  = $item_key;
			$row_data['role_key']  = $role_key;

			$row_data['item_hash'] = Database::item_hash( $item_type, $item_key, $role_key );

				// with the $row_data key order above: source_type, source_name,

				self::insert_attribution_row(
					$item_type,
					$item_key,
					$role_key,
					$row_data,
					array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
				);

			if ( ! self::get_attribution_row( $item_type, $item_key, $role_key ) ) {
				error_log(
					sprintf(
						'[synergy-role-manager] force_override_attribution: the attribution row for item_type=%s item_key=%s role_key=%s could not be written. No override was recorded.',
						$item_type,
						$item_key,
						var_export( $role_key, true )
					)
				);
				return false;
			}
		}

		return true;
	}

	private static function upsert_attribution( string $item_type, string $item_key, ?string $role_key, string $source, string $confidence, string $layer ): void {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		$existing = self::get_attribution_row( $item_type, $item_key, $role_key );

		if ( $existing && (int) ( $existing['is_manually_overridden'] ?? 0 ) === 1 ) {
			return;
		}

		if ( $existing ) {
			$confidence_rank = array( 'low' => 1, 'medium' => 2, 'high' => 3 );
			$existing_rank   = $confidence_rank[ $existing['confidence'] ] ?? 0;
			$new_rank        = $confidence_rank[ $confidence ] ?? 0;

			if ( $new_rank < $existing_rank ) {
				return;
			}

			$wpdb->update(
				$table,
				array(
					'source_type'        => self::source_type_from_label( $source ),
					'source_name'        => $source,
					'confidence'         => $confidence,
					'resolved_by_layer'  => $layer,
					'last_resolved_at'   => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $existing['id'] ),
				array( '%s', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {

			self::insert_attribution_row(
				$item_type,
				$item_key,
				$role_key,
				array(
					'item_type'         => $item_type,
					'item_key'          => $item_key,
					'role_key'          => $role_key,
					'item_hash'         => Database::item_hash( $item_type, $item_key, $role_key ),
					'source_type'       => self::source_type_from_label( $source ),
					'source_name'       => $source,
					'confidence'        => $confidence,
					'resolved_by_layer' => $layer,
					'last_resolved_at'  => gmdate( 'Y-m-d H:i:s' ),
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
		}
	}

	/**
 * @param string              $item_type Item type ('role'|'capability').
 * @param string              $item_key  Role/capability key.
 * @param string|null         $role_key  Role anchor; null for role rows.
 * @param array<string,mixed> $row_data  Column => value payload (positional
 * wpdb format list maps 1:1 to it).
 * @param array<string>       $format    wpdb format list, same length and
 * order as $row_data.
 * @return void
 */
	private static function insert_attribution_row(
		string $item_type,
		string $item_key,
		?string $role_key,
		array $row_data,
		array $format
	): void {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		$ok = $wpdb->insert( $table, $row_data, $format );

		if ( false !== $ok ) {
			return;
		}

		$hash = isset( $row_data['item_hash'] ) ? (string) $row_data['item_hash'] : '';
		$error = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';

		if ( ! self::is_duplicate_key_error( $error ) ) {
			error_log(
				sprintf(
					'[synergy-role-manager] source_attribution: insert for item_type=%s item_key=%s role_key=%s failed with a NON-DUPLICATE database error (%s); the attribution is NOT recorded and no duplicate handling is claimed.',
					$item_type,
					$item_key,
					var_export( $role_key, true ),
					$error
				)
			);
			return;
		}

		$existing = self::find_row_by_full_identity( $item_type, $item_key, $role_key );

		if ( is_array( $existing ) ) {
			error_log(
				sprintf(
					'[synergy-role-manager] source_attribution: duplicate insert for item_type=%s item_key=%s role_key=%s ignored — row id=%d already holds this exact identity. The existing record and its hash are left unchanged.',
					$item_type,
					$item_key,
					var_export( $role_key, true ),
					(int) ( $existing['id'] ?? 0 )
				)
			);
			return;
		}

		error_log(
			sprintf(
				'[synergy-role-manager] source_attribution INTEGRITY ERROR: duplicate key for hash=%s belongs to a different logical identity than item_type=%s item_key=%s role_key=%s. The attribution is not recorded; inspect the item_hash index and the stored row.',
				$hash,
				$item_type,
				$item_key,
				var_export( $role_key, true )
			)
		);
	}

	/**
 * @param string $error wpdb last_error.
 * @return bool
 */
	private static function is_duplicate_key_error( string $error ): bool {
		return '' !== $error
			&& ( false !== stripos( $error, 'Duplicate entry' )
				|| false !== strpos( $error, '1062' )
				|| false !== stripos( $error, 'Duplicate key name' ) );
	}

	/**
 * @param string      $item_type Item type.
 * @param string      $item_key  Role/capability key.
 * @param string|null $role_key  Role anchor; null for role rows.
 * @return array|null Matched row (associative) or null.
 */
	private static function find_row_by_full_identity( string $item_type, string $item_key, ?string $role_key ): ?array {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		if ( null !== $role_key ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE item_type = %s AND item_key = %s AND role_key = %s",
					$item_type,
					$item_key,
					$role_key
				),
				ARRAY_A
			);
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE item_type = %s AND item_key = %s AND role_key IS NULL",
					$item_type,
					$item_key
				),
				ARRAY_A
			);
		}

		return is_array( $row ) ? $row : null;
	}

	private static function source_type_from_label( string $label ): string {
		if ( 0 === strpos( $label, 'plugin:' ) ) {
			return 'plugin';
		}
		if ( 0 === strpos( $label, 'theme:' ) ) {
			return 'theme';
		}
		if ( 'mu-plugin' === $label || 0 === strpos( $label, 'mu-plugin:' ) ) {
			return 'mu-plugin';
		}
		if ( 'core' === $label ) {
			return 'core';
		}
		if ( 'manual' === $label || 0 === strpos( $label, 'manual:' ) ) {
			return 'manual';
		}
		return 'unknown';
	}

	/**
 * @param string $label Free-form source label as provided by the admin.
 * @return bool
 */
	public static function is_recognized_source_label( string $label ): bool {
		if ( '' === $label || strlen( $label ) > 200 ) {
			return false;
		}
		if ( in_array( $label, array( 'core', 'manual', 'mu-plugin' ), true ) ) {
			return true;
		}
		if ( 'manual:' === substr( $label, 0, 7 ) ) {
			return '' !== trim( substr( $label, 7 ) );
		}
		if ( 0 === strpos( $label, 'mu-plugin:' ) ) {
			$slug = substr( $label, 10 );
		} elseif ( 0 === strpos( $label, 'plugin:' ) ) {
			$slug = substr( $label, 7 );
		} elseif ( 0 === strpos( $label, 'theme:' ) ) {
			$slug = substr( $label, 6 );
		} else {
			return false;
		}
		return 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,100}$/', $slug );
	}

	private static function get_attribution_row( string $item_type, string $item_key, ?string $role_key ): ?array {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		$hash = Database::item_hash( $item_type, $item_key, $role_key );

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE item_hash = %s",
				$hash
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$same_identity = $row['item_type'] === $item_type
			&& $row['item_key'] === $item_key
			&& ( $row['role_key'] ?? null ) === $role_key;

		return $same_identity ? $row : null;
	}

	/**
 * @return bool True when a reconciliation pass was executed.
 */
	public static function maybe_populate_empty_table(): bool {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		if ( ! Database::table_exists( 'source_attribution' ) ) {
			return false;
		}

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( 0 !== $count ) {
			return false;
		}

		$wp_roles = wp_roles();
		if ( 0 === count( (array) $wp_roles->roles ) ) {
			return false;
		}

		self::reconcile_all();
		return true;
	}

	/**
 * @return int Number of identity rows this pass wrote or attempted
 * (0 = coverage already complete). A logged write
 * failure STILL counts here: the caller uses the value
 * only to decide whether one re-read is worthwhile, and
 * the next read retries the missing rows naturally.
 */
	public static function ensure_coverage(): int {
		global $wpdb;

		if ( array() !== Database::missing_tables( array( 'source_attribution', 'core_baseline' ) ) ) {
			return 0;
		}

		$table = Database::table( 'source_attribution' );

		$existing_map = array();
		foreach ( (array) $wpdb->get_results( "SELECT item_type, item_key, role_key FROM {$table}", ARRAY_A ) as $row ) {
			$existing_map[ $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' ) ] = true;
		}

		$baseline_map = CoreBaselineReference::get_baseline_map();

		$filled = 0;

		foreach ( (array) wp_roles()->roles as $role_key => $role_data ) {
			$role_map_key = 'role|' . $role_key . '|';
			if ( ! isset( $existing_map[ $role_map_key ] ) ) {
				$evidence = self::layer3_evidence( 'role', $role_key, null, $baseline_map );
				self::upsert_attribution(
					'role',
					$role_key,
					null,
					$evidence[0],
					$evidence[1],
					'layer3_baseline'
				);

				$existing_map[ $role_map_key ] = true;
				++$filled;
			}

			if ( ! empty( $role_data['capabilities'] ) && is_array( $role_data['capabilities'] ) ) {
				foreach ( $role_data['capabilities'] as $cap_key => $granted ) {
					$map_key = 'capability|' . $cap_key . '|' . $role_key;
					if ( ! isset( $existing_map[ $map_key ] ) ) {
						$evidence = self::layer3_evidence( 'capability', $cap_key, $role_key, $baseline_map );
						self::upsert_attribution(
							'capability',
							$cap_key,
							$role_key,
							$evidence[0],
							$evidence[1],
							'layer3_baseline'
						);
						$existing_map[ $map_key ] = true;
						++$filled;
					}
				}
			}
		}

		if ( $filled > 0 ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Attribution coverage fill on read: %d missing identity row(s) written (roles/capabilities registered after the last reconciliation). Idempotent: repeated reads fill nothing.',
					$filled
				)
			);
		}

		return $filled;
	}

	public static function reconcile_all(): void {
		global $wpdb;
		$wp_roles = wp_roles();

		if ( array() !== Database::missing_tables( array( 'source_attribution', 'core_baseline', 'audit_log' ) ) ) {
			return;
		}

		$table = Database::table( 'source_attribution' );
		$existing_map = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, item_type, item_key, role_key, source_type, confidence, resolved_by_layer, is_manually_overridden FROM {$table}", ARRAY_A ) as $row ) {
			$existing_map[ $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' ) ] = array(
				'id'         => (string) ( $row['id'] ?? '' ),
				'layer'      => (string) ( $row['resolved_by_layer'] ?? '' ),
				'overridden' => 0 !== (int) ( $row['is_manually_overridden'] ?? 0 ),
				'source'     => (string) ( $row['source_type'] ?? '' ),
				'confidence' => (string) ( $row['confidence'] ?? '' ),
			);
		}

		$baseline_map = CoreBaselineReference::get_baseline_map();

		// this pass; anything in $existing_map outside this set is a stale

		$current_identities = array();

		foreach ( $wp_roles->roles as $role_key => $role_data ) {
			$role_map_key = 'role|' . $role_key . '|';
			$current_identities[ $role_map_key ] = true;
			$evidence     = self::layer3_evidence( 'role', $role_key, null, $baseline_map );
			$existing     = $existing_map[ $role_map_key ] ?? null;

			if ( null === $existing ) {
				self::upsert_attribution(
					'role',
					$role_key,
					null,
					$evidence[0],
					$evidence[1],
					'layer3_baseline'
				);
			} else {
				self::apply_layer3_classification( $existing, $role_map_key, 'role', $role_key, null, $evidence );
			}

			if ( ! empty( $role_data['capabilities'] ) && is_array( $role_data['capabilities'] ) ) {
				foreach ( $role_data['capabilities'] as $cap_key => $granted ) {
					$map_key  = 'capability|' . $cap_key . '|' . $role_key;
					$current_identities[ $map_key ] = true;
					$evidence = self::layer3_evidence( 'capability', $cap_key, $role_key, $baseline_map );
					$existing = $existing_map[ $map_key ] ?? null;

					if ( null === $existing ) {
						self::upsert_attribution(
							'capability',
							$cap_key,
							$role_key,
							$evidence[0],
							$evidence[1],
							'layer3_baseline'
						);
					} else {
						self::apply_layer3_classification( $existing, $map_key, 'capability', $cap_key, $role_key, $evidence );
					}
				}
			}
		}

		foreach ( $existing_map as $identity => $meta ) {
			if ( isset( $current_identities[ $identity ] ) ) {
				continue;
			}

			$id = (int) $meta['id'];
			if ( $id <= 0 ) {
				continue;
			}

			$full = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
			if ( ! is_array( $full ) ) {
				error_log(
					sprintf(
						'[synergy-role-manager] Reconcile removal pass: could not read the full state of attribution row #%d (%s) before disposal — skipped, will be retried on the next reconcile.',
						$id,
						$identity
					)
				);
				continue;
			}

			$object_type = (string) ( $full['item_type'] ?? '' );
			$row_scoped_identity = $identity . '|row' . $id;
			if ( ! AuditLogger::event_exists( 'reconcile_item_removed', $object_type, $row_scoped_identity ) ) {
				$event_id = AuditLogger::log(
					'reconcile_item_removed',
					$object_type,
					$row_scoped_identity,
					array(
						'identity'       => $identity,
						'item_key'       => (string) ( $full['item_key'] ?? '' ),
						'role_key'       => null !== ( $full['role_key'] ?? null ) ? (string) $full['role_key'] : null,
						'prior_evidence' => array(
							'source_type'            => (string) ( $full['source_type'] ?? '' ),
							'source_name'            => (string) ( $full['source_name'] ?? '' ),
							'confidence'             => (string) ( $full['confidence'] ?? '' ),
							'resolved_by_layer'      => (string) ( $full['resolved_by_layer'] ?? '' ),
							'is_manually_overridden' => (int) ( $full['is_manually_overridden'] ?? 0 ),
						),
						'removed_at'     => gmdate( 'Y-m-d H:i:s' ),
					),
					null
				);
				if ( $event_id <= 0 ) {

					error_log(
						sprintf(
							'[synergy-role-manager] Reconcile removal pass: disposal event for attribution row #%d (%s) could not be persisted — row preserved, will be retried on the next reconcile.',
							$id,
							$identity
						)
					);
					continue;
				}
			}

			$deleted = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			if ( false === $deleted || 0 === (int) $deleted ) {

				error_log(
					sprintf(
						'[synergy-role-manager] Reconcile removal pass: deleting stale attribution row #%d (%s) failed — row preserved, will be retried on the next reconcile.',
						$id,
						$identity
					)
				);
				continue;
			}
		}
	}

	private const WP_CORE_ROLES = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );

	private const WP_CORE_ROLE_CAPABILITIES = array(
		'administrator' => array(
			'switch_themes', 'edit_themes', 'activate_plugins', 'edit_plugins', 'edit_users',
			'edit_files', 'manage_options', 'moderate_comments', 'manage_categories', 'manage_links',
			'unfiltered_html', 'unfiltered_upload', 'edit_published_posts', 'upload_files', 'edit_pages', 'read',
			'level_0', 'level_1', 'level_2', 'level_3', 'level_4',
			'level_5', 'level_6', 'level_7', 'level_8', 'level_9', 'level_10',
			'delete_users', 'create_users', 'list_users', 'promote_users', 'remove_users',
			'edit_theme_options', 'edit_dashboard', 'update_core', 'update_plugins', 'update_themes',
			'install_plugins', 'install_themes', 'delete_themes', 'delete_plugins',
			'export', 'import', 'edit_posts', 'edit_others_posts', 'publish_posts',
			'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts',
			'edit_private_posts', 'read_private_posts', 'delete_pages', 'delete_others_pages',
			'delete_published_pages', 'delete_private_pages', 'edit_others_pages', 'edit_published_pages',
			'publish_pages', 'edit_private_pages', 'read_private_pages',
		),
		'editor' => array(
			'moderate_comments', 'manage_categories', 'manage_links', 'edit_pages',
			'edit_others_pages', 'edit_published_pages', 'publish_pages', 'delete_pages',
			'delete_others_pages', 'delete_published_pages', 'delete_private_pages',
			'edit_private_pages', 'read_private_pages', 'edit_posts', 'edit_others_posts',
			'edit_published_posts', 'publish_posts', 'delete_posts', 'delete_others_posts',
			'delete_published_posts', 'delete_private_posts', 'edit_private_posts',
			'read_private_posts', 'unfiltered_html', 'read',
			'level_0', 'level_1', 'level_2', 'level_3', 'level_4', 'level_5', 'level_6', 'level_7',
			'upload_files',
		),
		'author' => array(
			'upload_files', 'edit_posts', 'edit_published_posts', 'publish_posts',
			'delete_posts', 'delete_published_posts', 'read',
			'level_0', 'level_1', 'level_2',
		),
		'contributor' => array(
			'edit_posts', 'delete_posts', 'read', 'level_0', 'level_1',
		),
		'subscriber' => array(
			'read', 'level_0',
		),
	);

	/**
 * @param string      $item_type 'role'|'capability'.
 * @param string      $item_key  Role/capability key.
 * @param string|null $role_key  Capability's role anchor; null for role rows.
 * @return bool
 */
	public static function is_canonical_core_item( string $item_type, string $item_key, ?string $role_key ): bool {
		if ( 'role' === $item_type ) {
			return in_array( $item_key, self::WP_CORE_ROLES, true );
		}
		if ( 'capability' === $item_type && null !== $role_key
			&& in_array( $role_key, self::WP_CORE_ROLES, true ) ) {
			return in_array( $item_key, self::WP_CORE_ROLE_CAPABILITIES[ $role_key ] ?? array(), true );
		}
		return false;
	}

	/**
 * @param array<string, true> $baseline_map Layer-3 state map.
 * @return array{0:string, 1:string} [ source_type, confidence ].
 */
	private static function layer3_evidence( string $item_type, string $item_key, ?string $role_key, array $baseline_map ): array {
		if ( 'role' === $item_type ) {
			if ( self::is_canonical_core_item( $item_type, $item_key, $role_key )
				&& ! empty( $baseline_map[ 'role|' . $item_key . '|' ] ) ) {
				return array( 'core', 'medium' );
			}
		} elseif ( 'capability' === $item_type
			&& self::is_canonical_core_item( $item_type, $item_key, $role_key )
			&& ! empty( $baseline_map[ 'role|' . $role_key . '|' ] )
			&& ! empty( $baseline_map[ 'capability|' . $item_key . '|' . $role_key ] ) ) {
			return array( 'core', 'medium' );
		}
		return array( 'unknown', 'low' );
	}

	/**
 * @param array{id:string,layer:string,overridden:bool,source:string,confidence:string} $row
 * @return bool
 */
	private static function can_reclassify_layer3_row( array $row ): bool {
		return 'layer3_baseline' === $row['layer'] && ! $row['overridden'];
	}

	/**
 * @param array{id:string,layer:string,overridden:bool,source:string,confidence:string} $existing
 * @param string       $map_key     Identity key (item_type|item_key|role).
 * @param string       $item_type   'role'|'capability'.
 * @param string       $item_key    Role/capability key.
 * @param string|null  $role_key    Capability's role anchor or null.
 * @param array{0:string,1:string} $evidence [ source_type, confidence ].
 * @return void
 */
	private static function apply_layer3_classification( array $existing, string $map_key, string $item_type, string $item_key, ?string $role_key, array $evidence ): void {
		if ( ! self::can_reclassify_layer3_row( $existing ) ) {
			return;
		}
		if ( $existing['source'] === $evidence[0] && $existing['confidence'] === $evidence[1] ) {
			return;
		}

		if ( 'unknown' === $existing['source'] ) {
			self::upsert_attribution( $item_type, $item_key, $role_key, $evidence[0], $evidence[1], 'layer3_baseline' );
			return;
		}

		global $wpdb;
		$wpdb->update(
			Database::table( 'source_attribution' ),
			array(
				'source_type'       => self::source_type_from_label( $evidence[0] ),
				'source_name'       => $evidence[0],
				'confidence'        => $evidence[1],
				'resolved_by_layer' => 'layer3_baseline',
				'last_resolved_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $existing['id'] ),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		error_log(
			'[synergy-role-manager] Attribution: layer-3 row ' . $map_key . ' re-classified from '
			. (string) $existing['source'] . '/' . (string) $existing['confidence'] . ' to '
			. $evidence[0] . '/' . $evidence[1] . ' (unsupported layer-3 claim corrected; no other-layer evidence or manual override on this row).'
		);
	}

	/**
 * @return array|null
 */
	public static function get_all_attributions(): ?array {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		if ( ! Database::table_exists( 'source_attribution' ) ) {
			return null;
		}

		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY item_type, item_key ASC", ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return null;
		}

		foreach ( $rows as $i => $row ) {
			$manual = ( 'manual_override' === ( $row['resolved_by_layer'] ?? '' ) )
				|| ( 1 === (int) ( $row['is_manually_overridden'] ?? 0 ) );
			$rows[ $i ]['origin_is_manual']       = $manual ? 1 : 0;
			if ( $manual ) {
				$label = trim( (string) ( $row['source_name'] ?? '' ) );
				if ( '' === $label && 'core' === ( $row['source_type'] ?? '' ) ) {

					$label = 'core';
				}
			} else {
				$label = null;
			}
			$rows[ $i ]['origin_registered_label'] = $label;
		}

		return $rows;
	}

	public static function invalidate_cache(): void {
		self::$cache_invalidated = true;
	}
}
