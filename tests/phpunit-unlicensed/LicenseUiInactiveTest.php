<?php
/**
 * License presentation contracts for an INACTIVE license.
 *
 * The existing restrictions must stay visible and enforceable: a warning
 * notice, no active flag for the React panel, and the same verdict every
 * enforcement check reads.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Admin\AdminMenu;
use SynergyRoleManager\Licensing\LicenseManager;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php';
require_once dirname( __DIR__, 2 ) . '/src/Admin/AdminMenu.php';

class LicenseUiInactiveTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options' );
	}

	public function testInactiveLicenseIsReportedConsistently(): void {
		$this->assertFalse( LicenseManager::is_active() );
		$this->assertSame( 'inactive', LicenseManager::status() );
		$this->assertSame( array( 'active' => false, 'status' => 'inactive' ), LicenseManager::ui_state() );
	}

	public function testWarningNoticeIsRenderedOnThePluginScreen(): void {
		$GLOBALS['arm_test_current_screen'] = 'toplevel_page_synergy-role-manager';

		ob_start();
		AdminMenu::render_license_notice();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'inactive', $html );
	}

	public function testNoNoticeIsRenderedOnUnrelatedScreens(): void {
		$GLOBALS['arm_test_current_screen'] = 'edit-post';

		ob_start();
		AdminMenu::render_license_notice();
		$html = (string) ob_get_clean();

		$this->assertSame( '', $html, 'the licence notice is scoped to this plugin and the dashboard' );
	}

	public function testLocalizedConfigDisablesTheProtectedUi(): void {
		AdminMenu::enqueue_assets( 'toplevel_page_synergy-role-manager' );

		$config = $GLOBALS['arm_test_localized']['ARM_CONFIG'] ?? null;

		$this->assertIsArray( $config );
		$this->assertFalse( $config['licenseActive'], 'locked indicators must be shown' );
		$this->assertSame( 'inactive', $config['licenseStatus'] );
	}
}
