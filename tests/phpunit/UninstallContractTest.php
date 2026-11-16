<?php
/**
 * AUD-20 (corrected): uninstall cleanup contract.
 *
 * Owner requirement: uninstall must preserve BOTH
 *   - the roles and capabilities themselves, and
 *   - the ownership/adoption evidence that distinguishes a plugin-created
 *     role from an adopted or externally managed one.
 *
 * Roles and capabilities outlive an uninstall (WordPress keeps them in the
 * roles option), so the ledger that records which of them this plugin
 * created is the ONLY remaining evidence of that distinction. Deleting it
 * would destroy evidence that cannot be reconstructed and would leave the
 * surviving roles unattributable after a reinstall.
 *
 * What uninstall may still remove: the plugin's own tables, its ordinary
 * configuration options, and transient diagnostic state.
 *
 * This is a STATIC contract check: uninstall.php executes destructive
 * DROP/DELETE statements and therefore must never run against any database
 * (especially not the shared development site) — the file is inspected
 * textually instead, which proves presence, path placement, and the
 * "no role/capability mutation" boundary.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\OwnedRoleRegistry;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';

class UninstallContractTest extends TestCase {

	/** @var string Raw uninstall.php contents. */
	private static $source;

	public static function setUpBeforeClass(): void {
		$path         = dirname( __DIR__, 2 ) . '/uninstall.php';
		self::$source = (string) file_get_contents( $path );
	}

	protected function setUp(): void {
		test_reset();
	}

	private function option_delete_count( string $option ): int {
		return (int) preg_match_all(
			'/delete_option\s*\(\s*\'' . preg_quote( $option, '/' ) . '\'\s*\)/',
			self::$source
		);
	}

	/**
	 * AUD-20: the ownership ledger is EVIDENCE, not configuration. It must
	 * survive uninstall on both the single-site and multisite paths.
	 */
	public function test_ownership_ledger_is_never_deleted(): void {
		$this->assertSame(
			0,
			$this->option_delete_count( 'arm_owned_roles' ),
			'uninstall.php must never delete the ownership/adoption ledger (AUD-20).'
		);
		$this->assertDoesNotMatchRegularExpression(
			'/\b(delete_option|update_option)\s*\(\s*[\'"]arm_owned_roles[\'"]/',
			self::$source,
			'No uninstall path may overwrite or delete the ownership ledger.'
		);
	}

	/**
	 * AUD-20: the ledger survives a reinstall, so the roles it recorded are
	 * still attributable and are still treated as plugin-owned.
	 */
	public function test_ownership_evidence_survives_the_uninstall_reinstall_cycle(): void {
		// Lifecycle: ARM creates the role, then the plugin is uninstalled.
		add_role( 'arm_vendor', 'ARM Vendor', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_vendor', 'ARM Vendor' );

		$ledger_before_uninstall = $GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ];

		// Uninstall deletes configuration + transient diagnostics, never the
		// ledger and never the role (asserted statically above/below). Model
		// exactly that: only the other options disappear.
		unset( $GLOBALS['arm_test_options']['arm_db_version'] );
		unset( $GLOBALS['arm_test_options']['arm_settings'] );
		unset( $GLOBALS['arm_test_options']['arm_schema_error'] );

		$this->assertSame(
			$ledger_before_uninstall,
			$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] ?? null,
			'The ownership evidence is byte-for-byte intact after uninstall.'
		);
		$this->assertArrayHasKey( 'arm_vendor', $GLOBALS['arm_test_roles'], 'The role itself survives uninstall.' );

		// Reinstall: the preserved ledger still proves the plugin created it.
		$this->assertTrue(
			OwnedRoleRegistry::owns( 'arm_vendor' ),
			'After reinstall the preserved evidence still identifies the plugin-created role.'
		);
		$this->assertFalse(
			OwnedRoleRegistry::owns( 'externally_managed' ),
			'A role the plugin never created is still not owned after a reinstall.'
		);
	}

	/**
	 * AUD-20: adopted and externally managed roles are never claimed by the
	 * preserved ledger — it proves only what the plugin actually created.
	 */
	public function test_preserved_ledger_never_claims_adopted_or_external_roles(): void {
		// A pre-existing (adopted) role and an externally created one exist
		// in WordPress; neither was registered by ARM.
		add_role( 'existing_shop_manager', 'Shop Manager', array( 'read' => true ) );
		add_role( 'external_plugin_role', 'External', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_made', 'ARM Made' );

		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_made' ) );
		$this->assertFalse( OwnedRoleRegistry::owns( 'existing_shop_manager' ), 'An adopted role is not plugin-owned evidence.' );
		$this->assertFalse( OwnedRoleRegistry::owns( 'external_plugin_role' ), 'An externally managed role is not plugin-owned evidence.' );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'existing_shop_manager' ) );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'external_plugin_role' ) );
	}

	/**
	 * Transient diagnostic state is still cleaned up on both branches.
	 */
	public function test_transient_diagnostic_state_is_removed_on_both_branches(): void {
		$this->assertGreaterThanOrEqual(
			2,
			$this->option_delete_count( 'arm_schema_error' ),
			'arm_schema_error must be deleted in BOTH uninstall branches (single-site + multisite loop).'
		);
	}

	/**
	 * The second deletion of each cleaned option must be positioned INSIDE
	 * the multisite branch (after the is_multisite() guard), not merely
	 * duplicated earlier in the file.
	 */
	public function test_multisite_branch_contains_the_cleanup_calls(): void {
		$multisite_pos = strpos( self::$source, 'is_multisite()' );
		$this->assertNotFalse( $multisite_pos, 'The multisite branch must exist in uninstall.php.' );

		$inside = substr( self::$source, $multisite_pos );
		$this->assertMatchesRegularExpression(
			'/delete_option\s*\(\s*\'arm_schema_error\'\s*\)/',
			$inside,
			'The diagnostic cleanup must also run for every site of a multisite network.'
		);
		$this->assertDoesNotMatchRegularExpression(
			'/delete_option\s*\(\s*\'arm_owned_roles\'\s*\)/',
			$inside,
			'No multisite site may lose its ownership evidence either.'
		);
	}

	/**
	 * The legacy trio (db version, settings, baseline flag) must be present
	 * as well — the corrected cleanup adds to the existing removal list, it
	 * does not replace it.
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
	 * AUD-20 (Phase 3): the three ownership categories must still be
	 * distinguishable by the PRESERVED records after an uninstall/reinstall
	 * cycle — not merely "the ledger option still exists".
	 *
	 *  - plugin-created: ledger lease + the generation token in the role's own
	 *    entry (both survive, because uninstall never touches either);
	 *  - pre-existing (adopted): no lease, and the plugin has no adoption path
	 *    at all (see RoleCreateOwnershipContractTest), so there is nothing to
	 *    preserve and nothing is claimed;
	 *  - external: no lease, no token, never claimed.
	 *
	 * The uninstall step is MODELLED (its file is never executed — it issues
	 * DROP TABLE); the static assertions above prove which options it does and
	 * does not touch.
	 */
	public function test_preserved_evidence_distinguishes_all_three_categories_after_reinstall(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';

		// 1) Plugin-created role: registered at creation + provable generation.
		add_role( 'arm_created_by_plugin', 'Plugin Created', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_created_by_plugin', 'Plugin Created' );
		$token = OwnedRoleRegistry::establish_generation( 'arm_created_by_plugin' );
		$this->assertNotNull( $token, 'Precondition: the created role has a provable generation.' );

		// 2) Pre-existing role the plugin never adopted, and 3) external role.
		add_role( 'existing_shop_manager', 'Shop Manager', array( 'read' => true ) );
		add_role( 'external_plugin_role', 'External', array( 'read' => true ) );

		// --- uninstall: tables + configuration + diagnostics go, roles and
		// the ledger stay (asserted statically by the tests above).
		unset( $GLOBALS['arm_test_options']['arm_db_version'] );
		unset( $GLOBALS['arm_test_options']['arm_settings'] );
		unset( $GLOBALS['arm_test_options']['arm_baseline_captured'] );
		unset( $GLOBALS['arm_test_options']['arm_schema_error'] );

		// --- reinstall: the preserved evidence is unchanged and still correct.
		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_created_by_plugin' ), 'Still owned after reinstall.' );
		$this->assertSame( $token, OwnedRoleRegistry::current_generation( 'arm_created_by_plugin' ), 'The role entry still carries its token (uninstall never rewrote the roles option).' );
		$this->assertSame( $token, OwnedRoleRegistry::recorded_generation( 'arm_created_by_plugin' ), 'The ledger still records the SAME generation.' );

		$this->assertFalse( OwnedRoleRegistry::owns( 'existing_shop_manager' ), 'A pre-existing role is not plugin-owned evidence.' );
		$this->assertNull( OwnedRoleRegistry::current_generation( 'existing_shop_manager' ), 'A never-adopted role has no token.' );

		$this->assertFalse( OwnedRoleRegistry::owns( 'external_plugin_role' ), 'An external role is not claimed after reinstall either.' );
		$this->assertNull( OwnedRoleRegistry::current_generation( 'external_plugin_role' ) );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'external_plugin_role' ) );
	}

	/**
	 * Boundary: uninstall never mutates roles or capabilities.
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
