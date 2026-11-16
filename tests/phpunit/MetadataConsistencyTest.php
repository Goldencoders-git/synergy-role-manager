<?php
/**
 * AUD-01 — PHP minimum-version and release-metadata alignment.
 *
 * The finding: the plugin header, composer.json and readme.txt disagreed
 * about the supported PHP floor (a stale 7.4 claim survived while the source
 * used union return types). The owner-approved minimum is PHP 8.2; every
 * declaration must say exactly that, and the release version must agree
 * between the plugin header and readme.
 *
 * Static by nature: this reads the metadata files, it never executes them.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class MetadataConsistencyTest extends TestCase {

	/** @var string */
	private static $plugin;

	/** @var string */
	private static $readme;

	/** @var string */
	private static $composer;

	public static function setUpBeforeClass(): void {
		$root           = dirname( __DIR__, 2 );
		self::$plugin   = (string) file_get_contents( $root . '/synergy-role-manager.php' );
		self::$readme   = (string) file_get_contents( $root . '/readme.txt' );
		self::$composer = (string) file_get_contents( $root . '/composer.json' );
	}

	public function test_every_metadata_file_declares_php_82(): void {
		$this->assertMatchesRegularExpression(
			'/^[ \t\/*#@]*Requires PHP:[ \t]*8\.2$/m',
			self::$plugin,
			'The plugin header must declare Requires PHP: 8.2.'
		);
		$this->assertMatchesRegularExpression(
			'/^[ \t\/*#@]*Requires PHP:[ \t]*8\.2$/m',
			self::$readme,
			'readme.txt must declare Requires PHP: 8.2.'
		);
		$this->assertMatchesRegularExpression(
			'/"php"\s*:\s*">=8\.2"/',
			self::$composer,
			'composer.json must require PHP >=8.2.'
		);
	}

	public function test_no_stale_php_minimum_survives_in_the_metadata(): void {
		foreach ( array( 'plugin header' => self::$plugin, 'readme' => self::$readme ) as $source => $text ) {
			$this->assertDoesNotMatchRegularExpression(
				'/Requires PHP:[ \t]*7\./',
				$text,
				"The {$source} must not claim a PHP 7.x floor."
			);
		}
		$composer = json_decode( self::$composer, true );
		$this->assertIsArray( $composer, 'composer.json must stay valid JSON.' );
		$this->assertSame( '>=8.2', $composer['require']['php'] ?? null );
	}

	public function test_release_version_agrees_between_header_and_readme(): void {
		$this->assertSame( 1, preg_match( '/^[ \t\/*#@]*Version:[ \t]*(\S+)$/m', self::$plugin, $header ) );
		$this->assertSame( 1, preg_match( '/^Stable tag:[ \t]*(\S+)$/m', self::$readme, $stable ) );
		$this->assertSame(
			$header[1],
			$stable[1],
			'The plugin header Version and readme Stable tag must be the same release.'
		);
	}

	public function test_declared_floor_matches_the_code_actually_used(): void {
		// The plugin relies on PHP 8 syntax (union types / named args in
		// signatures). A floor below 8.0 would be a runtime fatal, so the
		// declared 8.2 must not be lowered to satisfy a stale tool.
		$source = '';
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$source .= (string) file_get_contents( $file->getPathname() );
			}
		}
		$this->assertMatchesRegularExpression(
			'/\):\s*(?:[A-Za-z_\\\\][\w\\\\]*)\|(?:[A-Za-z_\\\\][\w\\\\]*)\s*\{/',
			$source,
			'Union return types are in use — the 8.2 floor is a real requirement, not decoration.'
		);
	}
}
