<?php
/**
 * Test double that keeps the PRODUCTION artifact's file name and class name,
 * so the entry file's exact call (resolve_for_plugin on the plugin directory)
 * can be reproduced against an isolated directory.
 *
 * Only one file may define RTL_License_255c7cbb4a805598 in a process, so this
 * fixture is the single production-shaped double (activated). Other states are
 * covered by the uniquely-named fixtures.
 *
 * @package SynergyRoleManager\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RTL_License_255c7cbb4a805598 {

	public function isActive() {
		return true;
	}
}
