<?php
/**
 * Entry-file licence contracts.
 *
 * The licensing mechanism is the ONE that already ships with this plugin:
 * the validation block in synergy-role-manager.php publishes two constants,
 * and the rest of the plugin reads them through LicenseManager. This test
 * protects that structure - including the product owner's temporary manual
 * activation, which is intentional during development and must not be removed.
 *
 * Assertions run on COMMENT-STRIPPED source, so a commented-out statement can
 * never satisfy them.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class LicenseEntryContractTest extends TestCase {

	private const APPROVED_PIN = '134014e533f02db93d96cf014695fc12ecc7ae28';

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	private static function code( string $relative ): string {
		$stripped = '';

		foreach ( token_get_all( (string) file_get_contents( self::root() . '/' . $relative ) ) as $token ) {
			if ( is_array( $token ) ) {
				if ( T_COMMENT === $token[0] || T_DOC_COMMENT === $token[0] ) {
					continue;
				}
				$stripped .= $token[1];
				continue;
			}
			$stripped .= $token;
		}

		return $stripped;
	}

	public function testTheArtifactPinIsTheApprovedOneAndAppearsOnce(): void {
		$code = self::code( 'synergy-role-manager.php' );

		$this->assertSame( 1, preg_match_all( '/([0-9a-f]{40})/', $code, $matches ) );
		$this->assertSame( self::APPROVED_PIN, $matches[1][0] );
	}

	public function testTheShippedArtifactIsUntouched(): void {
		$artifact = self::root() . '/RTL_License_255c7cbb4a805598.php';

		$this->assertFileExists( $artifact );
		$this->assertSame( self::APPROVED_PIN, sha1_file( $artifact ) );

		$entry = self::code( 'synergy-role-manager.php' );
		$this->assertGreaterThanOrEqual(
			1,
			substr_count( $entry, 'RTL_License_255c7cbb4a805598' ),
			'the official class name is the one the entry file validates'
		);
	}

	public function testTheTemporaryManualActivationIsPreserved(): void {
		$code = self::code( 'synergy-role-manager.php' );

		// Product owner's development switch: the licence stays active while the
		// product is being developed. It is intentional; do not remove it.
		// The temporary block is the LAST occurrence: it stands after the whole
		// validation block (including its catch) and before the constants, so
		// the single validation pass still runs first and its result cannot be
		// skipped.
		$catch      = strpos( $code, 'catch (\\ReflectionException' );
		$activation = strrpos( $code, '$rtlLicenseActive = true;' );
		$constants  = strpos( $code, "define('SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE'" );

		$this->assertNotFalse( $catch );
		$this->assertNotFalse( $activation );
		$this->assertNotFalse( $constants );
		$this->assertGreaterThan( $catch, $activation );
		$this->assertGreaterThan( $activation, $constants );

		$this->assertStringStartsWith(
			"\$rtlLicenseActive = true;\n                    \$rtlLicenseState  = 'active';",
			substr( $code, $activation ),
			'the temporary manual activation must remain in the entry file, unchanged'
		);
	}

	public function testTheConstantsArePublishedOnceAndGuarded(): void {
		$code = self::code( 'synergy-role-manager.php' );

		foreach ( array( 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_ACTIVE', 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_STATE' ) as $constant ) {
			$this->assertSame(
				1,
				substr_count( $code, "define('" . $constant . "'" ),
				$constant . ' must be defined exactly once per request'
			);
			$this->assertStringContainsString(
				"if (!defined('" . $constant . "'))",
				$code,
				$constant . ' must stay behind its !defined() guard'
			);
		}
	}

	public function testTheValidationSequenceIsUnchanged(): void {
		$code = self::code( 'synergy-role-manager.php' );

		$this->assertStringContainsString( 'class_exists($rtlLicenseClassName, false)', $code );
		$this->assertStringContainsString( "method_exists(\$rtlLicenseClassName, 'isActive')", $code );
		$this->assertStringContainsString( 'sha1_file($rtlLicenseFilePath)', $code );
		$this->assertStringContainsString( 'hash_equals(', $code );
		$this->assertStringContainsString( "->{'isActive'}() === true", $code );
	}

	public function testNoSecondLicensingAbstractionExists(): void {
		$this->assertFileDoesNotExist(
			self::root() . '/src/Licensing/LicenseGate.php',
			'the plugin must keep its single existing licensing mechanism'
		);

		$files = array( 'synergy-role-manager.php' );
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( self::root() . '/src', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			$path = str_replace( '\\', '/', (string) $file->getPathname() );
			if ( '.php' === substr( $path, -4 ) ) {
				$files[] = substr( $path, strlen( str_replace( '\\', '/', self::root() ) ) + 1 );
			}
		}

		foreach ( $files as $relative ) {
			$this->assertStringNotContainsString( 'LicenseGate', self::code( $relative ), $relative . ' must not reference a removed abstraction' );
		}
	}

	public function testLicenseStateIsReadThroughLicenseManagerOnly(): void {
		$offenders = array();
		$iterator  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( self::root() . '/src', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			$path = str_replace( '\\', '/', (string) $file->getPathname() );
			if ( '.php' !== substr( $path, -4 ) ) {
				continue;
			}
			$relative = substr( $path, strlen( str_replace( '\\', '/', self::root() ) ) + 1 );

			if ( 0 === strpos( $relative, 'src/Licensing/' ) ) {
				continue;
			}

			if ( false !== strpos( self::code( $relative ), 'SYNERGY_ROLE_MANAGER_RTL_LICENSE_' ) ) {
				$offenders[] = $relative;
			}
		}

		$this->assertSame( array(), $offenders, 'features must read the licence through LicenseManager' );
	}

	public function testProductionHasNoKnowledgeOfTestInputs(): void {
		$code = self::code( 'synergy-role-manager.php' );

		foreach ( array( 'ARM_LICENSE_SCENARIO', 'ARMTest_License', 'getenv(', '/tests/' ) as $marker ) {
			$this->assertStringNotContainsString( $marker, $code );
		}
	}
}
