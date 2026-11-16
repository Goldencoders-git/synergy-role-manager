<?php
/**
 * @package SynergyRoleManager\Core
 */

namespace SynergyRoleManager\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProtectedTargets {

	const ADMIN_ROLE = 'administrator';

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
 * @param string $role_key Rule scope.
 * @return bool
 */
	public static function denies_rule_scope( string $role_key ): bool {
		return self::is_protected_role( $role_key );
	}
}
