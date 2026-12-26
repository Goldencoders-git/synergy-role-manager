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
        private $args = array();

        public function __construct( $args = array() ) {
            ++self::$instances;
            $this->args = is_array( $args ) ? $args : array();
            $this->role = isset( $this->args['role'] ) ? (string) $this->args['role'] : '';
        }

        public function get_total(): int {
            if ( '' !== $this->role ) {
                return (int) ( $GLOBALS['arm_test_role_user_counts'][ $this->role ] ?? 0 );
            }

            return count( $this->matching_users() );
        }

        /**
         * Role Lifecycle user picker: returns the modeled users filtered by
         * the search text and paginated (number/offset), shaped like
         * WP_User's get_results().
         */
        public function get_results() {
            $users   = $this->matching_users();
            $offset  = isset( $this->args['offset'] ) ? max( 0, (int) $this->args['offset'] ) : 0;
            $number  = isset( $this->args['number'] ) ? (int) $this->args['number'] : 0;

            if ( $number > 0 ) {
                $users = array_slice( $users, $offset, $number );
            } elseif ( $offset > 0 ) {
                $users = array_slice( $users, $offset );
            }

            $out = array();
            foreach ( $users as $user ) {
                $out[] = $user;
            }

            return $out;
        }

        private function matching_users(): array {
            $out = array();

            foreach ( (array) ( $GLOBALS['arm_test_users'] ?? array() ) as $id => $data ) {
                $user               = new stdClass();
                $user->ID           = (int) ( $data['ID'] ?? $id );
                $user->user_login   = (string) ( $data['user_login'] ?? ( 'user' . $id ) );
                $user->display_name = (string) ( $data['display_name'] ?? $user->user_login );
                $user->user_email   = (string) ( $data['user_email'] ?? ( $user->user_login . '@example.test' ) );

                if ( '' !== $this->role ) {
                    $roles = (array) ( $data['roles'] ?? array() );
                    if ( ! in_array( $this->role, $roles, true ) ) {
                        continue;
                    }
                }

                $search = isset( $this->args['search'] ) ? trim( (string) $this->args['search'], "* \t\n\r\0\x0B" ) : '';
                if ( '' !== $search ) {
                    $needle = strtolower( $search );
                    $hit    = false;
                    foreach ( array( $user->user_login, $user->display_name, $user->user_email ) as $field ) {
                        if ( false !== strpos( strtolower( $field ), $needle ) ) {
                            $hit = true;
                            break;
                        }
                    }
                    if ( ! $hit ) {
                        continue;
                    }
                }

                $out[] = $user;
            }

            if ( isset( $this->args['orderby'] ) && 'display_name' === $this->args['orderby'] ) {
                usort(
                    $out,
                    static function ( $a, $b ) {
                        $cmp = strcasecmp( (string) $a->display_name, (string) $b->display_name );
                        return 0 !== $cmp ? $cmp : ( (int) $a->ID <=> (int) $b->ID );
                    }
                );
            }

            return $out;
        }
    }
}
