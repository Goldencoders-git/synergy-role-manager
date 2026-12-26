<?php
/**
 * Test double for an artifact that provides the expected class but no
 * isActive() method - a truncated or wrong-version vendor build.
 *
 * @package SynergyRoleManager\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ARMTest_License_NoMethod {

	public function license() {
		return 'unknown';
	}
}
