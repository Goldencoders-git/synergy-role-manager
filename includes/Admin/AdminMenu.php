<?php
/**
 * Registers the top-level admin menu page that hosts the React application,
 * and enqueues the compiled JS/CSS bundle along with the data it needs
 * (REST nonce, REST root URL, current user capability info, locale).
 *
 * @package AdvancedRoleManager\Admin
 */

namespace AdvancedRoleManager\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminMenu {

	const PAGE_SLUG = 'advanced-role-manager';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_menu(): void {
		add_menu_page(
			__( 'مدیریت پیشرفته نقش‌ها', 'advanced-role-manager' ),
			__( 'مدیریت پیشرفته نقش‌ها', 'advanced-role-manager' ),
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

		wp_enqueue_script(
			'arm-app',
			ARM_PLUGIN_URL . 'dist/app.js',
			$asset_meta['dependencies'],
			$asset_meta['version'],
			true
		);

		wp_localize_script(
			'arm-app',
			'ARM_CONFIG',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'advanced-role-manager/v1' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'locale'      => get_user_locale(),
				'isRtl'       => is_rtl(),
				'adminUrl'    => admin_url(),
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
