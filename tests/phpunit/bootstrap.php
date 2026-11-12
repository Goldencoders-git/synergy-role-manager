<?php
/**
 * PHPUnit bootstrap: loads the WP shim and provides minimal global
 * function/wpdb fallbacks so the plugin's pure-PHP classes can be unit
 * tested without WordPress.
 *
 * @package AdvancedRoleManager\Tests
 */

// phpcs:ignoreFile

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/WpShim.php';

// Schema-recovery tests need the real schema specification
// (Database::REQUIRED_COLUMNS) and the once-per-request guard reset.
require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';

// Minimal wpdb double: only ->prefix is used by Database::table() in the
// code paths these tests exercise (create() calls table() before insert;
// the tests never reach an actual query because validation rejects first,
// and valid payloads use the $wpdb->insert path which we stub out below).
class ARM_TestWPDB {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $last_error = '';

	/** Some tracking code reads $wpdb->get_blog_prefix() (BacktraceWatcher). */
	public function get_blog_prefix() {
		return $this->prefix;
	}

	/**
	 * Normalizes a table reference ('wp_arm_x', 'arm_x', or 'x') to the
	 * short key used by the modeled arm_test_existing_tables registry.
	 */
	private function table_key( string $name ): string {
		if ( 0 === strpos( $name, $this->prefix ) ) {
			$name = substr( $name, strlen( $this->prefix ) );
		}
		if ( 0 === strpos( $name, ARM_TABLE_PREFIX ) ) {
			$name = substr( $name, strlen( ARM_TABLE_PREFIX ) );
		}
		return $name;
	}

	/** True when the modeled database lacks the given required table. */
	private function table_missing( string $key ): bool {
		$registry = isset( $GLOBALS['arm_test_existing_tables'] ) ? $GLOBALS['arm_test_existing_tables'] : array();
		return ! isset( $registry[ $key ] );
	}

	/** Models a real wpdb failure against a nonexistent table. */
	private function fail_missing( string $table_name ) {
		$this->last_error = "Table '{$table_name}' doesn't exist (modeled)";
		return null;
	}

	/**
	 * In-memory stores (Role Origins self-heal tests): arm_source_attribution
	 * and arm_core_baseline are served back through get_row/get_results/
	 * get_var for queries that touch them, so reconcile classification can
	 * be asserted end to end. Other tables keep the previous behavior so no
	 * existing test changes meaning.
	 */
	private static function tracked_stores(): array {
		return array(
			'arm_source_attribution' => $GLOBALS['arm_test_attribution_db'] ?? array(),
			'arm_core_baseline'      => $GLOBALS['arm_test_baseline_db'] ?? array(),
			// Phase 3: audit entries are stored + read back the same way, so
			// RollbackService::rollback() end-to-end tests can seed entries.
			'arm_audit_log'          => $GLOBALS['arm_test_audit_db'] ?? array(),
			// WP-6B (DATA-008): the snapshots store is modeled too, so the
			// snapshot-history gap contract (a failed insert is reported,
			// never silent) is testable end to end.
			'arm_snapshots'          => $GLOBALS['arm_test_snapshot_db'] ?? array(),
		);
	}

	/**
	 * Modeled COUNT semantics: honors the item_hash = '' backfill filter the
	 * way the real engine would, so empty-hash health probes see only the
	 * rows that still lack a computed hash.
	 */
	private static function count_rows_for( array $rows, string $query ): int {
		if ( false !== strpos( $query, "item_hash = ''" ) ) {
			$empty = 0;
			foreach ( $rows as $row ) {
				if ( ! isset( $row['item_hash'] ) || '' === $row['item_hash'] ) {
					++$empty;
				}
			}
			return $empty;
		}
		return count( $rows );
	}

	/**
	 * WP-6B: generic ORDER BY model for the generated plugin queries. Terms
	 * are parsed as "column [ASC|DESC]" pairs (comma-separated, prepared
	 * values are already substituted); numeric columns compare numerically
	 * (ids: 10 > 2), everything else with case-insensitive string
	 * comparison (timestamp format sorts lexicographically).
	 */
	private static function sort_rows_by_order_clause( array $rows, string $query ): array {
		if ( ! preg_match( '/\bORDER BY ([A-Za-z0-9_, ]+?)(?:\bLIMIT\b|$)/s', $query, $m ) ) {
			return $rows;
		}

		$terms = array();
		foreach ( explode( ',', trim( $m[1] ) ) as $term ) {
			if ( preg_match( '/^([a-z0-9_]+)\s*(ASC|DESC)?$/i', trim( $term ), $t ) ) {
				$terms[] = array( strtolower( $t[1] ), isset( $t[2] ) ? strtoupper( $t[2] ) : 'ASC' );
			}
		}

		usort( $rows, static function ( $a, $b ) use ( $terms ) {
			foreach ( $terms as list( $col, $dir ) ) {
				$va = (string) ( $a[ $col ] ?? '' );
				$vb = (string) ( $b[ $col ] ?? '' );
				if ( is_numeric( $va ) && is_numeric( $vb ) ) {
					$cmp = ( (float) $va <=> (float) $vb );
				} else {
					$cmp = strcasecmp( $va, $vb );
				}
				if ( 0 !== $cmp ) {
					return 'DESC' === $dir ? -$cmp : $cmp;
				}
			}
			return 0;
		} );

		return $rows;
	}

	/**
	 * WP-6B: audit-log reader for the tracked arm_audit_log store. Parses the
	 * plugin's own generated audit queries (a small, known SQL subset):
	 *   SELECT ... | SELECT COUNT(*)
	 *   WHERE 1=1 [AND object_type = v] [AND user_id = v] [AND is_rolled_back = v]
	 *   [ORDER BY created_at[, id] [ASC|DESC]]
	 *   [LIMIT n [OFFSET n]]
	 * wpdb::prepare() models %s values unquoted (see prepare()), so every
	 * predicate value is a bare token; identity strings contain no
	 * whitespace, which is the same assumption the rest of the model makes.
	 */
	private static function select_audit_rows( array $rows, string $query ) {
		$flat = str_replace( "'", '', $query );

		// ---- WHERE filtering ------------------------------------------------
		$filtered = array();
		foreach ( $rows as $row ) {
			$ok = true;

			if ( preg_match( '/\bobject_type\s*=\s*([A-Za-z0-9_|]+)/', $flat, $m ) ) {
				if ( (string) ( $row['object_type'] ?? '' ) !== $m[1] ) {
					$ok = false;
				}
			}
			if ( $ok && preg_match( '/\buser_id\s*=\s*(\d+)/', $flat, $m ) ) {
				if ( (string) ( $row['user_id'] ?? '' ) !== $m[1] ) {
					$ok = false;
				}
			}
			if ( $ok && preg_match( '/\bis_rolled_back\s*=\s*(\d+)/', $flat, $m ) ) {
				// Rows missing the column model the schema default (0).
				$current = array_key_exists( 'is_rolled_back', $row ) ? $row['is_rolled_back'] : 0;
				if ( (string) $current !== $m[1] ) {
					$ok = false;
				}
			}

			if ( $ok ) {
				$filtered[] = $row;
			}
		}

		// ---- COUNT ----------------------------------------------------------
		if ( false !== strpos( $flat, 'COUNT(*)' ) ) {
			return count( $filtered );
		}

		// ---- ORDER BY (created_at [, id]) -----------------------------------
		$filtered = self::sort_rows_by_order_clause( $filtered, $flat );

		// ---- LIMIT / OFFSET --------------------------------------------------
		if ( preg_match( '/\bLIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?/', $flat, $m ) ) {
			$offset = isset( $m[2] ) ? (int) $m[2] : 0;
			$filtered = array_slice( $filtered, $offset, (int) $m[1] );
		}

		return array_values( $filtered );
	}

	private static function project_keys( array $row ): array {
		// v1.1.5 baseline-map bulk load key projection.
		return array(
			'item_type'             => $row['item_type'],
			'item_key'              => $row['item_key'],
			'role_key'              => $row['role_key'],
		);
	}

	/** v1.1.6: projection consumed by AttributionResolver::reconcile_all(). */
	private static function project_reconcile_row( array $row ): array {
		return array(
			'id'                     => $row['id'] ?? null,
			'item_type'              => $row['item_type'],
			'item_key'               => $row['item_key'],
			'role_key'                => $row['role_key'],
			'source_type'            => $row['source_type'] ?? null,
			'confidence'             => $row['confidence'] ?? null,
			'resolved_by_layer'      => $row['resolved_by_layer'] ?? null,
			'is_manually_overridden' => $row['is_manually_overridden'] ?? 0,
		);
	}

	public function table_select( string $table_name, $query ) {
		$rows = self::tracked_stores()[ $table_name ] ?? array();
		// WP-6B (DATA-009/DATA-010/DATA-015): the audit log is now served by
		// a dedicated reader that honors the WHERE predicates, the ORDER BY
		// (including the created_at/id determinism contract) and LIMIT/OFFSET
		// the way a real engine does — the previous verbatim full-table read
		// made every audit-listing behavior untestable.
		if ( 'arm_audit_log' === $table_name ) {
			return self::select_audit_rows( $rows, (string) $query );
		}
		if ( false !== strpos( (string) $query, 'COUNT(*)' ) ) {
			return self::count_rows_for( $rows, (string) $query );
		}
		if ( false !== strpos( (string) $query, 'SELECT item_type, item_key, role_key' ) ) {
			// Baseline bulk map: only the key columns. The WHERE is_core = 1
			// filter must be honored (real engines do) so rows overridden to
			// non-core stay out of the map.
			if ( false !== strpos( (string) $query, 'WHERE is_core = 1' ) ) {
				$rows = array_values(
					array_filter( $rows, static function ( $row ) {
						return isset( $row['is_core'] ) && (int) $row['is_core'] === 1;
					} )
				);
			}
			return array_values( array_map( array( __CLASS__, 'project_keys' ), $rows ) );
		}
		if ( false !== strpos( (string) $query, 'SELECT id, item_type, item_key, role_key' ) ) {
			// v1.1.6 reconcile bulk load: row identity + re-classification
			// eligibility fields (id, source_type, confidence,
			// resolved_by_layer, is_manually_overridden).
			return array_values( array_map( array( __CLASS__, 'project_reconcile_row' ), $rows ) );
		}
		// Full-table read (get_all_attributions / get_all_baseline_entries).
		return array_values( $rows );
	}

	public function tracked_row_lookup( $query ) {
		foreach ( self::tracked_stores() as $table_name => $rows ) {
			if ( false === strpos( (string) $query, $table_name ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				if ( 'arm_source_attribution' === $table_name ) {
					// Phase 3: id-keyed full-row fetch (lifecycle removal pass
					// preserves the full prior state in the audit record).
					if ( preg_match( '/WHERE id = (\d+)/', (string) $query, $id_match ) ) {
						foreach ( $rows as $row ) {
							if ( (string) ( $row['id'] ?? '' ) === $id_match[1] ) {
								return $row;
							}
						}
						return null;
					}
					// v1.1.4: the resolver locates rows via the item_hash; match
					// accordingly. Legacy modeled rows (no stored hash) respond
					// as if they hashed from their stored full values, exactly
					// the migration-backfill contract.
					// wpdb::prepare() quotes %s values; the model may pass through
				// either quoting style, so accept both (hex hashes only).
				if ( preg_match( "/item_hash = '?([0-9a-f]{32})'?/", (string) $query, $hash_match ) ) {
						if ( isset( $row['item_hash'] ) ) {
							if ( $row['item_hash'] === $hash_match[1] ) {
								return $row;
							}
						} elseif ( isset( $row['item_type'], $row['item_key'] )
							&& \AdvancedRoleManager\Core\Database::item_hash(
								(string) $row['item_type'],
								(string) $row['item_key'],
								isset( $row['role_key'] ) && '' !== $row['role_key'] ? (string) $row['role_key'] : null
							) === $hash_match[1] ) {
							return $row;
						}
						continue;
					}

					// get_attribution_row()-style FULL-identity matches (v1.1.4
					// fallback lookups plus the legacy pre-hash path). The query
					// arrives with or without argument quotes depending on the
					// prepare() modeling, so the comparison strips quotes and is
					// boundary-checked ("editor" must not match "editor_admin").
					$want_role_null = false !== strpos( (string) $query, 'role_key IS NULL' );
					$flat           = str_replace( "'", '', (string) $query );
					if ( preg_match( '/\bitem_type\s*=\s*' . preg_quote( (string) ( $row['item_type'] ?? '' ), '/' ) . '(?![\w])/', $flat )
						&& preg_match( '/\bitem_key\s*=\s*' . preg_quote( (string) ( $row['item_key'] ?? '' ), '/' ) . '(?![\w])/', $flat ) ) {
						$is_role_row = null === $row['role_key'];
						$role_ok     = $want_role_null
							? $is_role_row
							: ( ! $is_role_row && (bool) preg_match(
								'/\brole_key\s*=\s*' . preg_quote( (string) $row['role_key'], '/' ) . '(?![\w])/',
								$flat
							) );
						if ( $role_ok ) {
							return $row;
						}
					}
				} elseif ( 'arm_audit_log' === $table_name && false !== strpos( (string) $query, 'action_type =' ) ) {
					// Phase 3.2 (P3.1-01): idempotency lookup for disposal
					// events — the most recent row carrying the exact
					// action_type + object_type + object_key. Identity
					// strings contain no whitespace, so tokens parse safely
					// whether or not the engine quoted the bound values.
					$flat = str_replace( "'", '', (string) $query );
					if ( preg_match( '/\baction_type\s*=\s*(\S+?)\s+AND\b/', $flat, $at_match )
						&& preg_match( '/\bobject_key\s*=\s*([^\s]+)/', $flat, $key_match ) ) {
						if ( (string) ( $row['action_type'] ?? '' ) === $at_match[1]
							&& (string) ( $row['object_key'] ?? '' ) === $key_match[1] ) {
							return $row;
						}
						continue;
					}
					return null;
				} else {
					// Baseline override lookup matches by row id.
					if ( preg_match( '/WHERE id = (\d+)/', (string) $query, $m ) && isset( $row['id'] ) && (string) $row['id'] === $m[1] ) {
						return $row;
					}
				}
			}
		}
		return null;
	}

	public function insert( $table, $data, $format = array() ) {
		// Modeled behavior: writes into a required plugin table that is not
		// in the modeled registry are real wpdb failures (false + error). Only
		// plugin tables (wp_arm_*) are guarded so unrelated doubles stay valid.
		if ( 0 === strpos( (string) $table, $this->prefix . ARM_TABLE_PREFIX )
			&& $this->table_missing( $this->table_key( (string) $table ) ) ) {
			return $this->fail_missing( (string) $table );
		}

		// v1.1.4-final review guard: real wpdb consumes $format POSITIONALLY
		// against $data (wpdb::process_field_formats() does array_shift on the
		// format array for every data key, resetting to the first format when
		// exhausted). A shorter list silently mis-formats trailing columns.
		// Attribution inserts that carry the computed item_hash must keep
		// count($format) === count($data); anything else would model the
		// historical bug class (a 9-entry list with 10 data keys formatted
		// item_key with %d) as a success instead of a failure.
		if ( false !== strpos( (string) $table, 'arm_source_attribution' )
			&& isset( $data['item_hash'] )
			&& ! empty( $format )
			&& count( (array) $format ) !== count( (array) $data ) ) {
			$this->last_error = 'arm test double: insert format/data mismatch (' . count( (array) $format ) . ' formats for ' . count( (array) $data ) . ' columns)';
			return false;
		}

		// UNIQUE (item_hash) enforcement on source_attribution: a second row
		// with an identical item_hash collides exactly like the real engine.
		// "No value" rows (legacy seeds without a hash) are never compared.
		if ( false !== strpos( (string) $table, 'arm_source_attribution' ) && isset( $data['item_hash'] ) ) {
			foreach ( (array) ( $GLOBALS['arm_test_attribution_db'] ?? array() ) as $row ) {
				if ( isset( $row['item_hash'] ) && $row['item_hash'] === $data['item_hash'] ) {
					$this->last_error = "Duplicate entry '{$data['item_hash']}' for key 'item_hash_unique'";
					return false;
				}
			}
		}

		// Failure modeling: a fake that can ONLY succeed would make every
		// "write must fail" contract test pass for the wrong reason.
		if ( ! empty( $GLOBALS['arm_test_wpdb_fail_next_insert'] ) ) {
			unset( $GLOBALS['arm_test_wpdb_fail_next_insert'] );
			$this->last_error = 'Modeled insert failure';
			$this->insert_id  = 0;
			return false;
		}

		$GLOBALS['arm_test_inserts'][] = array( 'table' => $table, 'data' => $data, 'format' => $format );
		$this->insert_id               = count( $GLOBALS['arm_test_inserts'] );

		// Role Origins: land tracking-table inserts into the matching
		// in-memory store so reconcile seeds are visible to subsequent
		// SELECTs. The generic arm_test_inserts journal above still records
		// the row unchanged.
		$store_globals = array(
			'arm_source_attribution' => 'arm_test_attribution_db',
			'arm_core_baseline'      => 'arm_test_baseline_db',
			'arm_audit_log'          => 'arm_test_audit_db',
			// WP-6B (DATA-008): modeled snapshots store.
			'arm_snapshots'          => 'arm_test_snapshot_db',
		);
		foreach ( $store_globals as $table_name => $store_global ) {
			if ( false !== strpos( (string) $table, $table_name ) ) {
				$data['id'] = $this->insert_id;
				$GLOBALS[ $store_global ][] = $data;
				break;
			}
		}
		return 1;
	}

	public function update( $table, $data, $where, $format = array(), $where_format = array() ) {
		$GLOBALS['arm_test_updates'][] = array( 'table' => $table, 'data' => $data, 'where' => $where );

		// WP-6B (DATA-006): one-shot failure injection SCOPED to the tracked
		// attribution table. The generic arm_test_wpdb_update_result flag is
		// consumed by the FIRST update of the flow (the baseline write), so
		// multi-update flows (baseline then projection) need a separate leg
		// to fail. A failed write must not mutate the modeled row state.
		if ( ! empty( $GLOBALS['arm_test_wpdb_fail_next_attribution_update'] )
			&& false !== strpos( (string) $table, 'arm_source_attribution' ) ) {
			unset( $GLOBALS['arm_test_wpdb_fail_next_attribution_update'] );
			$this->last_error = 'Modeled attribution update failure';
			return false;
		}

		// v1.1.4 hash backfill modeling + v1.1.5: id-keyed updates on the
		// tracked attribution store are APPLIED to the in-memory rows so tests
		// can assert the resulting row state (the previous model only applied
		// single-column item_hash mutations; real engines apply every set).
		if ( false !== strpos( (string) $table, 'arm_source_attribution' )
			&& isset( $where['id'] ) ) {
			foreach ( $GLOBALS['arm_test_attribution_db'] as $i => $row ) {
				if ( (string) ( $row['id'] ?? '' ) === (string) $where['id'] ) {
					foreach ( (array) $data as $column => $value ) {
						$GLOBALS['arm_test_attribution_db'][ $i ][ $column ] = $value;
					}
				}
			}
		}

		// WP-6A (DATA-003): id-keyed updates on the tracked audit store are
		// APPLIED to the in-memory rows too (same reasoning as the
		// attribution modeling above), so rollback tests can assert the
		// is_rolled_back state transition end to end.
		// WP-6B (DATA-004): the model now honors the FULL where clause, not
		// just the id — mark_rolled_back() performs its compare-and-set by
		// passing `is_rolled_back = 0` inside $where, and the modeled counter
		// of affected rows decides the marking outcome exactly like a real
		// engine would.
		if ( false !== strpos( (string) $table, 'arm_audit_log' )
			&& isset( $where['id'] ) ) {
			$matched = 0;
			foreach ( $GLOBALS['arm_test_audit_db'] as $i => $row ) {
				if ( (string) ( $row['id'] ?? '' ) !== (string) $where['id'] ) {
					continue;
				}
				$all_match = true;
				foreach ( (array) $where as $column => $value ) {
					// Missing column models the schema default: the audit
					// log starts every row as un-rolled-back.
					$current = array_key_exists( $column, $row ) ? $row[ $column ] : ( 'is_rolled_back' === $column ? 0 : null );
					if ( (string) $current !== (string) $value ) {
						$all_match = false;
						break;
					}
				}
				if ( ! $all_match ) {
					continue;
				}
				++$matched;
				if ( ! isset( $GLOBALS['arm_test_wpdb_update_result'] ) ) {
					foreach ( (array) $data as $column => $value ) {
						$GLOBALS['arm_test_audit_db'][ $i ][ $column ] = $value;
					}
				}
			}

			if ( isset( $GLOBALS['arm_test_wpdb_update_result'] ) ) {
				$result = $GLOBALS['arm_test_wpdb_update_result'];
				unset( $GLOBALS['arm_test_wpdb_update_result'] );
				return $result;
			}
			return $matched;
		}

		// WP-6E: id-keyed updates on the tracked baseline store are APPLIED
		// to the in-memory rows (same modeling as the attribution store
		// above) so the override contract can assert the corrected row
		// state end to end. A modeled failure result (the generic
		// arm_test_wpdb_update_result flag) is honored first, exactly like
		// the DATA-006 contract at AttributionRestContractTest:444: a
		// failed write must not mutate the modeled row state.
		if ( false !== strpos( (string) $table, 'arm_core_baseline' )
			&& isset( $where['id'] )
			&& ! isset( $GLOBALS['arm_test_wpdb_update_result'] ) ) {
			foreach ( $GLOBALS['arm_test_baseline_db'] as $i => $row ) {
				if ( (string) ( $row['id'] ?? '' ) === (string) $where['id'] ) {
					foreach ( (array) $data as $column => $value ) {
						$GLOBALS['arm_test_baseline_db'][ $i ][ $column ] = $value;
					}
				}
			}
		}

		// Failure/row-count modeling: false = database error, 0 = no rows
		// changed, positive int = rows changed.
		if ( isset( $GLOBALS['arm_test_wpdb_update_result'] ) ) {
			$result = $GLOBALS['arm_test_wpdb_update_result'];
			unset( $GLOBALS['arm_test_wpdb_update_result'] );
			return $result;
		}

		return 1;
	}

	public function delete( $table, $where, $format = array() ) {
		// Phase 4 (H-1 tests): emulate rule-table deletes with a controllable
		// failure flag; everything else keeps the old "always 1" behavior.
		if ( ! empty( $GLOBALS['arm_test_wpdb_fail_next_delete'] ) ) {
			unset( $GLOBALS['arm_test_wpdb_fail_next_delete'] );
			return false;
		}

		// Row-count modeling: 0 rows affected (rule vanished between the
		// existence check and the delete) or false (database error).
		if ( isset( $GLOBALS['arm_test_wpdb_delete_result'] ) ) {
			$result = $GLOBALS['arm_test_wpdb_delete_result'];
			unset( $GLOBALS['arm_test_wpdb_delete_result'] );
			return $result;
		}

		if ( false !== strpos( (string) $table, 'arm_rules' ) && isset( $where['id'] ) ) {
			$GLOBALS['arm_test_rules_deleted'][] = 'arm_rules:' . $where['id'];
			unset( $GLOBALS['arm_test_rules_db'][ (int) $where['id'] ] );
			return 1;
		}

		// Phase 3: id-keyed deletes on the tracked attribution store are
		// APPLIED to the in-memory rows (mirrors the update() modeling) so
		// reconcile/lifecycle tests can assert post-deletion state.
		if ( false !== strpos( (string) $table, 'arm_source_attribution' ) && isset( $where['id'] ) ) {
			$matched = 0;
			foreach ( $GLOBALS['arm_test_attribution_db'] as $i => $row ) {
				if ( (string) ( $row['id'] ?? '' ) === (string) $where['id'] ) {
					unset( $GLOBALS['arm_test_attribution_db'][ $i ] );
					++$matched;
				}
			}
			if ( $matched > 0 ) {
				$GLOBALS['arm_test_attribution_db'] = array_values( $GLOBALS['arm_test_attribution_db'] );
			}
			return $matched;
		}

		return 1;
	}

	public function query( $query ) {
		// WP-2: one-shot thrown-exception injection (same convention as the
		// fail_next flags) — models a storage-layer exception escaping wpdb
		// (real wpdb rarely throws, but third-party DB wrappers/option
		// filters can); deterministic cron-failure signal for cron tests.
		if ( ! empty( $GLOBALS['arm_test_wpdb_throw_next'] ) ) {
			unset( $GLOBALS['arm_test_wpdb_throw_next'] );
			throw new \RuntimeException( 'arm_test: modeled storage exception' );
		}
		// v1.1.4 legacy-hash migration modeling: apply the two migration ALTERs
		// to the modeled registries so the idempotency guards and verification
		// observe consistent state.
		if ( preg_match( '/ALTER TABLE ([^ ;]+) ADD COLUMN item_hash/', (string) $query, $m ) ) {
			$key = $this->table_key( $m[1] );
			foreach ( (array) ( $GLOBALS['arm_test_table_columns'][ $key ] ?? null ) as $idx => $name ) {
				if ( 'item_hash' === $name ) {
					return 0;
				}
			}
			$GLOBALS['arm_test_table_columns'][ $key ][] = 'item_hash';
			return 1;
		}
		if ( preg_match( '/ALTER TABLE ([^ ;]+) ADD UNIQUE KEY (\w+)/', (string) $query, $m ) ) {
			$this->last_error = '';
			$key = $this->table_key( $m[1] );
			$idx = strtolower( $m[2] );
			if ( isset( $GLOBALS['arm_test_indexes'][ $key ][ $idx ] ) ) {
				$this->last_error = "Duplicate key name '{$idx}'";
				return false;
			}
			$GLOBALS['arm_test_indexes'][ $key ][ $idx ] = true;
			return 1;
		}
		return 1;
	}

	public function prepare( $query, ...$args ) {
		// Phase 4 (H-1 tests): emulate WP's %s / %d substitution so queries
		// passed to get_row()/get_results() carry their bound values (the
		// previous pass-through left %d placeholders in the SQL text).
		// Real wpdb also accepts a single args ARRAY as the second argument
		// (prepare($sql, array(...))) — model that convention too (Phase 3).
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		if ( $args ) {
			return vsprintf(
				str_replace( array( '%d', '%s' ), array( '%u', '%s' ), (string) $query ),
				array_map(
					static function ( $v ) {
						return is_array( $v ) ? implode( ',', $v ) : $v;
					},
					$wpdb_args = $args
				)
			);
		}
		return $query;
	}

	public function get_results( $query, $output = null ) {
		// WP-2: same one-shot thrown-exception injection as query() above.
		if ( ! empty( $GLOBALS['arm_test_wpdb_throw_next'] ) ) {
			unset( $GLOBALS['arm_test_wpdb_throw_next'] );
			throw new \RuntimeException( 'arm_test: modeled storage exception' );
		}
		// Database::missing_columns(): column inventory for an existing
		// modeled table; a modeled failure when the table does not exist.
		// arm_test_table_columns lets tests model LEGACY column layouts.
		if ( preg_match( '/SHOW COLUMNS FROM ([^ ;]+)/', (string) $query, $m ) ) {
			$key = $this->table_key( $m[1] );
			if ( $this->table_missing( $key ) ) {
				return $this->fail_missing( $m[1] );
			}
			$cols = (array) ( $GLOBALS['arm_test_table_columns'][ $key ]
				?? \AdvancedRoleManager\Core\Database::REQUIRED_COLUMNS[ $key ]
				?? array() );
			$rows = array();
			foreach ( $cols as $column ) {
				$rows[] = array( 'Field' => $column );
			}
			return $rows;
		}
		// SHOW INDEX: modeled index names per table (arm_test_indexes).
		if ( preg_match( '/SHOW INDEX(?:ES)? FROM ([^ ;]+)/', (string) $query, $m ) ) {
			$key = $this->table_key( $m[1] );
			if ( $this->table_missing( $key ) ) {
				return $this->fail_missing( $m[1] );
			}
			$rows = array();
			foreach ( array_keys( (array) ( $GLOBALS['arm_test_indexes'][ $key ] ?? array() ) ) as $name ) {
				$rows[] = array( 'Key_name' => $name );
			}
			return $rows;
		}
		// Role Origins: serve the seeded attribution/baseline tables.
		foreach ( array_keys( self::tracked_stores() ) as $table_name ) {
			if ( false !== strpos( (string) $query, $table_name ) ) {
				if ( $this->table_missing( $this->table_key( $table_name ) ) ) {
					return $this->fail_missing( $table_name );
				}
				return $this->table_select( $table_name, $query );
			}
		}
		// Phase 3 (AF-05): a SELECT that explicitly targets a modeled plugin
		// table that is missing fails like real wpdb — null, not an empty
		// array. This lets repositories distinguish "no rows exist" from
		// "storage unavailable" without a WordPress install.
		if ( preg_match( '/\bFROM\s+(?:`?)(?:[a-z0-9_]*arm_)([a-z_]+)(`?)\b/i', (string) $query, $m ) ) {
			$key = $m[1];
			if ( $this->table_missing( $key ) ) {
				return $this->fail_missing( $m[1] );
			}
		}
		// Phase 4 (H-1 tests): serve the seeded rule rows for the Rule
		// Engine's active-rule query; other queries keep the old behavior.
		// WP-6B (DATA-013): the ORDER BY is now honored (priority ASC,
		// id ASC) so the deterministic tiebreaker contract is actually
		// exercised instead of silently depending on seed order.
		if ( false !== strpos( (string) $query, 'WHERE is_active = 1' ) && ! empty( $GLOBALS['arm_test_rules_db'] ) ) {
			return self::sort_rows_by_order_clause( array_values( (array) $GLOBALS['arm_test_rules_db'] ), (string) $query );
		}
		// Phase 3 (AF-05): plain reads against the modeled rules table (e.g.
		// RuleRepository::get_all()'s full-table SELECT) come back verbatim.
		if ( false !== strpos( (string) $query, 'arm_rules' ) && isset( $GLOBALS['arm_test_rules_db'] ) ) {
			return array_values( (array) $GLOBALS['arm_test_rules_db'] );
		}
		return array();
	}

	public function get_row( $query, $output = null ) {
		// Role Origins: per-item tracking-table lookup from the seeded stores.
		foreach ( array_keys( self::tracked_stores() ) as $table_name ) {
			if ( false !== strpos( (string) $query, $table_name ) ) {
				if ( $this->table_missing( $this->table_key( $table_name ) ) ) {
					return $this->fail_missing( $table_name );
				}
				return $this->tracked_row_lookup( $query );
			}
		}
		// Phase 4 (H-1 tests): RuleRepository::get() queries the rules table
		// by id. Serve the row the current test seeded, if any, and only for
		// that table - otherwise preserve the old null return.
		if ( false !== strpos( (string) $query, 'FROM ' )
			&& false !== strpos( (string) $query, 'arm_rules' )
			&& preg_match( '/WHERE id = (\d+)/', (string) $query, $m )
			&& isset( $GLOBALS['arm_test_rules_db'][ (int) $m[1] ] ) ) {
			return $GLOBALS['arm_test_rules_db'][ (int) $m[1] ];
		}
		return null;
	}

	public function get_var( $query ) {
		// Database::table_exists(): table-existence probe against the modeled
		// arm_test_existing_tables registry.
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", (string) $query, $m ) ) {
			$key = $this->table_key( $m[1] );
			if ( $this->table_missing( $key ) ) {
				return $this->fail_missing( $m[1] );
			}
			return $m[1];
		}
		// Role Origins: row-count probe for the empty-table self-heal and
		// baseline membership checks.
		foreach ( array_keys( self::tracked_stores() ) as $table_name ) {
			if ( false !== strpos( (string) $query, $table_name ) ) {
				if ( $this->table_missing( $this->table_key( $table_name ) ) ) {
					return $this->fail_missing( $table_name );
				}
				return $this->table_select( $table_name, $query );
			}
		}
		return null;
	}

	public function get_charset_collate() {
		return '';
	}
}

$GLOBALS['arm_test_inserts'] = array();
$GLOBALS['wpdb']             = new ARM_TestWPDB();

// Schema recovery: initial modeled state (all required tables exist).
$GLOBALS['arm_test_dbdelta_journal'] = array();
$GLOBALS['arm_test_dbdelta_fail']    = array();
$GLOBALS['arm_test_mysql_key_limit'] = null;
$GLOBALS['arm_test_table_columns']   = array();
$GLOBALS['arm_test_indexes']         = array();
$GLOBALS['arm_test_is_admin']        = false;
$GLOBALS['arm_test_doing_cron']      = false;
test_default_existing_tables();

// -------------------------------------------------------------------------
// WordPress function fallbacks (single definition point).
// -------------------------------------------------------------------------

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['arm_test_filters'][ $hook ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		foreach ( $GLOBALS['arm_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = call_user_func( $callback, $value );
		}
		return $value;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone() {
		if ( ! empty( $GLOBALS['arm_test_wp_timezone'] ) && $GLOBALS['arm_test_wp_timezone'] instanceof DateTimeZone ) {
			return $GLOBALS['arm_test_wp_timezone'];
		}
		return new DateTimeZone( 'UTC' );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return is_scalar( $str ) ? trim( preg_replace( '/[\r\n\t ]+/', ' ', (string) $str ) ) : '';
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) {
		return is_scalar( $str ) ? (string) $str : '';
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * WP-6B (Q-001): capability check for RestServer::check_permission().
	 * The modeled user's capability set lives in
	 * $GLOBALS['arm_test_user_capabilities'] (cleared per test).
	 */
	function current_user_can( $capability ) {
		return in_array( (string) $capability, (array) ( $GLOBALS['arm_test_user_capabilities'] ?? array() ), true );
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	/**
	 * WP-6B (DATA-012): distinguishes "meta key absent" from "meta value is
	 * ''" for the user_meta rule condition's absent-handling contract.
	 */
	function metadata_exists( $object_id, $object_type, $meta_key ) {
		if ( 'user' !== $object_type ) {
			return false;
		}
		return array_key_exists( (string) $meta_key, (array) ( $GLOBALS['arm_test_users'][ (int) $object_id ]['meta'] ?? array() ) );
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * WP-6B (Q-001): records every register_rest_route() call so tests can
	 * audit the route/authorization wiring of all controllers.
	 */
	function register_rest_route( $namespace, $route, $args = array(), $override = false ) {
		$GLOBALS['arm_test_rest_routes'][] = array(
			'namespace'        => (string) $namespace,
			'route'            => (string) $route,
			'args'             => $args,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		$user             = new stdClass();
		$user->ID         = 1;
		$user->user_login = 'admin';
		return $user;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return stripslashes( (string) $value );
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		$data = $GLOBALS['arm_test_users'][ (int) $user_id ] ?? false;
		if ( ! $data ) {
			return false;
		}
		$user       = new stdClass();
		$user->ID   = $data['ID'] ?? (int) $user_id;
		$user->roles = $data['roles'] ?? array();
		return $user;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key, $single = false ) {
		return $GLOBALS['arm_test_users'][ (int) $user_id ]['meta'][ $key ] ?? '';
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		$post = $GLOBALS['arm_test_posts'][ (int) $post_id ] ?? null;
		if ( ! $post ) {
			return null;
		}
		$object              = new stdClass();
		$object->ID          = (int) $post_id;
		$object->post_author = $post['post_author'];
		return $object;
	}
}

/**
 * Minimal WP_Role double (Phase 2 / RollbackService + RolesController
 * tests): holds capabilities by REFERENCE to the $GLOBALS['arm_test_roles']
 * store so add_cap()/remove_cap() mutate the same shared state that
 * add_role()/remove_role() and later get_role() calls see.
 */
class ARM_TestRole {
	public $name;
	public $capabilities;

	public function __construct( string $role_key ) {
		if ( ! isset( $GLOBALS['arm_test_roles'][ $role_key ]['capabilities'] ) ) {
			$GLOBALS['arm_test_roles'][ $role_key ]['capabilities'] = array();
		}
		$this->name         = (string) ( $GLOBALS['arm_test_roles'][ $role_key ]['name'] ?? $role_key );
		$this->capabilities = &$GLOBALS['arm_test_roles'][ $role_key ]['capabilities'];
	}

	public function add_cap( string $cap, $grant = true ): void {
		$this->capabilities[ $cap ] = (bool) $grant;
	}

	public function remove_cap( string $cap ): void {
		unset( $this->capabilities[ $cap ] );
	}
}

if ( ! function_exists( 'get_role' ) ) {
	function get_role( $role_key ) {
		if ( ! isset( $GLOBALS['arm_test_roles'][ $role_key ] ) ) {
			return null;
		}
		return new ARM_TestRole( (string) $role_key );
	}
}

if ( ! function_exists( 'add_role' ) ) {
	function add_role( $role_key, $display_name, $capabilities = array() ) {
		// WP-1: simulate a racing writer — a foreign creator registers the
		// role between the caller's existence pre-check and the add_role()
		// call. The caller's add_role() then hits WordPress's "already
		// exists" branch: null return, NO write, and the foreign-created
		// role is left exactly as the other writer made it.
		if ( ! empty( $GLOBALS['arm_test_add_role_race'] ) ) {
			unset( $GLOBALS['arm_test_add_role_race'] );
			$GLOBALS['arm_test_roles'][ $role_key ] = array(
				'name'         => 'other-plugin-role',
				'capabilities' => array( 'foreign_cap' => true ),
			);
			return null;
		}
		if ( isset( $GLOBALS['arm_test_roles'][ $role_key ] ) ) {
			return null; // WP: add_role returns null when the role exists.
		}
		$GLOBALS['arm_test_roles'][ $role_key ] = array(
			'name'         => $display_name,
			'capabilities' => is_array( $capabilities ) ? $capabilities : array(),
		);
		return new ARM_TestRole( (string) $role_key );
	}
}

if ( ! function_exists( 'remove_role' ) ) {
	function remove_role( $role_key ) {
		unset( $GLOBALS['arm_test_roles'][ $role_key ] );
	}
}

// BacktraceTracker / file-origin shims (Phase 2 AF-12 tests): deterministic
// modeled roots; guarded so any real definition keeps precedence.
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', '/srv/test/wp-content/plugins' );
}
if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}
if ( ! function_exists( 'get_theme_root' ) ) {
	function get_theme_root() {
		return '/srv/test/wp-content/themes';
	}
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '|(?<=.)/+|', '/', $path );
		if ( 0 !== preg_match( '/^[A-Za-z]:/', $path ) ) {
			$path = ucfirst( $path[0] ) . substr( $path, 1 );
		}
		return $path;
	}
}

// WordPress $wpdb output-mode constants (used by ARRAY_A query calls).
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

// Role Origins: minimal wp_roles() shim so AttributionResolver::reconcile_all()
// can iterate the registered roles/capabilities under test. Phase 3: the
// object carries the real WP_Roles (role_names + role_key) shape so the
// rename paths in RolesController/RollbackService stay testable without
// dynamic-property writes.
if ( ! function_exists( 'wp_roles' ) ) {
	function wp_roles() {
		return new class() {
			public $roles      = array();
			public $role_names = array();
			public $role_key   = 'wp_user_roles';

			public function __construct() {
				$this->roles      = $GLOBALS['arm_test_wp_roles'] ?? array();
				$this->role_names = array();
				foreach ( $this->roles as $key => $data ) {
					$this->role_names[ $key ] = is_array( $data ) ? (string) ( $data['name'] ?? $key ) : $key;
				}
			}
		};
	}
}

function test_set_wp_role( string $key, array $capabilities ): void {
	$GLOBALS['arm_test_wp_roles'][ $key ] = array( 'name' => $key, 'capabilities' => $capabilities );
}

// Role Origins / Activator tests: option-store + rewrite shims so
// Activator::activate() can run under the test double.
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $GLOBALS['arm_test_options'][ $name ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		// WP-1: one-shot failure injection (same convention as the wpdb
		// fail_next flags): models a real wp_options write failure —
		// update_option() returns false and nothing is stored.
		if ( ! empty( $GLOBALS['arm_test_update_option_fail_next'] ) ) {
			unset( $GLOBALS['arm_test_update_option_fail_next'] );
			return false;
		}
		$GLOBALS['arm_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		if ( isset( $GLOBALS['arm_test_options'][ $name ] ) ) {
			return false; // WP: add_option fails silently if the option exists.
		}
		$GLOBALS['arm_test_options'][ $name ] = $value;
		return true;
	}
}

// WP-6B (DATA-008): transient shims so SnapshotManager's pending-snapshot
// flow is testable without WordPress.
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $transient, $value, $expiration = 0 ) {
		$GLOBALS['arm_test_transients'][ $transient ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $transient ) {
		return $GLOBALS['arm_test_transients'][ $transient ] ?? false;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $transient ) {
		unset( $GLOBALS['arm_test_transients'][ $transient ] );
		return true;
	}
}

if ( ! function_exists( 'flush_rewrite_rules' ) ) {
	function flush_rewrite_rules( $hard = true ) {
		$GLOBALS['arm_test_rewrite_flushed'] = true;
	}
}

// Security/lifecycle shims used by Database::maybe_upgrade().
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return ! empty( $GLOBALS['arm_test_is_admin'] );
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() {
		return ! empty( $GLOBALS['arm_test_doing_cron'] );
	}
}

// -------------------------------------------------------------------------
// Phase 3 (AF-03): modeled event scheduling for the post-upgrade
// reconciliation. The store maps event => sorted list of timestamps; tests
// assert exactly the "one pending one-shot event" idempotency contract and
// simulate wp-cron execution by running the callback at the next timestamp.
// -------------------------------------------------------------------------

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) {
		$pending = (array) ( $GLOBALS['arm_test_cron_events'][ $hook ] ?? array() );
		sort( $pending );
		return $pending ? (int) $pending[0] : false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook ) {
		$GLOBALS['arm_test_cron_events'][ $hook ][] = (int) $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook ) {
		$GLOBALS['arm_test_cron_events'][ $hook ][] = (int) $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $timestamp, $hook ) {
		$pending = (array) ( $GLOBALS['arm_test_cron_events'][ $hook ] ?? array() );
		$idx     = array_search( (int) $timestamp, $pending, true );
		if ( false !== $idx ) {
			unset( $pending[ $idx ] );
			$GLOBALS['arm_test_cron_events'][ $hook ] = array_values( $pending );
			return true;
		}
		return false;
	}
}

if ( ! function_exists( 'wp_unschedule_hook' ) ) {
	function wp_unschedule_hook( $hook ) {
		unset( $GLOBALS['arm_test_cron_events'][ $hook ] );
		return true;
	}
}

/** Test helper: run every pending event (cron simulation, chronological). */
function test_run_pending_cron_events(): array {
	$ran = array();
	foreach ( $GLOBALS['arm_test_cron_events'] ?? array() as $hook => $timestamps ) {
		sort( $timestamps );
		foreach ( $timestamps as $ts ) {
			$ran[] = $hook . '@' . $ts;
		}
		unset( $GLOBALS['arm_test_cron_events'][ $hook ] );
	}
	return $ran;
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		unset( $GLOBALS['arm_test_options'][ $name ] );
		return true;
	}
}

// -------------------------------------------------------------------------
// Schema recovery (v1.1.3): modeled dbDelta + modeled table registry.
//
// arm_test_existing_tables maps SHORT table keys (source_attribution, ...)
// to true, modeling what physically exists. dbDelta records every executed
// statement and "creates" missing tables; keys listed in
// arm_test_dbdelta_fail are silently NOT created although dbDelta still
// returns success for them — the exact historical silent-failure mode the
// verified recovery must protect against.
// -------------------------------------------------------------------------

/**
 * Computes the utf8mb4 byte cost of the WIDEST KEY/UNIQUE KEY defined by
	 * a CREATE statement. Column widths are taken from VARCHAR/CHAR
	 * declarations; an explicit prefix length (col(n)) overrides them.
	 * utf8mb4 costs 4 bytes per character — mirroring MySQL/MariaDB index
	 * accounting, and the model that produced the 1000-byte engine ceiling.
	 */
	function arm_model_key_bytes( string $statement ): int {
		// Column name → declared char length, from the table body.
		$widths = array();
		if ( preg_match_all( '/\b(\w+)\s+(?:VARCHAR|CHAR)\((\d+)\)/i', $statement, $c, PREG_SET_ORDER ) ) {
			foreach ( $c as $m1 ) {
				$widths[ strtolower( $m1[1] ) ] = (int) $m1[2];
			}
		}

		$widest = 0;
		if ( preg_match_all( '/\b(UNIQUE\s+)?KEY\s+(\w+)\s*\(([^)]+)\)/i', $statement, $k, PREG_SET_ORDER ) ) {
			foreach ( $k as $m2 ) {
				$bytes = 0;
				foreach ( array_map( 'trim', explode( ',', (string) $m2[3] ) ) as $col ) {
					if ( preg_match( '/(\(\d+\))$/', $col, $p ) ) {
						$bytes += (int) $p[1] * 4;
					} elseif ( preg_match( '/^(\w+)/', $col, $n ) ) {
						$bytes += ( $widths[ strtolower( $n[1] ) ] ?? 191 ) * 4;
					}
				}
				$widest = max( $widest, $bytes );
			}
		}
		return $widest;
	}

	if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $queries ) {
		$GLOBALS['arm_test_dbdelta_journal'][] = (string) $queries;

		if ( ! preg_match( '/CREATE TABLE ([^ (]+)/', (string) $queries, $m ) ) {
			return array();
		}
		$full_name = trim( $m[1], '`' );
		$full      = ( isset( $GLOBALS['wpdb']->prefix ) ? $GLOBALS['wpdb']->prefix : 'wp_' ) . ARM_TABLE_PREFIX;
		$key       = 0 === strpos( $full_name, $full ) ? substr( $full_name, strlen( $full ) ) : $full_name;

		if ( ! empty( $GLOBALS['arm_test_dbdelta_fail'] ) && in_array( $key, (array) $GLOBALS['arm_test_dbdelta_fail'], true ) ) {
			// Report success WITHOUT creating the table: the adversarial case.
			return array( 'Created table ' . $full_name );
		}

		// Engine emulation: composite-index byte ceiling (utf8mb4 accounting).
		// Mirrors the live failure: the statement FAILS, the table stays
		// missing, and wpdb records the error message.
		if ( isset( $GLOBALS['arm_test_mysql_key_limit'] ) ) {
			$bytes = arm_model_key_bytes( (string) $queries );
			$limit = (int) $GLOBALS['arm_test_mysql_key_limit'];
			if ( $bytes > $limit ) {
				$GLOBALS['wpdb']->last_error = "Specified key was too long; max key length is {$limit} bytes";
				return array();
			}
		}

		// Register modeled index names so SHOW INDEX-based guards (hash
		// migration idempotency) observe what "exists".
		if ( preg_match_all( '/\b(UNIQUE\s+)?KEY\s+(\w+)\s*\(/i', (string) $queries, $idx, PREG_SET_ORDER ) ) {
			foreach ( $idx as $i1 ) {
				$GLOBALS['arm_test_indexes'][ $key ][ strtolower( $i1[2] ) ] = true;
			}
		}

		// Real dbDelta behavior: when the table already exists, columns that
		// the DDL declares but the physical table lacks are ADDED (ALTER TABLE
		// ADD COLUMN). Model that for tests that seeded a LEGACY column layout
		// (arm_test_table_columns set): fresh tables keep the REQUIRED_COLUMNS
		// fallback so unrelated suite behavior is unchanged.
		if ( isset( $GLOBALS['arm_test_existing_tables'][ $key ] )
			&& is_array( $GLOBALS['arm_test_table_columns'][ $key ] ?? null ) ) {
			$column_names = array();
			if ( preg_match_all(
				'/([a-z_][a-z0-9_]*)\s+(?=(?:BIGINT|INT|TINYINT|VARCHAR|CHAR|TEXT|LONGTEXT|DATETIME)\b)/im',
				(string) $queries,
				$cols_match,
				PREG_SET_ORDER
			) ) {
				foreach ( $cols_match as $c2 ) {
					$column_names[] = $c2[1];
				}
			}
			if ( array() !== $column_names ) {
				$known = $GLOBALS['arm_test_table_columns'][ $key ];
				foreach ( $column_names as $col_name ) {
					if ( ! in_array( $col_name, $known, true ) ) {
						$GLOBALS['arm_test_table_columns'][ $key ][] = $col_name;
					}
				}
			}
		}

		$GLOBALS['arm_test_existing_tables'][ $key ] = true;
		return array( 'Created table ' . $full_name );
	}
}

/** Sets the modeled registry to exactly these short table keys. */
function test_set_existing_tables( array $short_keys ): void {
	$GLOBALS['arm_test_existing_tables'] = array_fill_keys( $short_keys, true );
}

/** Restores the default model: all six required tables exist. */
function test_default_existing_tables(): void {
	$GLOBALS['arm_test_existing_tables'] = array_fill_keys(
		array_keys( \AdvancedRoleManager\Core\Database::REQUIRED_COLUMNS ),
		true
	);
}

/** Number of CREATE statements dbDelta has executed so far. */
function test_dbdelta_journal_count(): int {
	return count( (array) $GLOBALS['arm_test_dbdelta_journal'] );
}

// -------------------------------------------------------------------------
// Phase 4 (H-1 tests): minimal WP REST doubles.
//
// RulesController::delete_rule() type-hints WP_REST_Request/WP_REST_Response.
// The controller only uses get_param() on the request, and the tests only
// need get_status()/get_data() on the response - so a pair of tiny doubles
// in the GLOBAL namespace satisfy the type hints without a WordPress install.
// -------------------------------------------------------------------------

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $params;

		public function __construct( array $params = array() ) {
			$this->params = $params;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			protected $data;
			protected $status;

			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = $status;
			}

			public function get_data() {
				return $this->data;
			}

			public function get_status() {
				return $this->status;
			}
		}
	}

// -------------------------------------------------------------------------
// Phase D (final-audit tests): minimal WP_Error double.
//
// RulesController::get_rule()/create_rule()/update_rule() return WP_Error on
// not-found and validation failures. The real class carries the status in its
// third argument (['status' => N]); the double preserves that shape and adds
// get_error_status() so tests can assert the HTTP status the real REST server
// would derive from it.
// -------------------------------------------------------------------------

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		protected $code;
		protected $message;
		protected $data;

		public function __construct( $code = '', $message = '', $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_data() {
			return $this->data;
		}

		public function get_error_status() {
			return is_array( $this->data ) && isset( $this->data['status'] ) ? (int) $this->data['status'] : 0;
		}

		public function get_status() {
			return $this->get_error_status();
		}
	}
}

// Phase 3: RolesController::count_users_with_role() uses WP_User_Query.
// Tests drive the result through arm_test_role_user_counts[role_key];
// unset means zero users (the common gate-pass case).
if ( ! class_exists( 'WP_User_Query' ) ) {
	class WP_User_Query {
		private $role = '';

		public function __construct( $args = array() ) {
			$this->role = is_array( $args ) && isset( $args['role'] ) ? (string) $args['role'] : '';
		}

		public function get_total(): int {
			return (int) ( $GLOBALS['arm_test_role_user_counts'][ $this->role ] ?? 0 );
		}
	}
}

// -------------------------------------------------------------------------
// Test-state setters, exposed globally for test cases.
// -------------------------------------------------------------------------

function test_set_user( int $id, array $roles, array $meta = array() ): void {
	$GLOBALS['arm_test_users'][ $id ] = array(
		'roles' => $roles,
		'meta'  => $meta,
		'ID'    => $id,
	);
}

function test_set_post( int $id, int $author ): void {
	$GLOBALS['arm_test_posts'][ $id ] = array( 'post_author' => $author );
}

function test_set_role( string $key ): void {
	$GLOBALS['arm_test_roles'][ $key ] = array( 'name' => $key, 'capabilities' => array() );
}

function test_reset(): void {
	$GLOBALS['arm_test_users'] = array();
	$GLOBALS['arm_test_posts'] = array();
	$GLOBALS['arm_test_roles'] = array();
	$GLOBALS['arm_test_wp_timezone'] = null;
	$GLOBALS['arm_test_filters'] = array();
	$GLOBALS['arm_test_inserts'] = array();
	// Phase 4 (H-1 tests): rule-store + delete-failure state must not leak
	// between tests either.
	$GLOBALS['arm_test_rules_db']              = array();
	$GLOBALS['arm_test_rules_deleted']         = array();
	$GLOBALS['arm_test_wpdb_fail_next_delete'] = null;
	// Phase D (final-audit tests): write-failure flags and update recorder
	// must reset per test so no failure mode or recorded update leaks.
	$GLOBALS['arm_test_updates']               = array();
	$GLOBALS['arm_test_wpdb_fail_next_insert'] = null;
	$GLOBALS['arm_test_wpdb_update_result']    = null;
	$GLOBALS['arm_test_wpdb_delete_result']    = null;
	// Role Origins: attribution/baseline stores + registered-roles fixture
	// must not leak between tests.
	$GLOBALS['arm_test_attribution_db'] = array();
	$GLOBALS['arm_test_baseline_db']    = array();
	$GLOBALS['arm_test_wp_roles']       = array();
	// WP-1: role-creation race and option-write failure flags must not leak.
	$GLOBALS['arm_test_add_role_race']           = null;
	$GLOBALS['arm_test_update_option_fail_next'] = null;
	// WP-2: thrown-exception injection flag must not leak between tests.
	$GLOBALS['arm_test_wpdb_throw_next']         = null;
	// WP-6B (Q-001/DATA-002): REST route recorder, capability store and
	// IpHelper log guards must not leak between tests.
	$GLOBALS['arm_test_rest_routes']            = array();
	$GLOBALS['arm_test_user_capabilities']      = array();
	$GLOBALS['arm_test_transients']             = array();
	$GLOBALS['arm_test_snapshot_db']            = array();
	if ( class_exists( '\AdvancedRoleManager\Core\IpHelper' ) && method_exists( '\AdvancedRoleManager\Core\IpHelper', 'reset_request_state' ) ) {
		\AdvancedRoleManager\Core\IpHelper::reset_request_state();
	}
	// Phase 3: modeled audit entries (rollback round-trip tests).
	$GLOBALS['arm_test_audit_db']       = array();
	// Phase 3 (AF-03): scheduled events must not leak between tests.
	$GLOBALS['arm_test_cron_events']    = array();
	// Activator: option store must not leak between tests.
	$GLOBALS['arm_test_options']        = array();
	// Schema recovery: modeled registry/failure flags + admin/cron context
	// and the Database once-per-request guard must reset per test. Default
	// registry: all six required tables exist (previous-suite behavior).
	\AdvancedRoleManager\Core\Database::reset_request_state();
	$GLOBALS['arm_test_dbdelta_journal']    = array();
	$GLOBALS['arm_test_dbdelta_fail']       = array();
	$GLOBALS['arm_test_mysql_key_limit']    = null;
	$GLOBALS['arm_test_table_columns']      = array();
	$GLOBALS['arm_test_indexes']            = array();
	$GLOBALS['arm_test_is_admin']           = false;
	$GLOBALS['arm_test_doing_cron']         = false;
	test_default_existing_tables();
}

function test_set_timezone( string $tz ): void {
	$GLOBALS['arm_test_wp_timezone'] = new DateTimeZone( $tz );
}
