<?php
/**
 * Fires only when the plugin is deleted (not deactivated) via the WordPress
 * admin "Delete" action. Removes all custom tables and options created by
 * this plugin, since at this point the site owner has explicitly chosen to
 * remove it entirely.
 *
 * The cleanup itself lives in src/Core/Uninstaller.php (SRM-1115-023) so the
 * single-site and multisite paths share one option/table list. The
 * ownership/adoption ledger (arm_owned_roles) is intentionally preserved.
 *
 * WordPress requires this exact filename/location to be picked up
 * automatically - no need to register any hook for it.
 *
 * @package SynergyRoleManager
 */

// Exit if accessed directly, or if this isn't a genuine uninstall request.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Core/Uninstaller.php';

\SynergyRoleManager\Core\Uninstaller::uninstall();
