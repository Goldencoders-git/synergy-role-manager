<?php
/**
 * WordPress test shim: global state + constants. Function shims live in
 * bootstrap.php (single definition point to avoid redeclaration).
 *
 * @package SynergyRoleManager\Tests
 */

// phpcs:ignoreFile

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

if ( ! defined( 'ARM_TABLE_PREFIX' ) ) {
	define( 'ARM_TABLE_PREFIX', 'arm_' );
}

if ( ! defined( 'ARM_PLUGIN_DIR' ) ) {
	define( 'ARM_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}

if ( ! defined( 'ARM_DISABLE_RULES' ) ) {
	define( 'ARM_DISABLE_RULES', false );
}

if ( ! defined( 'ARM_TRUSTED_PROXIES' ) ) {
	define( 'ARM_TRUSTED_PROXIES', '' );
}

if ( ! defined( 'ARM_REQUIRED_CAPABILITY' ) ) {
	define( 'ARM_REQUIRED_CAPABILITY', 'manage_options' );
}

$GLOBALS['arm_test_users']        = array();
$GLOBALS['arm_test_posts']        = array();
$GLOBALS['arm_test_roles']        = array();
$GLOBALS['arm_test_wp_timezone']  = null;
$GLOBALS['arm_test_filters']      = array();
$GLOBALS['arm_test_query_flags']  = array();
$GLOBALS['arm_test_queried_object'] = null;
$GLOBALS['arm_test_queried_object_id'] = 0;
$GLOBALS['arm_test_taxonomies']   = array();
$GLOBALS['arm_test_comments']     = array();
$GLOBALS['arm_test_is_preview']   = false;
$GLOBALS['arm_test_is_customize_preview'] = false;
