<?php
/**
 * Test double for a malformed artifact whose isActive() returns a truthy
 * non-boolean ('yes'). The gate must NOT activate: activation requires a
 * literal true, so a sloppy vendor build cannot unlock protected features by
 * accident.
 *
 * @package SynergyRoleManager\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ARMTest_License_Truthy {

	public function isActive() {
		return 'yes';
	}
}
