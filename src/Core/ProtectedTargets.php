<?php
/**
 * Centralized protection policy for administrator and protected capabilities
 * (AUD-15).
 *
 * Every mutation path — matrix bulk updates, role update/delete, rule
 * targeting and rollback — asks THIS class instead of re-deriving the rule,
 * so an alternate endpoint cannot bypass the guard.
 *
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProtectedTargets {

	/** The role that can never be stripped, deleted or renamed by this plugin. */
	const ADMIN_ROLE = 'administrator';

	/**
	 * Capabilities no deny rule may target (mirrors RuleRepository's list;
	 * kept here so non-rule paths share one definition).
	 */
	const PROTECTED_CAPABILITIES = array(
		'manage_options',
		'activate_plugins',
		'read',
		'edit_users',
		'create_users',
		'delete_users',
		'promote_users',
		'list_users',
		'remove_users',
		// SRM-1115-008: plugin/theme/network/user/core administration
		// capabilities are never safe rule targets (no legitimate role-scoped
		// rule needs to withhold them, and an unscoped rule would lock out
		// administrators).
		'delete_plugins',
		'edit_plugins',
		'install_plugins',
		'update_plugins',
		'delete_themes',
		'edit_themes',
		'install_themes',
		'update_themes',
		'switch_themes',
		'edit_theme_options',
		'manage_network',
		'manage_sites',
		'create_sites',
		'delete_sites',
		'setup_network',
		'update_core',
		'export',
		'import',
		'unfiltered_html',
		'unfiltered_upload',
		'edit_dashboard',
		'customize',
	);

	/**
	 * @param string $role_key Role identifier.
	 * @return bool
	 */
	public static function is_protected_role( string $role_key ): bool {
		return self::ADMIN_ROLE === $role_key;
	}

	/**
	 * @param string $capability_key Capability identifier.
	 * @return bool
	 */
	public static function is_protected_capability( string $capability_key ): bool {
		return in_array( strtolower( $capability_key ), self::PROTECTED_CAPABILITIES, true );
	}

	/**
	 * Whether a capability TRANSITION on a role is forbidden: only revoking a
	 * currently-granted capability on the administrator role is denied.
	 *
	 * @param string $role_key   Target role.
	 * @param string $cap_key    Target capability.
	 * @param bool   $currently  Current grant state.
	 * @param bool   $requested  Requested grant state.
	 * @return bool
	 */
	public static function denies_matrix_transition( string $role_key, string $cap_key, bool $currently, bool $requested ): bool {
		return self::is_protected_role( $role_key ) && $currently && ! $requested;
	}

	/**
	 * A rule may not target the administrator role at all (deny rules there
	 * would lock administrators out; allow rules would silently narrow it).
	 *
	 * @param string $role_key Rule scope.
	 * @return bool
	 */
	public static function denies_rule_scope( string $role_key ): bool {
		return self::is_protected_role( $role_key );
	}
}
