<?php
/**
 *
 * @package SynergyRoleManager\Tests
 */
namespace ARMTests;

class ARMTestRole {
    public $name;
    public $capabilities;

    public function __construct( string $role_key ) {
        if ( ! isset( $GLOBALS['arm_test_roles'][ $role_key ]['capabilities'] ) ) {
            $GLOBALS['arm_test_roles'][ $role_key ]['capabilities'] = array();
        }
        $this->name         = (string) ( $GLOBALS['arm_test_roles'][ $role_key ]['name'] ?? $role_key );
        $this->capabilities = &$GLOBALS['arm_test_roles'][ $role_key ]['capabilities'];
    }

    public function add_cap( string $cap, $grant = true ): void {
        $this->capabilities[ $cap ] = (bool) $grant;
    }

    public function remove_cap( string $cap ): void {
        unset( $this->capabilities[ $cap ] );
    }
}