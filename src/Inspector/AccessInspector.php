<?php
/**
 * Access Inspector.
 *
 * Answers a practical question for an administrator: "can this role or user
 * reach this page, and where would I change it?"
 *
 * WHAT THIS TOOL DOES NOT DO
 * --------------------------
 * WordPress has no central registry of URL permissions. A page's access can be
 * enforced by core, by a role/capability check inside a plugin, by a template
 * redirect, by a request handler, or by nothing at all. This inspector
 * therefore never presents an inference as a guaranteed access decision. Each
 * check states:
 *
 *   - what was actually looked at (source),
 *   - whether the result is confirmed for the selected subject, or only
 *     inconclusive because it depends on runtime context,
 *   - and what the tool cannot see (limitations).
 *
 * Confirmed checks:
 *   - WordPress content visibility (published + no password), when the URL
 *     resolves to a post/page on this site;
 *   - capability membership of the selected role/user for the capabilities
 *     the tool evaluates;
 *   - Synergy rule conditions that are decidable for the selected subject
 *     (user-meta conditions for a chosen user).
 *
 * Inconclusive:
 *   - rules whose conditions depend on the request (time, IP, ownership);
 *   - URLs that do not resolve to a known object;
 *   - any restriction enforced by other code, which cannot be enumerated.
 *
 * @package SynergyRoleManager\Inspector
 */

namespace SynergyRoleManager\Inspector;

use SynergyRoleManager\Access\ContentAccessEvaluator;
use SynergyRoleManager\Access\ContentAccessService;
use SynergyRoleManager\Lifecycle\RoleLifecycleService;
use SynergyRoleManager\Rules\RuleRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AccessInspector {

	/**
	 * Capabilities that can govern whether a page is reachable.
	 *
	 * A rule on any other capability cannot answer a URL question, so it is
	 * not presented as a page-access finding.
	 */
	const PAGE_CAPABILITIES = array(
		'read',
		'read_post',
		'read_private_posts',
		'read_private_pages',
		'edit_posts',
		'edit_pages',
		'edit_others_posts',
		'edit_others_pages',
		'edit_published_posts',
		'edit_published_pages',
		'edit_private_posts',
		'edit_private_pages',
		'publish_posts',
		'publish_pages',
		'manage_options',
	);

	/**
	 * Inspects one URL for one role or user.
	 *
	 * @param array $args url, subject_type ('role'|'user'), subject_key.
	 * @return array{success:bool,error?:string,result?:array}
	 */
	public static function inspect( array $args ): array {
		$url = isset( $args['url'] ) && is_string( $args['url'] ) ? trim( $args['url'] ) : '';
		$url = $url_list = esc_url_raw( $url );

		if ( '' === $url ) {
			return array( 'success' => false, 'error' => 'invalid_url' );
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] )
			|| ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return array( 'success' => false, 'error' => 'invalid_url' );
		}

		$home = wp_parse_url( home_url( '/' ) );
		$home_host = is_array( $home ) && ! empty( $home['host'] ) ? strtolower( (string) $home['host'] ) : '';
		if ( '' === $home_host || strtolower( (string) $parts['host'] ) !== $home_host ) {
			return array( 'success' => false, 'error' => 'external_url' );
		}

		$subject = self::resolve_subject(
			isset( $args['subject_type'] ) ? (string) $args['subject_type'] : '',
			isset( $args['subject_key'] ) ? (string) $args['subject_key'] : ''
		);

		if ( null === $subject ) {
			return array( 'success' => false, 'error' => 'invalid_subject' );
		}

		$target  = self::resolve_target( $url );
		$checks  = array();

		// 1) WordPress content visibility (confirmed only for a resolved
		//    published object; anything else states its own limitation).
		$checks[] = self::check_wordpress_visibility( $target, $subject );

		// 2) Synergy Role Manager rules that can govern page access.
		foreach ( self::rule_checks( $subject, $target ) as $check ) {
			$checks[] = $check;
		}

		// 3) Content-access rules (post type / content / taxonomy / media).
		$content = self::content_access_check( $subject, $target );
		if ( null !== $content ) {
			$checks[] = $content;
		}

		// 4) Time-limited role assignments (Synergy) that affect this subject.
		$lifecycle = self::lifecycle_check( $subject );
		if ( null !== $lifecycle ) {
			$checks[] = $lifecycle;
		}

		$overall = self::overall( $checks );

		return array(
			'success' => true,
			'result'  => array(
				'url'         => $url_list,
				'path'        => isset( $parts['path'] ) ? (string) $parts['path'] : '/',
				'subject'     => $subject,
				'target'      => $target,
				'checks'      => $checks,
				'overall'     => $overall,
				'limitations' => array(
					__( 'WordPress has no central URL-permission registry. Other plugins, themes and custom code may allow or deny this URL through their own hooks, templates or redirects. Those restrictions cannot be determined here and are not claimed either way.', 'synergy-role-manager' ),
					__( 'A confirmed result only covers the checks listed here.', 'synergy-role-manager' ),
					__( 'Capability membership does not prove that a page is reachable: it proves only what this role/user may do in WordPress terms.', 'synergy-role-manager' ),
					__( 'Rules with time, IP or ownership conditions depend on the request and are reported as inconclusive.', 'synergy-role-manager' ),
				),
				'links'       => self::links( $subject, $target ),
			),
		);
	}

	/**
	 * Compares every role for one URL.
	 *
	 * @param string $url URL.
	 * @return array{success:bool,error?:string,items?:array}
	 */
	public static function compare_roles( string $url ): array {
		$roles = wp_roles();
		$items = array();

		if ( ! $roles || ! is_array( $roles->roles ) ) {
			return array( 'success' => false, 'error' => 'invalid_subject' );
		}

		foreach ( array_keys( $roles->roles ) as $role_key ) {
			$inspection = self::inspect(
				array(
					'url'         => $url,
					'subject_type' => 'role',
					'subject_key' => (string) $role_key,
				)
			);

			if ( ! $inspection['success'] ) {
				return $inspection;
			}

			$items[] = array(
				'role_key'    => (string) $role_key,
				'role_name'   => isset( $roles->role_names[ $role_key ] ) ? (string) $roles->role_names[ $role_key ] : (string) $role_key,
				'overall'     => $inspection['result']['overall'],
				'checks'      => $inspection['result']['checks'],
			);
		}

		return array( 'success' => true, 'items' => $items );
	}

	// -----------------------------------------------------------------
	// Subject
	// -----------------------------------------------------------------

	/**
	 * @param string $type role|user.
	 * @param string $key  Role key or user ID.
	 * @return array|null
	 */
	private static function resolve_subject( string $type, string $key ): ?array {
		if ( 'role' === $type ) {
			$role = get_role( $key );

			if ( ! $role ) {
				return null;
			}

			return array(
				'type'         => 'role',
				'key'          => $key,
				'label'        => (string) $role->name,
				'user_id'      => 0,
				'roles'        => array( $key ),
				'capabilities' => self::true_capabilities( (array) $role->capabilities ),
			);
		}

		if ( 'user' === $type ) {
			$user_id = (int) $key;
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;

			if ( ! $user ) {
				return null;
			}

			$roles = array_values( array_map( 'strval', (array) $user->roles ) );
			$caps  = array();

			foreach ( $roles as $role_key ) {
				$role = get_role( $role_key );
				if ( $role ) {
					$caps = array_merge( $caps, self::true_capabilities( (array) $role->capabilities ) );
				}
			}

			return array(
				'type'         => 'user',
				'key'          => (string) $user_id,
				'label'        => isset( $user->display_name ) ? (string) $user->display_name : (string) ( $user->user_login ?? $user_id ),
				'user_id'      => $user_id,
				'roles'        => $roles,
				'capabilities' => array_values( array_unique( $caps ) ),
			);
		}

		return null;
	}

	/**
	 * @param array $capabilities Role capability map.
	 * @return array<int,string>
	 */
	private static function true_capabilities( array $capabilities ): array {
		$granted = array();

		foreach ( $capabilities as $capability => $value ) {
			if ( true === $value || 1 === $value || '1' === (string) $value ) {
				$granted[] = (string) $capability;
			}
		}

		sort( $granted );

		return $granted;
	}

	// -----------------------------------------------------------------
	// Target
	// -----------------------------------------------------------------

	/**
	 * @param string $url Validated absolute URL on this site.
	 * @return array
	 */
	private static function resolve_target( string $url ): array {
		$post_id = function_exists( 'url_to_postid' ) ? (int) url_to_postid( $url ) : 0;

		if ( $post_id > 0 ) {
			return self::describe_post( $post_id );
		}

		$path = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' );
		$home_path = (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?? '/' );

		if ( rtrim( $path, '/' ) === rtrim( $home_path, '/' ) || '' === trim( $path, '/' ) ) {
			$front = (int) get_option( 'page_on_front', 0 );

			if ( 'page' === get_option( 'show_on_front' ) && $front > 0 ) {
				return self::describe_post( $front );
			}

			return array(
				'resolution'  => 'front_page',
				'post_id'     => 0,
				'post_type'   => 'front_page',
				'post_status' => 'publish',
				'title'       => get_bloginfo( 'name' ),
				'explanation' => __( 'The URL is the site front page (a published archive/listing).', 'synergy-role-manager' ),
			);
		}

		return array(
			'resolution'  => 'unknown',
			'post_id'     => 0,
			'post_type'   => '',
			'post_status' => '',
			'title'       => '',
			'explanation' => __( 'The URL does not resolve to a post, page or the front page on this site. It may be a plugin-provided route, a term archive or a virtual URL, which WordPress cannot map to a single access decision.', 'synergy-role-manager' ),
		);
	}

	/**
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private static function describe_post( int $post_id ): array {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return array(
				'resolution'  => 'unknown',
				'post_id'     => $post_id,
				'post_type'   => '',
				'post_status' => '',
				'title'       => '',
				'explanation' => __( 'WordPress returned no object for this URL.', 'synergy-role-manager' ),
			);
		}

		$status = isset( $post->post_status ) ? (string) $post->post_status : 'publish';

		return array(
			'resolution'   => 'post',
			'post_id'      => $post_id,
			'post_type'    => isset( $post->post_type ) ? (string) $post->post_type : '',
			'post_status'  => $status,
			'title'        => isset( $post->post_title ) ? (string) $post->post_title : '',
			'password'     => ! empty( $post->post_password ),
			'explanation'  => $status === 'publish'
				? __( 'The URL resolves to a published WordPress object.', 'synergy-role-manager' )
				: __( 'The URL resolves to a WordPress object that is not published.', 'synergy-role-manager' ),
		);
	}

	// -----------------------------------------------------------------
	// Checks
	// -----------------------------------------------------------------

	/**
	 * WordPress content visibility.
	 *
	 * @param array $target  Resolved target.
	 * @param array $subject Selected subject.
	 * @return array
	 */
	private static function check_wordpress_visibility( array $target, array $subject ): array {
		$base = array(
			'id'          => 'wordpress-visibility',
			'source'      => 'wordpress',
			'capability'  => '',
			'rule_id'     => 0,
			'link'        => null,
		);

		if ( 'unknown' === $target['resolution'] ) {
			return array_merge(
				$base,
				array(
					'result'      => 'inconclusive',
					'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
					'explanation' => $target['explanation'],
				)
			);
		}

		if ( 'front_page' === $target['resolution'] ) {
			return array_merge(
				$base,
				array(
					'result'      => 'allow',
					'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
					/* translators: %s: subject label */
					'explanation' => sprintf(
						__( 'Confirmed: the front page is published content and WordPress requires no capability to view it, for %s too.', 'synergy-role-manager' ),
						$subject['label']
					),
				)
			);
		}

		if ( ! empty( $target['password'] ) ) {
			return array_merge(
				$base,
				array(
					'result'      => 'inconclusive',
					'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
					'explanation' => __( 'The object is password protected. Access then depends on the password, not on roles or capabilities.', 'synergy-role-manager' ),
				)
			);
		}

		if ( 'publish' === $target['post_status'] ) {
			return array_merge(
				$base,
				array(
					'result'      => 'allow',
					'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
					/* translators: 1: post type, 2: subject label */
					'explanation' => sprintf(
						__( 'Confirmed: the URL is a published %1$s. Viewing published content requires no capability, so WordPress itself does not deny it to %2$s.', 'synergy-role-manager' ),
						'' !== $target['post_type'] ? $target['post_type'] : 'post',
						$subject['label']
					),
				)
			);
		}

		$status    = $target['post_status'];
		$post_type = (string) ( $target['post_type'] ?? '' );

		if ( in_array( $status, array( 'draft', 'pending', 'future' ), true ) ) {
			// SRM-1115-019: evaluate the edit capabilities for both the post
			// and page families (including edit_others_* / edit_published_* /
			// edit_private_*), instead of only edit_posts/edit_pages.
			$edit_caps = array_merge(
				self::post_type_capabilities( 'post' ),
				self::post_type_capabilities( 'page' )
			);
			$can_edit  = in_array( 'manage_options', $subject['capabilities'], true );
			foreach ( $edit_caps as $edit_cap ) {
				if ( in_array( $edit_cap, $subject['capabilities'], true ) ) {
					$can_edit = true;
					break;
				}
			}

			return array_merge(
				$base,
				array(
					'result'      => $can_edit ? 'inconclusive' : 'deny',
					'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
					/* translators: 1: post status, 2: subject label */
					'explanation' => $can_edit
						? sprintf(
							__( 'The object is "%1$s". %2$s has an editing capability, so whether the preview is reachable also depends on ownership and the exact edit capability WordPress resolves; that is not decided here.', 'synergy-role-manager' ),
							$status,
							$subject['label']
						)
						: sprintf(
							__( 'Confirmed: the object is "%1$s" and %2$s has no editing capability, so WordPress does not serve it to this subject.', 'synergy-role-manager' ),
							$status,
							$subject['label']
						),
				)
			);
		}

		if ( 'private' === $status ) {
			$private_cap     = self::private_read_capability( $post_type );
			$can_read_private = in_array( $private_cap, $subject['capabilities'], true );

			return array_merge(
				$base,
				array(
					'result'      => $can_read_private ? 'allow' : 'deny',
					'capability'  => $private_cap,
					'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
					/* translators: 1: required capability, 2: subject label */
					'explanation' => $can_read_private
						? sprintf( __( 'Confirmed: the object is private and %2$s holds "%1$s".', 'synergy-role-manager' ), $private_cap, $subject['label'] )
						: sprintf( __( 'Confirmed: the object is private and %2$s does not hold "%1$s".', 'synergy-role-manager' ), $private_cap, $subject['label'] ),
				)
			);
		}

		return array_merge(
			$base,
			array(
				'result'      => 'inconclusive',
				'label'       => __( 'WordPress content visibility', 'synergy-role-manager' ),
				/* translators: %s: post status */
				'explanation' => sprintf( __( 'The object status "%s" has no single visibility rule this tool can confirm.', 'synergy-role-manager' ), $status ),
			)
		);
	}

	/**
	 * Editing capabilities for a post type's capability family (SRM-1115-019).
	 *
	 * @param string $post_type Post type slug.
	 * @return array<int,string>
	 */
	private static function post_type_capabilities( string $post_type ): array {
		$suffixes = array(
			'edit_posts',
			'edit_others_posts',
			'edit_published_posts',
			'edit_private_posts',
		);

		$object = null;
		if ( 'page' === $post_type ) {
			$plural = 'pages';
		} elseif ( '' === $post_type || 'post' === $post_type || 'attachment' === $post_type ) {
			$plural = 'posts';
		} else {
			if ( function_exists( 'get_post_type_object' ) ) {
				$object = get_post_type_object( $post_type );
			}
			$plural = self::post_type_plural( $post_type, $object );
		}

		$caps = array();
		foreach ( $suffixes as $suffix ) {
			if ( is_object( $object ) && isset( $object->cap ) && is_object( $object->cap )
				&& isset( $object->cap->{$suffix} ) && is_string( $object->cap->{$suffix} ) ) {
				$caps[] = $object->cap->{$suffix};
			} else {
				$caps[] = (string) str_replace( 'posts', $plural, $suffix );
			}
		}

		return array_values( array_unique( $caps ) );
	}

	/**
	 * Capability required to read private objects of a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	private static function private_read_capability( string $post_type ): string {
		if ( 'page' === $post_type ) {
			return 'read_private_pages';
		}
		if ( '' === $post_type || 'post' === $post_type || 'attachment' === $post_type ) {
			return 'read_private_posts';
		}

		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post_type ) : null;
		if ( is_object( $object ) && isset( $object->cap ) && is_object( $object->cap )
			&& isset( $object->cap->read_private_posts ) && is_string( $object->cap->read_private_posts ) ) {
			return $object->cap->read_private_posts;
		}

		$plural = self::post_type_plural( $post_type, $object );
		return (string) str_replace( 'posts', $plural, 'read_private_posts' );
	}

	/**
	 * Resolve the plural capability base for a post type.
	 *
	 * @param string    $post_type Post type slug.
	 * @param mixed     $object    Post type object, when available.
	 * @return string
	 */
	private static function post_type_plural( string $post_type, $object ): string {
		if ( is_object( $object ) && ! empty( $object->capability_type ) ) {
			$capability_type = (array) $object->capability_type;
			$singular        = isset( $capability_type[0] ) ? (string) $capability_type[0] : $post_type;
			return isset( $capability_type[1] ) ? (string) $capability_type[1] : $singular . 's';
		}
		return $post_type;
	}

	/**
	 * Resolves a site URL to the same target description the inspector uses.
	 * Shared with the Permission Simulator so both agree on what a URL means.
	 *
	 * @param string $url URL on this site.
	 * @return array
	 */
	public static function resolve_target_url( string $url ): array {
		return self::resolve_target( $url );
	}

	/**
	 * Content access decisions from the shared evaluator.
	 *
	 * Only reported when the URL resolves to a real object: a content rule
	 * cannot be decided for an unknown URL.
	 *
	 * @param array $subject Subject.
	 * @param array $target  Resolved target.
	 * @return array|null
	 */
	private static function content_access_check( array $subject, array $target ): ?array {
		if ( 'post' !== ( $target['resolution'] ?? '' ) || (int) ( $target['post_id'] ?? 0 ) <= 0 ) {
			return null;
		}

		$content_target = ContentAccessService::target_for_post( (int) $target['post_id'] );
		if ( 'unknown' === ( $content_target['kind'] ?? '' ) ) {
			return null;
		}

		$snapshot = array(
			'user_id'       => (int) $subject['user_id'],
			'authenticated' => (int) $subject['user_id'] > 0,
			'roles'         => (array) $subject['roles'],
			'capabilities'  => (array) $subject['capabilities'],
		);

		$decision = ContentAccessEvaluator::decide( ContentAccessService::content_rules(), $snapshot, $content_target );
		$rule     = is_array( $decision['rule'] ?? null ) ? $decision['rule'] : array();
		$name     = (string) ( $rule['rule_name'] ?? '' );
		$priority = (int) ( $rule['priority'] ?? 10 );

		$check = array(
			'id'          => 'synergy-content-access',
			'source'      => 'synergy',
			'label'       => __( 'Content access rules', 'synergy-role-manager' ),
			'capability'  => '',
			'rule_id'     => (int) ( $rule['id'] ?? 0 ),
			'rule_action' => (string) ( $rule['rule_action'] ?? '' ),
			'link'        => array(
				'label' => __( 'Open Rule Builder', 'synergy-role-manager' ),
				'url'   => '#/rules',
			),
		);

		if ( ContentAccessEvaluator::RESTRICT === $decision['decision'] ) {
			$check['result']      = 'deny';
			/* translators: 1: rule name, 2: action, 3: priority, 4: subject label */
			$check['explanation'] = sprintf(
				__( 'Rule "%1$s" (%2$s, priority %3$d) withholds this content from %4$s. This decision comes from the shared content-access evaluator, the same code that enforces the request.', 'synergy-role-manager' ),
				'' !== $name ? $name : '#' . (int) ( $rule['id'] ?? 0 ),
				(string) ( $decision['action'] ?? 'deny' ),
				$priority,
				$subject['label']
			);
			return $check;
		}

		if ( ContentAccessEvaluator::ALLOW === $decision['decision'] ) {
			$check['result']      = 'allow';
			/* translators: 1: rule name, 2: priority, 3: subject label */
			$check['explanation'] = sprintf(
				__( 'Rule "%1$s" (priority %2$d) permits this content for %3$s.', 'synergy-role-manager' ),
				'' !== $name ? $name : '#' . (int) ( $rule['id'] ?? 0 ),
				$priority,
				$subject['label']
			);
			return $check;
		}

		if ( 'administrator_exempt' === ( $decision['reason'] ?? '' ) ) {
			$check['result']      = 'not_applicable';
			$check['explanation'] = __( 'Content-access rules do not apply to administrators (manage_options), matching enforcement.', 'synergy-role-manager' );
			return $check;
		}

		if ( 'inconclusive' === ( $decision['reason'] ?? '' ) ) {
			$check['result']      = 'inconclusive';
			/* translators: 1: rule name, 2: reasons */
			$check['explanation'] = sprintf(
				__( 'Content rule "%1$s" could not be decided for this subject (%2$s).', 'synergy-role-manager' ),
				'' !== $name ? $name : '#' . (int) ( $rule['id'] ?? 0 ),
				implode( ', ', array_merge( (array) ( $decision['unknown'] ?? array() ), (array) ( $decision['runtime_conditions'] ?? array() ) ) )
			);
			return $check;
		}

		$check['result']      = 'not_applicable';
		$check['explanation'] = __( 'No active content-access rule changes this URL for this subject.', 'synergy-role-manager' );

		return $check;
	}

	/**
	 * Synergy rules that can govern page access.
	 *
	 * @param array $subject Subject.
	 * @param array $target  Target.
	 * @return array<int,array>
	 */
	private static function rule_checks( array $subject, array $target ): array {
		$checks = array();
		$rules  = RuleRepository::get_all();

		foreach ( $rules as $rule ) {
			if ( empty( $rule['is_active'] ) || '0' === (string) $rule['is_active'] ) {
				continue;
			}

			$capability = (string) ( $rule['capability_key'] ?? '' );

			if ( ! in_array( $capability, self::PAGE_CAPABILITIES, true ) ) {
				continue;
			}

			$role_scope = (string) ( $rule['role_key'] ?? '' );
			if ( '' !== $role_scope && ! in_array( $role_scope, $subject['roles'], true ) ) {
				continue;
			}

			$checks[] = self::rule_check( $rule, $subject, $target );
		}

		return $checks;
	}

	/**
	 * One rule's page-access finding.
	 *
	 * @param array $rule    Rule row.
	 * @param array $subject Subject.
	 * @param array $target  Target.
	 * @return array
	 */
	private static function rule_check( array $rule, array $subject, array $target ): array {
		$id       = (int) ( $rule['id'] ?? 0 );
		$action   = 'allow' === (string) ( $rule['rule_action'] ?? '' ) ? 'allow' : 'deny';
		$name     = (string) ( $rule['rule_name'] ?? ( '#' . $id ) );
		$cap      = (string) ( $rule['capability_key'] ?? '' );
		// SRM-1115-019: the rule's actual role scope is its role_key (already
		// filtered against the subject's roles in rule_checks()), not whether
		// the role key happens to equal the literal string "role".
		$applies  = (string) ( $rule['role_key'] ?? '' );
		$conditions = json_decode( (string) ( $rule['conditions_json'] ?? '' ), true );
		$conditions = is_array( $conditions ) ? $conditions : array();

		$check = array(
			'id'          => 'rule-' . $id,
			'source'      => 'synergy',
			'result'      => 'inconclusive',
			'label'       => $name,
			'capability'  => $cap,
			'rule_id'     => $id,
			'rule_action' => $action,
			'role_scope'  => $applies,
			'link'        => array(
				'label' => __( 'Open Rule Builder', 'synergy-role-manager' ),
				'url'   => '#/rules',
			),
		);

		$relevant = in_array( $cap, $subject['capabilities'], true );
		if ( ! $relevant ) {
			// The rule edits a capability this subject does not hold (for an
			// allow rule there is nothing to narrow; for a deny rule there is
			// nothing left to deny). Either way it cannot change whether this
			// subject reaches the page, so it is reported as not applicable
			// instead of being counted as a deny.
			$check['result']      = 'not_applicable';
			/* translators: 1: capability, 2: subject label */
			$check['explanation'] = sprintf(
				__( 'This rule changes "%1$s", which %2$s does not hold, so it does not change the page decision for this subject.', 'synergy-role-manager' ),
				$cap,
				$subject['label']
			);
			return $check;
		}

		$runtime = self::runtime_dependent_conditions( $conditions );

		if ( array() !== $runtime ) {
			$check['result']      = 'inconclusive';
			/* translators: 1: rule name, 2: condition types */
			$check['explanation'] = sprintf(
				__( 'Rule "%1$s" applies to "%3$s", but its conditions depend on the request (%2$s), so its effect for this subject cannot be decided here.', 'synergy-role-manager' ),
				$name,
				implode( ', ', $runtime ),
				$cap
			);
			$check['runtime_conditions'] = $runtime;
			return $check;
		}

		if ( empty( $conditions ) ) {
			// A rule with no conditions applies to every request for the
			// subject (vacuous AND) - it is not inconclusive (SRM-1115-019).
			$matched = true;
		} else {
			if ( 'user' !== $subject['type'] ) {
				$check['result']      = 'inconclusive';
				$check['explanation'] = __( 'This rule is decided by user metadata. Select a specific user to evaluate it.', 'synergy-role-manager' );
				return $check;
			}

			$matched = self::match_conditions( $conditions, (string) ( $rule['match_logic'] ?? 'AND' ), (int) $subject['user_id'] );

			if ( null === $matched ) {
				$check['result']      = 'inconclusive';
				$check['explanation'] = __( 'The rule conditions could not be evaluated for this subject.', 'synergy-role-manager' );
				return $check;
			}
		}

		$decides_deny = ( 'deny' === $action && $matched ) || ( 'allow' === $action && ! $matched );

		$check['result']      = $decides_deny ? 'deny' : 'allow';
		$check['conditions_matched'] = $matched;
		/* translators: 1: rule name, 2: capability, 3: subject label */
		$check['explanation'] = $decides_deny
			? sprintf(
				__( 'Rule "%1$s" currently decides "%2$s" for %3$s: the %4$s rule\'s conditions %5$s. WordPress consults this capability when it resolves access.', 'synergy-role-manager' ),
				$name,
				$cap,
				$subject['label'],
				$action,
				$matched ? __( 'match', 'synergy-role-manager' ) : __( 'do not match', 'synergy-role-manager' )
			)
			: sprintf(
				__( 'Rule "%1$s" does not currently deny "%2$s" for %3$s (the %4$s rule\'s conditions %5$s).', 'synergy-role-manager' ),
				$name,
				$cap,
				$subject['label'],
				$action,
				$matched ? __( 'match', 'synergy-role-manager' ) : __( 'do not match', 'synergy-role-manager' )
			);

		return $check;
	}

	/**
	 * Conditions this tool cannot decide without a live request.
	 *
	 * @param array $conditions Rule conditions.
	 * @return array<int,string>
	 */
	private static function runtime_dependent_conditions( array $conditions ): array {
		$found = array();

		foreach ( $conditions as $condition ) {
			$type = is_array( $condition ) ? (string) ( $condition['type'] ?? '' ) : '';

			if ( in_array( $type, array( 'time', 'ip', 'ownership' ), true ) ) {
				$found[ $type ] = 'ownership' === $type
					? __( 'content ownership', 'synergy-role-manager' )
					: ( 'ip' === $type ? __( 'client IP', 'synergy-role-manager' ) : __( 'time window', 'synergy-role-manager' ) );
				continue;
			}

			if ( 'user_meta' !== $type ) {
				$found[] = __( 'unknown condition', 'synergy-role-manager' );
			}
		}

		return array_values( $found );
	}

	/**
	 * Evaluates decidable conditions (AND semantics, like the engine).
	 *
	 * @param array  $conditions  Conditions.
	 * @param string $match_logic Rule match logic (AND/OR).
	 * @param int    $user_id     User ID.
	 * @return bool|null Null when a condition type is unknown.
	 */
	private static function match_conditions( array $conditions, string $match_logic, int $user_id ): ?bool {
		$match_logic = 'OR' === strtoupper( $match_logic ) ? 'OR' : 'AND';
		$results     = array();

		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || 'user_meta' !== ( $condition['type'] ?? '' ) ) {
				return null;
			}

			$value    = is_array( $condition['value'] ?? null ) ? $condition['value'] : array();
			$key      = isset( $value['meta_key'] ) && is_string( $value['meta_key'] ) ? $value['meta_key'] : '';
			$operator = isset( $value['operator'] ) ? (string) $value['operator'] : 'equals';
			$expected = isset( $value['meta_value'] ) ? (string) $value['meta_value'] : '';

			if ( '' === $key || ! in_array( $operator, array( 'equals', 'not_equals', 'contains' ), true ) ) {
				return null;
			}

			if ( function_exists( 'metadata_exists' ) && ! metadata_exists( $user_id, 'user', $key ) ) {
				$results[] = 'not_equals' === $operator;
				continue;
			}

			$actual = (string) get_user_meta( $user_id, $key, true );

			if ( 'equals' === $operator ) {
				$results[] = $actual === $expected;
			} elseif ( 'not_equals' === $operator ) {
				$results[] = $actual !== $expected;
			} else {
				$results[] = false !== strpos( $actual, $expected );
			}
		}

		if ( array() === $results ) {
			return null;
		}

		return 'OR' === $match_logic
			? in_array( true, $results, true )
			: ! in_array( false, $results, true );
	}

	/**
	 * Time-limited role assignments that affect the subject.
	 *
	 * @param array $subject Subject.
	 * @return array|null
	 */
	private static function lifecycle_check( array $subject ): ?array {
		if ( 'user' !== $subject['type'] ) {
			return null;
		}

		$assignments = RoleLifecycleService::list_assignments( array( 'user_id' => (int) $subject['user_id'] ) );

		if ( array() === $assignments ) {
			return null;
		}

		$soon = array();
		foreach ( $assignments as $assignment ) {
			if ( in_array( $assignment['status'], array( 'expiring', 'expired' ), true ) ) {
				$soon[] = sprintf(
					/* translators: 1: role name, 2: status, 3: local expiry */
					__( '%1$s (%2$s, expires %3$s)', 'synergy-role-manager' ),
					$assignment['role_name'],
					$assignment['status'],
					$assignment['expires_local']
				);
			}
		}

		return array(
			'id'          => 'role-lifecycle',
			'source'      => 'synergy',
			'result'      => array() === $soon ? 'not_applicable' : 'inconclusive',
			'label'       => __( 'Time-limited role assignments', 'synergy-role-manager' ),
			'capability'  => '',
			'rule_id'     => 0,
			'explanation' => array() === $soon
				? __( 'This user has time-limited roles, but none is expiring or expired, so they do not change the current role set.', 'synergy-role-manager' )
				: sprintf(
					/* translators: %s: list of assignments */
					__( 'Roles that are expiring or expired: %s. An expired role is removed by the scheduled sweep; until then the stored role set still applies.', 'synergy-role-manager' ),
					implode( '; ', $soon )
				),
			'link'        => array(
				'label' => __( 'Open Role Lifecycle', 'synergy-role-manager' ),
				'url'   => '#/lifecycle',
			),
		);
	}

	/**
	 * Overall verdict.
	 *
	 * @param array $checks Checks.
	 * @return string allowed|denied|inconclusive
	 */
	private static function overall( array $checks ): string {
		$has_inconclusive = false;

		foreach ( $checks as $check ) {
			if ( 'deny' === $check['result'] ) {
				return 'denied';
			}
			if ( 'inconclusive' === $check['result'] ) {
				$has_inconclusive = true;
			}
		}

		return $has_inconclusive ? 'inconclusive' : 'allowed';
	}

	/**
	 * Configuration links for the selected subject/target.
	 *
	 * @param array $subject Subject.
	 * @param array $target  Target.
	 * @return array<int,array{label:string,url:string}>
	 */
	private static function links( array $subject, array $target ): array {
		$links = array(
			array(
				'label' => __( 'Roles & capabilities', 'synergy-role-manager' ),
				'url'   => '#/roles',
			),
			array(
				'label' => __( 'Permission matrix', 'synergy-role-manager' ),
				'url'   => '#/matrix',
			),
			array(
				'label' => __( 'Rule Builder', 'synergy-role-manager' ),
				'url'   => '#/rules',
			),
		);

		if ( 'user' === $subject['type'] && $subject['user_id'] > 0 ) {
			$links[] = array(
				'label' => __( 'Edit this user', 'synergy-role-manager' ),
				'url'   => admin_url( 'user-edit.php?user_id=' . (int) $subject['user_id'] ),
			);
			$links[] = array(
				'label' => __( 'Role Lifecycle', 'synergy-role-manager' ),
				'url'   => '#/lifecycle',
			);
		}

		if ( 'post' === $target['resolution'] && $target['post_id'] > 0 ) {
			$links[] = array(
				'label' => __( 'Edit this content', 'synergy-role-manager' ),
				'url'   => admin_url( 'post.php?post=' . (int) $target['post_id'] . '&action=edit' ),
			);
		}

		return $links;
	}
}
