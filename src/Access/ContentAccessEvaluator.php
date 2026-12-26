<?php
/**
 * Shared content-access evaluator (v1.1.6).
 *
 * ONE decision function for every consumer: front-end enforcement, REST
 * enforcement, the Media Library filter, the Access Inspector and the
 * Permission Simulator. There is no second rule format and no second
 * evaluator: this class reads the same `arm_rules` rows the capability
 * RuleEngine reads, and returns a decision plus its source.
 *
 * RULE SHAPE (unchanged storage, extended meaning)
 * ------------------------------------------------
 *   target_type : capability | post_type | post | taxonomy | media
 *   target_value: the post-type slug, post ID, taxonomy (or taxonomy:term_id),
 *                 or '' (all media)
 *   rule_action : allow | deny | redirect | message
 *   action_config (JSON): { redirect_url, message }
 *   conditions  : list of conditions, match_logic AND/OR between them
 *
 * DECISION SEMANTICS (priority order, deterministic)
 * --------------------------------------------------
 *  1. Rules are evaluated in `priority ASC, id ASC` order.
 *  2. A rule that does not apply to the request (different target) is
 *     skipped without effect.
 *  3. The FIRST rule whose conditions MATCH decides:
 *       deny / redirect / message -> restrict
 *       allow                     -> permit (and stop)
 *  4. An ALLOW rule whose conditions do NOT match restricts (narrowing),
 *     exactly like the capability RuleEngine's allow rules.
 *  5. Conditions that cannot be evaluated from the given context
 *     (anonymous user with a user-meta condition, missing object, ...)
 *     make the rule inconclusive: it decides nothing and evaluation
 *     continues with the next rule.
 *  6. If no rule decides, the result is "no rule applies". WordPress'
 *     own behavior is then unchanged: this engine never denies by default.
 *
 * @package SynergyRoleManager\Access
 */

namespace SynergyRoleManager\Access;

use SynergyRoleManager\Core\IpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ContentAccessEvaluator {

	/** Actions the rule model accepts. */
	const ACTIONS = array( 'allow', 'deny', 'redirect', 'message' );

	/** Actions that withhold the content. */
	const RESTRICTING_ACTIONS = array( 'deny', 'redirect', 'message' );

	/** Target types the rule model accepts. */
	const TARGET_TYPES = array( 'capability', 'post_type', 'post', 'taxonomy', 'media' );

	/** Condition types that depend on the live request. */
	const RUNTIME_CONDITIONS = array( 'time', 'ip' );

	/** Decision verdicts. */
	const ALLOW    = 'allow';
	const RESTRICT = 'restrict';
	const NONE     = 'none';

	/**
	 * Whether a target type addresses content (not a capability).
	 *
	 * @param string $type Target type.
	 * @return bool
	 */
	public static function is_content_target( string $type ): bool {
		return in_array( $type, array( 'post_type', 'post', 'taxonomy', 'media' ), true );
	}

	/**
	 * Whether an action withholds content.
	 *
	 * @param string $action Rule action.
	 * @return bool
	 */
	public static function restricts( string $action ): bool {
		return in_array( $action, self::RESTRICTING_ACTIONS, true );
	}

	/**
	 * Does a rule's target describe this request?
	 *
	 * @param array $rule   Rule row (target_type/target_value).
	 * @param array $target Request target (see below).
	 * @return bool
	 *
	 * $target keys: kind, post_id, post_type, post_status, post_author,
	 *               terms (list of array{taxonomy:string,term_id:int}).
	 */
	public static function target_matches( array $rule, array $target ): bool {
		$type  = (string) ( $rule['target_type'] ?? 'capability' );
		$value = trim( (string) ( $rule['target_value'] ?? '' ) );

		$post_type = (string) ( $target['post_type'] ?? '' );
		$post_id   = (int) ( $target['post_id'] ?? 0 );
		$post_types = self::target_post_types( $target );

		switch ( $type ) {
			case 'post_type':
				return '' !== $value && in_array( $value, $post_types, true );

			case 'post':
				return ctype_digit( $value ) && (int) $value > 0 && (int) $value === $post_id;

			case 'media':
				if ( ! in_array( 'attachment', $post_types, true ) ) {
					return false;
				}
				// Empty value: every attachment. Numeric value: that one item.
				return '' === $value ? true : ( ctype_digit( $value ) && (int) $value === $post_id );

			case 'taxonomy':
				return self::taxonomy_target_matches( $value, $target );

			case 'capability':
			default:
				return false;
		}
	}

	/**
	 * Every post type described by a target. Archive/search/feed targets can
	 * cover several post types at once (for example a taxonomy attached to
	 * both posts and pages); a singular target has exactly one.
	 *
	 * @param array $target Target.
	 * @return array<int,string>
	 */
	private static function target_post_types( array $target ): array {
		$types = array();

		if ( isset( $target['post_types'] ) && is_array( $target['post_types'] ) ) {
			$types = array_map( 'strval', $target['post_types'] );
		}
		$post_type = (string) ( $target['post_type'] ?? '' );
		if ( '' !== $post_type ) {
			$types[] = $post_type;
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * Taxonomy target: "category" or "category:12".
	 *
	 * @param string $value  Target value.
	 * @param array  $target Request target.
	 * @return bool
	 */
	private static function taxonomy_target_matches( string $value, array $target ): bool {
		if ( '' === $value ) {
			return false;
		}

		$taxonomy = $value;
		$term_id  = 0;

		if ( false !== strpos( $value, ':' ) ) {
			list( $taxonomy, $term_part ) = explode( ':', $value, 2 );
			$term_id = ctype_digit( (string) $term_part ) ? (int) $term_part : -1;
			if ( -1 === $term_id ) {
				return false; // Malformed term part: never match.
			}
		}

		foreach ( (array) ( $target['terms'] ?? array() ) as $term ) {
			if ( ! is_array( $term ) ) {
				continue;
			}
			if ( (string) ( $term['taxonomy'] ?? '' ) !== $taxonomy ) {
				continue;
			}
			if ( $term_id > 0 && (int) ( $term['term_id'] ?? 0 ) !== $term_id ) {
				continue;
			}
			return true;
		}

		return false;
	}

	/**
	 * Evaluates one rule's conditions.
	 *
	 * @param array $rule    Rule row.
	 * @param array $subject Subject snapshot.
	 * @param array $target  Request target.
	 * @return array{result:string,runtime:array<int,string>,unknown:array<int,string>}
	 *         result: match | no_match | unknown.
	 */
	public static function conditions_result( array $rule, array $subject, array $target ): array {
		$decoded = json_decode( (string) ( $rule['conditions_json'] ?? '' ), true );
		$conditions = is_array( $decoded ) ? $decoded : array();

		if ( array() === $conditions ) {
			// No conditions: the rule applies whenever its target matches.
			return array( 'result' => 'match', 'runtime' => array(), 'unknown' => array() );
		}

		$results = array();
		$runtime = array();
		$unknown = array();

		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) ) {
				$unknown[] = 'malformed';
				$results[] = null;
				continue;
			}

			$type = (string) ( $condition['type'] ?? '' );

			if ( in_array( $type, self::RUNTIME_CONDITIONS, true ) ) {
				$runtime[] = $type;
			}

			$result = self::evaluate_condition( $condition, $subject, $target, $unknown );

			// SRM-1115-005: mirror RuleEngine's IP gate polarity. For
			// restricting actions (deny/redirect/message) the raw mode-aware
			// IP result is inverted so a whitelist-style condition restricts
			// clients OUTSIDE the listed values; allow rules consume the raw
			// result. This keeps both engines in exact parity.
			if ( 'ip' === $type && is_bool( $result )
				&& self::restricts( (string) ( $rule['rule_action'] ?? 'deny' ) ) ) {
				$result = ! $result;
			}

			$results[] = $result;
		}

		$logic = 'OR' === strtoupper( (string) ( $rule['match_logic'] ?? 'AND' ) ) ? 'OR' : 'AND';

		// SRM-1115-004: three-valued logic (true / false / unknown).
		//  - OR:  any TRUE decides match; otherwise any UNKNOWN is unknown.
		//  - AND: any FALSE decides no_match; otherwise any UNKNOWN is unknown.
		if ( 'OR' === $logic ) {
			if ( in_array( true, $results, true ) ) {
				$result = 'match';
			} elseif ( in_array( null, $results, true ) ) {
				$result = 'unknown';
			} else {
				$result = 'no_match';
			}
		} else {
			if ( in_array( false, $results, true ) ) {
				$result = 'no_match';
			} elseif ( in_array( null, $results, true ) ) {
				$result = 'unknown';
			} else {
				$result = 'match';
			}
		}

		return array(
			'result'  => $result,
			'runtime' => array_values( array_unique( $runtime ) ),
			'unknown' => 'unknown' === $result ? array_values( array_unique( $unknown ) ) : array(),
		);
	}

	/**
	 * Dispatches one condition. Returns true/false, or null when the
	 * condition cannot be decided from this context.
	 *
	 * @param array      $condition Condition.
	 * @param array      $subject   Subject.
	 * @param array      $target    Target.
	 * @param array|null $unknown   Collector for undecidable reasons.
	 * @return bool|null
	 */
	private static function evaluate_condition( array $condition, array $subject, array $target, ?array &$unknown ) {
		$type  = (string) ( $condition['type'] ?? '' );
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		switch ( $type ) {
			case 'role':
				$roles = array_map( 'strval', (array) ( $value['roles'] ?? array() ) );
				if ( array() === $roles ) {
					$unknown[] = 'role';
					return null;
				}
				$logic = 'all' === ( $value['match'] ?? 'any' ) ? 'all' : 'any';
				$held  = array_values( array_intersect( $roles, (array) ( $subject['roles'] ?? array() ) ) );
				return 'all' === $logic ? count( $held ) === count( $roles ) : array() !== $held;

			case 'user_identity':
				$ids = array_map( 'intval', (array) ( $value['user_ids'] ?? array() ) );
				if ( array() === $ids ) {
					$unknown[] = 'user_identity';
					return null;
				}
				return in_array( (int) ( $subject['user_id'] ?? 0 ), $ids, true );

			case 'login_state':
				$state = (string) ( $value['state'] ?? '' );
				if ( ! in_array( $state, array( 'authenticated', 'anonymous' ), true ) ) {
					$unknown[] = 'login_state';
					return null;
				}
				$authenticated = ! empty( $subject['authenticated'] );
				return 'authenticated' === $state ? $authenticated : ! $authenticated;

			case 'content_type':
				$types = array_map( 'strval', (array) ( $value['post_types'] ?? array() ) );
				if ( array() === $types ) {
					$unknown[] = 'content_type';
					return null;
				}
				return array() !== array_intersect( $types, self::target_post_types( $target ) );

			case 'content_item':
				$ids = array_map( 'intval', (array) ( $value['post_ids'] ?? array() ) );
				if ( array() === $ids ) {
					$unknown[] = 'content_item';
					return null;
				}
				return in_array( (int) ( $target['post_id'] ?? 0 ), $ids, true );

			case 'taxonomy':
				$taxonomy = trim( (string) ( $value['taxonomy'] ?? '' ) );
				if ( '' === $taxonomy ) {
					$unknown[] = 'taxonomy';
					return null;
				}
				$term_ids = array_map( 'intval', (array) ( $value['term_ids'] ?? array() ) );
				foreach ( (array) ( $target['terms'] ?? array() ) as $term ) {
					if ( ! is_array( $term ) || (string) ( $term['taxonomy'] ?? '' ) !== $taxonomy ) {
						continue;
					}
					if ( array() === $term_ids || in_array( (int) ( $term['term_id'] ?? 0 ), $term_ids, true ) ) {
						return true;
					}
				}
				return false;

			case 'time':
				return self::evaluate_time( $value );

			case 'ip':
				return self::evaluate_ip( $value );

			case 'ownership':
				$object_id = (int) ( $target['post_id'] ?? 0 );
				if ( $object_id <= 0 || ! isset( $target['post_author'] ) ) {
					$unknown[] = 'ownership';
					return null;
				}
				return (int) $target['post_author'] === (int) ( $subject['user_id'] ?? 0 );

			case 'user_meta':
				$user_id = (int) ( $subject['user_id'] ?? 0 );
				if ( $user_id <= 0 || empty( $subject['authenticated'] ) ) {
					$unknown[] = 'user_meta';
					return null;
				}
				return self::evaluate_user_meta( $value, $user_id );

			default:
				$unknown[] = 'unknown_condition';
				return null;
		}
	}

	/**
	 * Time-of-day / weekday condition. Same semantics as the capability
	 * RuleEngine (a one-sided range is invalid and never matches).
	 *
	 * @param array $value Condition value.
	 * @return bool
	 */
	private static function evaluate_time( array $value ): bool {
		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$now      = new \DateTime( 'now', $timezone );
		$dow      = (int) $now->format( 'w' );

		if ( ! empty( $value['days'] ) ) {
			if ( ! is_array( $value['days'] ) ) {
				return false;
			}
			$days = array_map( 'intval', $value['days'] );
			foreach ( $days as $day ) {
				if ( $day < 0 || $day > 6 ) {
					return false;
				}
			}
			if ( ! in_array( $dow, $days, true ) ) {
				return false;
			}
		}

		$start = (string) ( $value['start_time'] ?? '' );
		$end   = (string) ( $value['end_time'] ?? '' );

		if ( '' === $start && '' === $end ) {
			return ! empty( $value['days'] );
		}

		if ( '' === $start || '' === $end ) {
			return false;
		}

		$pattern = '/^([01]\d|2[0-3]):[0-5]\d$/';
		if ( ! preg_match( $pattern, $start ) || ! preg_match( $pattern, $end ) ) {
			return false;
		}

		$current = (int) $now->format( 'H' ) * 60 + (int) $now->format( 'i' );
		$from    = (int) substr( $start, 0, 2 ) * 60 + (int) substr( $start, 3, 2 );
		$to      = (int) substr( $end, 0, 2 ) * 60 + (int) substr( $end, 3, 2 );

		if ( $from <= $to ) {
			return $current >= $from && $current <= $to;
		}

		return $current >= $from || $current <= $to;
	}

	/**
	 * IP condition. Mode-aware, same contract as the capability engine.
	 *
	 * @param array $value Condition value.
	 * @return bool
	 */
	private static function evaluate_ip( array $value ): bool {
		$mode = (string) ( $value['mode'] ?? 'whitelist' );
		$list = $value['ips'] ?? array();

		if ( ! in_array( $mode, array( 'whitelist', 'blacklist' ), true ) || ! is_array( $list ) ) {
			return false;
		}

		$ip = IpHelper::get_client_ip();
		if ( '' === $ip ) {
			return 'blacklist' === $mode;
		}

		$found = false;
		foreach ( $list as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}
			if ( IpHelper::ip_matches( $ip, trim( $entry ) ) ) {
				$found = true;
				break;
			}
		}

		return 'whitelist' === $mode ? $found : ! $found;
	}

	/**
	 * User-meta condition. An absent key is not an empty value (DATA-012).
	 *
	 * @param array $value   Condition value.
	 * @param int   $user_id User ID.
	 * @return bool
	 */
	private static function evaluate_user_meta( array $value, int $user_id ): bool {
		$key      = (string) ( $value['meta_key'] ?? '' );
		$operator = (string) ( $value['operator'] ?? 'equals' );
		$expected = (string) ( $value['meta_value'] ?? '' );

		if ( '' === $key || ! in_array( $operator, array( 'equals', 'not_equals', 'contains' ), true ) ) {
			return false;
		}

		if ( function_exists( 'metadata_exists' ) && ! metadata_exists( $user_id, 'user', $key ) ) {
			return 'not_equals' === $operator;
		}

		$actual = (string) get_user_meta( $user_id, $key, true );

		if ( 'equals' === $operator ) {
			return $actual === $expected;
		}
		if ( 'not_equals' === $operator ) {
			return $actual !== $expected;
		}
		return false !== strpos( $actual, $expected );
	}

	/**
	 * Decides access for one subject/target pair.
	 *
	 * @param array $rules   Rule rows, already ordered by priority ASC, id ASC.
	 * @param array $subject Subject snapshot.
	 * @param array $target  Request target.
	 * @return array{decision:string,action:string,rule:?array,reason:string,considered:int,runtime_conditions:array<int,string>,unknown:array<int,string>}
	 */
	public static function decide( array $rules, array $subject, array $target ): array {
		$considered = 0;

		// SRM-1115-008: parity with ContentAccessService - administrators are
		// exempt from content rules. The inspector and simulator call this
		// evaluator directly, so the exemption must live here as well.
		if ( self::subject_is_exempt( $subject ) ) {
			return array(
				'decision'           => self::NONE,
				'action'             => '',
				'rule'               => null,
				'reason'             => 'administrator_exempt',
				'considered'         => 0,
				'runtime_conditions' => array(),
				'unknown'            => array(),
			);
		}

		// SRM-1115-004: an inconclusive rule decides NOTHING and evaluation
		// continues with later rules (as documented). Remember the first
		// inconclusive rule so a request where no rule decides still reports
		// why, while a later definitive rule (deny/allow) takes effect.
		$inconclusive        = null;
		$inconclusive_runtime = array();
		$inconclusive_unknown = array();

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			if ( isset( $rule['is_active'] ) && '0' === (string) $rule['is_active'] ) {
				continue;
			}

			$type = (string) ( $rule['target_type'] ?? 'capability' );
			if ( ! self::is_content_target( $type ) ) {
				continue;
			}

			if ( ! self::target_matches( $rule, $target ) ) {
				continue;
			}

			// Optional role scope: a rule for "editor" must not apply to
			// every user that happens to see the same content.
			$role_scope = (string) ( $rule['role_key'] ?? '' );
			if ( '' !== $role_scope && ! in_array( $role_scope, (array) ( $subject['roles'] ?? array() ), true ) ) {
				continue;
			}

			++$considered;

			$action  = (string) ( $rule['rule_action'] ?? 'deny' );
			$checked = self::conditions_result( $rule, $subject, $target );

			if ( 'unknown' === $checked['result'] ) {
				if ( null === $inconclusive ) {
					$inconclusive = array(
						'action' => $action,
						'rule'   => $rule,
					);
				}
				$inconclusive_runtime = array_values(
					array_unique( array_merge( $inconclusive_runtime, (array) $checked['runtime'] ) )
				);
				$inconclusive_unknown = array_values(
					array_unique( array_merge( $inconclusive_unknown, (array) $checked['unknown'] ) )
				);
				continue;
			}

			$matched = 'match' === $checked['result'];

			if ( $matched && self::restricts( $action ) ) {
				return array(
					'decision'           => self::RESTRICT,
					'action'             => $action,
					'rule'               => $rule,
					'reason'             => 'rule_matched',
					'considered'         => $considered,
					'runtime_conditions' => $checked['runtime'],
					'unknown'            => array(),
				);
			}

			if ( $matched && 'allow' === $action ) {
				return array(
					'decision'           => self::ALLOW,
					'action'             => 'allow',
					'rule'               => $rule,
					'reason'             => 'allow_matched',
					'considered'         => $considered,
					'runtime_conditions' => $checked['runtime'],
					'unknown'            => array(),
				);
			}

			if ( ! $matched && 'allow' === $action ) {
				// Narrowing: an allow rule that does not match withholds.
				return array(
					'decision'           => self::RESTRICT,
					'action'             => 'deny',
					'rule'               => $rule,
					'reason'             => 'allow_not_matched',
					'considered'         => $considered,
					'runtime_conditions' => $checked['runtime'],
					'unknown'            => array(),
				);
			}
		}

		if ( null !== $inconclusive ) {
			return array(
				'decision'           => self::NONE,
				'action'             => $inconclusive['action'],
				'rule'               => $inconclusive['rule'],
				'reason'             => 'inconclusive',
				'considered'         => $considered,
				'runtime_conditions' => $inconclusive_runtime,
				'unknown'            => $inconclusive_unknown,
			);
		}

		return array(
			'decision'           => self::NONE,
			'action'             => '',
			'rule'               => null,
			'reason'             => array() === $rules ? 'no_rules' : 'no_rule_matched',
			'considered'         => $considered,
			'runtime_conditions' => array(),
			'unknown'            => array(),
		);
	}

	/**
	 * Whether a subject is exempt from every content rule (administrator or
	 * manage_options holder), matching ContentAccessService.
	 *
	 * @param array $subject Subject snapshot.
	 * @return bool
	 */
	private static function subject_is_exempt( array $subject ): bool {
		$roles = array_map( 'strval', (array) ( $subject['roles'] ?? array() ) );
		if ( in_array( 'administrator', $roles, true ) ) {
			return true;
		}
		return in_array( 'manage_options', (array) ( $subject['capabilities'] ?? array() ), true );
	}

	/**
	 * Orders rules deterministically (priority ASC, id ASC). Mirrors the
	 * RuleEngine's ordering so both engines agree on precedence.
	 *
	 * @param array $rules Rules.
	 * @return array
	 */
	public static function sort_rules( array $rules ): array {
		usort(
			$rules,
			static function ( $a, $b ) {
				$pa = (int) ( $a['priority'] ?? 10 );
				$pb = (int) ( $b['priority'] ?? 10 );
				if ( $pa !== $pb ) {
					return $pa <=> $pb;
				}
				return (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 );
			}
		);
		return array_values( $rules );
	}
}
