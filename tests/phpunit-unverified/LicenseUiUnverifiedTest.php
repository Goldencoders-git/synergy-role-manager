<?php
/**
 * License presentation contracts when NO verdict could be established.
 *
 * Fail-closed: the state is 'unverified', the notice is an error (the artifact
 * is missing or damaged rather than merely inactive), and nothing is allowed.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Admin\AdminMenu;
use SynergyRoleManager\Licensing\LicenseManager;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php';
require_once dirname( __DIR__, 2 ) . '/src/Admin/AdminMenu.php';

class LicenseUiUnverifiedTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options' );
	}

	public function testUnverifiedStateIsFailClosedAndDistinct(): void {
		$this->assertFalse( LicenseManager::is_active() );
		$this->assertSame( 'unverified', LicenseManager::status() );
		$this->assertSame( array( 'active' => false, 'status' => 'unverified' ), LicenseManager::ui_state() );
	}

	public function testErrorNoticeIsRenderedAndDistinctFromInactive(): void {
		$GLOBALS['arm_test_current_screen'] = 'toplevel_page_synergy-role-manager';

		ob_start();
		AdminMenu::render_license_notice();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'could not be verified', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	public function testLocalizedConfigIsFailClosed(): void {
		AdminMenu::enqueue_assets( 'toplevel_page_synergy-role-manager' );

		$config = $GLOBALS['arm_test_localized']['ARM_CONFIG'] ?? null;

		$this->assertIsArray( $config );
		$this->assertFalse( $config['licenseActive'] );
		$this->assertSame( 'unverified', $config['licenseStatus'] );
	}
}
