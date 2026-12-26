<?php
/**
 * Combines the three tracking layers into one final "source attribution"
 * answer per role/capability, persisted in arm_source_attribution.
 *
 * Resolution priority (highest confidence first):
 *   1. Manual override (admin explicitly set this)            -> confidence: high
 *   2. Layer 2 - Backtrace hint (we saw the exact calling file)-> confidence: high
 *   3. Layer 1 - Snapshot diff (we saw it appear after a       -> confidence: medium
 *      specific plugin's activation)
 *   4. Layer 3 - Canonical WordPress-core evidence CROSS-JOINED with the      -> confidence: medium
 *      baseline (v1.1.6: a role/capability is classified core ONLY when it
 *      is in the canonical WP-core set AND it was present at baseline
 *      capture; baseline membership alone records STATE that existed at
 *      capture time, never WHO created the item — a third-party role in
 *      the baseline stays honestly unknown)
 *   5. None of the above matched -> source_type 'unknown', confidence: low
 *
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
		// Periodically (daily) reconcile the full attribution table, in case
		// caps were modified by direct DB writes that bypassed our hooks.
		// WP-2 (P3.1-03): the callback goes through the guarded scheduled
		// wrapper — this hook also runs on the same cron request as
		// Cleanup::run(), so an exception here would abort the whole daily
		// request; synchronous callers keep calling reconcile_all() directly.
		add_action( 'arm_daily_cleanup', array( __CLASS__, 'reconcile_all_scheduled' ) );
	}

	/**
	 * Cron-boundary wrapper for the daily reconciliation (WP-2/P3.1-03).
	 *
	 * Containment only: a thrown exception is logged without pretending the
	 * run succeeded, and the failure is retried by the NEXT daily event
	 * naturally (no invented retry machinery). Deliberately NOT used as a
	 * library-level catch-all — synchronous callers (activation, REST
	 * runs, self-heals) must see real failures propagate.
	 *
	 * @return void
	 */
	public static function reconcile_all_scheduled(): void {
		// LICENSE GATE: scheduled attribution maintenance is a
		// License-Protected Feature. Denying the run is enforcement; it never
		// deletes, rewrites or re-seeds existing attribution rows.
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			return;
		}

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
	 * Called by SnapshotManager after a plugin activation diff is computed.
	 * Marks every added role/cap as attributed to that plugin (Layer 1 signal).
	 *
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

	/**
	 * Called by BacktraceTracker immediately after capturing a mutation.
	 * This is higher-confidence than the snapshot diff because we observed
	 * the exact call site, so it overrides a previous Layer 1 guess.
	 */
	public static function apply_backtrace_hint( string $action_type, ?string $role_key, ?string $capability_key, string $caller_plugin ): void {
		if ( in_array( $action_type, array( 'add_role' ), true ) && $role_key ) {
			self::upsert_attribution( 'role', $role_key, null, $caller_plugin, 'high', 'layer2_backtrace' );
		}

		if ( in_array( $action_type, array( 'add_cap' ), true ) && $capability_key && $role_key ) {
			self::upsert_attribution( 'capability', $capability_key, $role_key, $caller_plugin, 'high', 'layer2_backtrace' );
		}

		// remove_role / remove_cap: we don't reassign attribution since the
		// item no longer exists; the backtrace_log row still records who removed it.
	}

	/**
	 * WP-6E (H3): records ARM's OWN role creation as layer-2 provenance.
	 *
	 * BacktraceTracker deliberately skips this plugin's own mutations
	 * (its caller-resolution ignores files inside this plugin's own
	 * directory — the AF-02/AF-12 gate), so without an explicit write at
	 * the creation site an ARM-created role has NO attribution row at all
	 * until the next reconciliation fills it with the honest but
	 * indefinite unknown/low shape, and the Role Origins page reads
	 * "Unknown" for a role ARM itself created.
	 *
	 * We ARE the observed exact call site here, so the row uses the same
	 * layer-2 semantics as BacktraceTracker's own hints (confidence high,
	 * resolved_by_layer layer2_backtrace) with ARM's own recognized plugin
	 * label from the established label grammar. upsert_attribution()
	 * beneath respects manual admin decisions and confidence ranking, so
	 * a pre-existing override on the identity is never clobbered.
	 *
	 * Best-effort by design: a failed write is logged loudly downstream
	 * (insert_attribution_row's fail-loud fallback) and the NEXT
	 * reconciliation fills the missing row honestly as unknown/low. Role
	 * creation success must never hinge on this display-only dataset.
	 *
	 * @return void
	 */
	public static function record_arm_created_role( string $role_key ): void {
		$source = 'plugin:synergy-role-manager';

		if ( ! self::is_recognized_source_label( $source ) ) {
			// Unreachable while the label grammar accepts plugin:slug slugs;
			// kept as AF-02 defense in depth for any future grammar change.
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
	 * Forcibly sets (insert or overwrite) the source_attribution row for a
	 * single item, marking it as manually overridden. Used when an admin
	 * corrects a Layer 3 baseline classification via the override panel -
	 * unlike upsert_attribution(), this ALWAYS wins regardless of existing
	 * confidence level, since it represents an explicit human decision.
	 *
	 * AF-02: 'manual_override' + 'high' is reserved for RECOGNIZED source
	 * provenance (see is_recognized_source_label()). An unrecognized label
	 * is refused (returns false, nothing written) instead of being stored
	 * as an 'unknown' + 'high' row — that corruption pattern is exactly
	 * what made the operator's single bad row permanent. REST callers
	 * validate earlier, so this is defense in depth for any future caller
	 * that forgets to.
	 *
	 * @return bool True when the row was written; false when the label was
	 *              rejected (no write performed, nothing else modified).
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
			// DATA-006: the update result is checked. false = genuine write
			// failure (0 affected rows is an idempotent no-op: the override
			// values — including the timestamp to the second — were already
			// identical, so the requested end state provably holds). A
			// failed write returns false; callers must not report success.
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

			// v1.1.4: uniqueness is enforced on the computed item hash; the
			// full values above remain the authoritative content.
			$row_data['item_hash'] = Database::item_hash( $item_type, $item_key, $role_key );
				// wpdb consumes format lists POSITIONALLY (wpdb::process_field_formats
				// does array_shift on the format array), so this list must stay 1:1
				// with the $row_data key order above: source_type, source_name,
				// confidence, resolved_by_layer, is_manually_overridden (%d),
				// last_resolved_at, item_type, item_key, role_key, item_hash. An
				// earlier short list formatted item_key with %d — a real engine
				// would have stored the integer cast of the item key.
				self::insert_attribution_row(
					$item_type,
					$item_key,
					$role_key,
					$row_data,
					array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
				);

			// DATA-006: insert_attribution_row() has no return contract (its
			// internal self-heal rewrites, or fails hard and logs). What the
			// caller needs is the ACTUAL outcome: re-read the full identity
			// — the same lookup used at the top of this method — and only
			// claim success when the row provably exists now.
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

	/**
	 * Inserts or updates a source_attribution row, respecting manual overrides
	 * (never silently clobbered) and confidence ranking (higher confidence
	 * sources win over lower confidence ones for the same item).
	 */
	private static function upsert_attribution( string $item_type, string $item_key, ?string $role_key, string $source, string $confidence, string $layer ): bool {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		$existing = self::get_attribution_row( $item_type, $item_key, $role_key );

		// Null-coalesce: minimal/legacy rows may lack the flag column value
		// (the safe interpretation is "not a manual override").
		if ( $existing && (int) ( $existing['is_manually_overridden'] ?? 0 ) === 1 ) {
			return true; // never overwrite a manual admin decision automatically.
		}

		if ( $existing ) {
			$confidence_rank = array( 'low' => 1, 'medium' => 2, 'high' => 3 );
			$existing_rank   = $confidence_rank[ $existing['confidence'] ] ?? 0;
			$new_rank        = $confidence_rank[ $confidence ] ?? 0;

			if ( $new_rank < $existing_rank ) {
				return true; // don't downgrade an existing higher-confidence attribution.
			}

			// SRM-1115-020: a failed attribution UPDATE is surfaced instead
			// of being silently discarded.
			$updated = $wpdb->update(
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

			if ( false === $updated ) {
				error_log(
					sprintf(
						'[synergy-role-manager] source_attribution: UPDATE failed for item_type=%s item_key=%s role_key=%s (row id=%d, wpdb: %s); the new attribution was NOT persisted.',
						$item_type,
						$item_key,
						var_export( $role_key, true ),
						(int) $existing['id'],
						isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? (string) $wpdb->last_error : '(no wpdb error string)'
					)
				);
				return false;
			}

			return true;
		} else {
			// wpdb consumes format lists POSITIONALLY; keyed order matches the
			// row below 1:1 (role_key null is written as SQL NULL by wpdb core,
			// bypassing the format for that column).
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
			return true;
		}
	}

	/**
	 * Final INSERT into arm_source_attribution with a collision-safe,
	 * fail-loud fallback (v1.1.4 review hardening). The engine's
	 * UNIQUE (item_hash) index — or a transient database failure — can reject
	 * the write; a rejected attribution must never silently disappear and
	 * must never inherit another item's row. On failure the row is located
	 * by FULL stored values (never by hash, so a hash collision cannot
	 * attach to the wrong identity), its stale/empty hash is self-healed in
	 * place, and if no matching row exists the rejection is reported to the
	 * PHP error log with the exact identity.
	 *
	 * @param string              $item_type Item type ('role'|'capability').
	 * @param string              $item_key  Role/capability key.
	 * @param string|null         $role_key  Role anchor; null for role rows.
	 * @param array<string,mixed> $row_data  Column => value payload (positional
	 *                                        wpdb format list maps 1:1 to it).
	 * @param array<string>       $format    wpdb format list, same length and
	 *                                        order as $row_data.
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

		// The write was rejected. Distinguish the ONLY case that is a
		// legitimate duplicate (F-02A items 9-12):
		//
		//  1. the driver reported a duplicate-key violation (1062),
		//  2. and a row with the SAME three identity fields already exists.
		//
		// Then the request is idempotent: the existing record is the answer
		// and it is returned UNCHANGED — no insert, no update, no hash
		// rewrite, no "self-heal". A hash that maps to a DIFFERENT identity
		// is an integrity error, and any other database failure is reported
		// as a storage failure; neither may be presented as successful
		// duplicate handling.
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

		// Re-read and verify the three identity fields (F-02A item 10).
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

		// Duplicate key without a matching identity: the UNIQUE payload maps
		// to a different logical identity. That is an integrity error, never
		// a success (F-02A item 11).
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
	 * Whether a wpdb error string reports a duplicate-key violation.
	 *
	 * WordPress exposes no errno, so the driver text is matched explicitly
	 * (MySQL: "Duplicate entry ... for key", SQLSTATE 23000 / errno 1062).
	 * Anything else is a storage failure, not a duplicate (F-02A item 12).
	 *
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
	 * Tolerant server-side FULL-identity lookup used only in the rejected-
	 * insert fallback: two-branch with role_key IS NULL (the engine cannot
	 * use = NULL against column NULLs), matching the resolver's identity
	 * verification exactly — case-, quote-, and hash-agnostic.
	 *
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
	 * AF-02 label policy (single server-side source of truth):
	 *  - bare literals: 'core', 'manual', 'mu-plugin';
	 *  - 'plugin:<slug>', 'theme:<slug>', 'mu-plugin:<slug>' where the slug
	 *    matches [A-Za-z0-9_.\-]{1,100} (WordPress role/cap-style charset;
	 *    the slug is stored VERBATIM — no case or character rewriting);
	 *  - 'manual:<note>' where the note is any non-empty descriptive text
	 *    (max 200 chars for the whole label) — an admin's own annotation.
	 * Anything else is NOT recognized provenance and must never be stored
	 * as high-confidence evidence: the REST layer rejects it with HTTP 400
	 * and force_override_attribution() defensively refuses it. Genuinely
	 * unknown provenance is expressed as an honest 'unknown' + 'low'
	 * reconciliation row — never as a manual 'unknown' + 'high' row.
	 *
	 * Historical rows written before this policy (including the corrupted
	 * 'unknown' + 'high' pattern) are preserved as-is per the no-historical-
	 * rewrite rule; they remain manual overrides and are never "repaired" in
	 * place.
	 *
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

	/**
	 * Single-row lookup by FULL item identity. v1.1.4: the row is located via
	 * the compact assigned hash (the only equality-reliable index on storages
	 * with a 1000-byte composite-key ceiling) and then verified against the
	 * FULL item_type/item_key/role_key values, so a hash collision (however
	 * astronomically unlikely) can never cause one item to inherit another
	 * item's attribution.
	 */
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

		// Collision-safe full-value verification: hash hit + different full
		// identity means a REAL hash collision — do NOT treat it as this item.
		$same_identity = $row['item_type'] === $item_type
			&& $row['item_key'] === $item_key
			&& ( $row['role_key'] ?? null ) === $role_key;

		return $same_identity ? $row : null;
	}

	/**
	 * Self-heal for installs activated before attribution seeding existed on
	 * activation: manual testing showed the Role Origins page stayed empty
	 * on such installs because nothing populated arm_source_attribution
	 * until the daily cron or a manual reconcile ran. If the resolved table
	 * is still empty but roles ARE registered, run one reconciliation pass
	 * now and report whether we did. Idempotent: rows are filled from the
	 * Layer 3 baseline or marked 'unknown' — attribution is never invented,
	 * and the genuinely-empty-site case stays an honest empty state.
	 *
	 * @return bool True when a reconciliation pass was executed.
	 */
	public static function maybe_populate_empty_table(): bool {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		// Schema recovery is Database's lifecycle job, not this self-heal:
		// when the table is missing there is nothing to populate (and probing
		// it would throw a MySQL error), so report "nothing done".
		if ( ! Database::table_exists( 'source_attribution' ) ) {
			return false;
		}

		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( 0 !== $count ) {
			return false;
		}

		$wp_roles = wp_roles();
		if ( 0 === count( (array) $wp_roles->roles ) ) {
			return false; // Nothing registered to attribute: empty state is correct.
		}

		self::reconcile_all();
		return true;
	}

	/**
	 * WP-6E (H5): ADDITIVE-ONLY coverage fill for the Role Origins read.
	 *
	 * The established population triggers (activation, upgrade, the daily
	 * cron, the manual rebuild endpoint, and the completely-empty-table
	 * self-heal above) all share one blind spot: an identity registered
	 * AFTER the last pass — a role created moments ago, a plugin activated
	 * without touching this plugin — has no attribution row, and the
	 * Origins page silently renders its list without it, looking for all
	 * the world like the role vanished from WordPress.
	 *
	 * This pass repairs exactly and only that: identities that currently
	 * exist in WordPress but have no row yet. It is deliberately
	 * narrower than reconcile_all():
	 *
	 *   - EXISTING ROWS ARE NEVER TOUCHED — not re-classified, not
	 *     corrected, not even rewritten with equal values. That makes the
	 *     pass safe to run from a GET endpoint: manual overrides and
	 *     Layer-1/2 evidence survive bit-for-bit by construction.
	 *   - NOTHING IS DELETED — the stale-identity removal pass stays the
	 *     scheduled/manual reconciliation's lifecycle job, never a side
	 *     effect of a read.
	 *   - EVIDENCE IS NEVER MANUFACTURED — missing identities get the same
	 *     layer3_evidence() cross-join verdict as reconciliation
	 *     (canonical-set x baseline presence), i.e. 'core'/'medium' or the
	 *     honest 'unknown'/'low'; never a guess, never ARM's own label
	 *     (ARM-created roles get their origin from record_arm_created_role
	 *     at the creation site instead).
	 *   - IDEMPOTENT — a completed pass writes nothing on the next read;
	 *     only NEW identities ever produce writes.
	 *
	 * @return int Number of identity rows this pass wrote or attempted
	 *               (0 = coverage already complete). A logged write
	 *               failure STILL counts here: the caller uses the value
	 *               only to decide whether one re-read is worthwhile, and
	 *               the next read retries the missing rows naturally.
	 */
	public static function ensure_coverage(): int {
		global $wpdb;

		// Never write into storage that does not (yet) exist: schema creation
		// and repair are Database's lifecycle job (same guard as reconcile_all).
		if ( array() !== Database::missing_tables( array( 'source_attribution', 'core_baseline' ) ) ) {
			return 0;
		}

		$table = Database::table( 'source_attribution' );

		// One bulk read of the currently-rowed identities (same map shape
		// as reconcile_all). The rows themselves are READ-ONLY for this pass.
		$existing_map = array();
		foreach ( (array) $wpdb->get_results( "SELECT item_type, item_key, role_key FROM {$table}", ARRAY_A ) as $row ) {
			$existing_map[ $row['item_type'] . '|' . $row['item_key'] . '|' . ( $row['role_key'] ?? '' ) ] = true;
		}

		// Layer-3 evidence state (single full-table read, same as reconcile_all).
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
				// Mark even when the insert was rejected (fail-loud upstream):
				// one attempt per identity per pass, the next read retries.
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

	/**
	 * Full reconciliation pass: for every role/cap currently in the system,
	 * if it has no attribution row yet, fall back to the Layer 3 baseline
	 * check (core vs unknown). Run daily and also on-demand from the REST
	 * "rebuild attribution" endpoint.
	 */
	public static function reconcile_all(): void {
		global $wpdb;
		$wp_roles = wp_roles();

		// Never write into storage that does not (yet) exist: schema creation
		// and repair are Database's lifecycle job (ensure_schema/recovery),
		// and inserts against missing tables would only fail silently below.
		// audit_log (Phase 3) is part of the contract: a lifecycle disposal
		// that cannot be recorded as history is not performed (fail safe).
		if ( array() !== Database::missing_tables( array( 'source_attribution', 'core_baseline', 'audit_log' ) ) ) {
			return;
		}

		// PERFORMANCE: bulk-load the whole attribution table ONCE (in-memory
		// map keyed exactly like get_attribution_row's lookup) instead of
		// issuing 2 queries per role/capability (N+1 pattern). On a site with
		// 8 roles x 40 caps that turns ~700 queries into 1.
		//
		// v1.1.6 provenance fix: map values carry re-classification
		// eligibility per row. ONLY rows whose entire evidence is the Layer-3
		// pass (resolved_by_layer 'layer3_baseline', no manual override) are
		// re-evaluated; every other row's values are read-only here.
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

		// Layer-3 evidence state. The baseline records WHAT EXISTED at
		// capture time — it does NOT establish who created an item.
		$baseline_map = CoreBaselineReference::get_baseline_map();

		// Phase 3 lifecycle: identities still present in WordPress after
		// this pass; anything in $existing_map outside this set is a stale
		// current-state record the removal pass below disposes of.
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

		// ===== Phase 3 lifecycle: current-state dispositions =================
		// A row whose stored identity no longer exists in WordPress is a
		// stale CURRENT-STATE record: reconcile removes it from the registry
		// after preserving its full prior state as a lifecycle audit event
		// (the only change type WordPress mutation hooks can never record —
		// the item and its hooks are gone). Deactivation is NOT removal: a
		// deactivated source's role/capability stays in wp_roles(), so it
		// stays in the inventory with its origin evidence untouched. The
		// pass is idempotent: only true transitions produce events, and a
		// failed delete leaves the row in place (error logged) so the next
		// run retries it.
		foreach ( $existing_map as $identity => $meta ) {
			if ( isset( $current_identities[ $identity ] ) ) {
				continue;
			}

			$id = (int) $meta['id'];
			if ( $id <= 0 ) {
				continue; // Cannot prove which row this is; never guess.
			}

			// Fetch the FULL stored state first: the audit record is the
			// historical evidence this disposal must not lose.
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

			// Phase 3.2 (P3.1-01): the disposal event is persisted BEFORE the
			// current-state row is deleted. The previous delete-then-log
			// order lost the historical evidence whenever the audit insert
			// failed after a successful delete — the item was gone with no
			// record of what evidence used to exist about it. Ordering this
			// way, the attribution row can never outlive an UNRECORDED
			// disposal: if the audit table refuses the event, the row is
			// preserved for the next run along with a diagnostic.
			//
			// Phase 3.4 (P3.3-01): the idempotency identity is scoped to the
			// STORED ROW INSTANCE — the row's CURRENT database id (fetched
			// above), never a value reconstructed after deletion. Retrying
			// the SAME failing row re-processes id N and matches its
			// already-persisted event (no duplicate); a re-created item is a
			// fresh row with a NEW id and records its own removal event
			// again, so every disappearance cycle keeps its own history.
			// object_key carries the FULL identity (not a bare item key) so
			// identical capability keys on different roles stay
			// distinguishable in the audit log itself.
			//
			// Collision note: tracked ARM identifiers must match
			// RuleRepository::IDENTIFIER_PATTERN (no "|"), so "|row<digits>"
			// can never be a suffix of any attribution identity built from
			// those values; unrelated to event_exists() exact matching.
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
					// The event was refused (wpdb insert failed — insert_id
					// alone cannot prove persistence). Evidence-first: the
					// last available current-state record is NOT destroyed
					// unrecorded. The row stays and the disposal retries on
					// the next reconcile.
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
				// The event is durably recorded (or already was on a prior
				// attempt); only the current-state copy remains. Error is
				// logged and the row is retried on the next reconcile — with
				// NO duplicate event, because the idempotency lookup above
				// finds the already-persisted one.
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

	/**
	 * Canonical WordPress-core evidence — the ONLY proven source for
	 * classifying a role/capability as created by WordPress core.
	 *
	 * WordPress core creates exactly these five roles (plus the multisite
	 * network role set) and defines a fixed default capability template for
	 * each, on every supported WordPress version. Anything outside the
	 * canonical sets has NO reliable built-in footprint in the WordPress
	 * registry: wp_roles() records the CURRENT state, not the original
	 * creator, and role names are suggestive hints, never proof.
	 *
	 * Template provenance (AF-15, verified against the running WordPress
	 * 7.1.3 core, wp_db_version 61833 — wp-admin/includes/schema.php,
	 * populate_roles_100() … populate_roles_300()): the capability lists
	 * below are the END STATE of WordPress's own role-creation chain. Two
	 * drifts were corrected:
	 *  - 'assign_categories' was listed for editor/author although no
	 *    default role template ever grants it: wp-includes/capabilities.php
	 *    (map_meta_cap, ~751-761) maps assign_categories -> edit_posts
	 *    dynamically, and the populate chain contains no such add_cap call.
	 *  - 'unfiltered_upload' IS granted to administrator by
	 *    populate_roles_230() and was missing from the template.
	 * CanonicalCoreTemplateTest() locks this list to the verified chain so
	 * future template drift fails the suite loudly instead of silently
	 * mis-attributing rows.
	 */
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
	 * Answers whether an item sits inside the canonical WordPress-core sets:
	 * one of the five default roles, or a capability in a canonical role's
	 * fixed default template. Single source of truth for the core side of
	 * the Layer-3 evidence cross-join AND for baseline-capture flags, so
	 * capture and classification can never drift apart again.
	 *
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
	 * Layer-3 classification from CROSS-JOINED evidence:
	 * 1. current state (the registered role/capability exists) — never proof of creator;
	 * 2. baseline presence (the item existed at capture time) — state, not provenance;
	 * 3. the canonical WordPress-core sets — the only reliable core footprint.
	 * A classification of 'core' / 'medium' requires BOTH the canonical set
	 * match AND the relevant baseline presence; anything else remains the
	 * honest 'unknown' / 'low' (documented limitation: for roles that predate
	 * tracking and are outside the canonical sets, the original creator cannot
	 * be recovered from the available stored data — use the manual override
	 * panel to record known provenance).
	 *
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
	 * True when a stored row sits inside the Layer-3 re-classification zone:
	 * its ONLY evidence is the Layer-3 pass (no Layer 1/2 record, no manual
	 * override). Every other row is protected regardless of its values.
	 *
	 * @param array{id:string,layer:string,overridden:bool,source:string,confidence:string} $row
	 * @return bool
	 */
	private static function can_reclassify_layer3_row( array $row ): bool {
		return 'layer3_baseline' === $row['layer'] && ! $row['overridden'];
	}

	/**
	 * Applies the evidence classification to an existing Layer-3 row:
	 *  - equal values: no write (deterministic, idempotent passes);
		 *  - knowledge-free rows ('unknown'): the ordinary, ranking-aware upsert;
	 *  - wrong non-unknown values (the v1.1.5-era unsupported 'core'/
	 *    'medium' claims): an exact correction — permitted only because the
	 *    row is proven to carry no other layer's evidence and no manual
	 *    override, so no historical provenance can be destroyed.
	 *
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
			return; // Manual overrides and Layer 1/2 evidence are permanently protected.
		}
		if ( $existing['source'] === $evidence[0] && $existing['confidence'] === $evidence[1] ) {
			return; // Already correct: idempotent pass, no write churn.
		}

		if ( 'unknown' === $existing['source'] ) {
			self::upsert_attribution( $item_type, $item_key, $role_key, $evidence[0], $evidence[1], 'layer3_baseline' );
			return;
		}

		// Wrong unsupported claim (e.g. 'core' from baseline-only semantics):
		// deterministic correction, preserving the row id and identity.
		global $wpdb;
		$table   = Database::table( 'source_attribution' );
		$updated = $wpdb->update(
			$table,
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

		// SRM-1115-020: report a failed correction; never log that the row
		// was re-classified when the write did not land.
		if ( false === $updated ) {
			error_log(
				sprintf(
					'[synergy-role-manager] Attribution: layer-3 re-classification UPDATE failed for row %s (id=%d, wpdb: %s); the row keeps its previous values.',
					$map_key,
					(int) $existing['id'],
					isset( $wpdb->last_error ) && '' !== $wpdb->last_error ? (string) $wpdb->last_error : '(no wpdb error string)'
				)
			);
			return;
		}

		error_log(
			'[synergy-role-manager] Attribution: layer-3 row ' . $map_key . ' re-classified from '
			. (string) $existing['source'] . '/' . (string) $existing['confidence'] . ' to '
			. $evidence[0] . '/' . $evidence[1] . ' (unsupported layer-3 claim corrected; no other-layer evidence or manual override on this row).'
		);
	}

	/**
	 * Returns the full attribution table joined with display-friendly data,
	 * for the REST API / Permission Matrix UI.
	 *
	 * Storage states are deliberately distinct:
	 *  - non-empty array: data present;
	 *  - empty array ([]): healthy storage, genuinely no rows yet;
	 *  - null: storage UNAVAILABLE (table missing or the query failed) — this
	 *    must never be silently delivered as an empty "success", so callers
	 *    (REST layer) turn it into a diagnosable error.
	 *
	 * @return array|null
	 */
	public static function get_all_attributions(): ?array {
		global $wpdb;
		$table = Database::table( 'source_attribution' );

		// Missing table is a diagnosable failure, not an empty result set.
		if ( ! Database::table_exists( 'source_attribution' ) ) {
			return null;
		}

		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY item_type, item_key ASC", ARRAY_A );

		// get_results() returns null on query failure (only an empty set is
		// an array), so the empty state stays honest and failures surface.
		if ( ! is_array( $rows ) ) {
			return null;
		}

		// WP-6H (manual-only origin display): the serving layer additionally
		// reports WHETHER an origin was explicitly registered by an
		// administrator and, when it was, the exact label they registered.
		// Derived fields are computed read-only from the stored row — they
		// never introduce a second source of truth (the raw columns above
		// remain authoritative) and no write ever happens on this path.
		// UI consumers render the localized "Not registered" label whenever
		// origin_is_manual is 0, so weak, baseline-derived or automatically
		// inferred evidence can never be presented as manually confirmed.
		foreach ( $rows as $i => $row ) {
			$manual = ( 'manual_override' === ( $row['resolved_by_layer'] ?? '' ) )
				|| ( 1 === (int) ( $row['is_manually_overridden'] ?? 0 ) );
			$rows[ $i ]['origin_is_manual']       = $manual ? 1 : 0;
			if ( $manual ) {
				$label = trim( (string) ( $row['source_name'] ?? '' ) );
				if ( '' === $label && 'core' === ( $row['source_type'] ?? '' ) ) {
					// Core provenance asserted with an empty label
					// (override_entry passes the literal 'core' as type
					// and '' as name when the field was left empty).
					$label = 'core';
				}
			} else {
				$label = null;
			}
			$rows[ $i ]['origin_registered_label'] = $label;
		}

		return $rows;
	}

	/**
	 * Invalidates any in-memory caching (placeholder for future object-cache
	 * integration). Called whenever a manual baseline override happens.
	 */
	/**
	 * Invalidates in-memory resolver state and NOTHING ELSE (AUD-13).
	 *
	 * This method used to also call reconcile_all(), so its name promised a
	 * cache operation while it performed a full write pass. Callers that
	 * wanted both (e.g. CoreBaselineReference::add_manual_entry()) then
	 * called reconcile_all() explicitly right after it — running the whole
	 * reconciliation TWICE per write. Reconciliation is now the caller's
	 * explicit decision; this method is idempotent and cheap.
	 */
	public static function invalidate_cache(): void {
		self::$cache_invalidated = true;
	}
}
