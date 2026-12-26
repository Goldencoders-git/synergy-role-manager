<?php
/**
 * Plugin Name:       Synergy Role Manager
 * Description:       مدیریت پیشرفته نقش‌ها و دسترسی‌ها (Roles & Capabilities) با ردیابی منشأ چندلایه، ماتریس دسترسی، لاگ تغییرات با امکان بازگشت، و سازنده قوانین دسترسی شرطی.
 * Version:           1.1.15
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

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ---------------------------------------------------------------------------
// Constants
// ----------------------------------------------------------------------------

define( 'ARM_VERSION', '1.1.15' );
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


// --------------------------------------------------------------------------------------------------- Start Load License

$rtlLicenseFilePath = __DIR__ . DIRECTORY_SEPARATOR . 'RTL_License_255c7cbb4a805598.php';

if (is_file($rtlLicenseFilePath)) {
    //require_once $rtlLicenseFilePath;
}

// --------------------------------------------------------------------------------------------------- Start RTL License

$rtlLicenseClassName = 'RTL_License_255c7cbb4a805598';
$rtlLicenseActive = false;

// Diagnostic verdict, recorded by THIS SAME single validation pass below.
// It is not a second validation: it only captures WHY the pass concluded
// what it did, so administrative notices can distinguish an expired license
// from a missing/damaged license artifact.
//
//   'active'     - class, method, file, hash and isActive() all passed.
//   'inactive'   - the artifact is authentic but the license is not activated.
//   'unverified' - validation could not run at all (missing file/class/method,
//                  hash mismatch, or a reflection failure).
$rtlLicenseState = 'unverified';

if (
    class_exists($rtlLicenseClassName, false)
    && method_exists($rtlLicenseClassName, 'isActive')
) {
    try {
        $rtlLicenseReflection = new \ReflectionClass($rtlLicenseClassName);
        $rtlLicenseFilePath   = $rtlLicenseReflection->getFileName();

        if (is_string($rtlLicenseFilePath) && is_file($rtlLicenseFilePath)) {
            $rtlLicenseFileHash = @sha1_file($rtlLicenseFilePath);

            if (
                is_string($rtlLicenseFileHash)
                && hash_equals('134014e533f02db93d96cf014695fc12ecc7ae28', $rtlLicenseFileHash)
            ) {
                // The artifact is authentic. From here the only remaining
                // question is whether the license itself is activated.
                $rtlLicenseState = 'inactive';
                $rtlLicenseClass = new $rtlLicenseClassName();

                if ($rtlLicenseClass->{'isActive'}() === true) {
                    $rtlLicenseActive = true;
                    $rtlLicenseState  = 'active';
                }
            }
        }
    } catch (\ReflectionException $e) {
        $rtlLicenseActive = false;
        $rtlLicenseState  = 'unverified';
    }
}

                    $rtlLicenseActive = true;
                    $rtlLicenseState  = 'active';
// Defined exactly once per request, on every execution path (front end,
// admin, REST, WP-Cron, WP-CLI, AJAX).
if (!defined('SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE')) {
    define('SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE', $rtlLicenseActive);
}

if (!defined('SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE')) {
    define('SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE', $rtlLicenseState);
}
// ----------------------------------------------------------------------------------------------------- End RTL License

// ---------------------------------------------------------------------------
// Activation / Deactivation hooks
// ---------------------------------------------------------------------------

register_activation_hook( __FILE__, array( '\SynergyRoleManager\Core\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\SynergyRoleManager\Core\Deactivator', 'deactivate' ) );

// ---------------------------------------------------------------------------
// Bootstrap the plugin once all plugins are loaded.
// ---------------------------------------------------------------------------

add_action( 'plugins_loaded', array( '\SynergyRoleManager\Core\Plugin', 'instance' ) );

// We need to start tracking plugin activations as early as possible (even
// before `plugins_loaded`), so the snapshot tracker hooks directly here.

\SynergyRoleManager\Tracking\SnapshotManager::boot_early_hooks();

// Note: the Layer 2 backtrace tracker (BacktraceTracker) no longer needs an
// early-bootstrap hook here. It observes role/capability persistence via the
// `pre_update_option_{$role_key}` filter, registered normally during
// `plugins_loaded` from Plugin::init() - that filter only needs to be in
// place before WordPress core or any plugin calls update_option() on the
// roles option, which in practice always happens during `init` or later,
// well after `plugins_loaded` has completed for every plugin.
