<?php
/**
 * Plugin Name:       Synergy Role Manager
 * Description:       مدیریت پیشرفته نقش‌ها و دسترسی‌ها (Roles & Capabilities) با ردیابی منشأ چندلایه، ماتریس دسترسی، لاگ تغییرات با امکان بازگشت، و سازنده قوانین دسترسی شرطی.
 * Version:           1.1.14
 * Requires at least: 5.8
 * Requires PHP:      8.2
 * Author:            SynergySystems
 * Author URI:        https://www.helpcompany.ir
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       synergy-role-manager
 * Domain Path:       /languages
 *
 * @package SynergyRoleManager
 */

namespace SynergyRoleManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ARM_VERSION', '1.1.14' );
define( 'ARM_PLUGIN_FILE', __FILE__ );
define( 'ARM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ARM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ARM_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Table prefix used by all custom tables created by this plugin (without $wpdb->prefix).
define( 'ARM_TABLE_PREFIX', 'arm_' );

define( 'ARM_REQUIRED_CAPABILITY', 'manage_options' );

if ( ! defined( 'ARM_DISABLE_RULES' ) ) {
	define( 'ARM_DISABLE_RULES', false );
}

if ( ! defined( 'ARM_TRUSTED_PROXIES' ) ) {
	define( 'ARM_TRUSTED_PROXIES', '' );
}

$arm_autoload = ARM_PLUGIN_DIR . 'vendor/autoload.php';

if ( file_exists( $arm_autoload ) ) {
	require_once $arm_autoload;
} else {

	spl_autoload_register(
		function ( $class ) {
			$prefix = 'SynergyRoleManager\\';
			if ( strpos( $class, $prefix ) !== 0 ) {
				return;
			}
			$relative = substr( $class, strlen( $prefix ) );
			$relative = str_replace( '\\', '/', $relative );
			$file     = ARM_PLUGIN_DIR . 'src/' . $relative . '.php';
			if ( file_exists( $file ) ) {
				require $file;
			}
		}
	);
}

register_activation_hook( __FILE__, array( '\SynergyRoleManager\Core\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\SynergyRoleManager\Core\Deactivator', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\SynergyRoleManager\Core\Plugin', 'instance' ) );

\SynergyRoleManager\Tracking\SnapshotManager::boot_early_hooks();

// `pre_update_option_{$role_key}` filter, registered normally during

