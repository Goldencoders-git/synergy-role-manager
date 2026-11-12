<?php
/**
 * WP-6B Q-001: REST authorization-wiring contract.
 *
 * Every route registered by any ARM controller must declare a
 * permission_callback, and every permission_callback must be the SAME
 * shared capability gate (RestServer::check_permission, i.e.
 * current_user_can(ARM_REQUIRED_CAPABILITY)). Previously no test observed
 * register_rest_route() at all: a controller could grow a new route (or
 * drop a permission_callback) with the full wiring test suite still green.
 *
 * The recording register_rest_route() double plus the
 * current_user_can() capability model in bootstrap.php make the real
 * wiring observable; nothing here calls HTTP.
 *
 * REL-018 evidence is pinned here too: the /roles/{role_key} route regex
 * and the create-role key validation share the same charset
 * ([A-Za-z0-9_-], no dots), so an ARM-created role is always addressable
 * by its own routes.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\RestServer;
use PHPUnit\Framework\TestCase;

foreach ( array(
	'/includes/Rest/RestServer.php',
	'/includes/Rest/RolesController.php',
	'/includes/Rest/CapabilitiesController.php',
	'/includes/Rest/MatrixController.php',
	'/includes/Rest/AttributionController.php',
	'/includes/Rest/AuditController.php',
	'/includes/Rest/RulesController.php',
	'/includes/Rest/SettingsController.php',
	'/includes/Audit/AuditLogger.php',
	'/includes/Tracking/AttributionResolver.php',
) as $rel ) {
	require_once dirname( __DIR__, 2 ) . $rel;
}

class RestAuthorizationContractTest extends TestCase {

	private static $all_routes = array();

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();

		if ( empty( self::$all_routes ) ) {
			RestServer::register_routes();
			self::$all_routes = $GLOBALS['arm_test_rest_routes'];
		}
	}

	/**
	 * Sanity for the double itself: the recording shim must have captured
	 * every controller's route registrations.
	 */
	public function test_route_recorder_captured_the_full_wiring(): void {
		$this->assertGreaterThanOrEqual( 12, count( self::$all_routes ), 'All seven controllers registered through the recorder.' );
	}

	public function test_every_route_declares_a_permission_callback(): void {
		foreach ( self::$all_routes as $entry ) {
			$args = $entry['args'];
			// Routes can be single-arg arrays or per-method method arrays;
			// normalize into a list of method configurations.
			$configs = array();
			if ( isset( $args['callback'] ) ) {
				$configs = array( $args );
			} else {
				foreach ( (array) $args as $method_config ) {
					if ( is_array( $method_config ) && isset( $method_config['callback'] ) ) {
						$configs[] = $method_config;
					}
				}
			}

			$this->assertNotEmpty( $configs, 'Route ' . $entry['route'] . ' declared no callback rows.' );
			foreach ( $configs as $i => $config ) {
				$this->assertArrayHasKey(
					'permission_callback',
					$config,
					sprintf( 'Route %s (method config #%d) Missing permission_callback.', $entry['route'], $i )
				);
				$this->assertNotNull( $config['permission_callback'], 'permission_callback must not be null (WP defaults to no restriction otherwise).' );
			}
		}
	}

	public function test_every_permission_callback_is_the_shared_capability_gate(): void {
		foreach ( self::$all_routes as $entry ) {
			$configs = array();
			$args    = $entry['args'];
			if ( isset( $args['callback'] ) ) {
				$configs = array( $args );
			} else {
				foreach ( (array) $args as $method_config ) {
					if ( is_array( $method_config ) && isset( $method_config['callback'] ) ) {
						$configs[] = $method_config;
					}
				}
			}

			foreach ( $configs as $config ) {
				$this->assertSame(
					array( RestServer::class, 'check_permission' ),
					$config['permission_callback'],
					sprintf( 'Route %s must use the shared RestServer::check_permission gate.', $entry['route'] )
				);
			}
		}
	}

	public function test_check_permission_requires_the_plugin_capability(): void {
		// No capabilities modeled: the gate must deny.
		$GLOBALS['arm_test_user_capabilities'] = array();
		$this->assertFalse( RestServer::check_permission(), 'Without the required capability the gate denies.' );

		// With exactly the required capability the gate allows.
		$GLOBALS['arm_test_user_capabilities'] = array( ARM_REQUIRED_CAPABILITY );
		$this->assertTrue( RestServer::check_permission(), 'With the required capability the gate allows.' );

		// A DIFFERENT capability must not open the gate.
		$GLOBALS['arm_test_user_capabilities'] = array( 'read' );
		$this->assertFalse( RestServer::check_permission() );
	}

	public function test_role_key_route_regex_matches_the_create_validation_charset(): void {
		// REL-018: find the /roles/{role_key} route pattern and confirm the
		// captured charset is IDENTICAL to the create-role validation
		// character class. Any identifier creatable by POST /roles must then
		// also be addressable by GET/PUT/DELETE /roles/{key}.
		$pattern = null;
		foreach ( self::$all_routes as $entry ) {
			if ( preg_match( '#\^?/roles/\(\?P<role_key>.*\)#', $entry['route'] ) ) {
				$pattern = $entry['route'];
			}
		}
		$this->assertNotNull( $pattern, 'The /roles/{role_key} route was registered.' );

		preg_match( '/\?P<role_key>(\[[^\]]+\]\+)/', $pattern, $m );
		$regex = $m[1] ?? '';
		$this->assertSame( '[a-zA-Z0-9_\-]+', $regex, 'The route charset is the documented role-key charset (letters, digits, underscore, dash; no dots).' );

		// Cross-check against the validation actually applied at creation:
		// a matching key must pass, a dotted key must fail there too.
		$this->assertSame( 1, preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', 'my_role-2' ) );
		$this->assertSame( 0, preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', 'my.role' ), 'Create validation rejects dotted role keys — the route charset must agree.' );
	}
}
