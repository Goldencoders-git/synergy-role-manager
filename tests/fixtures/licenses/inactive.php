<?php
/**
 * Test double for the official RTL artifact: authentic, NOT activated.
 *
 * This is the ordinary expired/never-activated license: the file is the real
 * thing and its hash matches the pin, but the vendor class reports false.
 *
 * @package SynergyRoleManager\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ARMTest_License_Inactive {

	public function isActive() {
		return false;
	}
}
