<?php
/**
 * Plugin Name:       Advanced Role Manager
 * Plugin URI:        https://example.com/advanced-role-manager
 * Description:       مدیریت پیشرفته نقش‌ها و دسترسی‌ها (Roles & Capabilities) با ردیابی منشأ چندلایه، ماتریس دسترسی، لاگ تغییرات با امکان بازگشت، و سازنده قوانین دسترسی شرطی.
 * Version:          1.1.13
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            SynergySystems
 * Author URI:        https://www.helpcompany.ir
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       advanced-role-manager
 * Domain Path:       /languages
 *
 * @package AdvancedRoleManager
 */

namespace AdvancedRoleManager;

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

define( 'ARM_VERSION', '1.1.13' );
define( 'ARM_PLUGIN_FILE', __FILE__ );
define( 'ARM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ARM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ARM_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Table prefix used by all custom tables created by this plugin (without $wpdb->prefix).
define( 'ARM_TABLE_PREFIX', 'arm_' );

// Minimum required capability to access any part of the plugin's admin UI / REST API.
define( 'ARM_REQUIRED_CAPABILITY', 'manage_options' );

// EMERGENCY RECOVERY: set to true in wp-config.php to disable ALL conditional
// rules (Rule Engine) at runtime - e.g. if a rule ever locks you out of the
// admin. Example: define( 'ARM_DISABLE_RULES', true );
if ( ! defined( 'ARM_DISABLE_RULES' ) ) {
	define( 'ARM_DISABLE_RULES', false );
}

// TRUSTED PROXIES (optional): comma-separated IPs or CIDR ranges of reverse
// proxies in front of this site. When empty (default), client IPs are taken
// ONLY from REMOTE_ADDR and forwarding headers like X-Forwarded-For are
// ignored, so clients cannot spoof IP-based rules or audit records.
// Example: define( 'ARM_TRUSTED_PROXIES', '10.0.0.5,192.168.1.0/24' );
if ( ! defined( 'ARM_TRUSTED_PROXIES' ) ) {
	define( 'ARM_TRUSTED_PROXIES', '' );
}

// ---------------------------------------------------------------------------
// Composer autoload (falls back gracefully if composer install wasn't run,
// although in production composer install must be executed before deploy).
// ---------------------------------------------------------------------------

$arm_autoload = ARM_PLUGIN_DIR . 'vendor/autoload.php';

if ( file_exists( $arm_autoload ) ) {
	require_once $arm_autoload;
} else {
	// Minimal manual PSR-4-ish autoloader fallback so the plugin still boots
	// in environments where `composer install` has not been run yet.
	spl_autoload_register(
		function ( $class ) {
			$prefix = 'AdvancedRoleManager\\';
			if ( strpos( $class, $prefix ) !== 0 ) {
				return;
			}
			$relative = substr( $class, strlen( $prefix ) );
			$relative = str_replace( '\\', '/', $relative );
			$file     = ARM_PLUGIN_DIR . 'includes/' . $relative . '.php';
			if ( file_exists( $file ) ) {
				require $file;
			}
		}
	);
}

// ---------------------------------------------------------------------------
// Activation / Deactivation hooks
// ---------------------------------------------------------------------------

register_activation_hook( __FILE__, array( '\AdvancedRoleManager\Core\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\AdvancedRoleManager\Core\Deactivator', 'deactivate' ) );

// ---------------------------------------------------------------------------
// Bootstrap the plugin once all plugins are loaded.
// ---------------------------------------------------------------------------

add_action( 'plugins_loaded', array( '\AdvancedRoleManager\Core\Plugin', 'instance' ) );

// We need to start tracking plugin activations as early as possible (even
// before `plugins_loaded`), so the snapshot tracker hooks directly here.

\AdvancedRoleManager\Tracking\SnapshotManager::boot_early_hooks();

// Note: the Layer 2 backtrace tracker (BacktraceTracker) no longer needs an
// early-bootstrap hook here. It observes role/capability persistence via the
// `pre_update_option_{$role_key}` filter, registered normally during
// `plugins_loaded` from Plugin::init() - that filter only needs to be in
// place before WordPress core or any plugin calls update_option() on the
// roles option, which in practice always happens during `init` or later,
// well after `plugins_loaded` has completed for every plugin.
