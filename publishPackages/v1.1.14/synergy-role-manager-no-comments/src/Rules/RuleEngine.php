<?php
/**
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
 */
	private static $rules_load_failed = false;

	public static function init(): void {

		if ( defined( 'ARM_DISABLE_RULES' ) && ARM_DISABLE_RULES ) {
			return;
		}

		// (priority 10) so $caps already contains the resolved PRIMITIVE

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

		if ( array( 'do_not_allow' ) === $caps ) {
			return $caps;
		}

		$rules = self::get_rules_for( $cap, $caps );

		if ( empty( $rules ) ) {
			return $caps;
		}

		foreach ( $rules as $rule ) {

			if ( ! self::is_rule_active( $rule ) ) {
				continue;
			}

			if ( ! empty( $rule['role_key'] ) && ! self::user_has_role( $user_id, $rule['role_key'] ) ) {
				continue;
			}

			$matched = self::evaluate_rule( $rule, $user_id, $args );

			if ( 'deny' === $rule['rule_action'] && $matched ) {
				return array( 'do_not_allow' );
			}

			if ( 'allow' === $rule['rule_action'] && ! $matched ) {
				return array( 'do_not_allow' );
			}
		}

		return $caps;
	}

	private static function user_has_role( int $user_id, string $role_key ): bool {
		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return false;
		}

		return in_array( $role_key, (array) $user->roles, true );
	}

	private static function evaluate_rule( array $rule, int $user_id, array $args ): bool {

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

			if ( self::is_ip_gate_condition( $condition ) && 'deny' === $rule['rule_action'] ) {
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

		return ! in_array( false, $results, true );
	}

	private static function is_rule_active( array $rule ): bool {
		if ( empty( $rule['is_active'] ) ) {
			return false;
		}
		return '0' !== (string) $rule['is_active'];
	}

	private static function is_ip_gate_condition( array $condition ): bool {
		$type = is_array( $condition ) ? ( $condition['type'] ?? '' ) : '';
		return 'ip' === $type;
	}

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
				return false;
		}
	}

	private static function evaluate_time_condition( array $condition ): bool {
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		$timezone   = wp_timezone();
		$now        = new \DateTime( 'now', $timezone );
		$current_dow = (int) $now->format( 'w' );

		if ( ! empty( $value['days'] ) ) {
			if ( ! is_array( $value['days'] ) ) {
				return false;
			}
			$days = array_map( 'intval', $value['days'] );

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

			return false;
		}

		if ( $has_start && $has_end ) {
			if ( ! self::is_hhmm( (string) $value['start_time'] ) || ! self::is_hhmm( (string) $value['end_time'] ) ) {
				return false;
			}

			$current_minutes = ( (int) $now->format( 'H' ) ) * 60 + (int) $now->format( 'i' );

			$start_parts = array_map( 'intval', explode( ':', (string) $value['start_time'] ) );
			$end_parts   = array_map( 'intval', explode( ':', (string) $value['end_time'] ) );

			$start_minutes = ( $start_parts[0] ?? 0 ) * 60 + ( $start_parts[1] ?? 0 );
			$end_minutes   = ( $end_parts[0] ?? 0 ) * 60 + ( $end_parts[1] ?? 0 );

			if ( $start_minutes <= $end_minutes ) {
				return $current_minutes >= $start_minutes && $current_minutes <= $end_minutes;
			}

			return $current_minutes >= $start_minutes || $current_minutes <= $end_minutes;
		}

		return ! empty( $value['days'] );
	}

	private static function evaluate_ip_condition( array $condition ): bool {
		$value      = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();
		$mode       = $value['mode'] ?? 'whitelist';
		$ip_list    = $value['ips'] ?? array();
		$current_ip = IpHelper::get_client_ip();

		if ( ! is_array( $ip_list ) ) {
			return false;
		}

		if ( ! in_array( $mode, array( 'whitelist', 'blacklist' ), true ) ) {
			return false;
		}

		if ( '' === $current_ip ) {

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

	private static function evaluate_ownership_condition( array $condition, int $user_id, array $args ): bool {
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		$object_type = $value['object_type'] ?? 'post';
		if ( 'post' !== $object_type ) {
			return false;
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

	private static function evaluate_user_meta_condition( array $condition, int $user_id ): bool {
		$value = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();

		$meta_key = $value['meta_key'] ?? '';
		$operator = $value['operator'] ?? 'equals';
		$expected = $value['meta_value'] ?? '';

		if ( ! is_string( $meta_key ) || '' === $meta_key ) {
			return false;
		}

		if ( ! in_array( $operator, array( 'equals', 'not_equals', 'contains' ), true ) ) {
			return false;
		}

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

	private static function is_hhmm( string $value ): bool {
		return (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value );
	}

	private static function get_rules_for( string $cap, array $mapped_caps ): array {
		if ( null === self::$rules_cache ) {
			self::load_all_active_rules();
		}

		$relevant = array();

		foreach ( self::$rules_cache[ $cap ] ?? array() as $rule ) {
			$relevant[ $rule['id'] ] = $rule;
		}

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

		// `(array) $rows` cast conflated the two and let a storage failure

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

	public static function invalidate_rules_cache(): void {
		self::$rules_cache       = null;
		self::$rules_load_failed = false;
	}
}
