<?php
/**
 * Content access enforcement (v1.1.6).
 *
 * Server-side enforcement for the rules whose target_type is content
 * (post_type, post, taxonomy, media). Decisions come from
 * ContentAccessEvaluator - the same code the Access Inspector and the
 * Permission Simulator use - so there is exactly one rule semantics.
 *
 * WHAT IS ENFORCED HERE
 * ---------------------
 *  - Front-end singular content, term archives, post-type archives and
 *    search results: the request is stopped with 403 + the configured
 *    message, or redirected to the configured URL.
 *  - REST: single objects and collections under /wp/v2/{type} and
 *    /wp/v2/media return 403 for a restricted object.
 *  - Media Library: attachment queries are filtered (AJAX grid, admin list).
 *  - Attachment pages (`attachment` singular requests).
 *
 * WHAT IS NOT ENFORCED HERE (documented, never claimed otherwise)
 * ---------------------------------------------------------------
 *  - The physical file URL of an upload (e.g. /wp-content/uploads/x.jpg).
 *    That needs web-server or storage-level rules; this plugin cannot do it
 *    and does not pretend to. See docs/CONTENT_ACCESS_CONTROL.md.
 *
 * SAFETY GUARDS
 * -------------
 *  - Never applies in wp-admin (except AJAX/REST paths), so editing,
 *    previewing and the plugin's own screens keep working.
 *  - Never applies to a user who can `manage_options` (administrator
 *    recovery path), and never to previews.
 *  - Never applies when ARM_DISABLE_RULES is true.
 *  - A recursion guard stops re-entry while a decision is being computed.
 *  - On a storage read failure the plugin falls back to WordPress' own
 *    behaviour (no rule applies) and logs it, exactly like the capability
 *    RuleEngine: availability first, never a self-inflicted lockout.
 *
 * @package SynergyRoleManager\Access
 */

namespace SynergyRoleManager\Access;

use SynergyRoleManager\Rules\RuleRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ContentAccessService {

	/** @var array|null Request-scoped content rules (priority ASC). */
	private static $rules = null;

	/** @var bool Re-entry guard. */
	private static $evaluating = false;

	/** @var array|null Request-scoped decision cache, keyed per target/subject. */
	private static $decisions = array();

	/** @var array Request-scoped map of denied post IDs per user. */
	private static $denied_ids = array();

	/** @var array Request-scoped map of denied whole post types per user. */
	private static $denied_types = array();

	/** @var array Request-scoped map of denied taxonomy terms per user. */
	private static $denied_terms = array();

	/** @var bool Guards our own candidate lookups from the listing filter. */
	private static $loading_candidates = false;

	public static function init(): void {
		if ( defined( 'ARM_DISABLE_RULES' ) && ARM_DISABLE_RULES ) {
			return;
		}

		add_action( 'template_redirect', array( __CLASS__, 'enforce_frontend' ), 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'filter_rest_dispatch' ), 10, 3 );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'filter_media_query_args' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_media_admin_query' ) );
		// Item-level rules: hide the restricted items from every post listing
		// (blog index, category/tag/custom-taxonomy archives, search results,
		// post-type archives, feeds and REST collections), in one SQL clause.
		add_filter( 'posts_clauses', array( __CLASS__, 'filter_listing_clauses' ), 10, 2 );
		// SRM-1115-006: comments on restricted content must not leak through
		// comment listings/feeds/REST collections either.
		add_filter( 'comments_clauses', array( __CLASS__, 'filter_comment_clauses' ), 10, 2 );
	}

	// -----------------------------------------------------------------
	// Rule loading
	// -----------------------------------------------------------------

	/**
	 * Active content rules, ordered by priority. An unreadable store yields
	 * an empty list (documented availability-first policy).
	 *
	 * @return array
	 */
	public static function content_rules(): array {
		if ( null !== self::$rules ) {
			return self::$rules;
		}

		$all    = RuleRepository::get_all();
		$active = array();

		foreach ( $all as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			if ( isset( $rule['is_active'] ) && '0' === (string) $rule['is_active'] ) {
				continue;
			}
			if ( ! ContentAccessEvaluator::is_content_target( (string) ( $rule['target_type'] ?? 'capability' ) ) ) {
				continue;
			}
			$active[] = $rule;
		}

		self::$rules = ContentAccessEvaluator::sort_rules( $active );

		return self::$rules;
	}

	/**
	 * Forgets the request-scoped rule and decision caches. Called after a
	 * rule write so the same request sees fresh data.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$rules      = null;
		self::$decisions  = array();
		self::$denied_ids = array();
		self::$denied_types = array();
		self::$denied_terms = array();
		self::$evaluating = false;
		self::$loading_candidates = false;
	}

	// -----------------------------------------------------------------
	// Context
	// -----------------------------------------------------------------

	/**
	 * Subject snapshot for a user ID (0 = anonymous).
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function subject_for_user( int $user_id ): array {
		$roles = array();
		$caps  = array();

		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				$roles = array_values( array_map( 'strval', (array) ( $user->roles ?? array() ) ) );
			}
			foreach ( $roles as $role_key ) {
				$role = get_role( $role_key );
				if ( ! $role || ! is_array( $role->capabilities ) ) {
					continue;
				}
				foreach ( $role->capabilities as $capability => $granted ) {
					if ( true === $granted || 1 === $granted || '1' === (string) $granted ) {
						$caps[] = (string) $capability;
					}
				}
			}
		}

		$caps = array_values( array_unique( $caps ) );
		sort( $caps );

		return array(
			'user_id'       => $user_id,
			'authenticated' => $user_id > 0,
			'roles'         => $roles,
			'capabilities'  => $caps,
		);
	}

	/**
	 * Target description for a post ID.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public static function target_for_post( int $post_id ): array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post ) {
			return array(
				'kind'        => 'unknown',
				'post_id'     => $post_id,
				'post_type'   => '',
				'post_status' => '',
				'post_author' => null,
				'terms'       => array(),
			);
		}

		return self::target_from_post(
			$post,
			self::terms_for_post( (int) $post_id, (string) ( $post->post_type ?? '' ) )
		);
	}

	/**
	 * Target built from an already-loaded post object.
	 *
	 * Kept separate from target_for_post() so a batch of candidates can be
	 * evaluated without re-reading the same post or its terms per item.
	 *
	 * @param object $post  Post object.
	 * @param array  $terms Pre-loaded terms (taxonomy/term_id/slug).
	 * @return array
	 */
	private static function target_from_post( $post, array $terms ): array {
		return array(
			'kind'        => 'singular',
			'post_id'     => (int) ( $post->ID ?? 0 ),
			'post_type'   => (string) ( $post->post_type ?? '' ),
			'post_status' => (string) ( $post->post_status ?? '' ),
			'post_author' => isset( $post->post_author ) ? (int) $post->post_author : null,
			'title'       => (string) ( $post->post_title ?? '' ),
			'terms'       => $terms,
		);
	}

	/**
	 * Taxonomy terms attached to a post, limited to public taxonomies.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @return array<int,array{taxonomy:string,term_id:int,slug:string}>
	 */
	private static function terms_for_post( int $post_id, string $post_type ): array {
		if ( ! function_exists( 'get_object_taxonomies' ) || ! function_exists( 'wp_get_post_terms' ) ) {
			return array();
		}

		$terms = array();

		foreach ( (array) get_object_taxonomies( $post_type ) as $taxonomy ) {
			$post_terms = wp_get_post_terms( $post_id, $taxonomy );
			if ( ! is_array( $post_terms ) ) {
				continue;
			}
			foreach ( $post_terms as $term ) {
				if ( ! is_object( $term ) || ! isset( $term->term_id ) ) {
					continue;
				}
				$terms[] = array(
					'taxonomy' => (string) $taxonomy,
					'term_id'  => (int) $term->term_id,
					'slug'     => isset( $term->slug ) ? (string) $term->slug : '',
				);
			}
		}

		return $terms;
	}

	/**
	 * Empty archive-style target.
	 *
	 * @param string $kind Target kind.
	 * @return array
	 */
	private static function empty_archive_target( string $kind = 'archive' ): array {
		return array(
			'kind'        => $kind,
			'post_id'     => 0,
			'post_type'   => '',
			'post_types'  => array(),
			'post_status' => '',
			'post_author' => null,
			'terms'       => array(),
		);
	}

	/**
	 * Archive target for one concrete post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return array
	 */
	private static function archive_target( string $post_type ): array {
		$target = self::empty_archive_target( 'archive' );
		if ( '' !== $post_type ) {
			$target['post_type']  = $post_type;
			$target['post_types'] = array( $post_type );
		}
		return $target;
	}

	/**
	 * Post types a taxonomy is attached to.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<int,string>
	 */
	private static function post_types_for_taxonomy( string $taxonomy ): array {
		if ( '' === $taxonomy ) {
			return array();
		}

		if ( function_exists( 'get_taxonomy' ) ) {
			$object = get_taxonomy( $taxonomy );
			if ( is_object( $object ) && ! empty( $object->object_type ) ) {
				$types = array_values( array_filter( array_map( 'strval', (array) $object->object_type ), 'strlen' ) );
				if ( array() !== $types ) {
					return $types;
				}
			}
		}

		$types = array();
		if ( function_exists( 'get_post_types' ) && function_exists( 'get_object_taxonomies' ) ) {
			foreach ( (array) get_post_types( array(), 'names' ) as $post_type ) {
				if ( in_array( $taxonomy, (array) get_object_taxonomies( (string) $post_type ), true ) ) {
					$types[] = (string) $post_type;
				}
			}
		}

		return array_values( array_unique( $types ) );
	}

	/**
	 * Public, searchable post types (attachments are never search results).
	 *
	 * @return array<int,string>
	 */
	private static function searchable_post_types(): array {
		$types = array();

		if ( function_exists( 'get_post_types' ) ) {
			$types = array_values(
				array_map(
					'strval',
					(array) get_post_types(
						array(
							'public'              => true,
							'exclude_from_search' => false,
						),
						'names'
					)
				)
			);
		}

		$types = array_values( array_diff( $types, array( 'attachment' ) ) );

		if ( array() === $types ) {
			$types = array( 'post', 'page' );
		}

		return $types;
	}

	/**
	 * Target for a term archive / post-type archive / search / feed request.
	 *
	 * @return array
	 */
	private static function target_for_request(): array {
		$target = self::empty_archive_target( 'archive' );

		if ( function_exists( 'is_singular' ) && is_singular() ) {
			$post_id = (int) get_queried_object_id();
			if ( $post_id > 0 ) {
				$single = self::target_for_post( $post_id );
				$single['kind'] = 'singular';
				return $single;
			}
		}

		if ( function_exists( 'is_tax' ) || function_exists( 'is_category' ) || function_exists( 'is_tag' ) ) {
			$is_term_archive = ( function_exists( 'is_category' ) && is_category() )
				|| ( function_exists( 'is_tag' ) && is_tag() )
				|| ( function_exists( 'is_tax' ) && is_tax() );

			if ( $is_term_archive && function_exists( 'get_queried_object' ) ) {
				$term = get_queried_object();
				if ( is_object( $term ) && isset( $term->term_id ) ) {
					$taxonomy = isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
					$target['kind']   = 'archive';
					$target['terms']  = array(
						array(
							'taxonomy' => $taxonomy,
							'term_id'  => (int) $term->term_id,
							'slug'     => isset( $term->slug ) ? (string) $term->slug : '',
						),
					);
					// SRM-1115-006: populate the post types the taxonomy is
					// attached to so post-type rules apply to term archives.
					$types = self::post_types_for_taxonomy( $taxonomy );
					if ( array() !== $types ) {
						$target['post_types'] = $types;
						if ( 1 === count( $types ) ) {
							$target['post_type'] = $types[0];
						}
					}
				}
			}
		}

		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() && function_exists( 'get_queried_object' ) ) {
			$object = get_queried_object();
			if ( is_object( $object ) && isset( $object->name ) ) {
				$type = (string) $object->name;
				$target['post_type']  = $type;
				$target['post_types'] = array( $type );
				$target['kind']       = 'archive';
			}
		}

		if ( function_exists( 'is_search' ) && is_search() ) {
			$target['kind'] = 'search';
			if ( array() === $target['post_types'] ) {
				$target['post_types'] = self::searchable_post_types();
			}
		}

		if ( function_exists( 'is_feed' ) && is_feed() ) {
			$target['kind'] = 'feed';
			if ( array() === $target['post_types'] ) {
				$target['post_types'] = self::searchable_post_types();
			}
		}

		return $target;
	}

	// -----------------------------------------------------------------
	// Decisions
	// -----------------------------------------------------------------

	/**
	 * Decision for one subject/target pair, cached for this request.
	 *
	 * @param array $target Target.
	 * @param int   $user_id User ID (0 anonymous).
	 * @return array
	 */
	public static function decision( array $target, int $user_id ): array {
		$key = $user_id . '|' . md5( wp_json_encode( $target ) );

		if ( isset( self::$decisions[ $key ] ) ) {
			return self::$decisions[ $key ];
		}

		if ( self::$evaluating ) {
			// Recursion guard: an evaluation that triggers another
			// evaluation (a hook that calls a permission function) must not
			// loop. The inner call decides nothing.
			return array(
				'decision'   => ContentAccessEvaluator::NONE,
				'action'     => '',
				'rule'       => null,
				'reason'     => 'recursive',
				'considered' => 0,
			);
		}

		self::$evaluating = true;
		try {
			$decision = ContentAccessEvaluator::decide(
				self::content_rules(),
				self::subject_for_user( $user_id ),
				$target
			);
		} finally {
			self::$evaluating = false;
		}

		self::$decisions[ $key ] = $decision;

		return $decision;
	}

	/**
	 * Should the current user bypass every content rule?
	 *
	 * @return bool
	 */
	public static function current_user_exempt(): bool {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}
		return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
	}

	/**
	 * Whether the rule restricts this subject/target pair.
	 *
	 * @param array $target  Target.
	 * @param int   $user_id User ID.
	 * @return array|null Restriction detail (rule, action config), or null.
	 */
	public static function restriction( array $target, int $user_id ): ?array {
		$decision = self::decision( $target, $user_id );

		if ( ContentAccessEvaluator::RESTRICT !== $decision['decision'] ) {
			return null;
		}

		$rule   = is_array( $decision['rule'] ) ? $decision['rule'] : array();
		$config = self::action_config( $rule );
		$action = (string) ( $decision['action'] ?? 'deny' );
		$name   = (string) ( $rule['rule_name'] ?? '' );

		return array(
			'action'       => $action,
			'rule_id'      => (int) ( $rule['id'] ?? 0 ),
			'rule_name'    => $name,
			'reason'       => (string) ( $decision['reason'] ?? '' ),
			'redirect_url' => 'redirect' === $action ? (string) ( $config['redirect_url'] ?? '' ) : '',
			'message'      => self::message_for( $action, $config, $name ),
		);
	}

	/**
	 * Decoded action configuration of a rule.
	 *
	 * @param array $rule Rule row.
	 * @return array
	 */
	public static function action_config( array $rule ): array {
		$raw = (string) ( $rule['action_config'] ?? '' );
		$data = '' !== $raw ? json_decode( $raw, true ) : array();
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Human-readable restriction text.
	 *
	 * @param string $action Rule action.
	 * @param array  $config Action config.
	 * @param string $name   Rule name.
	 * @return string
	 */
	private static function message_for( string $action, array $config, string $name ): string {
		$configured = trim( (string) ( $config['message'] ?? '' ) );

		if ( 'message' === $action ) {
			return '' !== $configured
				? $configured
				: __( 'You do not have access to this content.', 'synergy-role-manager' );
		}

		if ( '' !== $configured ) {
			return $configured;
		}

		return __( 'You do not have access to this content.', 'synergy-role-manager' );
	}

	// -----------------------------------------------------------------
	// Front-end enforcement
	// -----------------------------------------------------------------

	/**
	 * template_redirect hook: stops a restricted front-end request.
	 *
	 * @return void
	 */
	public static function enforce_frontend(): void {
		if ( ! self::should_enforce_frontend() ) {
			return;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( self::current_user_exempt() ) {
			return;
		}

		$target = self::target_for_request();
		if ( 'unknown' === ( $target['kind'] ?? '' ) ) {
			return;
		}

		$restriction = self::restriction( $target, $user_id );
		if ( null === $restriction ) {
			return;
		}

		self::render_restriction( $restriction );
	}

	/**
	 * @return bool
	 */
	private static function should_enforce_frontend(): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false; // Admin screens, AJAX and REST have their own paths.
		}
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return false; // Legitimate editorial preview must keep working.
		}
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return false;
		}
		return array() !== self::content_rules();
	}

	/**
	 * Sends the restriction response and ends the request.
	 *
	 * Front-end restrictions are rendered inside the active theme's shell
	 * (header/navigation/footer preserved) with accessible 403 markup and a
	 * plugin stylesheet. If the theme template functions are unavailable (for
	 * example in a non-theme context), the same semantic markup is returned in
	 * a self-contained document. REST requests keep their structured JSON 403
	 * response path (see filter_rest_dispatch()).
	 *
	 * @param array $restriction Restriction detail.
	 * @return void
	 */
	private static function render_restriction( array $restriction ): void {
		$redirect = (string) ( $restriction['redirect_url'] ?? '' );

		if ( 'redirect' === $restriction['action'] && '' !== $redirect && function_exists( 'wp_safe_redirect' ) ) {
			if ( function_exists( 'nocache_headers' ) ) {
				nocache_headers();
			}
			wp_safe_redirect( $redirect, 302 );
			exit;
		}

		if ( function_exists( 'nocache_headers' ) ) {
			nocache_headers();
		}
		if ( function_exists( 'status_header' ) ) {
			status_header( 403 );
		}
		if ( function_exists( 'header' ) && ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
		}

		$message = (string) $restriction['message'];
		$title   = __( 'Access restricted', 'synergy-role-manager' );
		$has_theme_shell = function_exists( 'get_header' ) && function_exists( 'get_footer' );

		if ( $has_theme_shell && function_exists( 'wp_enqueue_style' ) && defined( 'ARM_PLUGIN_URL' ) ) {
			wp_enqueue_style(
				'arm-frontend-restriction',
				ARM_PLUGIN_URL . 'assets/css/frontend-restriction.css',
				array(),
				defined( 'ARM_VERSION' ) ? ARM_VERSION : false
			);
		}

		if ( $has_theme_shell ) {
			get_header();
			echo self::restriction_markup( $title, $message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside restriction_markup().
			get_footer();
			exit;
		}

		$language_attributes = function_exists( 'get_language_attributes' )
			? trim( (string) get_language_attributes() )
			: '';
		$style_url = defined( 'ARM_PLUGIN_URL' )
			? ARM_PLUGIN_URL . 'assets/css/frontend-restriction.css'
			: '';
		$escaped_style_url = '';
		if ( '' !== $style_url ) {
			$escaped_style_url = function_exists( 'esc_url' )
				? esc_url( $style_url )
				: htmlspecialchars( $style_url, ENT_QUOTES, 'UTF-8' );
		}

		echo '<!DOCTYPE html><html' . ( '' !== $language_attributes ? ' ' . $language_attributes : '' ) . '><head>'
			. '<meta charset="utf-8" />'
			. '<meta name="viewport" content="width=device-width, initial-scale=1" />'
			. '<title>' . esc_html( $title ) . '</title>';
		if ( '' !== $escaped_style_url ) {
			echo '<link rel="stylesheet" href="' . $escaped_style_url . '" />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</head><body class="arm-restriction-standalone">'
			. self::restriction_markup( $title, $message ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside restriction_markup().
			. '</body></html>';
		exit;
	}

	/**
	 * Accessible content-region markup for a restricted front-end response.
	 *
	 * Kept separate from the theme/standalone document wrappers so the
	 * semantic structure and escaping can be unit-tested without exiting.
	 *
	 * @param string $title   Restriction heading.
	 * @param string $message Configured or default restriction message.
	 * @return string
	 */
	private static function restriction_markup( string $title, string $message ): string {
		$title_id = 'arm-restriction-title';

		return '<main id="arm-restriction" class="arm-restriction" role="main" aria-labelledby="' . esc_attr( $title_id ) . '">'
			. '<article class="arm-restriction__panel">'
			. '<p class="arm-restriction__code" aria-hidden="true">403</p>'
			. '<h1 id="' . esc_attr( $title_id ) . '" class="arm-restriction__title">' . esc_html( $title ) . '</h1>'
			. '<p class="arm-restriction__message">' . esc_html( $message ) . '</p>'
			. '</article>'
			. '</main>';
	}

	// -----------------------------------------------------------------
	// REST enforcement
	// -----------------------------------------------------------------

	/**
	 * Resolves a public URL to a post ID without letting the listing filter
	 * hide the very post being looked up.
	 *
	 * WordPress' url_to_postid() builds a secondary singular WP_Query; when a
	 * content rule hides that post, filter_listing_clauses() would remove it
	 * from that lookup and the oEmbed dispatcher would miss the restriction
	 * (surfacing a 404 instead of the rule's configured answer).
	 *
	 * @param string $url URL to resolve.
	 * @return int Post ID, or 0 when unresolved.
	 */
	private static function resolve_url_post_id( string $url ): int {
		if ( '' === $url || ! function_exists( 'url_to_postid' ) ) {
			return 0;
		}

		$previous                 = self::$loading_candidates;
		self::$loading_candidates = true;
		try {
			return (int) url_to_postid( $url );
		} finally {
			self::$loading_candidates = $previous;
		}
	}

	/**
	 * rest_pre_dispatch: refuses a restricted object or collection.
	 *
	 * @param mixed           $result  Pre-dispatch result.
	 * @param mixed           $server  REST server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function filter_rest_dispatch( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}

		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}

		if ( array() === self::content_rules() ) {
			return $result;
		}

		$route = (string) $request->get_route();

		// Reads only. Writes stay with WordPress' own capability checks
		// (edit_post/delete_post): blocking them here would break legitimate
		// editor workflows, and they cannot be reached without a capability
		// that already implies seeing the item.
		$method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return $result;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( self::current_user_exempt() ) {
			return $result;
		}

		// SRM-1115-006: explicit handling for REST read routes that expose
		// content but do not look like /wp/v2/<post-type> collections.
		if ( preg_match( '#^/wp/v2/block-renderer/[a-z0-9\-]+/[a-z0-9\-]+/?$#i', $route ) ) {
			$post_id = (int) self::request_param( $request, 'post_id', 0 );
			if ( $post_id > 0 ) {
				$target = self::target_for_post( $post_id );
				if ( 'unknown' !== (string) ( $target['kind'] ?? '' ) ) {
					$restriction = self::restriction( $target, $user_id );
					if ( null !== $restriction ) {
						return self::rest_error( $restriction );
					}
				}
			}
			return $result;
		}

		if ( preg_match( '#^/oembed/1\.0/(?:embed|proxy)/?$#i', $route ) ) {
			$url = (string) self::request_param( $request, 'url', '' );
			if ( '' !== $url && function_exists( 'url_to_postid' ) ) {
				$post_id = self::resolve_url_post_id( $url );
				if ( $post_id > 0 ) {
					$target = self::target_for_post( $post_id );
					if ( 'unknown' !== (string) ( $target['kind'] ?? '' ) ) {
						$restriction = self::restriction( $target, $user_id );
						if ( null !== $restriction ) {
							return self::rest_error( $restriction );
						}
					}
				}
			}
			return $result;
		}

		if ( preg_match( '#^/wp/v2/search/?$#i', $route ) ) {
			$search_type = strtolower( (string) self::request_param( $request, 'type', 'post' ) );
			if ( ! in_array( $search_type, array( '', 'post', 'any' ), true ) ) {
				return $result;
			}

			$subtypes = self::request_param( $request, 'subtype', array() );
			if ( is_string( $subtypes ) ) {
				$subtypes = preg_split( '/[\s,]+/', $subtypes, -1, PREG_SPLIT_NO_EMPTY );
			}
			$subtypes = array_values(
				array_filter(
					array_map( 'strval', (array) $subtypes ),
					static function ( $value ) {
						return '' !== $value;
					}
				)
			);

			$types = ( array() === $subtypes || in_array( 'any', $subtypes, true ) )
				? self::searchable_post_types()
				: $subtypes;

			foreach ( $types as $post_type ) {
				if ( '' === $post_type || 'any' === $post_type ) {
					continue;
				}
				$restriction = self::restriction( self::archive_target( (string) $post_type ), $user_id );
				if ( null !== $restriction ) {
					return self::rest_error( $restriction );
				}
			}
			return $result;
		}

		if ( preg_match( '#^/wp/v2/comments(?:/(\d+))?/?$#i', $route, $comment_matches ) ) {
			if ( ! empty( $comment_matches[1] ) ) {
				$post_id = self::comment_post_id( (int) $comment_matches[1] );
				if ( $post_id > 0 ) {
					$target = self::target_for_post( $post_id );
					if ( 'unknown' !== (string) ( $target['kind'] ?? '' ) ) {
						$restriction = self::restriction( $target, $user_id );
						if ( null !== $restriction ) {
							return self::rest_error( $restriction );
						}
					}
				}
				return $result;
			}

			$posts     = self::request_param( $request, 'post', array() );
			$post_ids  = is_array( $posts ) ? $posts : array( $posts );
			foreach ( $post_ids as $post_id ) {
				$post_id = (int) $post_id;
				if ( $post_id <= 0 ) {
					continue;
				}
				$target = self::target_for_post( $post_id );
				if ( 'unknown' === (string) ( $target['kind'] ?? '' ) ) {
					continue;
				}
				$restriction = self::restriction( $target, $user_id );
				if ( null !== $restriction ) {
					return self::rest_error( $restriction );
				}
			}
			// Without a specific post filter, comments on restricted posts are
			// removed by filter_comment_clauses() instead of refusing the
			// whole collection.
			return $result;
		}

		// Single object, its read-only sub-resources (revisions, autosaves,
		// edits) and the collection. A trailing path segment is allowed so a
		// restricted post cannot be read through /revisions or /autosaves.
		if ( ! preg_match( '#^/wp/v2/([a-z0-9_\-]+)(?:/(\d+)(?:/[a-z0-9_\-/]*)?)?/?$#i', $route, $matches ) ) {
			return $result;
		}

		$type = self::post_type_for_rest_base( (string) $matches[1] );
		if ( 'media' === (string) $matches[1] ) {
			$type = 'attachment';
		}

		// Single object.
		if ( ! empty( $matches[2] ) ) {
			$post_id = (int) $matches[2];
			$target  = self::target_for_post( $post_id );

			if ( 'unknown' === ( $target['kind'] ?? '' ) ) {
				return $result;
			}

			$restriction = self::restriction( $target, $user_id );
			if ( null !== $restriction ) {
				return self::rest_error( $restriction );
			}

			return $result;
		}

		// Collection: reads are filtered above, writes were returned already.
		$target = self::archive_target( $type );

		$restriction = self::restriction( $target, $user_id );

		if ( null !== $restriction ) {
			return self::rest_error( $restriction );
		}

		return $result;
	}

	/**
	 * Reads one request parameter from either a WP_REST_Request or a test
	 * double without assuming a particular access surface.
	 *
	 * @param mixed  $request Request.
	 * @param string $key     Parameter name.
	 * @param mixed  $default Default when absent.
	 * @return mixed
	 */
	private static function request_param( $request, string $key, $default = null ) {
		if ( is_object( $request ) ) {
			if ( method_exists( $request, 'get_param' ) ) {
				$value = $request->get_param( $key );
				if ( null !== $value ) {
					return $value;
				}
			}
			if ( $request instanceof \ArrayAccess && isset( $request[ $key ] ) ) {
				return $request[ $key ];
			}
		}
		return $default;
	}

	/**
	 * Post ID a comment belongs to (0 when unknown).
	 *
	 * @param int $comment_id Comment ID.
	 * @return int
	 */
	private static function comment_post_id( int $comment_id ): int {
		if ( $comment_id <= 0 || ! function_exists( 'get_comment' ) ) {
			return 0;
		}
		$comment = get_comment( $comment_id );
		if ( is_object( $comment ) && isset( $comment->comment_post_ID ) ) {
			return (int) $comment->comment_post_ID;
		}
		return 0;
	}

	/**
	 * Maps a REST collection segment to its post type.
	 *
	 * `/wp/v2/posts` is the REST base of the `post` type, so comparing the
	 * route segment with the rule's post-type slug would never match. The
	 * segment is resolved through `rest_base` (and the type name as a
	 * fallback). Unknown segments are returned unchanged: they simply cannot
	 * match a post-type rule.
	 *
	 * @param string $segment Route segment (for example `posts`).
	 * @return string Post type name (for example `post`).
	 */
	private static function post_type_for_rest_base( string $segment ): string {
		if ( '' === $segment || ! function_exists( 'get_post_types' ) ) {
			return $segment;
		}

		$types = get_post_types( array( 'show_in_rest' => true ), 'objects' );
		if ( ! is_array( $types ) ) {
			return $segment;
		}

		foreach ( $types as $type ) {
			if ( ! is_object( $type ) || ! isset( $type->name ) ) {
				continue;
			}
			if ( (string) $type->name === $segment ) {
				return (string) $type->name;
			}
		}

		foreach ( $types as $type ) {
			if ( ! is_object( $type ) || ! isset( $type->name ) ) {
				continue;
			}
			$rest_base = isset( $type->rest_base ) && '' !== (string) $type->rest_base
				? (string) $type->rest_base
				: (string) $type->name;
			if ( $rest_base === $segment ) {
				return (string) $type->name;
			}
		}

		return $segment;
	}

	/**
	 * @param array $restriction Restriction detail.
	 * @return \WP_Error
	 */
	private static function rest_error( array $restriction ) {
		return new \WP_Error(
			'arm_content_restricted',
			(string) $restriction['message'],
			array(
				'status'  => 403,
				'rule_id' => (int) $restriction['rule_id'],
			)
		);
	}

	// -----------------------------------------------------------------
	// Media Library
	// -----------------------------------------------------------------

	/**
	 * ajax_query_attachments_args: hides restricted attachments from the
	 * Media Library modal/grid.
	 *
	 * Only rules that address MEDIA are applied here. Item rules
	 * (target_type=post) remove exactly the listed attachment IDs.
	 *
	 * @param array $query Query args.
	 * @return array
	 */
	public static function filter_media_query_args( $query ) {
		if ( ! is_array( $query ) || array() === self::content_rules() ) {
			return $query;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( self::current_user_exempt() ) {
			return $query;
		}

		$target = array(
			'kind'        => 'archive',
			'post_id'     => 0,
			'post_type'   => 'attachment',
			'post_status' => '',
			'post_author' => null,
			'terms'       => array(),
		);

		$restriction = self::restriction( $target, $user_id );

		if ( null !== $restriction ) {
			// The whole library is withheld: an impossible ID makes an empty
			// result without touching the query's other arguments.
			$query['post__in'] = array( 0 );
			unset( $query['post__not_in'] );
			return $query;
		}

		$denied = self::denied_media_ids( $user_id );
		if ( array() !== $denied ) {
			$existing = isset( $query['post__not_in'] ) && is_array( $query['post__not_in'] )
				? array_map( 'intval', $query['post__not_in'] )
				: array();
			$query['post__not_in'] = array_values( array_unique( array_merge( $existing, $denied ) ) );
		}

		return $query;
	}

	/**
	 * Attachment IDs that item rules withhold from this user.
	 *
	 * @param int $user_id User ID.
	 * @return array<int,int>
	 */
	public static function denied_media_ids( int $user_id ): array {
		return self::denied_post_ids( $user_id, 'attachment' );
	}

	/**
	 * Post IDs that an item-level rule withholds from this subject.
	 *
	 * Only rules that name ONE item are considered (`target_type = post`, or
	 * `target_type = media` with a numeric value): those are the rules that can
	 * tell individually restricted content from everything else. Whole-archive
	 * rules are handled where the archive itself is requested.
	 *
	 * Cost: one batch look-up for every candidate post, plus one term query per
	 * taxonomy - never one query per listed row. The result is cached for the
	 * request.
	 *
	 * @param int    $user_id   User ID (0 anonymous).
	 * @param string $post_type Optional post-type filter.
	 * @return array<int,int>
	 */
	public static function denied_post_ids( int $user_id, string $post_type = '' ): array {
		$cache_key = $user_id . '|' . $post_type;
		if ( isset( self::$denied_ids[ $cache_key ] ) ) {
			return self::$denied_ids[ $cache_key ];
		}

		// Administrators are never filtered, whichever entry point asks:
		// listing filtering, media lists and the inspector share this answer.
		if ( self::subject_is_exempt( $user_id ) ) {
			self::$denied_ids[ $cache_key ] = array();
			return array();
		}

		$candidates = self::item_rule_candidates();
		if ( array() === $candidates ) {
			self::$denied_ids[ $cache_key ] = array();
			return array();
		}

		$targets = self::targets_for_ids( $candidates );
		$denied  = array();

		foreach ( $targets as $post_id => $target ) {
			if ( '' !== $post_type && (string) ( $target['post_type'] ?? '' ) !== $post_type ) {
				continue;
			}

			// Legitimate management: someone who can edit this exact post
			// keeps seeing it (an editor's block-editor request, a
			// contributor's own draft). Everyone else is filtered. SRM-1115-006:
			// check the SUPPLIED user, never the current user, so shared/
			// inspector callers evaluate the right subject.
			if ( self::subject_can_edit_post( $user_id, (int) $post_id ) ) {
				continue;
			}

			if ( null !== self::restriction( $target, $user_id ) ) {
				$denied[] = (int) $post_id;
			}
		}

		sort( $denied );
		self::$denied_ids[ $cache_key ] = $denied;

		return $denied;
	}

	/**
	 * Whether the supplied user can edit a specific post.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function subject_can_edit_post( int $user_id, int $post_id ): bool {
		if ( $user_id <= 0 || $post_id <= 0 ) {
			return false;
		}

		if ( function_exists( 'user_can' ) ) {
			return (bool) user_can( $user_id, 'edit_post', $post_id );
		}

		// Fallback for environments without user_can(): only the current
		// user's capability can be probed safely.
		if ( function_exists( 'current_user_can' ) && function_exists( 'get_current_user_id' )
			&& (int) get_current_user_id() === $user_id ) {
			return (bool) current_user_can( 'edit_post', $post_id );
		}

		return false;
	}

	/**
	 * Whether a subject is exempt from every content rule.
	 *
	 * @param int $user_id User ID (0 anonymous).
	 * @return bool
	 */
	private static function subject_is_exempt( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( function_exists( 'user_can' ) ) {
			return (bool) user_can( $user_id, 'manage_options' );
		}

		$current = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		return $current === $user_id && self::current_user_exempt();
	}

	/**
	 * IDs named by item-level content rules.
	 *
	 * @return array<int,int>
	 */
	private static function item_rule_candidates(): array {
		$ids = array();

		foreach ( self::content_rules() as $rule ) {
			$type  = (string) ( $rule['target_type'] ?? '' );
			$value = trim( (string) ( $rule['target_value'] ?? '' ) );

			if ( 'post' !== $type && 'media' !== $type ) {
				continue;
			}
			if ( ! ctype_digit( $value ) || (int) $value <= 0 ) {
				continue;
			}

			$ids[] = (int) $value;
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Targets for a batch of post IDs, with terms loaded in bulk.
	 *
	 * @param array<int,int> $ids Post IDs.
	 * @return array<int,array> Targets keyed by post ID.
	 */
	private static function targets_for_ids( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		self::$loading_candidates = true;
		$posts = array();

		try {
			// One query for every candidate (the guard above keeps this query
			// from being filtered by the very clause it is computing).
			if ( function_exists( 'get_posts' ) ) {
				$found = get_posts(
					array(
						'post__in'               => $ids,
						'post_type'              => 'any',
						'post_status'            => 'any',
						'numberposts'            => count( $ids ),
						'orderby'                => 'none',
						'suppress_filters'       => false,
						'no_found_rows'          => true,
						'update_post_term_cache' => false,
						'update_post_meta_cache' => false,
					)
				);
				foreach ( (array) $found as $post ) {
					if ( is_object( $post ) && isset( $post->ID ) ) {
						$posts[ (int) $post->ID ] = $post;
					}
				}
			}

			foreach ( $ids as $id ) {
				if ( ! isset( $posts[ $id ] ) && function_exists( 'get_post' ) ) {
					$post = get_post( $id );
					if ( is_object( $post ) ) {
						$posts[ $id ] = $post;
					}
				}
			}

			$terms = self::terms_for_posts( array_keys( $posts ) );
		} finally {
			self::$loading_candidates = false;
		}

		$targets = array();
		foreach ( $posts as $id => $post ) {
			$targets[ $id ] = self::target_from_post( $post, $terms[ $id ] ?? array() );
		}

		return $targets;
	}

	/**
	 * Terms of several posts, one query per taxonomy.
	 *
	 * @param array<int,int> $ids Post IDs.
	 * @return array<int,array<int,array{taxonomy:string,term_id:int,slug:string}>>
	 */
	private static function terms_for_posts( array $ids ): array {
		$terms = array();

		if ( array() === $ids || ! function_exists( 'get_object_taxonomies' ) ) {
			return $terms;
		}

		$taxonomies = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! is_object( $post ) ) {
				continue;
			}
			foreach ( (array) get_object_taxonomies( (string) ( $post->post_type ?? '' ) ) as $taxonomy ) {
				$taxonomies[ (string) $taxonomy ] = true;
			}
		}

		if ( array() === $taxonomies ) {
			return $terms;
		}

		$taxonomy_names = array_keys( $taxonomies );

		// Preferred: one call for all objects and taxonomies at once.
		if ( function_exists( 'wp_get_object_terms' ) ) {
			$all = wp_get_object_terms( $ids, $taxonomy_names );
			$is_error = function_exists( 'is_wp_error' ) ? is_wp_error( $all ) : false;
			if ( ! $is_error && is_array( $all ) ) {
				foreach ( $all as $term ) {
					if ( ! is_object( $term ) || ! isset( $term->term_id ) ) {
						continue;
					}
					$object_id = isset( $term->object_id ) ? (int) $term->object_id : 0;
					$taxonomy  = isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
					if ( 0 === $object_id || '' === $taxonomy ) {
						continue;
					}
					$terms[ $object_id ][] = array(
						'taxonomy' => $taxonomy,
						'term_id'  => (int) $term->term_id,
						'slug'     => isset( $term->slug ) ? (string) $term->slug : '',
					);
				}

				return $terms;
			}
		}

		// Fallback (older environments / test doubles): per-object reads.
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( is_object( $post ) ) {
				$terms[ $id ] = self::terms_for_post( $id, (string) ( $post->post_type ?? '' ) );
			}
		}

		return $terms;
	}

	// -----------------------------------------------------------------
	// Listings (archives, search, feeds, REST collections)
	// -----------------------------------------------------------------

	/**
	 * posts_clauses: removes restricted items from every listing query.
	 *
	 * Listings only: the singular main query is left alone so that a
	 * restricted item's own permalink gets the rule's configured answer
	 * (403 or redirect) from enforce_frontend().
	 *
	 * One `AND wp_posts.ID NOT IN (...)` clause keeps pagination, result
	 * counts and `include`/`exclude`/`search`/`parent` parameters correct,
	 * because WordPress' own SQL_CALC_FOUND_ROWS follow the filtered WHERE.
	 *
	 * @param array $clauses SQL clauses.
	 * @param mixed $query   WP_Query.
	 * @return array
	 */
	public static function filter_listing_clauses( $clauses, $query ) {
		if ( ! is_array( $clauses ) || ! isset( $clauses['where'] ) ) {
			return $clauses;
		}

		if ( ! self::should_filter_listing( $query ) ) {
			return $clauses;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( self::current_user_exempt() ) {
			return $clauses;
		}

		// SRM-1115-006: item rules produce explicit post IDs; whole-archive
		// post-type/taxonomy rules produce type and term exclusions. All three
		// are applied so listings reflect every content rule, not only items.
		$denied       = self::denied_post_ids( $user_id );
		$denied_types = self::denied_listing_post_types( $user_id );
		$denied_terms = self::denied_listing_taxonomy_terms( $user_id );

		if ( array() === $denied && array() === $denied_types && array() === $denied_terms ) {
			return $clauses;
		}

		global $wpdb;
		$table = isset( $wpdb->posts ) ? $wpdb->posts : ( ( isset( $wpdb->prefix ) ? $wpdb->prefix : 'wp_' ) . 'posts' );
		$where = '';

		if ( array() !== $denied ) {
			$ids    = implode( ',', array_map( 'intval', $denied ) );
			$where .= ' AND ' . $table . '.ID NOT IN (' . $ids . ')';
		}

		if ( array() !== $denied_types ) {
			$types = self::sql_string_list( $denied_types );
			if ( '' !== $types ) {
				$where .= ' AND ' . $table . '.post_type NOT IN (' . $types . ')';
			}
		}

		foreach ( $denied_terms as $spec ) {
			$where .= ' AND ' . $table . '.ID NOT IN (' . self::taxonomy_posts_subquery( $spec ) . ')';
		}

		$clauses['where'] .= $where;

		return $clauses;
	}

	/**
	 * Whole post types a subject cannot list at all.
	 *
	 * @param int $user_id User ID.
	 * @return array<int,string>
	 */
	private static function denied_listing_post_types( int $user_id ): array {
		if ( isset( self::$denied_types[ $user_id ] ) ) {
			return self::$denied_types[ $user_id ];
		}

		self::$denied_types[ $user_id ] = array();

		if ( self::subject_is_exempt( $user_id ) ) {
			return self::$denied_types[ $user_id ];
		}

		$types = array();
		foreach ( self::content_rules() as $rule ) {
			$type  = (string) ( $rule['target_type'] ?? '' );
			$value = trim( (string) ( $rule['target_value'] ?? '' ) );

			if ( 'post_type' === $type && '' !== $value ) {
				if ( null !== self::restriction( self::archive_target( $value ), $user_id ) ) {
					$types[] = $value;
				}
			} elseif ( 'media' === $type && '' === $value ) {
				if ( null !== self::restriction( self::archive_target( 'attachment' ), $user_id ) ) {
					$types[] = 'attachment';
				}
			}
		}

		$types = array_values( array_unique( $types ) );
		sort( $types );
		self::$denied_types[ $user_id ] = $types;

		return $types;
	}

	/**
	 * Taxonomy terms (or whole taxonomies, term_id = 0) a subject cannot list.
	 *
	 * @param int $user_id User ID.
	 * @return array<int,array{taxonomy:string,term_id:int}>
	 */
	private static function denied_listing_taxonomy_terms( int $user_id ): array {
		if ( isset( self::$denied_terms[ $user_id ] ) ) {
			return self::$denied_terms[ $user_id ];
		}

		self::$denied_terms[ $user_id ] = array();

		if ( self::subject_is_exempt( $user_id ) ) {
			return self::$denied_terms[ $user_id ];
		}

		$specs = array();
		foreach ( self::content_rules() as $rule ) {
			if ( 'taxonomy' !== (string) ( $rule['target_type'] ?? '' ) ) {
				continue;
			}

			$value = trim( (string) ( $rule['target_value'] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}

			$taxonomy = $value;
			$term_id  = 0;
			if ( false !== strpos( $value, ':' ) ) {
				list( $taxonomy, $term_part ) = explode( ':', $value, 2 );
				if ( ! ctype_digit( (string) $term_part ) || (int) $term_part <= 0 ) {
					continue;
				}
				$term_id = (int) $term_part;
			}
			if ( '' === $taxonomy ) {
				continue;
			}

			$target          = self::empty_archive_target( 'archive' );
			$target['terms'] = array(
				array(
					'taxonomy' => $taxonomy,
					'term_id'  => $term_id,
					'slug'     => '',
				),
			);
			// SRM-1115-006: a taxonomy archive covers the post types the
			// taxonomy is attached to, so content-type conditions evaluate on
			// the same shape as the live request target.
			$types = self::post_types_for_taxonomy( $taxonomy );
			if ( array() !== $types ) {
				$target['post_types'] = $types;
				if ( 1 === count( $types ) ) {
					$target['post_type'] = $types[0];
				}
			}

			if ( null !== self::restriction( $target, $user_id ) ) {
				$specs[ $taxonomy . ':' . $term_id ] = array(
					'taxonomy' => $taxonomy,
					'term_id'  => $term_id,
				);
			}
		}

		self::$denied_terms[ $user_id ] = array_values( $specs );

		return self::$denied_terms[ $user_id ];
	}

	/**
	 * Escapes and quotes a list of string values for an SQL IN (...) clause.
	 *
	 * @param array<int,string> $values Values.
	 * @return string
	 */
	private static function sql_string_list( array $values ): string {
		$quoted = array();
		foreach ( $values as $value ) {
			$value = (string) $value;
			if ( '' === $value ) {
				continue;
			}
			$escaped  = function_exists( 'esc_sql' ) ? esc_sql( $value ) : addslashes( $value );
			$quoted[] = "'" . $escaped . "'";
		}
		return implode( ',', $quoted );
	}

	/**
	 * Sub-select returning the IDs of posts carrying a taxonomy term.
	 *
	 * @param array{taxonomy:string,term_id:int} $spec Term spec.
	 * @return string
	 */
	private static function taxonomy_posts_subquery( array $spec ): string {
		global $wpdb;
		$prefix = isset( $wpdb->prefix ) ? $wpdb->prefix : 'wp_';
		$rel    = isset( $wpdb->term_relationships ) ? $wpdb->term_relationships : $prefix . 'term_relationships';
		$tt     = isset( $wpdb->term_taxonomy ) ? $wpdb->term_taxonomy : $prefix . 'term_taxonomy';
		$tax    = (string) ( $spec['taxonomy'] ?? '' );
		$tax    = function_exists( 'esc_sql' ) ? esc_sql( $tax ) : addslashes( $tax );

		$cond = "tt.taxonomy = '{$tax}'";
		if ( (int) ( $spec['term_id'] ?? 0 ) > 0 ) {
			$cond .= ' AND tt.term_id = ' . (int) $spec['term_id'];
		}

		return "SELECT tr.object_id FROM {$rel} tr INNER JOIN {$tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE {$cond}";
	}

	/**
	 * comments_clauses: hides comments attached to restricted posts.
	 *
	 * @param array $clauses Comment SQL clauses.
	 * @param mixed $query   WP_Comment_Query (unused).
	 * @return array
	 */
	public static function filter_comment_clauses( $clauses, $query = null ) {
		if ( ! is_array( $clauses ) || ! isset( $clauses['where'] ) ) {
			return $clauses;
		}
		if ( self::$loading_candidates ) {
			return $clauses;
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return $clauses;
		}
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return $clauses;
		}
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return $clauses;
		}
		if ( array() === self::content_rules() ) {
			return $clauses;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( self::current_user_exempt() ) {
			return $clauses;
		}

		$denied       = self::denied_post_ids( $user_id );
		$denied_types = self::denied_listing_post_types( $user_id );
		$denied_terms = self::denied_listing_taxonomy_terms( $user_id );

		if ( array() === $denied && array() === $denied_types && array() === $denied_terms ) {
			return $clauses;
		}

		global $wpdb;
		$prefix   = isset( $wpdb->prefix ) ? $wpdb->prefix : 'wp_';
		$comments = isset( $wpdb->comments ) ? $wpdb->comments : $prefix . 'comments';
		$posts    = isset( $wpdb->posts ) ? $wpdb->posts : $prefix . 'posts';

		$inner = array();
		if ( array() !== $denied ) {
			$inner[] = $posts . '.ID IN (' . implode( ',', array_map( 'intval', $denied ) ) . ')';
		}
		if ( array() !== $denied_types ) {
			$types = self::sql_string_list( $denied_types );
			if ( '' !== $types ) {
				$inner[] = $posts . '.post_type IN (' . $types . ')';
			}
		}
		foreach ( $denied_terms as $spec ) {
			$inner[] = $posts . '.ID IN (' . self::taxonomy_posts_subquery( $spec ) . ')';
		}

		if ( array() === $inner ) {
			return $clauses;
		}

		$clauses['where'] .= ' AND ' . $comments . '.comment_post_ID NOT IN (SELECT ' . $posts . '.ID FROM ' . $posts . ' WHERE ' . implode( ' OR ', $inner ) . ')';

		return $clauses;
	}

	/**
	 * Whether a query must be filtered.
	 *
	 * Never in wp-admin (management lists must keep every row), never for a
	 * preview, never for our own candidate look-up, never for the singular
	 * main query, and never when no content rule exists.
	 *
	 * @param mixed $query Query object.
	 * @return bool
	 */
	private static function should_filter_listing( $query ): bool {
		if ( self::$loading_candidates ) {
			return false;
		}
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return false;
		}

		// A singular request is not a listing. Removing the row from the main
		// query here would make WordPress answer 404 before template_redirect
		// could apply the rule's configured action, so the item's own permalink
		// stays with the front-end enforcement. Secondary singular queries
		// (not the main one) are still filtered.
		if ( ! empty( $query->is_singular ) ) {
			if ( ! method_exists( $query, 'is_main_query' ) || $query->is_main_query() ) {
				return false;
			}
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		if ( function_exists( 'is_preview' ) && is_preview() ) {
			return false;
		}
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return false;
		}

		return array() !== self::content_rules();
	}

	/**
	 * pre_get_posts: same filtering for the wp-admin upload.php list table.
	 *
	 * @param mixed $query Query.
	 * @return void
	 */
	public static function filter_media_admin_query( $query ): void {
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return;
		}
		// WP_Query accepts `post_type` as a string OR as a list, and the
		// Media Library modal really sends a list (for example
		// [ 'attachment' ]). Casting a list to string raised
		// "Array to string conversion" and made the check below fail apart
		// from each value, so the list is normalised first.
		$types = $query->get( 'post_type' );
		$types = array_map( 'strval', array_filter( (array) $types, 'is_scalar' ) );

		if ( ! in_array( 'attachment', $types, true ) ) {
			return;
		}
		if ( ! function_exists( 'is_admin' ) || ! is_admin() || array() === self::content_rules() ) {
			return;
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( self::current_user_exempt() ) {
			return;
		}

		$target = array(
			'kind'        => 'archive',
			'post_id'     => 0,
			'post_type'   => 'attachment',
			'post_status' => '',
			'post_author' => null,
			'terms'       => array(),
		);

		if ( null !== self::restriction( $target, $user_id ) ) {
			$query->set( 'post__in', array( 0 ) );
			return;
		}

		$denied = self::denied_media_ids( $user_id );
		if ( array() !== $denied ) {
			$existing = (array) $query->get( 'post__not_in' );
			$query->set( 'post__not_in', array_values( array_unique( array_merge( array_map( 'intval', $existing ), $denied ) ) ) );
		}
	}
}
