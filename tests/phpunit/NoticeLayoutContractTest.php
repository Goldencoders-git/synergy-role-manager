<?php
/**
 * Defect B contracts: WordPress administration notices must stay readable
 * beside the plugin's fixed sidebar.
 *
 * The root cause was geometric, not a z-index accident: the sidebar is pinned
 * to the viewport and starts under the admin bar, so it painted over the
 * inline-start part of every notice that WordPress prints above the React
 * application. The fix reserves the sidebar's width for those notices with a
 * logical margin, on this plugin's screen only.
 *
 * These are source contracts; the layout itself needs a browser and a real
 * WordPress page (see the delivery report).
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class NoticeLayoutContractTest extends TestCase {

	private static function css(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/admin-notices.css' );
	}

	private static function admin_menu(): string {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/AdminMenu.php' );

		return (string) preg_replace( '#^\s*(//|\*|/\*).*$#m', '', $source );
	}

	public function testTheStylesheetReservesTheSidebarWidthForNotices(): void {
		$css = self::css();

		$this->assertStringContainsString(
			'body.toplevel_page_synergy-role-manager #wpbody-content > .notice',
			$css,
			'the rule must target notices on this plugin screen'
		);
		$this->assertStringContainsString( 'margin-inline-start: 270px', $css );
		$this->assertStringContainsString(
			'margin-inline-start: 10px',
			$css,
			'the narrow-screen layout (no permanent sidebar) keeps normal margins'
		);
		$this->assertStringContainsString( '@media screen and (max-width: 899.98px)', $css );
	}

	public function testTheStylesheetCoversEveryStandardNoticeType(): void {
		$css = self::css();

		foreach ( array( '.notice', '.notice-error', '.notice-warning', '.notice-success', '.notice-info', '.updated', '.error', '.update-nag' ) as $selector ) {
			$this->assertStringContainsString( $selector, $css, "the standard notice type $selector must be covered" );
		}
	}

	public function testTheStylesheetNeverTargetsOtherAdminScreens(): void {
		$css = self::css();

		$this->assertDoesNotMatchRegularExpression(
			'~^\s*(\.[a-z-]+|\#wpbody-content)\s*\{~m',
			$css,
			'every selector must be scoped to this plugin screen (no global notice overrides)'
		);
	}

	public function testNoticesAreRaisedAboveTheSidebarAsAFallback(): void {
		$css = self::css();

		$this->assertMatchesRegularExpression(
			'/#wpbody-content > \.notice,[\s\S]*?z-index: 1100;/',
			$css,
			'even an unforeseen overlap must never hide a notice behind the sidebar (appBar layer - 1 = 1099)'
		);
	}

	public function testTheStylesheetIsLoadedOnlyOnThePluginScreen(): void {
		$source = self::admin_menu();

		$this->assertStringContainsString( "'arm-admin-notices'", $source );
		$this->assertStringContainsString( 'assets/css/admin-notices.css', $source );

		$guard = strpos( $source, "if ( 'toplevel_page_' . self::PAGE_SLUG !== \$hook )" );
		$enqueue = strpos( $source, "'arm-admin-notices'" );

		$this->assertNotFalse( $guard, 'enqueue_assets() keeps its screen guard' );
		$this->assertNotFalse( $enqueue );
		$this->assertGreaterThan( $guard, $enqueue, 'the stylesheet is enqueued after the screen guard' );
	}

	public function testNoticesAreContainedInAScrollablePluginOwnedRegion(): void {
		$css = self::css();

		$this->assertStringContainsString( '.arm-admin-notices', $css );
		$this->assertStringContainsString( 'max-height: clamp(', $css );
		$this->assertStringContainsString( 'overflow-y: auto', $css );
		$this->assertStringContainsString( 'overscroll-behavior: contain', $css );
		$this->assertStringContainsString( '.arm-admin-notices:focus-visible', $css );
		$this->assertStringContainsString( '> .arm-admin-notices > .notice', $css );
	}

	public function testAdminMenuWrapsNoticesOnlyOnThePluginScreen(): void {
		require_once dirname( __DIR__, 2 ) . '/src/Admin/AdminMenu.php';

		$GLOBALS['arm_test_current_screen'] = 'dashboard';
		ob_start();
		\SynergyRoleManager\Admin\AdminMenu::open_notices_region();
		$dashboard_open = (string) ob_get_clean();
		$this->assertSame( '', $dashboard_open, 'no wrapper outside the plugin screen' );

		$GLOBALS['arm_test_current_screen'] = 'toplevel_page_synergy-role-manager';
		ob_start();
		\SynergyRoleManager\Admin\AdminMenu::open_notices_region();
		$plugin_open = (string) ob_get_clean();
		$this->assertStringContainsString( 'class="arm-admin-notices"', $plugin_open );
		$this->assertStringContainsString( 'role="region"', $plugin_open );
		$this->assertStringContainsString( 'aria-label="Administration notices"', $plugin_open );
		$this->assertStringContainsString( 'tabindex="0"', $plugin_open );

		ob_start();
		\SynergyRoleManager\Admin\AdminMenu::close_notices_region();
		$plugin_close = (string) ob_get_clean();
		$this->assertSame( '</div>', $plugin_close );

		ob_start();
		\SynergyRoleManager\Admin\AdminMenu::close_notices_region();
		$this->assertSame( '', (string) ob_get_clean(), 'closing twice cannot emit an unmatched tag' );
	}

	public function testAdminMenuHooksOpenBeforeAndCloseAfterAllNotices(): void {
		$source = self::admin_menu();

		$this->assertStringContainsString( "add_action( 'admin_notices', array( __CLASS__, 'open_notices_region' ), -1000000 )", $source );
		$this->assertStringContainsString( "add_action( 'all_admin_notices', array( __CLASS__, 'close_notices_region' ), 1000000 )", $source );
	}
}
