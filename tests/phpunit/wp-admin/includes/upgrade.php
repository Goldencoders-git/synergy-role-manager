<?php
/**
 * PHPUnit shim for wp-admin/includes/upgrade.php.
 *
 * The real file pulls in the whole WordPress upgrade stack; under the test
 * double we only need dbDelta() to exist as a no-op that pretends the DDL
 * succeeded. Activator::activate() calls it via Database::create_tables().
 *
 * @package AdvancedRoleManager\Tests
 */

// phpcs:ignoreFile

if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $queries ) {
		return array();
	}
}
