<?php
/**
 * Test double for the official RTL artifact: an authentic, ACTIVATED license.
 *
 * The real artifact is an ionCube-encoded blob that terminates the process
 * when the loader is missing, so automated tests substitute a plain PHP class
 * with the same surface (a class exposing isActive()). The gate treats it
 * exactly like the vendor file: it is resolved by path, required, reflected to
 * prove which file defined it, hashed, and then asked whether it is active.
 *
 * @package SynergyRoleManager\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ARMTest_License_Active {

	public function isActive() {
		return true;
	}
}
