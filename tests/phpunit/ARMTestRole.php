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
        // SRM-1115-013: targeted modeled write failure (the write is silently
        // dropped, exactly like a WP_Roles::update_option() failure that does
        // not persist). Tests verify read-back catches it and rolls back.
        $fail = $GLOBALS['arm_test_role_add_cap_fail'] ?? '';
        if ( '' !== $fail ) {
            $fail_caps = is_array( $fail ) ? $fail : array( $fail );
            if ( in_array( '*', $fail_caps, true ) || in_array( $cap, $fail_caps, true ) ) {
                return;
            }
        }

        $this->capabilities[ $cap ] = (bool) $grant;
    }

    public function remove_cap( string $cap ): void {
        $fail = $GLOBALS['arm_test_role_remove_cap_fail'] ?? '';
        if ( '' !== $fail ) {
            $fail_caps = is_array( $fail ) ? $fail : array( $fail );
            if ( in_array( '*', $fail_caps, true ) || in_array( $cap, $fail_caps, true ) ) {
                return;
            }
        }

        unset( $this->capabilities[ $cap ] );
    }
}
