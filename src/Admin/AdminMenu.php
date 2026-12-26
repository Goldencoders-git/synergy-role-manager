<?php
/**
 * Registers the top-level admin menu page that hosts the React application,
 * and enqueues the compiled JS/CSS bundle along with the data it needs
 * (REST nonce, REST root URL, current user capability info, locale).
 *
 * @package SynergyRoleManager\Admin
 */

namespace SynergyRoleManager\Admin;

use SynergyRoleManager\Licensing\LicenseManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminMenu {

	const PAGE_SLUG = 'synergy-role-manager';

	/** @var bool Whether the wrapped notices region is currently open. */
	private static $notices_region_open = false;

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		// Open the bounded notices region before any core/plugin notice prints
		// and close it after all_admin_notices, so every notice on this screen
		// (core, third-party and this plugin's) stays visible, dismissible and
		// scrollable without pushing the React shell off the viewport.
		add_action( 'admin_notices', array( __CLASS__, 'open_notices_region' ), -1000000 );
		add_action( 'admin_notices', array( __CLASS__, 'render_license_notice' ) );
		add_action( 'all_admin_notices', array( __CLASS__, 'close_notices_region' ), 1000000 );
	}

	/**
	 * Whether the current admin screen is this plugin's own top-level page.
	 */
	private static function is_plugin_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return (bool) $screen && ( 'toplevel_page_' . self::PAGE_SLUG === $screen->id );
	}

	/**
	 * Opens the plugin-screen notices region. Only this plugin's screen is
	 * affected; notices on every other admin screen keep WordPress' markup.
	 */
	public static function open_notices_region(): void {
		if ( ! self::is_plugin_screen() ) {
			return;
		}

		self::$notices_region_open = true;
		printf(
			'<div class="arm-admin-notices" role="region" aria-label="%s" tabindex="0">',
			esc_attr__( 'Administration notices', 'synergy-role-manager' )
		);
	}

	/**
	 * Closes the notices region opened by open_notices_region().
	 */
	public static function close_notices_region(): void {
		if ( ! self::$notices_region_open ) {
			return;
		}

		self::$notices_region_open = false;
		echo '</div>';
	}

	/**
	 * License-status notice, shown ONLY on this plugin's own screens and the
	 * WordPress dashboard (PO-13) and only to users who can act on it.
	 *
	 * Presentation only: it reads the state the official RTL Gate already
	 * resolved and never validates anything itself.
	 */
	public static function render_license_notice(): void {
		if ( ! current_user_can( ARM_REQUIRED_CAPABILITY ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}

		$is_plugin_screen = ( 'toplevel_page_' . self::PAGE_SLUG === $screen->id );
		$is_dashboard     = ( 'dashboard' === $screen->id );

		if ( ! $is_plugin_screen && ! $is_dashboard ) {
			return;
		}

		// ONE presentation state, shared with the React panel (see
		// LicenseManager::ui_state()): active license means no notice at all.
		$license = LicenseManager::ui_state();

		if ( $license['active'] ) {
			return;
		}

		$is_unverified = ( 'unverified' === $license['status'] );

		printf(
			'<div class="notice %1$s"><p>%2$s</p></div>',
			$is_unverified ? 'notice-error' : 'notice-warning',
			esc_html(
				$is_unverified
					? __( 'The RTL license file could not be verified. License-protected features are unavailable; your data has not been removed.', 'synergy-role-manager' )
					: __( 'The RTL license is inactive. License-protected features are unavailable; your data has not been removed.', 'synergy-role-manager' )
			)
		);
	}

	public static function register_menu(): void {
		add_menu_page(
			__( 'سینرژی: مجوزها', 'synergy-role-manager' ),
			__( 'سینرژی: مجوزها', 'synergy-role-manager' ),
			ARM_REQUIRED_CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-shield',
			45
		);
	}

	public static function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		$asset_file = ARM_PLUGIN_DIR . 'dist/app.asset.php';
		$asset_meta = file_exists( $asset_file )
			? include $asset_file
			: array( 'dependencies' => array(), 'version' => ARM_VERSION );

		wp_enqueue_style(
			'arm-app',
			ARM_PLUGIN_URL . 'dist/app.css',
			array(),
			$asset_meta['version']
		);

		// WordPress notices must stay readable beside the fixed sidebar. Only
		// loaded on this plugin's screen; see assets/css/admin-notices.css.
		wp_enqueue_style(
			'arm-admin-notices',
			ARM_PLUGIN_URL . 'assets/css/admin-notices.css',
			array(),
			ARM_VERSION
		);

		wp_enqueue_script(
			'arm-app',
			ARM_PLUGIN_URL . 'dist/app.js',
			$asset_meta['dependencies'],
			$asset_meta['version'],
			true
		);

		$license = LicenseManager::ui_state();

		wp_localize_script(
			'arm-app',
			'ARM_CONFIG',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'synergy-role-manager/v1' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'locale'      => get_user_locale(),
				'isRtl'       => is_rtl(),
				'adminUrl'    => admin_url(),
				// License state resolved once per request by the official RTL
				// Gate. Presentation hint ONLY - every License-Protected REST
				// operation is refused server-side regardless of this value.
				// Both fields come from the same normalized state, so the
				// sidebar locks and the license notice cannot disagree.
				// v1.1.6 FIX: wp_localize_script casts every SCALAR to a string
				// before encoding, so a PHP `true` reached the browser as "1" and
				// the fail-closed `=== true` reader locked every protected screen
				// on a genuinely licensed site. A non-scalar value is passed
				// through untouched, so the nested object keeps real booleans
				// (same pattern as currentUser below). The two scalar keys stay
				// for older bundles and for diagnostics.
				'license' => array(
					'active' => $license['active'],
					'status' => $license['status'],
				),
				'licenseActive' => $license['active'],
				'licenseStatus' => $license['status'],
				'currentUser' => array(
					'id'   => get_current_user_id(),
					'name' => wp_get_current_user()->display_name,
				),
			)
		);
	}

	public static function render_page(): void {
		echo '<div id="arm-root" class="arm-root-container"></div>';
	}
}
