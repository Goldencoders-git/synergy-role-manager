<?php
/**
 * SRM-1115-028 regression: no stale backup files under assets/src.
 *
 * A dated backup (stylisRtlPlugin.js.bak-rtl-20261028-004229) lingered in the
 * source tree. Backup artifacts are dead repository clutter and can confuse
 * glob-based tooling; the active sources must be the only files present.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class RepositoryHygieneTest extends TestCase {

	public function test_no_backup_files_under_assets_src(): void {
		$base = dirname( __DIR__, 2 ) . '/assets/src';
		$this->assertDirectoryExists( $base );

		$offenders = array();
		$iterator  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$name = $file->getFilename();
			if ( preg_match( '/(\.bak(?:[-._].*)?|\.orig|\.old|~)$/i', $name ) ) {
				$offenders[] = $file->getPathname();
			}
		}

		$this->assertSame(
			array(),
			$offenders,
			'No backup/leftover files may remain under assets/src (SRM-1115-028).'
		);
	}

	public function test_known_leftover_backup_file_is_gone(): void {
		$this->assertFileDoesNotExist(
			dirname( __DIR__, 2 ) . '/assets/src/utils/stylisRtlPlugin.js.bak-rtl-20261028-004229'
		);
	}
}
