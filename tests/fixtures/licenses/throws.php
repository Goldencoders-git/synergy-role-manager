<?php
/**
 * Test double for an artifact whose isActive() throws. A vendor artifact that
 * fails while reporting its state must be treated as unverifiable - it must
 * never take the site down, and it must never be treated as licensed.
 *
 * @package SynergyRoleManager\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ARMTest_License_Throws {

	public function isActive() {
		throw new \RuntimeException( 'license backend unavailable' );
	}
}
