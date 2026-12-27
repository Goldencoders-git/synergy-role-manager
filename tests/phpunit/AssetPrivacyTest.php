<?php
/**
 * SRM-1115-027 regression: admin assets must not pull remote resources.
 *
 * The global stylesheet used to @import the Vazirmatn font from jsDelivr,
 * causing a third-party request (IP/privacy disclosure, CSP failure, broken
 * offline admin) on every plugin page. This static check locks both the
 * source stylesheet and the built dist CSS to no external URLs/imports.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class AssetPrivacyTest extends TestCase {

	/**
	 * Absolute filesystem paths to stylesheet sources and built CSS.
	 *
	 * @return string[]
	 */
	private function stylesheet_paths(): array {
		$root  = dirname( __DIR__, 2 );
		$paths = array( $root . '/assets/src/styles/global.scss' );

		foreach ( (array) glob( $root . '/assets/src/**/*.scss' ) as $file ) {
			$paths[] = $file;
		}
		foreach ( (array) glob( $root . '/assets/src/**/*.css' ) as $file ) {
			$paths[] = $file;
		}
		foreach ( (array) glob( $root . '/dist/*.css' ) as $file ) {
			$paths[] = $file;
		}

		return array_values( array_unique( $paths ) );
	}

	public function test_no_external_import_or_url_in_source_or_built_css(): void {
		$paths = $this->stylesheet_paths();

		// The source stylesheet and at least one built stylesheet must exist
		// so the check cannot pass vacuously on an empty list.
		$this->assertFileExists( dirname( __DIR__, 2 ) . '/assets/src/styles/global.scss' );
		$this->assertNotEmpty(
			glob( dirname( __DIR__, 2 ) . '/dist/*.css' ) ?: array(),
			'dist/app.css must exist for the built asset privacy check.'
		);

		foreach ( $paths as $path ) {
			$contents = (string) file_get_contents( $path );
			$this->assertDoesNotMatchRegularExpression(
				'/@import\s+(?:url\()?\s*[\'"]?(?:https?:)?\/\//i',
				$contents,
				$path . ' must not import external stylesheets.'
			);
			$this->assertDoesNotMatchRegularExpression(
				'/url\(\s*[\'"]?(?:https?:)?\/\//i',
				$contents,
				$path . ' must not reference external URL resources.'
			);
		}
	}

	public function test_global_stylesheet_has_no_external_urls_at_all(): void {
		$contents = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/src/styles/global.scss' );
		$this->assertDoesNotMatchRegularExpression(
			'#https?://#i',
			$contents,
			'global.scss must not contain external URLs; fonts/backgrounds are local or system.'
		);
	}
}
