<?php
/**
 * Rule Builder (v1 - simple conditions) execution engine.
 *
 * Each rule targets a capability (optionally scoped to a specific role),
 * defines a list of simple conditions (time / ip / ownership / user_meta),
 * a match_logic of AND or OR between them, and an action: 'deny' (block
 * the capability if conditions match) or 'allow' (grant only if conditions
 * match - used for narrowing).
 *
 * CAPABILITY RESOLUTION (WordPress semantics):
 * WordPress evaluates meta capabilities (e.g. `edit_post` with an object
 * ID) through map_meta_cap(), which translates them into PRIMITIVE
 * capabilities (e.g. `edit_posts`, `edit_others_posts`, `edit_published_posts`).
 * Because `current_user_can('edit_post', $id)` NEVER checks the literal
 * string 'edit_post' against a role's capability list, a rule keyed only on
 * the meta capability name would never fire for the real authorization
 * decision. This engine therefore:
 *
 *   1. Runs late on the `map_meta_cap` filter (AFTER core's mapper has
 *      produced the primitive capability list).
 *   2. Matches rules against the REQUESTED capability AND every primitive
 *      capability core derived from it (and the literal requested cap when
 *      it is itself primitive - core includes it in $caps in that case).
 *
 * Deny/allow evaluation happens on the final primitive set, which is the
 * set WordPress will actually grant against - so a rule on `edit_posts`
 * correctly affects `current_user_can('edit_post', $post_id)`.
 *
 * v1 deliberately keeps conditions flat (no nested groups) - a visual,
 * nested rule builder is planned for a future version.
 *
 * @package SynergyRoleManager\Rules
 */

namespace SynergyRoleManager\Rules;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\IpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RuleEngine {

	/**
	 * @var array|null Cached active rules for the current request.
	 */
	private static $rules_cache = null;

	/**
	 * @var bool Whether the most recent load attempt hit a storage failure
	 * (wpdb returned null instead of a row array). Request-scoped; see
	 * load_all_active_rules() for the failure policy. Reset together with
	 * the cache so the next attempt reads fresh data.
	 */
	private static $rules_load_failed = false;

	public static function init(): void {
		// EMERGENCY RECOVERY KILL-SWITCH: define ARM_DISABLE_RULES as true in
		// wp-config.php to bypass ALL conditional rules without deactivating
		// the plugin or touching the database. The intended recovery path if
		// a dangerous rule ever locks an administrator out (the repository
		// also prevents such rules from being created in the first place).
		if ( defined( 'ARM_DISABLE_RULES' ) && ARM_DISABLE_RULES ) {
			return;
		}

		// Priority 99: run AFTER WordPress core's default map_meta_cap()
		// (priority 10) so $caps already contains the resolved PRIMITIVE
		// capabilities. Our deny/allow decision then applies to the exact
		// primitive set WordPress will grant against.
		add_filter( 'map_meta_cap', array( __CLASS__, 'filter_map_meta_cap' ), 99, 4 );
	}

	/**
	 * @param string[] $caps    Required primitive capabilities (output of core's mapper).
	 * @param string   $cap     The meta/primitive capability being checked.
	 * @param int      $user_id
	 * @param array    $args    Additional context args (e.g. object ID for post ownership).
	 * @return string[]
	 */
	public static function filter_map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		// Never interfere with super-admin / multisite do_not_allow propagation.
		if ( array( 'do_not_allow' ) === $caps ) {
			return $caps;
		}

		// SRM-1115-008: administrators are exempt from capability rules. An
		// unscoped deny/allow rule on a common capability (edit_posts,
		// publish_posts, ...) must never lock an administrator out; role
		// scopes that name administrator are rejected at validation time.
		if ( self::is_administrator( $user_id ) ) {
			return $caps;
		}

		$rules = self::get_rules_for( $cap, $caps );

		if ( empty( $rules ) ) {
			return $caps;
		}

		foreach ( $rules as $rule ) {
			// INACTIVE RULES ARE SKIPPED, NOT EVALUATED. evaluate_rule()
			// returns false for an inactive rule (its own fail-safe guard),
			// and false is the MATCHING result for an 'allow' rule - so
			// evaluating an inactive allow rule here inverted its meaning and
			// withheld the capability (do_not_allow) instead of leaving it
			// untouched. An inactive rule must have no effect at all,
			// whichever action it declares.
			if ( ! self::is_rule_active( $rule ) ) {
				continue;
			}

			// If the rule is scoped to a specific role, skip it entirely for
			// users who don't actually have that role - otherwise a rule
			// meant only for "editor" would incorrectly apply to every user
			// who happens to share the same capability (e.g. administrator).
			if ( ! empty( $rule['role_key'] ) && ! self::user_has_role( $user_id, $rule['role_key'] ) ) {
				continue;
			}

			$matched = self::evaluate_rule( $rule, $user_id, $args );

			// v1.1.6: redirect and message are RESTRICTING actions too. A
			// capability rule with either action withholds the capability
			// exactly like deny; the redirect/message itself is rendered by
			// ContentAccessService for content rules.
			if ( in_array( (string) $rule['rule_action'], array( 'deny', 'redirect', 'message' ), true ) && $matched ) {
				return array( 'do_not_allow' );
			}

			if ( 'allow' === $rule['rule_action'] && ! $matched ) {
				return array( 'do_not_allow' );
			}
		}

		return $caps;
	}

	/**
	 * Whether the user is an administrator (role or multisite super admin).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function is_administrator( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		if ( in_array( 'administrator', (array) ( $user->roles ?? array() ), true ) ) {
			return true;
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$super_admins = function_exists( 'get_super_admins' ) ? get_super_admins() : array();
			return is_array( $super_admins )
				&& in_array( (string) ( $user->user_login ?? '' ), $super_admins, true );
		}

		// Single-site super admins are users holding delete_users. Inspect
		// the resolved capability map directly: is_super_admin() calls
		// WP_User::has_cap(), which calls map_meta_cap(), which re-enters
		// filter_map_meta_cap() and recurses until the stack overflows
		// (e.g. during wp-login.php authentication).
		return isset( $user->allcaps )
			&& is_array( $user->allcaps )
			&& ! empty( $user->allcaps['delete_users'] );
	}

	/**
	 * Checks whether the given user currently has the specified role.
	 */
	private static function user_has_role( int $user_id, string $role_key ): bool {
		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return false;
		}

		return in_array( $role_key, (array) $user->roles, true );
	}

	/**
	 * Evaluates all conditions of a rule against the current context using
	 * the rule's match_logic (AND/OR).
	 *
	 * FAIL-SAFE: malformed/unreadable conditions evaluate to FALSE (never
	 * match), so corrupt data can only ever make rules NOT apply, never
	 * accidentally authorize.
	 */
	private static function evaluate_rule( array $rule, int $user_id, array $args ): bool {
		// FAIL-SAFE: an inactive rule must never match, even if evaluate_rule
		// is reached through reflection or a cache seeded outside the normal
		// load path (which filters on is_active = 1).
		if ( ! self::is_rule_active( $rule ) ) {
			return false;
		}

		$conditions = json_decode( (string) ( $rule['conditions_json'] ?? '' ), true );

		if ( empty( $conditions ) || ! is_array( $conditions ) ) {
			return false;
		}

		$results = array();
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				$results[] = false;
				continue;
			}
			$match = self::evaluate_condition( $condition, $user_id, $args );

			// IP GATE SEMANTICS (deny rules only): an 'ip' condition on a
			// DENY rule models "which clients this rule REPLIES to" (matching
			// the UI: "Only allow these IPs" / "Block these IPs"), so the
			// evaluate_ip_condition() result is inverted: clients OUTSIDE the
			// whitelist make the deny rule match (blocking them), clients
			// inside skip it entirely; a blacklist deny blocks listed IPs.
			// ALLOW rules must NOT invert: evaluate_ip_condition() already
			// returns mode-aware polarity (whitelist => in-list, blacklist
			// => not-in-list), so an allow rule "only allows" the IPs the
			// condition describes, matching the condition result directly.
			// Inverting there produced F-1: listed clients were denied and
			// unlisted clients were granted.
			if ( self::is_ip_gate_condition( $condition ) && in_array( (string) $rule['rule_action'], array( 'deny', 'redirect', 'message' ), true ) ) {
				$match = ! $match;
			}

			$results[] = $match;
		}

		if ( empty( $results ) ) {
			return false;
		}

		if ( 'OR' === $rule['match_logic'] ) {
			return in_array( true, $results, true );
		}

		// Default AND.
		return ! in_array( false, $results, true );
	}

	/**
	 * Whether a rule row is active. Database values arrive as 1/"1"/0/"0"
	 * (and booleans through the REST layer) - normalize explicitly, never
	 * with truthiness, so a stored string "0" is inactive.
	 */
	private static function is_rule_active( array $rule ): bool {
		if ( empty( $rule['is_active'] ) ) {
			return false;
		}
		return '0' !== (string) $rule['is_active'];
	}

	/**
	 * An IP condition on a DENY rule participates as an access gate rather
	 * than a plain boolean: whether the rule should deny the request depends
	 * on the client IP being IN the ip list (whitelist) rather than outside
	 * it. ALLOW rules consume the raw, already mode-aware condition result.
	 */
	private static function is_ip_gate_condition( array $condition ): bool {
		$type = is_array( $condition ) ? ( $condition['type'] ?? '' ) : '';
		return 'ip' === $type;
	}

	/**
	 * Dispatches a single condition to its type-specific evaluator.
	 *
	 * Condition shape: { type: 'time'|'ip'|'ownership'|'user_meta', operator: string, value: mixed, meta_key?: string }
	 */
	private static function evaluate_condition( array $condition, int $user_id, array $args ): bool {
		$type = $condition['type'] ?? '';

		switch ( $type ) {
			case 'time':
				return self::evaluate_time_condition( $condition );

			case 'ip':
				return self::evaluate_ip_condition( $condition );

			case 'ownership':
				return self::evaluate_ownership_condition( $condition, $user_id, $args );

			case 'user_meta':
				return self::evaluate_user_meta_condition( $condition, $user_id );

			default:
				return false; // Unknown condition type: fail safe (never match).
		}
	}

	/**
	 * Time-based condition: checks if the current server time falls within
	 * (or outside) a given time-of-day range and/or set of allowed weekdays.
	 *
	 * value: { start_time: 'HH:MM', end_time: 'HH:MM', days: [0-6,...] (0=Sunday) }
	 *
	 * One-sided ranges (only start OR only end set) are INVALID per the
	 * validation contract and evaluate to false here - deterministically,
	 * never accidentally authorizing.
	 */
	private static function evaluate_time_condition( array $condition ): bool {
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		$timezone   = wp_timezone();
		$now        = new \DateTime( 'now', $timezone );
		$current_dow = (int) $now->format( 'w' );

		if ( ! empty( $value['days'] ) ) {
			if ( ! is_array( $value['days'] ) ) {
				return false; // Malformed days: fail safe.
			}
			$days = array_map( 'intval', $value['days'] );
			// Validate range 0 (Sunday) .. 6 (Saturday).
			foreach ( $days as $d ) {
				if ( $d < 0 || $d > 6 ) {
					return false;
				}
			}
			if ( ! in_array( $current_dow, $days, true ) ) {
				return false;
			}
		}

		$has_start = ! empty( $value['start_time'] );
		$has_end   = ! empty( $value['end_time'] );

		if ( $has_start !== $has_end ) {
			// One-sided range is incomplete/invalid: fail safe.
			return false;
		}

		if ( $has_start && $has_end ) {
			if ( ! self::is_hhmm( (string) $value['start_time'] ) || ! self::is_hhmm( (string) $value['end_time'] ) ) {
				return false; // Malformed time values: fail safe.
			}

			$current_minutes = ( (int) $now->format( 'H' ) ) * 60 + (int) $now->format( 'i' );

			$start_parts = array_map( 'intval', explode( ':', (string) $value['start_time'] ) );
			$end_parts   = array_map( 'intval', explode( ':', (string) $value['end_time'] ) );

			$start_minutes = ( $start_parts[0] ?? 0 ) * 60 + ( $start_parts[1] ?? 0 );
			$end_minutes   = ( $end_parts[0] ?? 0 ) * 60 + ( $end_parts[1] ?? 0 );

			if ( $start_minutes <= $end_minutes ) {
				return $current_minutes >= $start_minutes && $current_minutes <= $end_minutes;
			}

			// Range wraps past midnight (e.g. 22:00 -> 06:00).
			return $current_minutes >= $start_minutes || $current_minutes <= $end_minutes;
		}

		// Days-only condition (no time range): reaching this point means the
		// weekday filter above already matched - a non-matching weekday
		// returns false there - so "today is one of the selected weekdays"
		// is a match AND must evaluate to true. Returning false here made
		// every weekdays-only condition silently inert: a valid, storable
		// condition (RuleRepository accepts it; the UI can create it) never
		// fired for deny rules and always withheld the capability for allow
		// rules, even on the selected days.
		// A condition with NEITHER days NOR a time range is empty/invalid and
		// must fail safe (it is also rejected at validation time).
		return ! empty( $value['days'] );
	}

	/**
	 * IP-based condition: checks the current request IP against a list of
	 * allowed/blocked IPs or CIDR ranges.
	 *
	 * value: { mode: 'whitelist'|'blacklist', ips: ['1.2.3.4', '10.0.0.0/8', ...] }
	 */
	private static function evaluate_ip_condition( array $condition ): bool {
		$value      = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();
		$mode       = $value['mode'] ?? 'whitelist';
		$ip_list    = $value['ips'] ?? array();
		$current_ip = IpHelper::get_client_ip();

		if ( ! is_array( $ip_list ) ) {
			return false; // Malformed list: fail safe.
		}

		if ( ! in_array( $mode, array( 'whitelist', 'blacklist' ), true ) ) {
			return false; // Invalid mode: fail safe.
		}

		if ( '' === $current_ip ) {
			// Cannot determine client IP: whitelist fails closed, blacklist passes.
			return 'blacklist' === $mode;
		}

		$matches_any = false;
		foreach ( $ip_list as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}
			if ( IpHelper::ip_matches( $current_ip, trim( $entry ) ) ) {
				$matches_any = true;
				break;
			}
		}

		return 'whitelist' === $mode ? $matches_any : ! $matches_any;
	}

	/**
	 * Ownership condition: checks whether the user is the author/owner of
	 * the object being acted upon (relies on $args[0] containing the
	 * relevant post/object ID, as WordPress core passes it for meta caps
	 * like edit_post, delete_post, etc.)
	 *
	 * value: { object_type: 'post' } (post is the only supported type in v1)
	 */
	private static function evaluate_ownership_condition( array $condition, int $user_id, array $args ): bool {
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		$object_type = $value['object_type'] ?? 'post';
		if ( 'post' !== $object_type ) {
			return false; // Unsupported object type: fail safe.
		}

		if ( empty( $args[0] ) ) {
			return false;
		}

		$object_id = (int) $args[0];
		$post      = get_post( $object_id );

		if ( ! $post ) {
			return false;
		}

		return (int) $post->post_author === $user_id;
	}

	/**
	 * User meta condition: checks a usermeta key/value against an operator.
	 *
	 * value: { meta_key: 'department', operator: 'equals'|'not_equals'|'contains', meta_value: 'sales' }
	 */
	private static function evaluate_user_meta_condition( array $condition, int $user_id ): bool {
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		$meta_key = $value['meta_key'] ?? '';
		$operator = $value['operator'] ?? 'equals';
		$expected = $value['meta_value'] ?? '';

		if ( ! is_string( $meta_key ) || '' === $meta_key ) {
			return false; // Missing meta key: fail safe.
		}

		if ( ! in_array( $operator, array( 'equals', 'not_equals', 'contains' ), true ) ) {
			return false; // Invalid operator: fail safe.
		}

		// DATA-012: an ABSENT meta key is not the same as a stored empty
		// value. get_user_meta() returns '' for both, which made rules like
		// "contains ''" match every user who simply never set the key, and
		// let equals/contains comparisons leak as true for unrelated absent
		// data. When the key does not exist for this user, the condition
		// cannot be verified against any value: equals/contains are false
		// (there is no value to match), while not_equals is true in the
		// strict logical sense (nothing present, so it cannot equal the
		// forbidden expected value). A deliberately stored EMPTY string
		// keeps the original comparison behavior.
		if ( ! metadata_exists( $user_id, 'user', $meta_key ) ) {
			return 'not_equals' === $operator;
		}

		$actual = get_user_meta( $user_id, $meta_key, true );

		switch ( $operator ) {
			case 'equals':
				return (string) $actual === (string) $expected;
			case 'not_equals':
				return (string) $actual !== (string) $expected;
			case 'contains':
				return false !== strpos( (string) $actual, (string) $expected );
		}

		return false;
	}

	/**
	 * Strict HH:MM (24h) validation used by the time condition.
	 */
	private static function is_hhmm( string $value ): bool {
		return (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value );
	}

	/**
	 * Loads & caches all active rules once per request, then selects the
	 * rules relevant to this capability check.
	 *
	 * A rule is relevant when its capability_key equals the REQUESTED
	 * capability (meta or primitive) OR any primitive capability core
	 * mapped it to. This is what makes a rule on `edit_posts` fire for
	 * `current_user_can('edit_post', $id)`: core's mapper emits edit_posts
	 * (et al.) in $caps, and we match rules against both the requested cap
	 * and that resolved primitive set.
	 */
	private static function get_rules_for( string $cap, array $mapped_caps ): array {
		if ( null === self::$rules_cache ) {
			self::load_all_active_rules();
		}

		$relevant = array();

		// Rules keyed directly on the requested capability (primitive checks
		// like current_user_can('edit_posts') land here).
		foreach ( self::$rules_cache[ $cap ] ?? array() as $rule ) {
			$relevant[ $rule['id'] ] = $rule;
		}

		// Rules keyed on any primitive capability the requested (meta)
		// capability mapped to. This is the path that makes primitive-cap
		// rules actually govern meta-cap checks such as edit_post.
		foreach ( $mapped_caps as $mapped_cap ) {
			if ( ! is_string( $mapped_cap ) || '' === $mapped_cap || 'do_not_allow' === $mapped_cap ) {
				continue;
			}
			foreach ( self::$rules_cache[ $mapped_cap ] ?? array() as $rule ) {
				$relevant[ $rule['id'] ] = $rule;
			}
		}

		if ( empty( $relevant ) ) {
			return array();
		}

		// Rules were loaded in priority order; keep that order.
		$ordered = array();
		foreach ( self::$rules_cache as $rules ) {
			foreach ( $rules as $rule ) {
				if ( isset( $relevant[ $rule['id'] ] ) ) {
					$ordered[] = $rule;
				}
			}
		}

		return $ordered;
	}

	private static function load_all_active_rules(): void {
		global $wpdb;
		$table = Database::table( 'rules' );

		$rows = $wpdb->get_results(
			"SELECT * FROM {$table} WHERE is_active = 1 ORDER BY priority ASC, id ASC",
			ARRAY_A
		);

		// DATA-001: a wpdb READ FAILURE comes back as `null`; a successful
		// query with zero rows comes back as `array()`. The previous
		// `(array) $rows` cast conflated the two and let a storage failure
		// silently disable every restriction for the rest of the request.
		//
		// Failure policy (explicit, documented, never silent):
		//   1. The failure is surfaced through the PHP error log, in the
		//      same channel and format as RuleRepository::get_all(). Exactly
		//      one record per failed load: the empty cache below means later
		//      capability checks in this request do not re-query (and cannot
		//      flood the log), until invalidate_rules_cache() resets it.
		//   2. This request evaluates with an empty rule set. That is
		//      deliberately NOT a blanket do_not_allow: per the engine's
		//      contract, rules can only ever RESTRICT (the filter never
		//      grants anything), and denying every capability on a transient
		//      storage hiccup would lock every user - including
		//      administrators - out of the entire site, a worse and
		//      self-inflicted failure mode. The availability-first direction
		//      matches the file's existing fail-safe decisions (e.g.
		//      unknown-IP handling) and the ARM_DISABLE_RULES recovery
		//      kill-switch philosophy: operators keep access, and the error
		//      log records the degraded state loudly for investigation.
		//   3. The failure flag keeps the degraded state explicit; it is
		//      reset by invalidate_rules_cache(), so the next load attempt
		//      (after a rule mutation, or in a later request) reads fresh
		//      data as soon as the storage recovers.
		if ( null === $rows ) {
			self::$rules_load_failed = true;
			self::$rules_cache       = array();
			error_log(
				sprintf(
					'[synergy-role-manager] RuleEngine::load_all_active_rules(): rules storage read failed (table %s, last_error: %s) - rule enforcement is degraded for this request: restrictive rules could not be read, so they are NOT applied.',
					$table,
					(string) ( $wpdb->last_error ?? '' )
				)
			);
			return;
		}

		self::$rules_load_failed = false;
		self::$rules_cache = array();

		foreach ( $rows as $row ) {
			$cap_key = $row['capability_key'];
			if ( ! $cap_key ) {
				continue;
			}
			self::$rules_cache[ $cap_key ][] = $row;
		}
	}

	/**
	 * Invalidates the per-request rules cache. Called whenever a rule is
	 * created/updated/deleted so the very next capability check in the same
	 * request sees fresh data. (Cross-request staleness is impossible: the
	 * cache lives only for the lifetime of the PHP request.)
	 */
	public static function invalidate_rules_cache(): void {
		self::$rules_cache       = null;
		self::$rules_load_failed = false;
	}
}
