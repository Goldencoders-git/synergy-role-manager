<?php
if ( ! class_exists( 'WP_User_Query' ) ) {
    class WP_User_Query {
        private $role = '';

        public function __construct( $args = array() ) {
            $this->role = is_array( $args ) && isset( $args['role'] ) ? (string) $args['role'] : '';
        }

        public function get_total(): int {
            return (int) ( $GLOBALS['arm_test_role_user_counts'][ $this->role ] ?? 0 );
        }
    }
}