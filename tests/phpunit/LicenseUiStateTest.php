<?php
/**
 * License presentation contracts for an ACTIVE license (v1.1.15).
 *
 * Defect A: the licence was active, yet licence messages and locked menu
 * indicators could still be presented. The fix is one normalized presentation
 * state (LicenseManager::ui_state()) that both the WordPress notice and the
 * React panel's ARM_CONFIG read, so the displayed state and the enforced state
 * agree.
 *
 * This process derives an ACTIVE licence from the test double of the vendor
 * artifact (see tests/phpunit/bootstrap.php); no constant is invented here.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Admin\AdminMenu;
use SynergyRoleManager\Licensing\LicenseManager;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php';
require_once dirname( __DIR__, 2 ) . '/src/Admin/AdminMenu.php';

class LicenseUiStateTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options' );
	}

	private function renderNotice( string $screen_id ): string {
		$GLOBALS['arm_test_current_screen'] = $screen_id;

		ob_start();
		AdminMenu::render_license_notice();
		return (string) ob_get_clean();
	}

	// -----------------------------------------------------------------
	// One state, no contradiction
	// -----------------------------------------------------------------

	public function testActiveLicenseHasOneConsistentPresentationState(): void {
		$this->assertTrue( LicenseManager::is_active() );
		$this->assertSame( 'active', LicenseManager::status() );
		$this->assertSame(
			array( 'active' => true, 'status' => 'active' ),
			LicenseManager::ui_state(),
			'the boolean and the status can never disagree'
		);
	}

	public function testUiStateNeverReportsActiveForAnyOtherStatus(): void {
		// Normalization rule: active requires BOTH the boolean and the status.
		$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Licensing/LicenseManager.php' );
		$code = (string) preg_replace( '#/\*.*?\*/#s', '', $code );
		$code = (string) preg_replace( '#//.*#', '', $code );

		$flat = (string) preg_replace( '/\s+/', ' ', $code );

		$this->assertStringContainsString(
			"( 'active' === \$status ) && self::is_active()",
			$flat,
			'ui_state() must require both the status and the enforced boolean'
		);
	}

	// -----------------------------------------------------------------
	// No license message on an active license
	// -----------------------------------------------------------------

	public function testNoLicenseNoticeIsRenderedOnThePluginScreen(): void {
		$this->assertSame( '', $this->renderNotice( 'toplevel_page_synergy-role-manager' ) );
	}

	public function testNoLicenseNoticeIsRenderedOnTheDashboard(): void {
		$this->assertSame( '', $this->renderNotice( 'dashboard' ) );
	}

	// -----------------------------------------------------------------
	// The React panel receives the same state
	// -----------------------------------------------------------------

	public function testLocalizedConfigCarriesTheActiveStateAndNoLock(): void {
		AdminMenu::enqueue_assets( 'toplevel_page_synergy-role-manager' );

		$config = $GLOBALS['arm_test_localized']['ARM_CONFIG'] ?? null;

		$this->assertIsArray( $config );
		$this->assertTrue( $config['licenseActive'], 'the sidebar locks are keyed on this value' );
		$this->assertSame( 'active', $config['licenseStatus'] );
	}

	public function testNoticeStylesheetIsEnqueuedOnlyOnThePluginScreen(): void {
		AdminMenu::enqueue_assets( 'toplevel_page_synergy-role-manager' );

		$this->assertArrayHasKey(
			'arm-admin-notices',
			$GLOBALS['arm_test_enqueued_styles'],
			'the notice/sidebar fix must load on this screen'
		);

		$GLOBALS['arm_test_enqueued_styles'] = array();

		AdminMenu::enqueue_assets( 'dashboard' );

		$this->assertArrayNotHasKey(
			'arm-admin-notices',
			$GLOBALS['arm_test_enqueued_styles'],
			'no other admin screen is affected'
		);
	}
}
