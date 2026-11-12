<?php
/**
 * Regression tests for AF-15: the hardcoded canonical WordPress-core
 * template must exactly match the role-creation chain WordPress core
 * itself executes.
 *
 * Verification provenance: the frozen lists below are the END STATE of
 * wp-admin/includes/schema.php, populate_roles_100() … populate_roles_300()
 * as running in the supported WordPress 7.1.3 core on this site
 * (wp_db_version 61833), cross-checked BEFORE the test was written:
 *
 *  - 'assign_categories' is NEVER granted by any populate_roles_*() call:
 *    wp-includes/capabilities.php (map_meta_cap) resolves it dynamically,
 *    so listing it as a static editor/author capability is template drift.
 *  - 'unfiltered_upload' IS granted to administrator by
 *    populate_roles_230(); omitting it is template drift in the other
 *    direction.
 *  - 'setup_network' (multisite-only) and the multisite role set are
 *    deliberately EXCLUDED: this plugin targets single-site by default and
 *    the cross-join must not claim multisite-only evidence.
 *
 * These tests deliberately FAIL when WordPress core's chain changes or
 * when the plugin's constants drift again — the suite must force a fresh
 * verification instead of silently mis-attributing rows.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Tracking\AttributionResolver;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';

class CanonicalCoreTemplateTest extends TestCase {

	/**
	 * Frozen canonical template (see file header for provenance).
	 *
	 * @return array<string, string[]>
	 */
	private function frozen_template(): array {
		return array(
			'administrator' => array(
				'switch_themes', 'edit_themes', 'activate_plugins', 'edit_plugins', 'edit_users',
				'edit_files', 'manage_options', 'moderate_comments', 'manage_categories', 'manage_links',
				'unfiltered_html', 'unfiltered_upload', 'edit_published_posts', 'upload_files', 'edit_pages', 'read',
				'level_0', 'level_1', 'level_2', 'level_3', 'level_4',
				'level_5', 'level_6', 'level_7', 'level_8', 'level_9', 'level_10',
				'delete_users', 'create_users', 'list_users', 'promote_users', 'remove_users',
				'edit_theme_options', 'edit_dashboard', 'update_core', 'update_plugins', 'update_themes',
				'install_plugins', 'install_themes', 'delete_themes', 'delete_plugins',
				'export', 'import', 'edit_posts', 'edit_others_posts', 'publish_posts',
				'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts',
				'edit_private_posts', 'read_private_posts', 'delete_pages', 'delete_others_pages',
				'delete_published_pages', 'delete_private_pages', 'edit_others_pages', 'edit_published_pages',
				'publish_pages', 'edit_private_pages', 'read_private_pages',
			),
			'editor'        => array(
				'moderate_comments', 'manage_categories', 'manage_links', 'edit_pages',
				'edit_others_pages', 'edit_published_pages', 'publish_pages', 'delete_pages',
				'delete_others_pages', 'delete_published_pages', 'delete_private_pages',
				'edit_private_pages', 'read_private_pages', 'edit_posts', 'edit_others_posts',
				'edit_published_posts', 'publish_posts', 'delete_posts', 'delete_others_posts',
				'delete_published_posts', 'delete_private_posts', 'edit_private_posts',
				'read_private_posts', 'unfiltered_html', 'read',
				'level_0', 'level_1', 'level_2', 'level_3', 'level_4', 'level_5', 'level_6', 'level_7',
				'upload_files',
			),
			'author'        => array(
				'upload_files', 'edit_posts', 'edit_published_posts', 'publish_posts',
				'delete_posts', 'delete_published_posts', 'read',
				'level_0', 'level_1', 'level_2',
			),
			'contributor'   => array(
				'edit_posts', 'delete_posts', 'read', 'level_0', 'level_1',
			),
			'subscriber'    => array(
				'read', 'level_0',
			),
		);
	}

	/**
	 * @return array<string, mixed> Values of the private resolver constants.
	 */
	private function resolver_constants(): array {
		$ref = new \ReflectionClass( AttributionResolver::class );

		return array(
			'roles'         => $ref->getConstant( 'WP_CORE_ROLES' ),
			'capabilities'  => $ref->getConstant( 'WP_CORE_ROLE_CAPABILITIES' ),
		);
	}

	/** AF-15 regression: the role list is exactly the five default roles. */
	public function test_canonical_roles_are_exactly_the_five_default_roles(): void {
		$this->assertSame(
			array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ),
			$this->resolver_constants()['roles']
		);
	}

	/** AF-15 regression: every role template matches the verified WordPRess chain exactly (no extras, nothing missing). */
	public function test_templates_match_the_verified_wordpress_chain(): void {
		$resolved = $this->resolver_constants()['capabilities'];
		$frozen   = $this->frozen_template();

		$this->assertSame(
			array_keys( $frozen ),
			array_keys( $resolved ),
			'The template covers exactly the canonical roles, in the same key order.'
		);

		foreach ( $frozen as $role_key => $expected_caps ) {
			$this->assertSame(
				$expected_caps,
				$resolved[ $role_key ],
				sprintf(
					'The %1$s template drifted from the verified WordPress chain (wp-admin/includes/schema.php populate_roles_* — see the class docblock).',
					$role_key
				)
			);
		}
	}

	/** AF-15 regression: administrator's template contains unfiltered_upload (granted by populate_roles_230). */
	public function test_administrator_template_includes_unfiltered_upload(): void {
		$this->assertContains(
			'unfiltered_upload',
			$this->resolver_constants()['capabilities']['administrator'],
			'WordPress grants unfiltered_upload to administrator in populate_roles_230(); the template must reflect that.'
		);
	}

	/** AF-15 regression: assign_categories is nowhere in the static template (it is resolved dynamically by map_meta_cap). */
	public function test_assign_categories_is_never_a_static_template_capability(): void {
		foreach ( $this->resolver_constants()['capabilities'] as $role_key => $caps ) {
			$this->assertNotContains(
				'assign_categories',
				$caps,
				sprintf(
					'assign_categories is never statically granted to %1$s by any populate_roles_*() call; it is resolved dynamically by map_meta_cap.',
					$role_key
				)
			);
		}
	}

	/** The public canonical-membership helper agrees with the frozen template (positive cases). */
	public function test_is_canonical_core_item_accepts_the_frozen_sets(): void {
		foreach ( $this->frozen_template() as $role_key => $caps ) {
			$this->assertTrue( AttributionResolver::is_canonical_core_item( 'role', $role_key, null ) );

			foreach ( $caps as $cap_key ) {
				$this->assertTrue(
					AttributionResolver::is_canonical_core_item( 'capability', $cap_key, $role_key ),
					sprintf( '%1$s on %2$s must be canonical.', $cap_key, $role_key )
				);
			}
		}
	}

	/** The helper rejects non-canonical items and malformed shapes. */
	public function test_is_canonical_core_item_rejects_non_canonical_and_malformed_input(): void {
		// Non-canonical role, however suggestive its name.
		$this->assertFalse( AttributionResolver::is_canonical_core_item( 'role', 'shop_manager', null ) );
		// Case-sensitivity: 'Administrator' is not the core role 'administrator'.
		$this->assertFalse( AttributionResolver::is_canonical_core_item( 'role', 'Administrator', null ) );

		// A core-listed cap on a NON-canonical role is not core evidence.
		$this->assertFalse( AttributionResolver::is_canonical_core_item( 'capability', 'read', 'shop_manager' ) );
		// A plugin cap on a canonical role is not core evidence.
		$this->assertFalse( AttributionResolver::is_canonical_core_item( 'capability', 'manage_woocommerce', 'editor' ) );
		// Capability rows without a role anchor have no template to match.
		$this->assertFalse( AttributionResolver::is_canonical_core_item( 'capability', 'read', null ) );

		// Unknown item types are never canonical.
		$this->assertFalse( AttributionResolver::is_canonical_core_item( 'bogus', 'read', null ) );
	}
}
