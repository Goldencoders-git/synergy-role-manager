<?php
if ( ! class_exists( 'WP_User_Query' ) ) {
    class WP_User_Query {
        /**
         * AUD-17: number of user queries constructed. RolesController must
         * not build one per role when count_users() is available; tests
         * assert this counter stays at ZERO for the aggregation path (the
         * N+1 regression guard). Reset by test_reset().
         *
         * @var int
         */
        public static $instances = 0;

        private $role = '';

        public function __construct( $args = array() ) {
            ++self::$instances;
            $this->role = is_array( $args ) && isset( $args['role'] ) ? (string) $args['role'] : '';
        }

        public function get_total(): int {
            return (int) ( $GLOBALS['arm_test_role_user_counts'][ $this->role ] ?? 0 );
        }
    }
}