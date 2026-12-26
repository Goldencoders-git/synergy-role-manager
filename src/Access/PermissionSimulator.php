<?php
/**
 * Permission Simulator (v1.1.6). READ ONLY.
 *
 * Answers "what happens if I change this?" without changing anything:
 *  - the subject's current roles/capabilities vs. a hypothetical set,
 *  - the current content-access decision vs. the hypothetical one,
 *    including hypothetical rules that are evaluated but never saved.
 *
 * ISOLATION CONTRACT
 * ------------------
 * This class never writes. It performs no wpdb INSERT/UPDATE/DELETE, calls
 * no add_role()/remove_role()/add_cap()/remove_cap(), and never touches a
 * rule row. Hypothetical input exists only in local arrays. The test suite
 * asserts that no write reaches $wpdb.
 *
 * LIMITATIONS (stated in the response, never hidden)
 * --------------------------------------------------
 *  - Only the rules this plugin stores can be evaluated. Restrictions made
 *    by other plugins/themes are not visible and are never claimed either
 *    way.
 *  - Runtime-dependent conditions (time, IP) are evaluated against THIS
 *    request's context and are labelled as such.
 *
 * @package SynergyRoleManager\Access
 */

namespace SynergyRoleManager\Access;

use SynergyRoleManager\Inspector\AccessInspector;
use SynergyRoleManager\Rules\RuleRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PermissionSimulator {

	/** Hypothetical fields the simulator accepts. */
	const HYPOTHETICAL_KEYS = array( 'add_roles', 'remove_roles', 'add_capabilities', 'remove_capabilities', 'rules' );

	/**
	 * Runs one read-only simulation.
	 *
	 * @param array $args subject_type, subject_key, post_id|url, hypothetical.
	 * @return array{success:bool,error?:string,result?:array}
	 */
	public static function simulate( array $args ): array {
		$subject = self::resolve_subject(
			isset( $args['subject_type'] ) ? (string) $args['subject_type'] : '',
			isset( $args['subject_key'] ) ? (string) $args['subject_key'] : ''
		);

		if ( null === $subject ) {
			return array( 'success' => false, 'error' => 'invalid_subject' );
		}

		$target = self::resolve_target( $args );
		if ( null === $target ) {
			return array( 'success' => false, 'error' => 'invalid_target' );
		}

		$hypothetical_input = self::normalize_hypothetical( $args['hypothetical'] ?? array() );

		$current_subject      = $subject;
		$hypothetical_subject = self::apply_hypothetical_subject( $subject, $hypothetical_input );

		$stored_rules = ContentAccessEvaluator::sort_rules(
			array_values( array_filter( RuleRepository::get_all(), 'is_array' ) )
		);

		// The CURRENT decision sees only stored rules. Hypothetical rules
		// exist for the hypothetical evaluation alone - never for both, or a
		// simulation would compare a change with itself.
		$hypothetical_rules = ContentAccessEvaluator::sort_rules(
			array_merge( $stored_rules, $hypothetical_input['rules'] )
		);

		$current      = ContentAccessEvaluator::decide( $stored_rules, $current_subject, $target );
		$hypothetical = ContentAccessEvaluator::decide( $hypothetical_rules, $hypothetical_subject, $target );

		$current_summary      = self::summarize( $current, $current_subject, $target );
		$hypothetical_summary = self::summarize( $hypothetical, $hypothetical_subject, $target );

		$differences = self::differences( $current_summary, $hypothetical_summary, $current_subject, $hypothetical_subject );

		return array(
			'success' => true,
			'result'  => array(
				'read_only'    => true,
				'subject'      => array(
					'type'                => $subject['type'],
					'key'                 => $subject['key'],
					'label'               => $subject['label'],
					'roles'               => $current_subject['roles'],
					'capabilities'        => $current_subject['capabilities'],
					'hypothetical_roles'  => $hypothetical_subject['roles'],
					'hypothetical_capabilities' => $hypothetical_subject['capabilities'],
				),
				'target'       => $target,
				'current'      => $current_summary,
				'hypothetical' => $hypothetical_summary,
				'differences'  => $differences,
				'changed'      => array() !== $differences,
				'input'        => array(
					'add_roles'            => $hypothetical_input['add_roles'],
					'remove_roles'         => $hypothetical_input['remove_roles'],
					'add_capabilities'     => $hypothetical_input['add_capabilities'],
					'remove_capabilities'  => $hypothetical_input['remove_capabilities'],
					'hypothetical_rules'   => count( $hypothetical_input['rules'] ),
				),
				'limitations'  => array(
					__( 'This simulation changes nothing. No role, capability, rule or content record is written.', 'synergy-role-manager' ),
					__( 'Only rules stored by this plugin are evaluated. Restrictions added by other plugins, the theme or server configuration are not visible here and are not claimed either way.', 'synergy-role-manager' ),
					__( 'Time and IP conditions are evaluated against the current request, so their result can differ at another moment or from another network.', 'synergy-role-manager' ),
					__( 'A content-access decision covers the rule checks listed here. It does not replace WordPress capability checks on the editing screens.', 'synergy-role-manager' ),
				),
			),
		);
	}

	// -----------------------------------------------------------------
	// Subject
	// -----------------------------------------------------------------

	/**
	 * @param string $type user|role.
	 * @param string $key  User ID or role key.
	 * @return array|null
	 */
	private static function resolve_subject( string $type, string $key ): ?array {
		if ( 'user' === $type ) {
			$user_id = (int) $key;
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;

			if ( ! $user ) {
				return null;
			}

			$snapshot = ContentAccessService::subject_for_user( $user_id );

			return array(
				'type'         => 'user',
				'key'          => (string) $user_id,
				'label'        => isset( $user->display_name ) ? (string) $user->display_name : (string) $user_id,
				'user_id'      => $user_id,
				'roles'        => $snapshot['roles'],
				'capabilities' => $snapshot['capabilities'],
			);
		}

		if ( 'role' === $type ) {
			$role = get_role( $key );

			if ( ! $role ) {
				return null;
			}

			$caps = array();
			foreach ( (array) $role->capabilities as $capability => $granted ) {
				if ( true === $granted || 1 === $granted || '1' === (string) $granted ) {
					$caps[] = (string) $capability;
				}
			}
			$caps = array_values( array_unique( $caps ) );
			sort( $caps );

			return array(
				'type'         => 'role',
				'key'          => $key,
				'label'        => (string) $role->name,
				'user_id'      => 0,
				'roles'        => array( $key ),
				'capabilities' => $caps,
			);
		}

		return null;
	}

	/**
	 * Builds the hypothetical subject. Roles and capabilities are added or
	 * removed in local arrays only.
	 *
	 * @param array $subject Subject.
	 * @param array $input   Normalized hypothetical input.
	 * @return array
	 */
	private static function apply_hypothetical_subject( array $subject, array $input ): array {
		$roles = (array) $subject['roles'];

		foreach ( array( 'remove_roles' => false, 'add_roles' => true ) as $key => $add ) {
			foreach ( $input[ $key ] as $role_key ) {
				$roles = $add
					? array_values( array_unique( array_merge( $roles, array( $role_key ) ) ) )
					: array_values( array_diff( $roles, array( $role_key ) ) );
			}
		}

		$caps = (array) $subject['capabilities'];

		foreach ( array( 'remove_capabilities' => false, 'add_capabilities' => true ) as $key => $add ) {
			foreach ( $input[ $key ] as $capability ) {
				$caps = $add
					? array_values( array_unique( array_merge( $caps, array( $capability ) ) ) )
					: array_values( array_diff( $caps, array( $capability ) ) );
			}
		}

		sort( $caps );

		return array(
			'user_id'       => (int) $subject['user_id'],
			'authenticated' => (int) $subject['user_id'] > 0,
			'roles'         => $roles,
			'capabilities'  => $caps,
		);
	}

	// -----------------------------------------------------------------
	// Target
	// -----------------------------------------------------------------

	/**
	 * @param array $args Request args.
	 * @return array|null
	 */
	private static function resolve_target( array $args ): ?array {
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;

		if ( $post_id > 0 ) {
			$target = ContentAccessService::target_for_post( $post_id );
			return 'unknown' === $target['kind'] ? null : $target;
		}

		$url = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';
		if ( '' === $url ) {
			return null;
		}

		$resolved = AccessInspector::resolve_target_url( $url );
		if ( ! is_array( $resolved ) || 'post' !== ( $resolved['resolution'] ) || (int) $resolved['post_id'] <= 0 ) {
			return null;
		}

		return ContentAccessService::target_for_post( (int) $resolved['post_id'] );
	}

	// -----------------------------------------------------------------
	// Hypothetical input
	// -----------------------------------------------------------------

	/**
	 * Strictly normalizes the hypothetical payload. Unknown keys are
	 * ignored; malformed rules are dropped (never stored, never executed).
	 *
	 * @param mixed $raw Raw hypothetical payload.
	 * @return array
	 */
	private static function normalize_hypothetical( $raw ): array {
		$input = array(
			'add_roles'           => array(),
			'remove_roles'        => array(),
			'add_capabilities'    => array(),
			'remove_capabilities' => array(),
			'rules'               => array(),
		);

		if ( ! is_array( $raw ) ) {
			return $input;
		}

		foreach ( array( 'add_roles', 'remove_roles' ) as $key ) {
			foreach ( (array) ( $raw[ $key ] ?? array() ) as $role_key ) {
				if ( is_string( $role_key ) && preg_match( '/^[A-Za-z0-9_.\-]{1,191}$/', $role_key ) ) {
					$input[ $key ][] = $role_key;
				}
			}
		}

		foreach ( array( 'add_capabilities', 'remove_capabilities' ) as $key ) {
			foreach ( (array) ( $raw[ $key ] ?? array() ) as $capability ) {
				if ( is_string( $capability ) && preg_match( '/^[A-Za-z0-9_.\-]{1,191}$/', $capability ) ) {
					$input[ $key ][] = $capability;
				}
			}
		}

		foreach ( (array) ( $raw['rules'] ?? array() ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$normalized = self::normalize_rule( $rule );
			if ( null !== $normalized ) {
				$input['rules'][] = $normalized;
			}
		}

		return $input;
	}

	/**
	 * @param array $rule Raw rule.
	 * @return array|null
	 */
	private static function normalize_rule( array $rule ): ?array {
		$target_type = (string) ( $rule['target_type'] ?? '' );
		if ( ! in_array( $target_type, ContentAccessEvaluator::TARGET_TYPES, true ) ) {
			return null;
		}

		$action = (string) ( $rule['rule_action'] ?? 'deny' );
		if ( ! in_array( $action, ContentAccessEvaluator::ACTIONS, true ) ) {
			return null;
		}

		$conditions = $rule['conditions'] ?? array();
		if ( ! is_array( $conditions ) ) {
			return null;
		}

		$config = $rule['action_config'] ?? array();
		if ( is_string( $config ) ) {
			$config = json_decode( $config, true );
		}

		return array(
			'id'              => 0,
			'rule_name'       => isset( $rule['rule_name'] ) && is_string( $rule['rule_name'] ) ? $rule['rule_name'] : '',
			'role_key'        => isset( $rule['role_key'] ) && is_string( $rule['role_key'] ) ? $rule['role_key'] : '',
			'target_type'     => $target_type,
			'target_value'    => isset( $rule['target_value'] ) && is_scalar( $rule['target_value'] ) ? (string) $rule['target_value'] : '',
			'rule_action'     => $action,
			'action_config'   => is_array( $config ) ? wp_json_encode( $config ) : '',
			'conditions_json' => wp_json_encode( array_values( $conditions ) ),
			'match_logic'     => 'OR' === strtoupper( (string) ( $rule['match_logic'] ?? 'AND' ) ) ? 'OR' : 'AND',
			'priority'        => isset( $rule['priority'] ) ? (int) $rule['priority'] : 10,
			'is_active'       => 1,
			'hypothetical'    => true,
		);
	}

	// -----------------------------------------------------------------
	// Output
	// -----------------------------------------------------------------

	/**
	 * @param array $decision Evaluator decision.
	 * @param array $subject  Subject snapshot.
	 * @param array $target   Target.
	 * @return array
	 */
	private static function summarize( array $decision, array $subject, array $target ): array {
		$rule = is_array( $decision['rule'] ?? null ) ? $decision['rule'] : array();
		$name = (string) ( $rule['rule_name'] ?? '' );
		$id   = (int) ( $rule['id'] ?? 0 );

		$access = 'no_rule';

		if ( ContentAccessEvaluator::RESTRICT === $decision['decision'] ) {
			$access = 'restricted';
		} elseif ( ContentAccessEvaluator::ALLOW === $decision['decision'] ) {
			$access = 'allowed';
		} elseif ( 'inconclusive' === ( $decision['reason'] ?? '' ) ) {
			$access = 'inconclusive';
		}

		return array(
			'access'             => $access,
			'decision'           => (string) $decision['decision'],
			'action'             => (string) $decision['action'],
			'reason'             => (string) $decision['reason'],
			'rule'               => array() === $rule ? null : array(
				'id'           => $id,
				'name'         => $name,
				'priority'     => (int) ( $rule['priority'] ?? 10 ),
				'action'       => (string) ( $rule['rule_action'] ?? '' ),
				'target_type'  => (string) ( $rule['target_type'] ?? '' ),
				'target_value' => (string) ( $rule['target_value'] ?? '' ),
				'hypothetical' => ! empty( $rule['hypothetical'] ),
			),
			'considered'         => (int) ( $decision['considered'] ?? 0 ),
			'runtime_conditions' => array_values( (array) ( $decision['runtime_conditions'] ?? array() ) ),
			'unknown_conditions' => array_values( (array) ( $decision['unknown'] ?? array() ) ),
			'roles'              => array_values( (array) $subject['roles'] ),
			'capabilities'       => array_values( (array) $subject['capabilities'] ),
			'target'             => (string) ( $target['post_type'] ?? '' ),
		);
	}

	/**
	 * Human-readable differences between the two results.
	 *
	 * @param array $current      Current summary.
	 * @param array $hypothetical Hypothetical summary.
	 * @param array $subject      Current subject.
	 * @param array $hypo_subject Hypothetical subject.
	 * @return array<int,array>
	 */
	private static function differences( array $current, array $hypothetical, array $subject, array $hypo_subject ): array {
		$changes = array();

		if ( $current['access'] !== $hypothetical['access'] ) {
			$changes[] = array(
				'kind' => 'access',
				'from' => $current['access'],
				'to'   => $hypothetical['access'],
			);
		}

		$added_roles   = array_values( array_diff( $hypo_subject['roles'], $subject['roles'] ) );
		$removed_roles = array_values( array_diff( $subject['roles'], $hypo_subject['roles'] ) );

		if ( array() !== $added_roles ) {
			$changes[] = array( 'kind' => 'role_added', 'value' => $added_roles );
		}
		if ( array() !== $removed_roles ) {
			$changes[] = array( 'kind' => 'role_removed', 'value' => $removed_roles );
		}

		$added_caps   = array_values( array_diff( $hypo_subject['capabilities'], $subject['capabilities'] ) );
		$removed_caps = array_values( array_diff( $subject['capabilities'], $hypo_subject['capabilities'] ) );

		if ( array() !== $added_caps ) {
			$changes[] = array( 'kind' => 'capability_added', 'value' => $added_caps );
		}
		if ( array() !== $removed_caps ) {
			$changes[] = array( 'kind' => 'capability_removed', 'value' => $removed_caps );
		}

		return $changes;
	}
}
