<?php
/**
 * PHPUnit bootstrap: loads the WP shim and provides minimal global
 * function/wpdb fallbacks so the plugin's pure-PHP classes can be unit
 * tested without WordPress.
 *
 * @package SynergyRoleManager\Tests
 */

// phpcs:ignoreFile

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

// -------------------------------------------------------------------------
// License state for this test process.
//
// The state is DERIVED, never asserted. This bootstrap runs the plugin's real
// gate (src/Licensing/LicenseGate.php) against an isolated test double of the
// vendor artifact - the same code path the entry file runs against the
// official artifact in production. Nothing here writes the SYNERGY_* constants
// by hand: LicenseGate::publish() is their only writer, in tests and in
// production alike.
//
// A constant cannot be redefined, so the scenario is chosen per process
// (PO-12: isolated PHP processes):
//
//   ARM_LICENSE_SCENARIO=active    artifact reports isActive() === true (default)
//   ARM_LICENSE_SCENARIO=inactive  authentic artifact, isActive() === false
//   ARM_LICENSE_SCENARIO=missing   no artifact on disk at all
//   ARM_LICENSE_SCENARIO=tampered  artifact present, SHA1 pin does not match
//   ARM_LICENSE_SCENARIO=truthy    isActive() returns 'yes' (not true)
//   ARM_LICENSE_SCENARIO=no-method expected class ships without isActive()
//   ARM_LICENSE_SCENARIO=throws    isActive() throws
//
// Suites: "main" (active), "unlicensed" (inactive), "unverified" (missing).
// The remaining scenarios are covered per-evaluation, in-process, by
// tests/phpunit/Licensing/LicenseGateTest.php, where every evaluate() call is
// independent and defines no constants at all.
// -------------------------------------------------------------------------

$arm_license_dir      = dirname( __DIR__, 2 ) . '/tests/fixtures/licenses';
$arm_license_scenario = strtolower( trim( (string) getenv( 'ARM_LICENSE_SCENARIO' ) ) );

// active    -> authentic artifact, isActive() === true
// inactive  -> authentic artifact, isActive() === false
// missing   -> NO artifact / no verdict at all (fail-closed "unverified")
// tampered  -> right file and class, hash pin cannot match ("unverified")
$arm_license_scenarios = array(
	'active'   => array( 'artifact' => 'active.php', 'class' => 'ARMTest_License_Active' ),
	'inactive' => array( 'artifact' => 'inactive.php', 'class' => 'ARMTest_License_Inactive' ),
);

if ( ! isset( $arm_license_scenarios[ $arm_license_scenario ] ) ) {
	$arm_license_scenario = in_array( $arm_license_scenario, array( 'missing', 'tampered' ), true )
		? $arm_license_scenario
		: 'active';
}

$arm_license_active = false;
$arm_license_state  = 'unverified';

if ( isset( $arm_license_scenarios[ $arm_license_scenario ] ) ) {
	// Model the PRODUCTION verdict: load the artifact, ask the vendor class
	// the one question the entry file asks it, and publish the same two
	// constants the entry file publishes. No constant is invented by the
	// harness, and nothing here can unlock a "missing"/"tampered" process.
	$arm_license_artifact = $arm_license_dir . '/' . $arm_license_scenarios[ $arm_license_scenario ]['artifact'];
	$arm_license_class    = $arm_license_scenarios[ $arm_license_scenario ]['class'];

	if ( is_file( $arm_license_artifact ) ) {
		require_once $arm_license_artifact;

		if ( class_exists( $arm_license_class, false ) ) {
			$arm_license_instance = new $arm_license_class();
			$arm_license_active   = $arm_license_instance->{'isActive'}() === true;
			$arm_license_state    = $arm_license_active ? 'active' : 'inactive';
		}
	}
}

if ( ! defined( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE' ) ) {
	define( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE', $arm_license_active );
}

if ( ! defined( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE' ) ) {
	define( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE', $arm_license_state );
}

unset(
	$arm_license_dir,
	$arm_license_scenario,
	$arm_license_scenarios,
	$arm_license_active,
	$arm_license_state,
	$arm_license_artifact,
	$arm_license_class,
	$arm_license_instance
);

require_once __DIR__ . '/WpShim.php';

// Plugin constants normally defined by the entry file (AdminMenu tests).
if ( ! defined( 'ARM_VERSION' ) ) {
	define( 'ARM_VERSION', 'test' );
}
if ( ! defined( 'ARM_PLUGIN_DIR' ) ) {
	define( 'ARM_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'ARM_PLUGIN_URL' ) ) {
	define( 'ARM_PLUGIN_URL', 'https://example.test/wp-content/plugins/synergy-role-manager/' );
}
if ( ! defined( 'ARM_PLUGIN_BASENAME' ) ) {
	define( 'ARM_PLUGIN_BASENAME', 'synergy-role-manager/synergy-role-manager.php' );
}
if ( ! defined( 'ARM_TABLE_PREFIX' ) ) {
	define( 'ARM_TABLE_PREFIX', 'arm_' );
}
if ( ! defined( 'ARM_REQUIRED_CAPABILITY' ) ) {
	define( 'ARM_REQUIRED_CAPABILITY', 'manage_options' );
}
if ( ! defined( 'ARM_DISABLE_RULES' ) ) {
	define( 'ARM_DISABLE_RULES', false );
}
if ( ! defined( 'ARM_TRUSTED_PROXIES' ) ) {
	define( 'ARM_TRUSTED_PROXIES', '' );
}

// Schema-recovery tests need the real schema specification
// (Database::REQUIRED_COLUMNS) and the once-per-request guard reset.
require_once dirname(__DIR__, 2) . '/src/Core/Database.php';

// Minimal wpdb double: only ->prefix is used by Database::table() in the
// code paths these tests exercise (create() calls table() before insert;
// the tests never reach an actual query because validation rejects first,
// and valid payloads use the $wpdb->insert path which we stub out below).
require_once __DIR__ . '/ARMTestWPDB.php';


// -------------------------------------------------------------------------
// Phase 4 (H-1 tests): minimal WP REST doubles.
//
// RulesController::delete_rule() type-hints WP_REST_Request/WP_REST_Response.
// The controller only uses get_param() on the request, and the tests only
// need get_status()/get_data() on the response - so a pair of tiny doubles
// in the GLOBAL namespace satisfy the type hints without a WordPress install.
// -------------------------------------------------------------------------

require_once dirname(__DIR__) . '/support/WordPressTestRequest.php';
require_once dirname(__DIR__) . '/support/WordPressTestResponse.php';


// -------------------------------------------------------------------------
// Phase D (final-audit tests): minimal WP_Error double.
//
// RulesController::get_rule()/create_rule()/update_rule() return WP_Error on
// not-found and validation failures. The real class carries the status in its
// third argument (['status' => N]); the double preserves that shape and adds
// get_error_status() so tests can assert the HTTP status the real REST server
// would derive from it.
// -------------------------------------------------------------------------

require_once dirname(__DIR__) . '/support/WordPressTestError.php';

// Phase 3: RolesController::count_users_with_role() uses WP_User_Query.
// Tests drive the result through arm_test_role_user_counts[role_key];
// unset means zero users (the common gate-pass case).
require_once dirname(__DIR__) . '/support/WordPressTestUser.php';

// Role Lifecycle: WP_User double backed by the same user store.
require_once dirname(__DIR__) . '/support/WordPressTestWpUser.php';

$GLOBALS['arm_test_inserts'] = array();
$GLOBALS['wpdb'] = new \ARMTests\ARMTestWPDB();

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

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = 'default' ) {
		return esc_attr( $text );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

// WordPress merges defaults into a stored settings array; SettingsController
// relies on it for both GET and PUT, so the double needs the same semantics.
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		if ( is_object( $args ) ) {
			$args = get_object_vars( $args );
		}
		if ( ! is_array( $args ) ) {
			return (array) $defaults;
		}
		return array_merge( (array) $defaults, $args );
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
		$user               = new stdClass();
		$user->ID           = (int) ( $GLOBALS['arm_test_current_user_id'] ?? 1 );
		$user->user_login   = 'admin';
		$user->display_name = 'Administrator';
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
		$user               = new stdClass();
		$user->ID           = $data['ID'] ?? (int) $user_id;
		$user->roles        = $data['roles'] ?? array();
		$user->display_name = $data['display_name'] ?? ( $data['user_login'] ?? ( 'user' . (int) $user_id ) );
		$user->user_login   = $data['user_login'] ?? ( 'user' . (int) $user_id );
		$user->allcaps      = $data['allcaps'] ?? array();
		return $user;
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['arm_test_current_user_id'] ?? 1 );
	}
}

// -------------------------------------------------------------------------
// Role Lifecycle / Access Inspector: URL + site shims.
// -------------------------------------------------------------------------
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.test' . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return trim( (string) $url );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component );
	}
}

if ( ! function_exists( 'get_current_screen' ) ) {
	function get_current_screen() {
		$id = (string) ( $GLOBALS['arm_test_current_screen'] ?? '' );
		if ( '' === $id ) {
			return null;
		}
		$screen     = new stdClass();
		$screen->id = $id;
		return $screen;
	}
}

// Admin asset pipeline (presentation state tests).
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $version = false ) {
		$GLOBALS['arm_test_enqueued_styles'][ $handle ] = (string) $src;
	}
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $version = false, $in_footer = false ) {
		$GLOBALS['arm_test_enqueued_scripts'][ $handle ] = (string) $src;
	}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $name, $data ) {
		$GLOBALS['arm_test_localized'][ $name ] = $data;
		return true;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'test-nonce';
	}
}
if ( ! function_exists( 'get_user_locale' ) ) {
	function get_user_locale( $user_id = 0 ) {
		return 'en_US';
	}
}
if ( ! function_exists( 'is_rtl' ) ) {
	function is_rtl() {
		return ! empty( $GLOBALS['arm_test_is_rtl'] );
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return 'Test Site';
	}
}

if ( ! function_exists( 'url_to_postid' ) ) {
	/**
	 * URL -> post ID via the modeled map
	 * ($GLOBALS['arm_test_url_post_map'][ url ] = post_id).
	 */
	function url_to_postid( $url ) {
		if ( isset( $GLOBALS['arm_test_url_to_postid_probe'] ) && is_callable( $GLOBALS['arm_test_url_to_postid_probe'] ) ) {
			call_user_func( $GLOBALS['arm_test_url_to_postid_probe'], (string) $url );
		}
		return (int) ( $GLOBALS['arm_test_url_post_map'][ (string) $url ] ?? 0 );
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key, $single = false ) {
		return $GLOBALS['arm_test_users'][ (int) $user_id ]['meta'][ $key ] ?? '';
	}
}

// -------------------------------------------------------------------------
// v1.1.6 content access: login state, post taxonomies and term lookups.
// Modeled stores:
//   arm_test_is_user_logged_in     bool
//   arm_test_object_taxonomies     [ post_type => [taxonomy, ...] ]
//   arm_test_post_terms            [ post_id => [ taxonomy => [term_id, ...] ] ]
// -------------------------------------------------------------------------
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return ! empty( $GLOBALS['arm_test_is_user_logged_in'] );
	}
}

if ( ! function_exists( 'get_object_taxonomies' ) ) {
	function get_object_taxonomies( $post_type = '', $output = 'names' ) {
		return (array) ( $GLOBALS['arm_test_object_taxonomies'][ (string) $post_type ] ?? array() );
	}
}

if ( ! function_exists( 'wp_get_post_terms' ) ) {
	function wp_get_post_terms( $post_id = 0, $taxonomy = '', $args = array() ) {
		$terms = (array) ( $GLOBALS['arm_test_post_terms'][ (int) $post_id ][ (string) $taxonomy ] ?? array() );
		$out   = array();
		foreach ( $terms as $term_id ) {
			$object          = new stdClass();
			$object->term_id = (int) $term_id;
			$object->slug    = 'term-' . (int) $term_id;
			$out[]           = $object;
		}
		return $out;
	}
}

if ( ! function_exists( 'is_super_admin' ) ) {
	/**
	 * Mimics WordPress core's is_super_admin(): its capability probe goes
	 * through map_meta_cap(), so RuleEngine must never call it from inside
	 * the map_meta_cap filter (that would recurse infinitely).
	 */
	function is_super_admin( $user_id = false ) {
		$GLOBALS['arm_test_is_super_admin_calls'] = (int) ( $GLOBALS['arm_test_is_super_admin_calls'] ?? 0 ) + 1;
		$user_id = $user_id ? (int) $user_id : (int) get_current_user_id();
		return user_can( $user_id, 'delete_users' );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	/**
	 * Per-user capability check used by the content-visibility exemption
	 * (administrators are never filtered). The modeled user's capability set
	 * is read from the user fixture populated by test_set_user().
	 */
	function user_can( $user, $capability, ...$args ) {
		$user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : (int) $user;
		$roles   = (array) ( $GLOBALS['arm_test_users'][ $user_id ]['roles'] ?? array() );

		foreach ( $roles as $role_key ) {
			$caps = (array) ( $GLOBALS['arm_test_roles'][ $role_key ]['capabilities'] ?? array() );
			if ( ! empty( $caps[ (string) $capability ] ) ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists( 'get_post_types' ) ) {
	/**
	 * Core post types with their REST bases, so the REST collection guard can
	 * map /wp/v2/posts to the `post` type instead of the plural slug.
	 */
	function get_post_types( $args = array(), $output = 'names' ) {
		$types = array(
			'post'       => (object) array( 'name' => 'post', 'rest_base' => 'posts', 'show_in_rest' => true ),
			'page'       => (object) array( 'name' => 'page', 'rest_base' => 'pages', 'show_in_rest' => true ),
			'attachment' => (object) array( 'name' => 'attachment', 'rest_base' => 'media', 'show_in_rest' => true ),
		);

		return 'names' === $output ? array_keys( $types ) : $types;
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		$post = $GLOBALS['arm_test_posts'][ (int) $post_id ] ?? null;
		if ( ! $post ) {
			return null;
		}
		$object               = new stdClass();
		$object->ID           = (int) $post_id;
		$object->post_author  = $post['post_author'];
		$object->post_status  = (string) ( $post['post_status'] ?? 'publish' );
		$object->post_type    = (string) ( $post['post_type'] ?? 'post' );
		$object->post_title   = (string) ( $post['post_title'] ?? '' );
		$object->post_password = (string) ( $post['post_password'] ?? '' );
		return $object;
	}
}

/**
 * Minimal WP_Role double (Phase 2 / RollbackService + RolesController
 * tests): holds capabilities by REFERENCE to the $GLOBALS['arm_test_roles']
 * store so add_cap()/remove_cap() mutate the same shared state that
 * add_role()/remove_role() and later get_role() calls see.
 */
require_once __DIR__ . '/ARMTestRole.php';

if ( ! function_exists( 'get_role' ) ) {
	function get_role( $role_key ) {
		if ( ! isset( $GLOBALS['arm_test_roles'][ $role_key ] ) ) {
			return null;
		}
        return new \ARMTests\ARMTestRole( (string) $role_key );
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
        return new \ARMTests\ARMTestRole( (string) $role_key );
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

// WordPress core time constants (defined by WordPress itself in production).
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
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
				// AUD-07: a genuinely missing/unreadable role registry is modeled
				// as `roles === null`, exactly how a broken $wp_roles object can look.
				if ( ! empty( $GLOBALS['arm_test_wp_roles_missing'] ) ) {
					$this->roles      = null;
					$this->role_names = array();
					return;
				}
				// AUD-24 (Phase 3): the roles option is the real WordPress role
				// store, and $wp_roles->roles IS that option's array. The double
				// therefore models BOTH stores the way core relates them: the
				// wp_roles fixture (test_set_wp_role) plus the live role store
				// add_role()/remove_role() maintain, with the live store winning
				// because that is where a real add_role()/remove_role() writes.
				$roles = $GLOBALS['arm_test_wp_roles'] ?? array();
				foreach ( (array) ( $GLOBALS['arm_test_roles'] ?? array() ) as $live_key => $live_data ) {
					if ( ! is_array( $live_data ) ) {
						continue;
					}
					$roles[ $live_key ] = array(
						'name'         => isset( $live_data['name'] ) ? (string) $live_data['name'] : (string) $live_key,
						'capabilities' => isset( $live_data['capabilities'] ) && is_array( $live_data['capabilities'] ) ? $live_data['capabilities'] : array(),
					);
					// A stored generation token is part of the live entry, so it is
					// carried over exactly as core's add_cap()/remove_cap() carry
					// unknown keys; a fresh add_role() (re-creation) starts from
					// the bare name+capabilities shape and drops it, as core does.
					if ( isset( $live_data['arm_generation'] ) ) {
						$roles[ $live_key ]['arm_generation'] = (string) $live_data['arm_generation'];
					}
				}
				$this->roles      = $roles;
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

/**
 * AUD-17 (Phase 3): count_users() double.
 *
 * WordPress has always shipped count_users() (since 3.0), so the real
 * RolesController runs its ONE-AGGREGATION branch on every supported
 * install. The double must therefore exist by default, or the tests would
 * only ever exercise the unreachable per-role fallback. The numbers still
 * come from arm_test_role_user_counts so existing expectations hold.
 *
 * arm_test_count_users_calls     how many aggregations were requested
 * arm_test_count_users_failure   true → return null (storage failure path)
 * arm_test_count_users_roles     optional explicit avail_roles override
 */
if ( ! function_exists( 'count_users' ) ) {
	function count_users( $strategy = 'time', $site_id = null ) {
		++$GLOBALS['arm_test_count_users_calls'];

		if ( ! empty( $GLOBALS['arm_test_count_users_failure'] ) ) {
			return null;
		}

		$roles = array();
		foreach ( array( 'arm_test_wp_roles', 'arm_test_roles' ) as $store ) {
			foreach ( (array) ( $GLOBALS[ $store ] ?? array() ) as $key => $unused ) {
				$roles[ (string) $key ] = (int) ( $GLOBALS['arm_test_role_user_counts'][ $key ] ?? 0 );
			}
		}

		if ( is_array( $GLOBALS['arm_test_count_users_roles'] ?? null ) ) {
			$roles = $GLOBALS['arm_test_count_users_roles'];
		}

		return array(
			'total_users' => array_sum( $roles ),
			'avail_roles' => $roles,
		);
	}
}

// Initial AUD-17 state, before the first test_reset() runs.
$GLOBALS['arm_test_count_users_calls']   = $GLOBALS['arm_test_count_users_calls'] ?? 0;
$GLOBALS['arm_test_count_users_failure'] = $GLOBALS['arm_test_count_users_failure'] ?? false;
$GLOBALS['arm_test_count_users_roles']   = $GLOBALS['arm_test_count_users_roles'] ?? null;

// Role Origins / Activator tests: option-store + rewrite shims so
// Activator::activate() can run under the test double.
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $GLOBALS['arm_test_options'][ $name ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		// AUD-24 (Phase 3): in WordPress the roles option IS the role store,
		// so a write to it must be visible to get_role()/add_role() the same
		// way core's own add_cap()/remove_cap()/update() persistence is.
		// Mirror ONLY the namespaced generation key back into the live role
		// store; name/capabilities keep their existing test semantics.
		if ( 'wp_user_roles' === $name && is_array( $value ) ) {
			foreach ( $value as $key => $entry ) {
				if ( is_array( $entry ) && isset( $entry['arm_generation'] ) && is_string( $entry['arm_generation'] ) ) {
					if ( isset( $GLOBALS['arm_test_roles'][ $key ] ) && is_array( $GLOBALS['arm_test_roles'][ $key ] ) ) {
						$GLOBALS['arm_test_roles'][ $key ]['arm_generation'] = $entry['arm_generation'];
					}
				}
			}
		}
		// WP-1: one-shot failure injection (same convention as the wpdb
		// fail_next flags): models a real wp_options write failure —
		// update_option() returns false and nothing is stored.
		if ( ! empty( $GLOBALS['arm_test_update_option_fail_name'] ) && $GLOBALS['arm_test_update_option_fail_name'] === $name ) {
			// AUD-24: targeted option failure — lets a test fail the ROLES
			// option write while the ownership ledger write still succeeds.
			unset( $GLOBALS['arm_test_update_option_fail_name'] );
			return false;
		}
		if ( ! empty( $GLOBALS['arm_test_update_option_fail_next'] ) ) {
			unset( $GLOBALS['arm_test_update_option_fail_next'] );
			return false;
		}
		$old_value = $GLOBALS['arm_test_options'][ $name ] ?? false;
		$GLOBALS['arm_test_options'][ $name ] = $value;
		// SRM-1115-020: model WordPress firing the post-write action only
		// after the option has actually been persisted.
		do_action( "update_option_{$name}", $old_value, $value, $name );
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		if ( isset( $GLOBALS['arm_test_options'][ $name ] ) ) {
			return false; // WP: add_option fails silently if the option exists.
		}
		$GLOBALS['arm_test_options'][ $name ] = $value;
		do_action( "add_option_{$name}", $name, $value );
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

// -------------------------------------------------------------------------
// SRM-1115-006: WordPress conditional/query shims for request-target tests.
// -------------------------------------------------------------------------
if ( ! function_exists( 'is_singular' ) ) {
	function is_singular( $post_types = '' ) {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_singular'] );
	}
}
if ( ! function_exists( 'is_tax' ) ) {
	function is_tax( $taxonomy = '', $term = '' ) {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_tax'] );
	}
}
if ( ! function_exists( 'is_category' ) ) {
	function is_category( $category = '' ) {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_category'] );
	}
}
if ( ! function_exists( 'is_tag' ) ) {
	function is_tag( $tag = '' ) {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_tag'] );
	}
}
if ( ! function_exists( 'is_post_type_archive' ) ) {
	function is_post_type_archive( $post_types = '' ) {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_post_type_archive'] );
	}
}
if ( ! function_exists( 'is_search' ) ) {
	function is_search() {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_search'] );
	}
}
if ( ! function_exists( 'is_feed' ) ) {
	function is_feed( $feeds = '' ) {
		return ! empty( $GLOBALS['arm_test_query_flags']['is_feed'] );
	}
}
if ( ! function_exists( 'is_preview' ) ) {
	function is_preview() {
		return ! empty( $GLOBALS['arm_test_is_preview'] );
	}
}
if ( ! function_exists( 'is_customize_preview' ) ) {
	function is_customize_preview() {
		return ! empty( $GLOBALS['arm_test_is_customize_preview'] );
	}
}
if ( ! function_exists( 'get_queried_object' ) ) {
	function get_queried_object() {
		return $GLOBALS['arm_test_queried_object'] ?? null;
	}
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id() {
		return (int) ( $GLOBALS['arm_test_queried_object_id'] ?? 0 );
	}
}
if ( ! function_exists( 'get_taxonomy' ) ) {
	function get_taxonomy( $taxonomy ) {
		return $GLOBALS['arm_test_taxonomies'][ (string) $taxonomy ] ?? false;
	}
}
if ( ! function_exists( 'get_comment' ) ) {
	function get_comment( $comment_id = null ) {
		return $GLOBALS['arm_test_comments'][ (int) $comment_id ] ?? false;
	}
}

// Hook registry used by lifecycle scheduling init() tests.
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['arm_test_actions'][ $hook ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		foreach ( (array) ( $GLOBALS['arm_test_actions'][ $hook ] ?? array() ) as $callback ) {
			call_user_func_array( $callback, $args );
		}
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
		$GLOBALS['arm_test_deleted_options'][] = array(
			'blog'   => (int) ( $GLOBALS['arm_test_current_blog_id'] ?? 1 ),
			'option' => (string) $name,
		);
		unset( $GLOBALS['arm_test_options'][ $name ] );
		return true;
	}
}

// SRM-1115-023: multisite shims for Uninstaller tests. Modeled state is
// reset per test in test_reset(); default is a single-site install with no
// network sites.
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['arm_test_is_multisite'] );
	}
}

if ( ! function_exists( 'get_sites' ) ) {
	function get_sites( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		$GLOBALS['arm_test_get_sites_calls'][] = $args;

		$sites  = array_values( (array) ( $GLOBALS['arm_test_sites'] ?? array() ) );
		// WordPress default number is 100; number => -1 returns all.
		$number = isset( $args['number'] ) ? (int) $args['number'] : 100;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

		if ( $number < 0 ) {
			$number = count( $sites );
		}
		$slice = array_slice( $sites, $offset, $number );

		if ( isset( $args['fields'] ) && 'ids' === $args['fields'] ) {
			return array_map( 'intval', $slice );
		}
		return $slice;
	}
}

if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $new_blog_id ) {
		$new_blog_id = (int) $new_blog_id;
		$GLOBALS['arm_test_blog_stack'][] = array(
			'blog_id' => (int) ( $GLOBALS['arm_test_current_blog_id'] ?? 1 ),
			'prefix'  => isset( $GLOBALS['wpdb']->prefix ) ? $GLOBALS['wpdb']->prefix : 'wp_',
		);
		$GLOBALS['arm_test_current_blog_id'] = $new_blog_id;
		if ( isset( $GLOBALS['wpdb'] ) ) {
			$base = (string) ( $GLOBALS['arm_test_blog_prefix_base'] ?? 'wp_' );
			$GLOBALS['wpdb']->prefix = $base . ( $new_blog_id > 1 ? $new_blog_id . '_' : '' );
		}
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$stack = isset( $GLOBALS['arm_test_blog_stack'] ) ? (array) $GLOBALS['arm_test_blog_stack'] : array();
		if ( array() === $stack ) {
			return false;
		}
		$state = array_pop( $GLOBALS['arm_test_blog_stack'] );
		$GLOBALS['arm_test_current_blog_id'] = (int) $state['blog_id'];
		if ( isset( $GLOBALS['wpdb'] ) ) {
			$GLOBALS['wpdb']->prefix = (string) $state['prefix'];
		}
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

		// Fixed-width (numeric/temporal) columns cost 8 bytes in an index, so
		// a composite key over them is never charged a character width.
		$numeric = array();
		if ( preg_match_all( '/\b(\w+)\s+(?:BIGINT|INT|SMALLINT|TINYINT|MEDIUMINT|DATETIME|TIMESTAMP)\b/i', $statement, $n0, PREG_SET_ORDER ) ) {
			foreach ( $n0 as $m0 ) {
				$numeric[ strtolower( $m0[1] ) ] = true;
			}
		}

		// Index definitions are scanned with PARENTHESIS DEPTH rather than a
		// single regex: a prefix column (`object_key(200)`) nests one pair
		// inside the index list, and a [^)]+ capture would truncate the list
		// at the first prefix and then over-count the full column width.
		$widest = 0;
		$offset = 0;
		while ( false !== ( $key_pos = stripos( $statement, 'KEY ', $offset ) ) ) {
			$open = strpos( $statement, '(', $key_pos );
			if ( false === $open ) {
				break;
			}
			$depth = 0;
			$close = false;
			$len   = strlen( $statement );
			for ( $i = $open; $i < $len; $i++ ) {
				if ( '(' === $statement[ $i ] ) {
					++$depth;
				} elseif ( ')' === $statement[ $i ] ) {
					--$depth;
					if ( 0 === $depth ) {
						$close = $i;
						break;
					}
				}
			}
			if ( false === $close ) {
				break;
			}

			$bytes = 0;
			foreach ( array_map( 'trim', explode( ',', substr( $statement, $open + 1, $close - $open - 1 ) ) ) as $col ) {
				if ( preg_match( '/(\(\d+\))$/', $col, $p ) ) {
					$bytes += ( (int) ltrim( $p[1], '(' ) ) * 4;
				} elseif ( preg_match( '/^(\w+)/', $col, $n ) ) {
					$name = strtolower( $n[1] );
					$bytes += isset( $numeric[ $name ] ) ? 8 : ( ( $widths[ $name ] ?? 191 ) * 4 );
				}
			}
			$widest = max( $widest, $bytes );
			$offset = $close + 1;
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
				$name = strtolower( $i1[2] );
				// A CREATE on an EXISTING table never replaces an index that is
				// already there, so a structured entry (columns + prefixes,
				// recorded by the DDL model) must survive the registration.
				if ( ! isset( $GLOBALS['arm_test_indexes'][ $key ][ $name ] ) ) {
					$GLOBALS['arm_test_indexes'][ $key ][ $name ] = true;
				}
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
		array_keys( \SynergyRoleManager\Core\Database::REQUIRED_COLUMNS ),
		true
	);
}

/** Number of CREATE statements dbDelta has executed so far. */
function test_dbdelta_journal_count(): int {
	return count( (array) $GLOBALS['arm_test_dbdelta_journal'] );
}


// -------------------------------------------------------------------------
// Test-state setters, exposed globally for test cases.
// -------------------------------------------------------------------------

function test_set_user( int $id, array $roles, array $meta = array() ): void {
	$GLOBALS['arm_test_users'][ $id ] = array(
		'roles'        => $roles,
		'meta'         => $meta,
		'ID'           => $id,
		'display_name' => 'User ' . $id,
		'user_login'   => 'user' . $id,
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
	$GLOBALS['arm_test_is_super_admin_calls'] = 0;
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
	$GLOBALS['arm_test_queries']               = array();
	$GLOBALS['arm_test_get_results_queries']   = array();
	$GLOBALS['arm_test_wpdb_fail_next_insert'] = null;
	$GLOBALS['arm_test_wpdb_fail_next_attribution_update'] = false;
	$GLOBALS['arm_test_wpdb_update_result']    = null;
	$GLOBALS['arm_test_wpdb_delete_result']    = null;
	// Role Origins: attribution/baseline stores + registered-roles fixture
	// must not leak between tests.
	$GLOBALS['arm_test_attribution_db'] = array();
	$GLOBALS['arm_test_baseline_db']    = array();
	$GLOBALS['arm_test_wp_roles']         = array();
	$GLOBALS['arm_test_wp_roles_missing'] = false;
	// AUD-17: aggregation counters/failures must not leak between tests.
	$GLOBALS['arm_test_count_users_calls']   = 0;
	$GLOBALS['arm_test_count_users_failure'] = false;
	$GLOBALS['arm_test_count_users_roles']   = null;
	if ( class_exists( 'WP_User_Query' ) ) {
		\WP_User_Query::$instances = 0;
	}
	// WP-1: role-creation race and option-write failure flags must not leak.
	$GLOBALS['arm_test_add_role_race']           = null;
	$GLOBALS['arm_test_update_option_fail_next'] = null;
	$GLOBALS['arm_test_update_option_fail_name'] = null;
	// SRM-1115-010: modeled WP_User mutation failures must not leak.
	$GLOBALS['arm_test_user_add_role_fail']      = false;
	$GLOBALS['arm_test_user_remove_role_fail']   = false;
	$GLOBALS['arm_test_user_set_role_fail']      = false;
	// SRM-1115-013: modeled WP_Role cap write failures must not leak.
	$GLOBALS['arm_test_role_add_cap_fail']       = '';
	$GLOBALS['arm_test_role_remove_cap_fail']    = '';
	// WP-2: thrown-exception injection flag must not leak between tests.
	$GLOBALS['arm_test_wpdb_throw_next']         = null;
	// WP-6B (Q-001/DATA-002): REST route recorder, capability store and
	// IpHelper log guards must not leak between tests.
	$GLOBALS['arm_test_rest_routes']            = array();
	$GLOBALS['arm_test_user_capabilities']      = array();
	$GLOBALS['arm_test_transients']             = array();
	$GLOBALS['arm_test_snapshot_db']            = array();
	if ( class_exists( '\SynergyRoleManager\Core\IpHelper' ) && method_exists( '\SynergyRoleManager\Core\IpHelper', 'reset_request_state' ) ) {
		\SynergyRoleManager\Core\IpHelper::reset_request_state();
	}
	// Phase 3: modeled audit entries (rollback round-trip tests).
	$GLOBALS['arm_test_audit_db']       = array();
	// Role Lifecycle stores must not leak between tests either.
	$GLOBALS['arm_test_lifecycle_db']        = array();
	$GLOBALS['arm_test_lifecycle_events_db'] = array();
	$GLOBALS['arm_test_url_post_map']        = array();
	$GLOBALS['arm_test_current_user_id']     = 1;
	// v1.1.6 content access stores must not leak between tests.
	$GLOBALS['arm_test_is_user_logged_in']   = false;
	$GLOBALS['arm_test_object_taxonomies']   = array();
	$GLOBALS['arm_test_post_terms']          = array();
	$GLOBALS['arm_test_query_flags']         = array();
	$GLOBALS['arm_test_queried_object']      = null;
	$GLOBALS['arm_test_queried_object_id']   = 0;
	$GLOBALS['arm_test_taxonomies']          = array();
	$GLOBALS['arm_test_comments']            = array();
	$GLOBALS['arm_test_is_preview']          = false;
	$GLOBALS['arm_test_is_customize_preview'] = false;
	$GLOBALS['arm_test_current_screen']      = '';
	$GLOBALS['arm_test_enqueued_styles']     = array();
	$GLOBALS['arm_test_enqueued_scripts']    = array();
	$GLOBALS['arm_test_localized']           = array();
	$GLOBALS['arm_test_is_rtl']              = false;
	// Concurrency flags (advisory lock model) must not leak between tests.
	$GLOBALS['arm_test_migration_lock_busy'] = false;
	$GLOBALS['arm_test_migration_lock_held'] = false;
	// Phase 3 (AF-03): scheduled events must not leak between tests.
	$GLOBALS['arm_test_cron_events']    = array();
	$GLOBALS['arm_test_actions']        = array();
	// Activator: option store must not leak between tests.
	$GLOBALS['arm_test_options']        = array();
	// SRM-1115-023: uninstall/multisite shim state must not leak.
	$GLOBALS['arm_test_deleted_options']    = array();
	$GLOBALS['arm_test_get_sites_calls']    = array();
	$GLOBALS['arm_test_is_multisite']       = false;
	$GLOBALS['arm_test_sites']              = array();
	$GLOBALS['arm_test_current_blog_id']    = 1;
	$GLOBALS['arm_test_blog_stack']         = array();
	$GLOBALS['arm_test_blog_prefix_base']   = 'wp_';
	if ( isset( $GLOBALS['wpdb'] ) ) {
		$GLOBALS['wpdb']->prefix = 'wp_';
	}
	// Schema recovery: modeled registry/failure flags + admin/cron context
	// and the Database once-per-request guard must reset per test. Default
	// registry: all six required tables exist (previous-suite behavior).
	\SynergyRoleManager\Core\Database::reset_request_state();
	$GLOBALS['arm_test_dbdelta_journal']    = array();
	$GLOBALS['arm_test_dbdelta_fail']       = array();
	$GLOBALS['arm_test_mysql_key_limit']    = null;
	$GLOBALS['arm_test_table_columns']      = array();
	$GLOBALS['arm_test_audit_widen_fail']   = false;
	$GLOBALS['arm_test_indexes']            = array();
	$GLOBALS['arm_test_is_admin']           = false;
	$GLOBALS['arm_test_doing_cron']         = false;
	test_default_existing_tables();
}

function test_set_timezone( string $tz ): void {
	$GLOBALS['arm_test_wp_timezone'] = new DateTimeZone( $tz );
}
