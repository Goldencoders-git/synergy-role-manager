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

require_once __DIR__ . '/WpShim.php';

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

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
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
		$user             = new stdClass();
		$user->ID         = 1;
		$user->user_login = 'admin';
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
		$user       = new stdClass();
		$user->ID   = $data['ID'] ?? (int) $user_id;
		$user->roles = $data['roles'] ?? array();
		return $user;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key, $single = false ) {
		return $GLOBALS['arm_test_users'][ (int) $user_id ]['meta'][ $key ] ?? '';
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		$post = $GLOBALS['arm_test_posts'][ (int) $post_id ] ?? null;
		if ( ! $post ) {
			return null;
		}
		$object              = new stdClass();
		$object->ID          = (int) $post_id;
		$object->post_author = $post['post_author'];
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
				$this->roles      = $GLOBALS['arm_test_wp_roles'] ?? array();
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

// Role Origins / Activator tests: option-store + rewrite shims so
// Activator::activate() can run under the test double.
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $GLOBALS['arm_test_options'][ $name ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		// WP-1: one-shot failure injection (same convention as the wpdb
		// fail_next flags): models a real wp_options write failure —
		// update_option() returns false and nothing is stored.
		if ( ! empty( $GLOBALS['arm_test_update_option_fail_next'] ) ) {
			unset( $GLOBALS['arm_test_update_option_fail_next'] );
			return false;
		}
		$GLOBALS['arm_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		if ( isset( $GLOBALS['arm_test_options'][ $name ] ) ) {
			return false; // WP: add_option fails silently if the option exists.
		}
		$GLOBALS['arm_test_options'][ $name ] = $value;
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
		unset( $GLOBALS['arm_test_options'][ $name ] );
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

		$widest = 0;
		if ( preg_match_all( '/\b(UNIQUE\s+)?KEY\s+(\w+)\s*\(([^)]+)\)/i', $statement, $k, PREG_SET_ORDER ) ) {
			foreach ( $k as $m2 ) {
				$bytes = 0;
				foreach ( array_map( 'trim', explode( ',', (string) $m2[3] ) ) as $col ) {
					if ( preg_match( '/(\(\d+\))$/', $col, $p ) ) {
						$bytes += (int) $p[1] * 4;
					} elseif ( preg_match( '/^(\w+)/', $col, $n ) ) {
						$bytes += ( $widths[ strtolower( $n[1] ) ] ?? 191 ) * 4;
					}
				}
				$widest = max( $widest, $bytes );
			}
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
				$GLOBALS['arm_test_indexes'][ $key ][ strtolower( $i1[2] ) ] = true;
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
		'roles' => $roles,
		'meta'  => $meta,
		'ID'    => $id,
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
	$GLOBALS['arm_test_wpdb_fail_next_insert'] = null;
	$GLOBALS['arm_test_wpdb_update_result']    = null;
	$GLOBALS['arm_test_wpdb_delete_result']    = null;
	// Role Origins: attribution/baseline stores + registered-roles fixture
	// must not leak between tests.
	$GLOBALS['arm_test_attribution_db'] = array();
	$GLOBALS['arm_test_baseline_db']    = array();
	$GLOBALS['arm_test_wp_roles']       = array();
	// WP-1: role-creation race and option-write failure flags must not leak.
	$GLOBALS['arm_test_add_role_race']           = null;
	$GLOBALS['arm_test_update_option_fail_next'] = null;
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
	// Phase 3 (AF-03): scheduled events must not leak between tests.
	$GLOBALS['arm_test_cron_events']    = array();
	// Activator: option store must not leak between tests.
	$GLOBALS['arm_test_options']        = array();
	// Schema recovery: modeled registry/failure flags + admin/cron context
	// and the Database once-per-request guard must reset per test. Default
	// registry: all six required tables exist (previous-suite behavior).
	\SynergyRoleManager\Core\Database::reset_request_state();
	$GLOBALS['arm_test_dbdelta_journal']    = array();
	$GLOBALS['arm_test_dbdelta_fail']       = array();
	$GLOBALS['arm_test_mysql_key_limit']    = null;
	$GLOBALS['arm_test_table_columns']      = array();
	$GLOBALS['arm_test_indexes']            = array();
	$GLOBALS['arm_test_is_admin']           = false;
	$GLOBALS['arm_test_doing_cron']         = false;
	test_default_existing_tables();
}

function test_set_timezone( string $tz ): void {
	$GLOBALS['arm_test_wp_timezone'] = new DateTimeZone( $tz );
}
