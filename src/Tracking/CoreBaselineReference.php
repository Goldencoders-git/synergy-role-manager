<?php
/**
 * LAYER 3 of the Multi-Layer Tracking System: Core Baseline Reference.
 *
 * On first plugin activation, captures a complete snapshot of every
 * registered role and capability. This becomes the ground-truth reference
 * point: anything that appears LATER and was not part of this baseline is,
 * by definition, something added after the fact (by a plugin, theme, or
 * manual action).
 *
 * SEMANTICS (clarified v1.1.6; capture flags corrected in the Phase-1
 * provenance-semantics pass): the baseline is a STATE reference — it
 * records which roles/capabilities existed at capture time. It does NOT
 * establish creation provenance. The row flag is_core now means "verified
 * member of the canonical WordPress-core sets at capture time" (the five
 * default roles and their fixed default capability templates — the only
 * reliable core footprint in the WordPress registry), NOT "present at
 * capture". Present-but-non-canonical items (plugins/themes already active
 * on the site) are still recorded IN FULL as part of the state snapshot,
 * with is_core = 0, so the snapshot itself can no longer manufacture the
 * claim that WordPress core created them.
 *
 * Backward compatibility: rows written by earlier versions (which marked
 * every present item is_core = 1) are intentionally left untouched — no
 * historical rewrite, no migration. Baseline membership alone cannot
 * cause a 'core' classification under either scheme (the Layer-3
 * cross-join requires canonical-set membership), and only canonical
 * members carry is_core = 1 under both schemes, so reconciliation results
 * are unchanged for historical data.
 *
 * Attribution therefore requires evidential
 * support beyond baseline membership (see AttributionResolver::layer3_evidence()),
 * and the manual override panel in this class is where an admin records
 * actually known provenance for items the automatic layers cannot
 * establish.
 *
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
	 * Captures the initial baseline. Called exactly once, from
	 * Activator::activate(), and from maybe_recover_baseline() for the
	 * stale-flag repair below.
	 *
	 *
	/**
	 * DATA-007: the COMPLETE set of baseline rows the current roles/caps
	 * state would produce, without writing anything. Callers use
	 * count( baseline_plan() ) as the expected capture size so a partial
	 * insert set can never be (mistakenly) treated as "the baseline was
	 * captured" — the previous contract return-value contract made
	 * "captured 3 of 10 rows" indistinguishable from success at the
	 * activation call site.
	 *
	 * @return array<int, array{item_type:string, item_key:string, role_key:?string, is_core:int, captured_at:string}>
	 */
	public static function baseline_plan(): array {
		$now     = gmdate( 'Y-m-d H:i:s' );
		$wp_roles = wp_roles();

		$rows = array();

		foreach ( $wp_roles->roles as $role_key => $role_data ) {
			// Record the role itself. is_core = verified canonical WP-core
			// membership (AttributionResolver::is_canonical_core_item()):
			// present-but-non-canonical roles stay in the snapshot with
			// is_core = 0 instead of inheriting a core claim.
			$rows[] = array(
				'item_type'  => 'role',
				'item_key'   => $role_key,
				'role_key'   => null,
				'is_core'    => AttributionResolver::is_canonical_core_item( 'role', $role_key, null ) ? 1 : 0,
				'captured_at'=> $now,
			);

			// Record every capability attached to this role.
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

	/** DATA-007: stable identity of a planned/existing baseline row. */
	private static function plan_identity( array $row ): string {
		return (string) ( $row['item_type'] ?? '' )
			. '|' . (string) ( $row['item_key'] ?? '' )
			. '|' . (string) ( isset( $row['role_key'] ) ? $row['role_key'] : '' );
	}

	/**
	 * DATA-007: true only when EVERY planned identity is present in the
	 * table. Storage-read-side failures count as incomplete (fail closed:
	 * an unreadable baseline is never trusted to be complete).
	 */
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
	 * Captures the initial baseline. Called exactly once, from
	 * Activator::activate(), and from maybe_recover_baseline() for the
	 * stale-flag repair below.
	 *
	 * @return int Number of baseline rows that were written successfully
	 *             (used by callers to judge how much of the plan landed).
	 */
	public static function capture_initial_baseline(): int {
		global $wpdb;

		$table = Database::table( 'core_baseline' );

		$rows = self::baseline_plan();

		// DATA-007 (part 2): re-runs must not duplicate rows. Reads the
		// identities ALREADY present (one bulk read, cold path) and skips
		// them, so a re-attempt after a partial capture completes the
		// missing pieces instead of stacking a mixed state with duplicates.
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
					// AUD-09/F-02A: the canonical identity hash is written with
					// the row; the UNIQUE index on it prevents a re-capture (or a
					// concurrent writer) from ever creating a second row for the
					// same logical identity.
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
	 * One-shot self-heal for the exact live-failure state reported in
	 * v1.1.5: arm_baseline_captured is SET, yet arm_core_baseline is EMPTY.
	 * That state exists on installs activated before the guarded v1.1.3
	 * verification existed (the flag was written without verifying the
	 * schema, the capture silently landed nowhere), and it is permanent:
	 * no activation ever re-captures (the flag blocks it) and schema
	 * recovery repairs tables only, so reconciliation marks EVERY role
	 * 'unknown' with 'low' confidence — which is exactly how the Role
	 * Origins page degraded.
	 *
	 * Strictly conservative repair rules:
	 *  - fires only when the flag already claims capture happened;
	 *  - fires only when the baseline table exists AND is COMPLETELY empty
	 *    (a real, even partial, baseline is never overwritten or extended
	 *    by reconstruction — documented conservatism for partial states);
	 *  - fires only when roles are actually registered (a genuinely
	 *    role-less site stays an honest empty state — nothing is invented);
	 *  - uses the canonical capture service only (same documented
	 *    semantics as first activation, with the corrected is_core
	 *    semantics: verified canonical WP-core membership);
	 *  - the flag is re-verified: it is only refreshed when rowsActually
	 *    landed (count > 0), so the success flag can no longer reflect a
	 *    capture that never wrote anything;
	 *  - it never runs on ordinary page loads: it is invoked from verified
	 *    recovery passes and the explicit admin/manual reconcile action.
	 *
	 * @return bool True when a baseline re-capture was performed (rows
	 *              landed and the flag was refreshed).
	 */
	public static function maybe_recover_baseline(): bool {
		// Without the flag, the canonical first-activation capture path
		// (Activator::activate()) is the owner of baseline capture.
		if ( ! get_option( Activator::BASELINE_CAPTURED_OPTION ) ) {
			return false;
		}

		// Schema repair remains Database's lifecycle job.
		if ( ! Database::table_exists( 'core_baseline' ) ) {
			return false;
		}

		global $wpdb;
		$table = Database::table( 'core_baseline' );

		// Only a COMPLETELY empty baseline qualifies: a partially populated
		// one is preserved untouched (never overwritten, never extended by
		// a bulk capture that could duplicate rows).
		if ( 0 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ) {
			return false;
		}

		$wp_roles = wp_roles();
		if ( 0 === count( (array) $wp_roles->roles ) ) {
			return false; // Genuinely role-less site: honest empty state.
		}

		$captured = self::capture_initial_baseline();

		// DATA-007: verify COMPLETENESS before the flag claims success. The
		// previous "wrote more than 0 rows" check treated a PARTIAL capture
		// (e.g. 9 of 10 inserts landed) as a completed capture — the exact
		// state-below-the-flag lying that DATA-007 targets.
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

	/**
	 * Returns true if the given role key was part of the original baseline.
	 *
	 * AUD-23: RETAINED PUBLIC COMPATIBILITY SURFACE. No internal caller uses
	 * this helper today, but it is part of a public static class that
	 * third-party integrations and the documented extension points can
	 * call, so "no internal consumer" is not evidence that removal is safe.
	 * Its semantics are pinned by BaselineHelperCompatibilityTest; it must
	 * keep answering on `is_core = 1` rows only, and must answer false
	 * (never fatal) when the baseline table is unreadable.
	 */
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

	/**
	 * Returns true if the given (capability, role) pair was part of the
	 * original baseline. role_key may be null to check "any role".
	 *
	 * AUD-23: RETAINED PUBLIC COMPATIBILITY SURFACE — see
	 * is_role_in_baseline() above; the same compatibility and fail-safe
	 * rules apply (pinned by BaselineHelperCompatibilityTest).
	 */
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
	 * Single baseline row with an explicit three-state contract (AUD-16): the
	 * override endpoint must be able to answer 404 for a genuinely missing
	 * row and 503 for unreadable storage, instead of guessing from a boolean.
	 *
	 * @param int $entry_id Baseline row ID.
	 * @return array{status:'found'|'missing'|'error', entry:?array}
	 */
	public static function get_baseline_entry( int $entry_id ): array {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		// The error slot must describe THIS query: clear it first so a stale
		// message from an earlier failing query cannot fake a storage error.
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
	 * Fetches the full baseline table (for the admin override panel UI).
	 *
	 * Storage states are deliberately distinct:
	 *  - non-empty array: data present;
	 *  - empty array ([]): healthy storage, genuinely no rows yet;
	 *  - null: storage UNAVAILABLE (table missing or the query failed).
	 *    Callers (REST layer) turn null into a diagnosable error instead of
	 *    a misleading empty "success".
	 *
	 * @return array|null
	 */
	public static function get_all_baseline_entries(): ?array {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		// Missing table is a diagnosable failure, not an empty result set.
		if ( ! Database::table_exists( 'core_baseline' ) ) {
			return null;
		}

		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY item_type, item_key ASC", ARRAY_A );

		// get_results() only returns null on query failure (an empty set is
		// an empty array), so failures surface instead of becoming [] .
		if ( ! is_array( $rows ) ) {
			return null;
		}

		// Phase 2.1: wpdb/mysqli returns EVERY column as a PHP string ("0"/"1"),
		// and those strings go verbatim into wp_json_encode() — where the JSON
		// string "0" is TRUTHY in JavaScript. That is exactly how every
		// baseline row displayed "Manually corrected" and every is_core chip
		// read "Yes" (and how the override dialog pre-checked "Mark as core").
		// This endpoint is the ONLY production caller of this reader, and it
		// is a read-only presentation contract — so the numeric identity
		// columns are normalized to real JSON numbers here, once, at the
		// single source of truth. NULL stays NULL; all other columns are
		// passed through verbatim with their established meanings untouched.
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

			// WP-6H (legacy Core display): expose the TRUSTED canonical
			// classification next to the stored snapshot flag so the UI can
			// label pre-v1.1.6 rows (which carry is_core = 1 for every
			// registered item) as "legacy flag" instead of presenting the
			// polluted flag as current truth. Read-only derivation: the
			// stored is_core value is never rewritten here, the canonical
			// gate stays the arbiter for display, and a stale baseline flag
			// still cannot create a source_type = core attribution (that is
			// controlled by layer3_evidence() alone).
			$rows[ $i ]['canonical_is_core'] = AttributionResolver::is_canonical_core_item(
				(string) ( $row['item_type'] ?? '' ),
				(string) ( $row['item_key'] ?? '' ),
				isset( $row['role_key'] ) && '' !== $row['role_key'] ? (string) $row['role_key'] : null
			) ? 1 : 0;
		}

		return $rows;
	}

	/**
	 * PERFORMANCE: bulk lookup map for reconciliation. Returns a set of
	 * "item_type|item_key|role_key" keys for every CORE entry, plus
	 * "capability|cap_key|*" style per-role keys, replacing one COUNT query
	 * per item with a single full-table read.
	 *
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
	 * Manually overrides a baseline entry's classification. This is how an
	 * admin corrects entries that were wrongly captured as "core" because
	 * another plugin/theme was already active during initial activation.
	 *
	 * @param int    $entry_id        Row ID in arm_core_baseline.
	 * @param bool   $is_core         New is_core value the admin is asserting.
	 * @param string $overridden_source Free-text label, e.g. "plugin:woocommerce".
	 * @param int    $user_id         Admin user performing the override.
	 */
	public static function override_entry( int $entry_id, bool $is_core, string $overridden_source, int $user_id ): bool {
		global $wpdb;
		$table = Database::table( 'core_baseline' );

		// Fetch the row first so we know which item_type/item_key/role_key
		// this baseline entry corresponds to - needed to directly force the
		// matching source_attribution row to reflect this override.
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
			// Force the resolver to immediately reflect this override on the
			// matching source_attribution row (reconcile_all() alone is not
			// enough here, since it only fills in MISSING attribution rows -
			// this item very likely already has one that needs overwriting).
			// DATA-006: the projection result is honored — an override that
			// landed in the baseline but NOT in the attribution table is a
			// HALF-applied override. Returning false makes the REST layer
			// report failure; the retry is idempotent (same values, and the
			// attribution force re-attempts).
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
	 * Allows an admin to add a brand-new baseline entry manually (for cases
	 * where something needs to be explicitly marked core/non-core but
	 * wasn't captured automatically, e.g. a role added via wp-cli before
	 * this plugin existed on the site).
	 *
	 * AF-01 workflow completion: after a SUCCESSFUL insert this runs one
	 * reconciliation pass (idempotent, cold-path guarded inside the
	 * resolver) so the recorded assertion is immediately reflected for
	 * every currently-registered item — classified honestly from the same
	 * canonical evidence as every other row, never from the label alone.
	 * Items that are NOT currently registered receive no attribution row
	 * (nothing is invented for them). On an insert FAILURE the method
	 * returns 0 so callers report an actual error instead of a fictitious
	 * success (previous behavior always returned the possibly-stale
	 * insert_id, so a failed insert was indistinguishable from success).
	 *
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
				// AUD-09/F-02A: canonical identity hash, enforced UNIQUE.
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

		// Reflect the recorded assertion immediately (see docblock): the
		// classification itself stays strictly evidence-driven.
		AttributionResolver::reconcile_all();

		return (int) $wpdb->insert_id;
	}
}
