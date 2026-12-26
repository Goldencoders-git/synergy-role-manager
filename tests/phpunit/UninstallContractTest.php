<?php
/**
 * AUD-20 (corrected) + SRM-1115-023: uninstall cleanup contract.
 *
 * Owner requirement: uninstall must preserve BOTH
 *   - the roles and capabilities themselves, and
 *   - the ownership/adoption evidence that distinguishes a plugin-created
 *     role from an adopted or externally managed one.
 *
 * What uninstall may still remove: the plugin's own tables, its ordinary
 * configuration options (including lifecycle preferences), and transient
 * diagnostic state — on the single site and on every site of a multisite
 * network (beyond get_sites()' default 100-site limit).
 *
 * Static assertions guard the destructive surface, while behavioral tests
 * exercise the centralized cleaner through isolated in-memory shims.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Core\Uninstaller;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/Uninstaller.php';

class UninstallContractTest extends TestCase {

	/** @var string Raw uninstall.php contents. */
	private static $entry;

	/** @var string Raw centralized Uninstaller contents. */
	private static $source;

	public static function setUpBeforeClass(): void {
		$root         = dirname( __DIR__, 2 );
		self::$entry  = (string) file_get_contents( $root . '/uninstall.php' );
		self::$source = (string) file_get_contents( $root . '/src/Core/Uninstaller.php' );
	}

	protected function setUp(): void {
		test_reset();
	}

	/**
	 * All options that must be removed on every site.
	 *
	 * @return string[]
	 */
	private function expected_options(): array {
		return array(
			'arm_db_version',
			'arm_settings',
			'arm_baseline_captured',
			'arm_schema_error',
			'arm_lifecycle_expiration_behavior',
			'arm_lifecycle_expiring_days',
		);
	}

	public function test_uninstall_entry_delegates_to_centralized_cleaner(): void {
		$this->assertStringContainsString( "defined( 'WP_UNINSTALL_PLUGIN' )", self::$entry );
		$this->assertStringContainsString( "require_once __DIR__ . '/src/Core/Uninstaller.php'", self::$entry );
		$this->assertStringContainsString( '\SynergyRoleManager\Core\Uninstaller::uninstall()', self::$entry );

		// The destructive work must no longer be duplicated in the entry
		// file where single-site and multisite paths can drift.
		$this->assertDoesNotMatchRegularExpression( '/\bDROP\s+TABLE\b/i', self::$entry );
		$this->assertDoesNotMatchRegularExpression( '/\bdelete_option\s*\(/', self::$entry );
	}

	/**
	 * AUD-20: the ownership ledger is EVIDENCE, not configuration. It must
	 * survive uninstall on both the single-site and multisite paths.
	 */
	public function test_ownership_ledger_is_never_deleted(): void {
		$this->assertNotContains(
			OwnedRoleRegistry::OPTION,
			Uninstaller::OPTIONS,
			'The ownership/adoption ledger must not be part of the cleanup list.'
		);
		$this->assertDoesNotMatchRegularExpression(
			'/\b(delete_option|update_option)\s*\(\s*[\'"]arm_owned_roles[\'"]/',
			self::$source,
			'No uninstall path may overwrite or delete the ownership ledger.'
		);
	}

	public function test_cleanup_covers_every_plugin_option_including_lifecycle_preferences(): void {
		$this->assertSame( $this->expected_options(), Uninstaller::OPTIONS );

		$this->assertStringContainsString( 'foreach ( self::OPTIONS as $option )', self::$source );
		$this->assertStringContainsString( 'delete_option( $option )', self::$source );
	}

	public function test_cleanup_drops_every_plugin_table(): void {
		$this->assertSame(
			array(
				'core_baseline',
				'snapshots',
				'source_attribution',
				'backtrace_log',
				'audit_log',
				'rules',
				'role_lifecycles',
				'role_lifecycle_events',
			),
			Uninstaller::TABLES
		);
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS', self::$source );
	}

	/**
	 * AUD-20 + SRM-1115-023: ledger survives an actual modeled cleanup while
	 * all configuration/diagnostic options are removed.
	 */
	public function test_ownership_evidence_survives_the_uninstall_reinstall_cycle(): void {
		add_role( 'arm_vendor', 'ARM Vendor', array( 'read' => true ) );
		OwnedRoleRegistry::register( 'arm_vendor', 'ARM Vendor' );

		$ledger_before_uninstall = $GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ];

		$GLOBALS['arm_test_options']['arm_db_version']                    = '1.1.15';
		$GLOBALS['arm_test_options']['arm_settings']                      = array( 'a' => 1 );
		$GLOBALS['arm_test_options']['arm_baseline_captured']             = '2026-01-01';
		$GLOBALS['arm_test_options']['arm_schema_error']                  = 'diagnostic';
		$GLOBALS['arm_test_options']['arm_lifecycle_expiration_behavior'] = 'remove';
		$GLOBALS['arm_test_options']['arm_lifecycle_expiring_days']       = 7;

		Uninstaller::cleanup_site();

		foreach ( $this->expected_options() as $option ) {
			$this->assertArrayNotHasKey( $option, $GLOBALS['arm_test_options'], "{$option} must be removed on uninstall." );
		}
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
	 * SRM-1115-023: single-site uninstall removes all six options (including
	 * lifecycle preferences) plus every plugin table, and never deletes the
	 * ownership ledger.
	 */
	public function test_single_site_uninstall_cleans_all_options_and_tables(): void {
		$GLOBALS['arm_test_is_multisite'] = false;
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array( 'arm_keep' => array( 'label' => 'Keep' ) );
		foreach ( $this->expected_options() as $option ) {
			$GLOBALS['arm_test_options'][ $option ] = 'value';
		}

		Uninstaller::uninstall();

		foreach ( $this->expected_options() as $option ) {
			$this->assertArrayNotHasKey( $option, $GLOBALS['arm_test_options'], "Single-site uninstall must delete {$option}." );
		}
		$this->assertArrayHasKey( OwnedRoleRegistry::OPTION, $GLOBALS['arm_test_options'], 'Ownership ledger must be preserved.' );

		$drops = array_values(
			array_filter(
				(array) $GLOBALS['arm_test_queries'],
				static function ( $query ) {
					return 0 === stripos( (string) $query, 'DROP TABLE' );
				}
			)
		);
		$this->assertCount( count( Uninstaller::TABLES ), $drops, 'Every plugin table must be dropped once.' );
		foreach ( Uninstaller::TABLES as $suffix ) {
			$this->assertStringContainsString( 'wp_arm_' . $suffix, implode( "\n", $drops ) );
		}
		$this->assertSame( array(), $GLOBALS['arm_test_get_sites_calls'], 'Single-site uninstall must not query the network site list.' );
	}

	/**
	 * SRM-1115-023: multisite uninstall must clean every site, not just the
	 * first 100 returned by get_sites()' default limit.
	 */
	public function test_multisite_uninstall_batches_all_sites_beyond_the_default_limit(): void {
		$GLOBALS['arm_test_is_multisite'] = true;
		$GLOBALS['arm_test_sites']        = range( 1, 205 );
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array( 'arm_keep' => array( 'label' => 'Keep' ) );

		Uninstaller::uninstall();

		// 205 sites x each plugin option, attributed to the right blog.
		$deleted_by_blog = array();
		foreach ( (array) $GLOBALS['arm_test_deleted_options'] as $entry ) {
			$deleted_by_blog[ $entry['blog'] ][] = $entry['option'];
		}
		$this->assertCount( 205, $deleted_by_blog, 'All 205 sites must be cleaned.' );
		foreach ( array( 1, 2, 100, 101, 200, 205 ) as $site_id ) {
			$this->assertArrayHasKey( $site_id, $deleted_by_blog, "Site {$site_id} must be cleaned." );
			$this->assertSame( $this->expected_options(), $deleted_by_blog[ $site_id ] );
		}
		$this->assertNotContains( OwnedRoleRegistry::OPTION, array_column( $GLOBALS['arm_test_deleted_options'], 'option' ) );
		$this->assertArrayHasKey( OwnedRoleRegistry::OPTION, $GLOBALS['arm_test_options'] );

		$drops = (string) implode( "\n", (array) $GLOBALS['arm_test_queries'] );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_arm_rules', $drops );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_2_arm_rules', $drops );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS wp_205_arm_rules', $drops );

		// Bounded batches of 100 with explicit offsets (0, 100, 200).
		$calls = (array) $GLOBALS['arm_test_get_sites_calls'];
		$this->assertSame( array( 0, 100, 200 ), array_column( $calls, 'offset' ) );
		foreach ( $calls as $call ) {
			$this->assertSame( 'ids', $call['fields'] );
			$this->assertSame( 100, $call['number'] );
		}
		$this->assertSame( 'wp_', $GLOBALS['wpdb']->prefix, 'Blog switching must be restored after cleanup.' );
		$this->assertSame( array(), $GLOBALS['arm_test_blog_stack'] );
	}

	public function test_multisite_empty_site_list_falls_back_to_current_site(): void {
		$GLOBALS['arm_test_is_multisite'] = true;
		$GLOBALS['arm_test_sites']        = array();
		foreach ( $this->expected_options() as $option ) {
			$GLOBALS['arm_test_options'][ $option ] = 'value';
		}

		Uninstaller::uninstall();

		foreach ( $this->expected_options() as $option ) {
			$this->assertArrayNotHasKey( $option, $GLOBALS['arm_test_options'] );
		}
		$drops = array_filter(
			(array) $GLOBALS['arm_test_queries'],
			static function ( $query ) {
				return 0 === stripos( (string) $query, 'DROP TABLE' );
			}
		);
		$this->assertCount( count( Uninstaller::TABLES ), $drops );
	}

	public function test_multisite_exact_batch_boundary_terminates(): void {
		$GLOBALS['arm_test_is_multisite'] = true;
		$GLOBALS['arm_test_sites']        = range( 1, 100 );

		Uninstaller::uninstall();

		$this->assertCount( 100, array_unique( array_column( $GLOBALS['arm_test_deleted_options'], 'blog' ) ) );
		// Batches at offsets 0 and 100 (the latter returns empty and ends the loop).
		$this->assertSame( array( 0, 100 ), array_column( $GLOBALS['arm_test_get_sites_calls'], 'offset' ) );
	}

	/**
	 * AUD-20: adopted/external/plugin-created evidence remains distinguishable
	 * after the centralized uninstall path runs.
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
		// the ledger stay.
		$GLOBALS['arm_test_options']['arm_db_version']        = '1.1.15';
		$GLOBALS['arm_test_options']['arm_settings']          = array();
		$GLOBALS['arm_test_options']['arm_baseline_captured'] = '2026-01-01';
		$GLOBALS['arm_test_options']['arm_schema_error']      = 'diag';
		Uninstaller::cleanup_site();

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
		foreach ( array( self::$entry, self::$source ) as $source ) {
			$this->assertDoesNotMatchRegularExpression(
				'/\b(add_role|remove_role|add_cap|remove_cap)\s*\(/',
				$source,
				'Uninstall code must never create, delete, or alter roles/capabilities.'
			);
			$this->assertStringNotContainsString(
				'wp_user_roles',
				$source,
				'The WordPress role storage option itself must not be touched.'
			);
		}
	}
}
