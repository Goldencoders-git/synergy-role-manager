<?php
/**
 * Phase 3.2 (P3.1-02): uninstall cleanup contract for the ownership
 * registry.
 *
 * uninstall.php must remove ALL plugin-owned option state — including the
 * ownership trust ledger (arm_owned_roles) and the schema-recovery
 * diagnostic (arm_schema_error) — on BOTH the single-site branch and the
 * per-site multisite branch. Ownership evidence surviving uninstall would
 * make roles the NEXT installation never created look owned; removing it
 * restores the "fresh install owns nothing" default.
 *
 * This is a STATIC contract check: uninstall.php executes destructive
 * DROP/DELETE statements and therefore must never run against any database
 * (especially not the shared development site) — the file is inspected
 * textually instead, which proves presence, path placement, and the
 * "no role/capability mutation" boundary.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class UninstallContractTest extends TestCase {

	/** @var string Raw uninstall.php contents. */
	private static $source;

	public static function setUpBeforeClass(): void {
		$path         = dirname( __DIR__, 2 ) . '/uninstall.php';
		self::$source = (string) file_get_contents( $path );
	}

	private function option_delete_count( string $option ): int {
		return (int) preg_match_all(
			'/delete_option\s*\(\s*\'' . preg_quote( $option, '/' ) . '\'\s*\)/',
			self::$source
		);
	}

	/**
	 * Every plugin-owned option must be deleted twice: once in the
	 * single-site section, once inside the multisite per-site loop.
	 */
	public function test_ownership_registry_and_schema_error_are_deleted_on_both_branches(): void {
		foreach ( array( 'arm_owned_roles', 'arm_schema_error' ) as $option ) {
			$this->assertGreaterThanOrEqual(
				2,
				$this->option_delete_count( $option ),
				"{$option} must be deleted in BOTH uninstall branches (single-site + multisite loop)."
			);
		}
	}

	/**
	 * The second deletion of each option must be positioned INSIDE the
	 * multisite branch (after the is_multisite() guard), not merely
	 * duplicated earlier in the file.
	 */
	public function test_multisite_branch_contains_the_cleanup_calls(): void {
		$multisite_pos = strpos( self::$source, 'is_multisite()' );
		$this->assertNotFalse( $multisite_pos, 'The multisite branch must exist in uninstall.php.' );

		$inside = substr( self::$source, $multisite_pos );
		foreach ( array( 'arm_owned_roles', 'arm_schema_error' ) as $option ) {
			$this->assertMatchesRegularExpression(
				'/delete_option\s*\(\s*\'' . preg_quote( $option, '/' ) . '\'\s*\)/',
				$inside,
				"The {$option} cleanup must also run for every site of a multisite network."
			);
		}
	}

	/**
	 * The legacy trio (db version, settings, baseline flag) must be present
	 * as well — the new cleanup adds to the existing removal list, it does
	 * not replace it.
	 */
	public function test_existing_option_cleanup_is_still_present(): void {
		foreach ( array( 'arm_db_version', 'arm_settings', 'arm_baseline_captured' ) as $option ) {
			$this->assertGreaterThanOrEqual(
				2,
				$this->option_delete_count( $option ),
				"The pre-existing {$option} cleanup must be untouched."
			);
		}
	}

	/**
	 * Boundary: uninstall removes trust EVIDENCE, never the roles or
	 * capabilities themselves. No role-mutating call may appear.
	 */
	public function test_uninstall_never_mutates_roles_or_capabilities(): void {
		$this->assertDoesNotMatchRegularExpression(
			'/\b(add_role|remove_role|add_cap|remove_cap)\s*\(/',
			self::$source,
			'uninstall.php must never create, delete, or alter roles/capabilities.'
		);
		$this->assertStringNotContainsString(
			'wp_user_roles',
			self::$source,
			'The WordPress role storage option itself must not be touched.'
		);
	}
}
