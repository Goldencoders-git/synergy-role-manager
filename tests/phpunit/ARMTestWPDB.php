<?php
/**
 *
 * @package SynergyRoleManager\Tests
 */
namespace ARMTests;

class ARMTestWPDB {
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
            // Role Lifecycle (1.1.5): assignments + event history.
            'arm_role_lifecycles'       => $GLOBALS['arm_test_lifecycle_db'] ?? array(),
            'arm_role_lifecycle_events' => $GLOBALS['arm_test_lifecycle_events_db'] ?? array(),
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
        // AUD-23: the retained baseline-membership helpers ask the engine a
        // filtered COUNT (item_type + item_key [+ role_key] + is_core = 1).
        // Model those predicates — an unfiltered count would make the helper
        // semantics untestable (every row would answer "yes").
        if ( preg_match( "/item_type = '?(role|capability)'?/", $query, $type_match ) ) {
            $item_key = null;
            if ( preg_match( '/item_key = [\'\"]?([^\s\'\";]+)/', $query, $key_match ) ) {
                $item_key = $key_match[1];
            }
            $role_key = null;
            if ( preg_match( '/role_key = [\'\"]?([^\s\'\";]+)/', $query, $role_match ) ) {
                $role_key = $role_match[1];
            }
            $core_only = false !== strpos( $query, 'is_core = 1' );

            $count = 0;
            foreach ( $rows as $row ) {
                if ( (string) ( $row['item_type'] ?? '' ) !== $type_match[1] ) {
                    continue;
                }
                if ( null !== $item_key && (string) ( $row['item_key'] ?? '' ) !== $item_key ) {
                    continue;
                }
                if ( null !== $role_key && (string) ( $row['role_key'] ?? '' ) !== $role_key ) {
                    continue;
                }
                if ( $core_only && 1 !== (int) ( $row['is_core'] ?? 0 ) ) {
                    continue;
                }
                ++$count;
            }
            return $count;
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

    /**
     * Role Lifecycle reader: models the small SQL set the lifecycle
     * repository emits (WHERE id/status/expiry/user/role/lifecycle_id,
     * ORDER BY id, LIMIT) so expiration and history are testable end to end.
     */
    private static function select_lifecycle_rows( array $rows, string $query ): array {
        $flat = str_replace( "'", '', (string) $query );

        $filtered = array();
        foreach ( $rows as $row ) {
            $ok = true;

            if ( preg_match( '/\bWHERE id = (\d+)/', $flat, $m ) ) {
                $ok = (string) ( $row['id'] ?? '' ) === $m[1];
            }
            if ( $ok && preg_match( '/\blifecycle_id = (\d+)/', $flat, $m ) ) {
                $ok = (string) ( $row['lifecycle_id'] ?? '' ) === $m[1];
            }
            if ( $ok && preg_match( '/\bstatus = (\w+)/', $flat, $m ) ) {
                $ok = (string) ( $row['status'] ?? '' ) === $m[1];
            }
            if ( $ok && preg_match( '/\buser_id = (\d+)/', $flat, $m ) ) {
                $ok = (string) ( $row['user_id'] ?? '' ) === $m[1];
            }
            if ( $ok && preg_match( '/\brole_key = (\S+)/', $flat, $m ) ) {
                $ok = (string) ( $row['role_key'] ?? '' ) === trim( $m[1], ',' );
            }
            if ( $ok && preg_match( '/\bexpires_at <= ([0-9\-: ]+)/', $flat, $m ) ) {
                $ok = strcmp( (string) ( $row['expires_at'] ?? '' ), trim( $m[1] ) ) <= 0;
            }

            if ( $ok ) {
                $filtered[] = $row;
            }
        }

        $desc = false !== strpos( $flat, 'ORDER BY id DESC' );
        usort(
            $filtered,
            static function ( $a, $b ) use ( $desc ) {
                $cmp = (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 );
                return $desc ? -$cmp : $cmp;
            }
        );

        if ( preg_match( '/\bLIMIT (\d+)/', $flat, $m ) ) {
            $filtered = array_slice( $filtered, 0, (int) $m[1] );
        }

        return array_values( $filtered );
    }

    public function table_select( string $table_name, $query ) {
        $rows = self::tracked_stores()[ $table_name ] ?? array();

        if ( 'arm_role_lifecycles' === $table_name || 'arm_role_lifecycle_events' === $table_name ) {
            return self::select_lifecycle_rows( $rows, (string) $query );
        }
        // WP-6B (DATA-009/DATA-010/DATA-015): the audit log is now served by
        // a dedicated reader that honors the WHERE predicates, the ORDER BY
        // (including the created_at/id determinism contract) and LIMIT/OFFSET
        // the way a real engine does — the previous verbatim full-table read
        // made every audit-listing behavior untestable.
        if ( 'arm_audit_log' === $table_name ) {
            return self::select_audit_rows( $rows, (string) $query );
        }
        // SRM-1115-003: keyset-paginated identity projection used by the
        // duplicate scan and the batched hash rewrite. Honors WHERE id >,
        // ORDER BY id ASC and LIMIT like a real engine.
        if ( preg_match( '/SELECT id, item_type, item_key, .*FROM/i', (string) $query )
            && preg_match( '/ORDER BY id ASC LIMIT/i', (string) $query ) ) {
            $want_hash = false !== stripos( (string) $query, 'item_hash' );
            $after     = preg_match( '/WHERE id > (\d+)/i', (string) $query, $m1 ) ? (int) $m1[1] : 0;
            $limit     = preg_match( '/LIMIT (\d+)/i', (string) $query, $m2 ) ? (int) $m2[1] : count( $rows );
            $projected = array();
            foreach ( $rows as $row ) {
                $id = (int) ( $row['id'] ?? 0 );
                if ( $id <= $after ) {
                    continue;
                }
                $out = array(
                    'id'        => $id,
                    'item_type' => array_key_exists( 'item_type', $row ) ? (string) $row['item_type'] : '',
                    'item_key'  => array_key_exists( 'item_key', $row ) ? (string) $row['item_key'] : '',
                    'role_key'  => array_key_exists( 'role_key', $row ) ? $row['role_key'] : null,
                );
                if ( $want_hash ) {
                    $out['item_hash'] = array_key_exists( 'item_hash', $row ) ? (string) $row['item_hash'] : '';
                }
                $projected[] = $out;
            }
            usort(
                $projected,
                static function ( $a, $b ) {
                    return $a['id'] <=> $b['id'];
                }
            );
            return array_slice( $projected, 0, max( 0, $limit ) );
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
                    // AUD-09: the canonical hash is SHA-256 (64 hex chars).
                    if ( preg_match( "/item_hash = '?([0-9a-f]{64})'?/", (string) $query, $hash_match ) ) {
                        if ( isset( $row['item_hash'] ) ) {
                            if ( $row['item_hash'] === $hash_match[1] ) {
                                return $row;
                            }
                        } elseif ( isset( $row['item_type'], $row['item_key'] )
                            && \SynergyRoleManager\Core\Database::item_hash(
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
            $mode = $GLOBALS['arm_test_wpdb_fail_next_insert'];
            unset( $GLOBALS['arm_test_wpdb_fail_next_insert'] );
            // 'duplicate' models the real 1062 race: another request landed
            // the same row between our hash lookup and our INSERT.
            $this->last_error = 'duplicate' === $mode
                ? "Duplicate entry '" . (string) ( $data['item_hash'] ?? '' ) . "' for key 'item_hash_unique'"
                : 'Modeled insert failure';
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
            // Role Lifecycle (1.1.5): assignments + event history.
            'arm_role_lifecycles'       => 'arm_test_lifecycle_db',
            'arm_role_lifecycle_events' => 'arm_test_lifecycle_events_db',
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
        $GLOBALS['arm_test_updates'][] = array(
            'table'        => $table,
            'data'         => $data,
            'where'        => $where,
            'format'       => $format,
            'where_format' => $where_format,
        );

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

        // Role Lifecycle: apply id-keyed updates (claim/release/renew/cancel)
        // to the modeled rows and report the REAL affected-row count, because
        // the duplicate-execution guard depends on exactly 1.
        		if ( false !== strpos( (string) $table, 'arm_role_lifecycles' ) && isset( $where['id'] ) ) {
			// A modeled row-count/failure result wins and consumes the flag, so
			// a "lost claim" (0 rows) is exercised without mutating the row.
			if ( isset( $GLOBALS['arm_test_wpdb_update_result'] ) ) {
				$result = $GLOBALS['arm_test_wpdb_update_result'];
				unset( $GLOBALS['arm_test_wpdb_update_result'] );
				return $result;
			}

			$matched = 0;
            foreach ( $GLOBALS['arm_test_lifecycle_db'] as $i => $row ) {
                if ( (string) ( $row['id'] ?? '' ) !== (string) $where['id'] ) {
                    continue;
                }
                $all_match = true;
                foreach ( (array) $where as $column => $value ) {
                    if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) {
                        $all_match = false;
                        break;
                    }
                }
                if ( ! $all_match ) {
                    continue;
                }
                ++$matched;
                foreach ( (array) $data as $column => $value ) {
                    $GLOBALS['arm_test_lifecycle_db'][ $i ][ $column ] = $value;
                }
            }
            return $matched;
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

        // SRM-1115-010: assignment rows can be deleted (compensating cleanup
        // after a failed role grant), modeled like the other tracked stores.
        if ( false !== strpos( (string) $table, 'arm_role_lifecycles' ) && isset( $where['id'] ) ) {
            $matched = 0;
            foreach ( $GLOBALS['arm_test_lifecycle_db'] as $i => $row ) {
                if ( (string) ( $row['id'] ?? '' ) === (string) $where['id'] ) {
                    unset( $GLOBALS['arm_test_lifecycle_db'][ $i ] );
                    ++$matched;
                }
            }
            if ( $matched > 0 ) {
                $GLOBALS['arm_test_lifecycle_db'] = array_values( $GLOBALS['arm_test_lifecycle_db'] );
            }
            return $matched;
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
        // SQL journal: lets tests assert ordering of DDL steps that the
        // in-memory model applies as atomic operations.
        $GLOBALS['arm_test_queries'][] = (string) $query;
        // WP-2: one-shot thrown-exception injection (same convention as the
        // fail_next flags) — models a storage-layer exception escaping wpdb
        // (real wpdb rarely throws, but third-party DB wrappers/option
        // filters can); deterministic cron-failure signal for cron tests.
        if ( ! empty( $GLOBALS['arm_test_wpdb_throw_next'] ) ) {
            unset( $GLOBALS['arm_test_wpdb_throw_next'] );
            throw new \RuntimeException( 'arm_test: modeled storage exception' );
        }
        // SRM-1115-010: atomic lifecycle claim (`UPDATE ... WHERE status='active'
        // AND expires_at <= now`) is modeled with its real compare-and-set
        // semantics so expiry re-checks and lost claims are exercised.
        if ( preg_match( '/^\s*UPDATE\s+[`\w]*arm_role_lifecycles[`]?\s+SET\s/i', (string) $query )
            && preg_match( '/\bWHERE\b(.*)$/is', (string) $query, $wm ) ) {
            $where = $wm[1];
            if ( false !== stripos( $where, 'expires_at <=' ) && preg_match( '/\bstatus\s*=\s*[\'"]?active[\'"]?/i', $where ) ) {
                if ( isset( $GLOBALS['arm_test_wpdb_update_result'] ) ) {
                    $result = $GLOBALS['arm_test_wpdb_update_result'];
                    unset( $GLOBALS['arm_test_wpdb_update_result'] );
                    if ( false === $result ) {
                        $this->last_error = 'Modeled lifecycle claim failure';
                        return false;
                    }
                    return (int) $result;
                }
                if ( ! preg_match( '/\bid\s*=\s*(\d+)/i', $where, $im )
                    || ! preg_match( '/([0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})/', $where, $em ) ) {
                    return 0;
                }
                $now     = $em[1];
                $matched = 0;
                foreach ( $GLOBALS['arm_test_lifecycle_db'] as $i => $row ) {
                    if ( (string) ( $row['id'] ?? '' ) !== $im[1] ) {
                        continue;
                    }
                    if ( 'active' !== (string) ( $row['status'] ?? '' ) ) {
                        continue;
                    }
                    if ( strcmp( (string) ( $row['expires_at'] ?? '' ), $now ) > 0 ) {
                        continue;
                    }
                    ++$matched;
                    $GLOBALS['arm_test_lifecycle_db'][ $i ]['status']        = 'expired';
                    $GLOBALS['arm_test_lifecycle_db'][ $i ]['last_event_at'] = $now;
                    $GLOBALS['arm_test_lifecycle_db'][ $i ]['updated_at']    = $now;
                }
                return $matched;
            }
        }
        // v1.1.4 legacy-hash migration modeling: apply the two migration ALTERs
        // to the modeled registries so the idempotency guards and verification
        // observe consistent state.
        // AUD-12: Cleanup issues retention DELETEs through wpdb::query(),
        // not delete(), so the one-shot delete-failure flag must be honored
        // here too — otherwise "a failed retention DELETE is logged and
        // never claimed as success" cannot be exercised at all.
        if ( preg_match( '/^\s*DELETE\s+/i', (string) $query )
            && ! empty( $GLOBALS['arm_test_wpdb_fail_next_delete'] ) ) {
            unset( $GLOBALS['arm_test_wpdb_fail_next_delete'] );
            $this->last_error = 'Modeled retention DELETE failure';
            return false;
        }
        if ( preg_match( '/ALTER TABLE ([^ ;]+) DROP INDEX (\w+)/', (string) $query, $m ) ) {
            $key = $this->table_key( $m[1] );
            unset( $GLOBALS['arm_test_indexes'][ $key ][ strtolower( $m[2] ) ] );
            return 1;
        }
        // AUD-09: widening CHAR(32) → CHAR(64) is a metadata-only change for
        // the model (the column inventory is unchanged).
        if ( preg_match( '/ALTER TABLE ([^ ;]+) MODIFY (?:COLUMN )?item_hash/', (string) $query, $m ) ) {
            return 1;
        }
        // F-02B/AUD-11: the object_key widening is metadata-only too, but the
        // model must remember the new width — otherwise a rerun would keep
        // "seeing" the legacy VARCHAR(191) and re-issue the ALTER forever.
        if ( preg_match( '/ALTER TABLE ([^ ;]+) MODIFY (?:COLUMN )?object_key VARCHAR\((\d+)\)/', (string) $query, $m ) ) {
            if ( ! empty( $GLOBALS['arm_test_audit_widen_fail'] ) ) {
                unset( $GLOBALS['arm_test_audit_widen_fail'] );
                $this->last_error = 'Modeled object_key widen failure';
                return false;
            }
            $key = $this->table_key( $m[1] );
            foreach ( (array) ( $GLOBALS['arm_test_table_columns'][ $key ] ?? array() ) as $idx => $column ) {
                if ( is_array( $column ) && 'object_key' === ( $column['Field'] ?? null ) ) {
                    $GLOBALS['arm_test_table_columns'][ $key ][ $idx ]['Type'] = 'varchar(' . (int) $m[2] . ')';
                }
            }
            return 1;
        }
        if ( preg_match( '/ALTER TABLE ([^ ;]+) ADD COLUMN item_hash/', (string) $query, $m ) ) {
            $key = $this->table_key( $m[1] );
            foreach ( (array) ( $GLOBALS['arm_test_table_columns'][ $key ] ?? null ) as $idx => $name ) {
                if ( 'item_hash' === $name || ( is_array( $name ) && 'item_hash' === ( $name['Field'] ?? null ) ) ) {
                    return 0;
                }
            }
            $GLOBALS['arm_test_table_columns'][ $key ][] = 'item_hash';
            return 1;
        }
        // SRM-1115-003: additive column creation for legacy/partial tables
        // (role_key, item_type, item_key, object_key). Records the column in
        // the modeled column inventory so idempotency and post-state probes
        // observe it.
        if ( preg_match( '/ALTER TABLE ([^ ;]+) ADD COLUMN (\w+)/', (string) $query, $m ) ) {
            $key = $this->table_key( $m[1] );
            if ( isset( $GLOBALS['arm_test_table_columns'][ $key ] ) && is_array( $GLOBALS['arm_test_table_columns'][ $key ] ) ) {
                $known = array();
                foreach ( $GLOBALS['arm_test_table_columns'][ $key ] as $entry ) {
                    $known[] = is_array( $entry ) ? ( $entry['Field'] ?? '' ) : (string) $entry;
                }
                if ( ! in_array( $m[2], $known, true ) ) {
                    $GLOBALS['arm_test_table_columns'][ $key ][] = $m[2];
                }
            }
            return 1;
        }
        // Non-unique blueprint indexes (object_lookup prefix, rolled_back_lookup)
        // are modeled with their real column list and prefix lengths.
        if ( preg_match( '/ALTER TABLE ([^ ;]+) ADD KEY (\w+)\s*\((.+)\)/', (string) $query, $m ) ) {
            $key      = $this->table_key( $m[1] );
            $columns  = array();
            $prefixes = array();
            foreach ( array_map( 'trim', explode( ',', $m[3] ) ) as $part ) {
                if ( preg_match( '/^(\w+)(?:\((\d+)\))?$/', $part, $pm ) ) {
                    $columns[]  = $pm[1];
                    $prefixes[] = isset( $pm[2] ) && '' !== $pm[2] ? (int) $pm[2] : null;
                }
            }
            $GLOBALS['arm_test_indexes'][ $key ][ strtolower( $m[2] ) ] = array(
                'columns'  => $columns,
                'prefixes' => $prefixes,
                'unique'   => false,
            );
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
        $GLOBALS['arm_test_get_results_queries'][] = (string) $query;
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
                ?? \SynergyRoleManager\Core\Database::REQUIRED_COLUMNS[ $key ]
                ?? array() );
            $rows = array();
            foreach ( $cols as $column ) {
                // A plain string models a column whose type is not reported
                // (treated as already correct); an array models the real
                // catalog row, including Type for width-sensitive code.
                $rows[] = is_array( $column ) ? $column : array( 'Field' => $column );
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
            foreach ( (array) ( $GLOBALS['arm_test_indexes'][ $key ] ?? array() ) as $name => $meta ) {
                // A structured entry models a REAL index (one catalog row per
                // indexed column, with its prefix length). A bare `true`
                // models the migration's UNIQUE (item_hash) index.
                if ( is_array( $meta ) && ! empty( $meta['columns'] ) ) {
                    foreach ( (array) $meta['columns'] as $position => $column ) {
                        $rows[] = array(
                            'Key_name'    => $name,
                            'Non_unique'  => empty( $meta['unique'] ) ? 1 : 0,
                            'Column_name' => $column,
                            'Sub_part'    => $meta['prefixes'][ $position ] ?? null,
                        );
                    }
                    continue;
                }
                // Every other index this model records is created as UNIQUE
                // (the migration's only index), so the catalog shape the real
                // server returns is mirrored including Non_unique.
                $rows[] = array( 'Key_name' => $name, 'Non_unique' => 0 );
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
        // Concurrency model for the identity migration (F-02A item 13): the
        // real migration takes a MySQL advisory lock. '1' = acquired, '0' =
        // another session holds it, NULL = unsupported.
        if ( preg_match( '/GET_LOCK\s*\(/i', (string) $query ) ) {
            if ( ! empty( $GLOBALS['arm_test_migration_lock_busy'] ) ) {
                return '0';
            }
            $GLOBALS['arm_test_migration_lock_held'] = true;
            return '1';
        }
        if ( preg_match( '/RELEASE_LOCK\s*\(/i', (string) $query ) ) {
            $GLOBALS['arm_test_migration_lock_held'] = false;
            return '1';
        }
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