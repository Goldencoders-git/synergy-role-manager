<?php
/**
 * Minimal WP_User double for Role Lifecycle tests.
 *
 * Only what RoleLifecycleService uses: the role list plus add_role(),
 * remove_role() and set_role(). All three persist into the same
 * $GLOBALS['arm_test_users'] store that get_userdata() reads, so a role change
 * made through the service is visible to the next read - exactly the
 * relationship the real WP_User has with usermeta.
 */
if ( ! class_exists( 'WP_User' ) ) {
    class WP_User {
        public $ID = 0;
        public $roles = array();
        public $display_name = '';
        public $user_login = '';

        public function __construct( $id = 0, $name = '', $site_id = 0 ) {
            $this->ID = (int) $id;
            $this->sync();
        }

        private function sync(): void {
            $data = $GLOBALS['arm_test_users'][ $this->ID ] ?? array();

            $this->roles        = array_values( array_map( 'strval', (array) ( $data['roles'] ?? array() ) ) );
            $this->display_name = (string) ( $data['display_name'] ?? ( $data['user_login'] ?? '' ) );
            $this->user_login   = (string) ( $data['user_login'] ?? '' );
        }

        private function persist(): void {
            if ( ! isset( $GLOBALS['arm_test_users'][ $this->ID ] ) ) {
                $GLOBALS['arm_test_users'][ $this->ID ] = array( 'ID' => $this->ID, 'meta' => array() );
            }

            $GLOBALS['arm_test_users'][ $this->ID ]['roles'] = array_values( $this->roles );
        }

        public function add_role( $role ) {
            $role = (string) $role;

            // SRM-1115-010: one-shot modeled failure (grant does not persist).
            if ( ! empty( $GLOBALS['arm_test_user_add_role_fail'] ) ) {
                return;
            }

            if ( '' !== $role && ! in_array( $role, $this->roles, true ) ) {
                $this->roles[] = $role;
                $this->persist();
            }
        }

        public function remove_role( $role ) {
            // SRM-1115-010: one-shot modeled failure (removal does not persist).
            if ( ! empty( $GLOBALS['arm_test_user_remove_role_fail'] ) ) {
                return;
            }

            $role        = (string) $role;
            $this->roles = array_values( array_filter( $this->roles, static function ( $current ) use ( $role ) {
                return $current !== $role;
            } ) );

            $this->persist();
        }

        public function set_role( $role ) {
            // SRM-1115-010: one-shot modeled failure (replace does not persist).
            if ( ! empty( $GLOBALS['arm_test_user_set_role_fail'] ) ) {
                return;
            }

            $role        = (string) $role;
            $this->roles = '' === $role ? array() : array( $role );

            $this->persist();
        }
    }
}
